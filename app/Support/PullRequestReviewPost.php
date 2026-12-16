<?php

namespace App\Support;

use App\Models\PullRequest;
use App\Models\PullRequestReview;
use App\Models\ReviewFinding;
use App\Models\User;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Postet ausgewählte Befunde mit eigenem Kommentar und favorisierter Lösung als
 * GitHub-Review mit Bitte um Korrektur. Befunde mit Datei und Zeile landen als
 * Inline-Kommentar am Code, der Rest im Review-Text.
 */
class PullRequestReviewPost
{
    private const MAX_BODY = 60000;

    /**
     * @param  list<array{finding: ReviewFinding, comment: string, option: ?array{letter: ?string, text: string}}>  $items
     * @return array{url: string, github_id: ?int, event: string, commit_sha: ?string, inline_comments: int}
     *
     * @throws RuntimeException ohne Token oder wenn GitHub die Review ablehnt
     */
    public function post(PullRequest $pr, PullRequestReview $review, array $items, string $general, User $user): array
    {
        $token = config('planstack.github_token');
        if (empty($token)) {
            throw new RuntimeException(__('pull_requests.post_no_token'));
        }

        $client = Http::baseUrl(rtrim((string) config('planstack.github_api'), '/'))
            ->acceptJson()
            ->withHeaders(['User-Agent' => 'planstack'])
            ->withOptions(['verify' => config('planstack.github_verify_ssl', true)])
            ->withToken((string) $token)
            ->timeout(30);
        $path = "repos/{$pr->repository}/pulls/{$pr->pull_request_id}/reviews";

        $inline = [];
        $rest = [];
        foreach ($items as $item) {
            if ($item['finding']->file && $item['finding']->line) {
                $inline[] = $item;
            } else {
                $rest[] = $item;
            }
        }
        $attempts = [];
        if ($inline !== []) {
            $attempts[] = ['REQUEST_CHANGES', true];
        }
        // Zeilen außerhalb des Diffs lehnt GitHub ab; eigene PRs erlauben kein „Changes requested“.
        $attempts[] = ['REQUEST_CHANGES', false];
        $attempts[] = ['COMMENT', false];

        $status = null;
        foreach ($attempts as [$event, $withInline]) {
            $payload = [
                'event' => $event,
                'body' => self::body($withInline ? $rest : $items, $general, $user, $withInline ? count($inline) : 0),
            ];
            if ($withInline) {
                $payload['comments'] = array_map(fn (array $i) => [
                    'path' => $i['finding']->file,
                    'line' => (int) $i['finding']->line,
                    'side' => 'RIGHT',
                    'body' => self::block($i, null),
                ], $inline);
                if ($review->commit_sha) {
                    $payload['commit_id'] = $review->commit_sha;
                }
            }

            $response = $this->send($client, $path, $payload);
            if ($response->successful()) {
                return [
                    'url' => (string) ($response->json('html_url') ?? "https://github.com/{$pr->repository}/pull/{$pr->pull_request_id}"),
                    'github_id' => is_numeric($response->json('id')) ? (int) $response->json('id') : null,
                    'event' => $event,
                    'commit_sha' => $response->json('commit_id') ?? ($withInline ? $review->commit_sha : $pr->last_commit),
                    'inline_comments' => $withInline ? count($inline) : 0,
                ];
            }
            $status = $response->status();
            if ($status !== 422) {
                break;
            }
        }

        throw new RuntimeException(__('pull_requests.post_github_failed', ['status' => $status]));
    }

    /**
     * @param  list<array{finding: ReviewFinding, comment: string, option: ?array{letter: ?string, text: string}}>  $items
     */
    public static function body(array $items, string $general, User $user, int $inlineCount = 0): string
    {
        $parts = [__('pull_requests.post_intro')];
        if (trim($general) !== '') {
            $parts[] = trim($general);
        }
        if ($inlineCount > 0) {
            $parts[] = __('pull_requests.post_inline_count', ['count' => $inlineCount]);
        }
        foreach ($items as $n => $item) {
            $parts[] = self::block($item, $n + 1);
        }
        $parts[] = "— {$user->name}";

        $body = implode("\n\n", $parts);

        return mb_strlen($body) > self::MAX_BODY ? mb_substr($body, 0, self::MAX_BODY)."\n\n…" : $body;
    }

    /**
     * Ein Befund: Überschrift (nummeriert im Review-Text), Kommentar, favorisierte
     * Lösung und der ursprüngliche Befundtext eingeklappt.
     *
     * @param  array{finding: ReviewFinding, comment: string, option: ?array{letter: ?string, text: string}}  $item
     */
    public static function block(array $item, ?int $number): string
    {
        $finding = $item['finding'];
        $level = __('pull_requests.level_'.$finding->level->value);
        $lines = [($number === null ? '**' : "### {$number}. ").$finding->title.($number === null ? "** ({$level})" : " ({$level})")];
        if ($number !== null && $finding->file) {
            $lines[] = '`'.$finding->file.($finding->line ? ":{$finding->line}" : '').'`';
        }
        if ($item['comment'] !== '') {
            $lines[] = $item['comment'];
        }
        if ($item['option'] !== null) {
            $label = $item['option']['letter'] ? __('pull_requests.post_favorite_letter', ['letter' => $item['option']['letter']]) : __('pull_requests.post_favorite');
            $lines[] = "**{$label}:** ".trim($item['option']['text']);
        }
        $message = trim((string) (FindingSuggestions::parse($finding->message)['before'] ?? $finding->message));
        if ($message !== '') {
            $lines[] = '<details><summary>'.__('pull_requests.post_finding_details')."</summary>\n\n{$message}\n\n</details>";
        }

        return implode("\n\n", $lines);
    }

    private function send(PendingRequest $client, string $path, array $payload): Response
    {
        try {
            return $client->post($path, $payload);
        } catch (ConnectionException $e) {
            throw new RuntimeException(__('pull_requests.post_github_failed', ['status' => $e->getMessage()]), previous: $e);
        }
    }
}
