<?php

namespace App\Support\PrInsights;

/**
 * Stuft PRs und Reviews nach ihren KI-Spuren ein. Fehlende Spuren beweisen keine
 * Handarbeit — deshalb „none" (keine Spuren) statt „manuell".
 *
 * Stufen: bot (Bot-Account) > sure (eindeutiger Marker) > likely (Indizien) > none.
 */
class AiClassifier
{
    public const BOT = 'bot';

    public const SURE = 'sure';

    public const LIKELY = 'likely';

    public const NONE = 'none';

    private const AI_TRAILER = '/^co-authored-by:\s*(?:claude|copilot|cursor|codex|gemini|.*noreply@anthropic\.com|.*\+copilot@users\.noreply\.github\.com)/im';

    private const PR_FOOTER = '/generated (?:with|by) \[?(?:claude code|cursor|copilot|codex)/i';

    private const AI_BRANCH = '/^(?:claude|codex|copilot|cursor|ai)[\/-]/i';

    private const FIX_REPLY = '/^(?:done|fixed|addressed|behoben|erledigt|umgesetzt|angepasst)\s+(?:in|mit|with)\s+`?[0-9a-f]{7,40}\b/imu';

    private const SEVERITY_HEAD = '/^\*\*(?:kritisch|wichtig|hinweis|nit|critical|major|minor|blocker)\*\*\s*[—–:-]/imu';

    private const STRUCTURE = [
        '/^#{2,3}\s/m',
        '/\*\*(?:kritisch|wichtig|hinweis|critical|major|minor|blocker|nit|severity|befund|finding)/iu',
        '/^\s*[-*]\s+\*\*[^*]+\*\*/m',
        '/\b(?:konfidenz|confidence)\b/iu',
    ];

    /** Mindestzahl Inline-Kommentare für den „gleichzeitig gepostet"-Befund. */
    private const BURST_MIN_COMMENTS = 3;

    /** Diff-Zeilen, ab denen eine Review innerhalb von FAST_MINUTES als auffällig schnell gilt. */
    private const FAST_LINES = 400;

    private const FAST_MINUTES = 10;

    /**
     * @param  array<int, string>  $commitMessages
     * @return array{origin: string, signals: array<int, string>, aiCommits: int}
     */
    public function classifyPullRequest(bool $authorIsBot, ?string $body, ?string $headRef, array $commitMessages): array
    {
        $aiCommits = count(array_filter($commitMessages, fn ($m) => preg_match(self::AI_TRAILER, (string) $m) === 1));

        if ($authorIsBot) {
            return ['origin' => self::BOT, 'signals' => ['bot_author'], 'aiCommits' => $aiCommits];
        }

        $sure = [];
        $likely = [];

        if ($body !== null && preg_match(self::PR_FOOTER, $body) === 1) {
            $sure[] = 'pr_footer';
        }
        if ($aiCommits > 0) {
            $sure[] = 'commit_trailer';
        }
        if ($headRef !== null && preg_match(self::AI_BRANCH, $headRef) === 1) {
            $likely[] = 'branch_name';
        }
        if ($body !== null && str_contains($body, '🤖') && ! in_array('pr_footer', $sure, true)) {
            $likely[] = 'robot_emoji';
        }

        return ['origin' => $this->origin($sure, $likely), 'signals' => [...$sure, ...$likely], 'aiCommits' => $aiCommits];
    }

    /**
     * @param  array<int, array{createdAt: ?string, body: ?string}>  $comments
     * @param  array<string, string>  $fingerprints  Regex => Name
     * @return array{origin: string, signals: array<int, string>}
     */
    public function classifyReview(
        bool $authorIsBot,
        ?string $body,
        array $comments,
        array $fingerprints,
        ?int $minutesSinceRequest,
        int $diffLines,
    ): array {
        if ($authorIsBot) {
            return ['origin' => self::BOT, 'signals' => ['bot_author']];
        }

        $texts = array_filter([(string) $body, ...array_map(fn ($c) => (string) ($c['body'] ?? ''), $comments)]);
        $all = implode("\n\n", $texts);

        $sure = [];
        foreach ($fingerprints as $regex => $name) {
            if (@preg_match($regex, $all) === 1) {
                $sure[] = 'fingerprint:'.$name;
            }
        }

        $likely = [];
        if (preg_match(self::FIX_REPLY, $all) === 1) {
            $likely[] = 'fix_reply';
        }
        if (preg_match(self::SEVERITY_HEAD, $all) === 1) {
            $likely[] = 'severity_head';
        }
        if ($this->isBurst($comments)) {
            $likely[] = 'burst';
        }
        $structureHits = count(array_filter(self::STRUCTURE, fn ($r) => preg_match($r, $all) === 1));
        if ($structureHits >= 2) {
            $likely[] = 'structure';
        }
        if ($minutesSinceRequest !== null && $minutesSinceRequest < self::FAST_MINUTES
            && $diffLines >= self::FAST_LINES && count($comments) >= 2) {
            $likely[] = 'fast';
        }

        return ['origin' => $this->origin($sure, $likely), 'signals' => [...$sure, ...$likely]];
    }

    /**
     * Mehrere Inline-Kommentare mit (fast) demselben Zeitstempel: per API in einem
     * Rutsch angelegt.
     *
     * @param  array<int, array{createdAt: ?string}>  $comments
     */
    private function isBurst(array $comments): bool
    {
        $times = array_values(array_filter(array_map(
            fn ($c) => isset($c['createdAt']) ? strtotime((string) $c['createdAt']) : false,
            $comments,
        )));

        if (count($times) < self::BURST_MIN_COMMENTS) {
            return false;
        }

        return max($times) - min($times) <= 2;
    }

    /**
     * @param  array<int, string>  $sure
     * @param  array<int, string>  $likely
     */
    private function origin(array $sure, array $likely): string
    {
        if ($sure !== []) {
            return self::SURE;
        }

        return $likely !== [] ? self::LIKELY : self::NONE;
    }
}
