<?php

namespace App\Support\PrInsights;

use App\Models\PrInsightPullRequest;
use Carbon\Carbon;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/**
 * Holt alle PRs (offen, gemergt, geschlossen) eines Repos samt Commits, Dateien,
 * Review-Anfragen und Reviews über GraphQL, neueste Aktualisierung zuerst, und
 * stuft sie per AiClassifier ein. Inkrementell: der Lauf endet beim ersten PR,
 * der älter ist als der Stand der letzten Synchronisierung.
 */
class GitHubInsightsSync
{
    private const PAGE_SIZE = 10;

    private const PAGE_ATTEMPTS = 4;

    /** Puffer gegen Uhrzeit-Versatz und PRs, die sich während des Laufs ändern. */
    private const WATERMARK_OVERLAP_MINUTES = 15;

    private const TEST_PATH = '~(^|/)(tests?|__tests__|spec|e2e)/|(Test\.php|\.(test|spec)\.[cm]?[jt]sx?)$~i';

    private const CODE_PATH = '~\.(php|[cm]?[jt]sx?|vue|py|go|rb|sql)$~i';

    private const JIRA_KEY = '/\b([A-Z][A-Z0-9]{1,9}-\d+)\b/';

    private const QUERY = <<<'GQL'
    query($owner: String!, $repo: String!, $first: Int!, $after: String) {
      repository(owner: $owner, name: $repo) {
        pullRequests(first: $first, after: $after, states: [OPEN, MERGED, CLOSED], orderBy: {field: UPDATED_AT, direction: DESC}) {
          pageInfo { hasNextPage endCursor }
          nodes {
            number title url state isDraft createdAt updatedAt mergedAt closedAt headRefName body
            author { __typename login }
            additions deletions changedFiles
            files(first: 100) { nodes { path additions deletions } }
            commits(first: 100) { totalCount nodes { commit { committedDate message } } }
            recentCommits: commits(last: 10) {
              nodes { commit { statusCheckRollup { contexts(first: 40) { nodes {
                __typename
                ... on CheckRun { name status conclusion }
                ... on StatusContext { context state }
              } } } } }
            }
            reviewRequests(first: 20) { nodes { requestedReviewer { __typename ... on User { login } ... on Team { slug } } } }
            timelineItems(first: 50, itemTypes: [REVIEW_REQUESTED_EVENT, READY_FOR_REVIEW_EVENT]) {
              nodes {
                __typename
                ... on ReviewRequestedEvent { createdAt requestedReviewer { ... on User { login } } }
                ... on ReadyForReviewEvent { createdAt }
              }
            }
            reviews(first: 50) {
              nodes { id author { __typename login } state submittedAt body comments(first: 50) { totalCount nodes { createdAt body replyTo { id } } } }
            }
          }
        }
      }
    }
    GQL;

    public function __construct(private readonly AiClassifier $classifier) {}

    /**
     * @param  ?int  $days  Rückblick erzwingen (Backfill); null = ab letztem Stand
     * @return array{prs: int, pages: int, errors: array<int, string>, tokenMissing: bool}
     */
    public function syncRepo(string $repo, ?int $days = null, int $maxPages = 10): array
    {
        $result = ['prs' => 0, 'pages' => 0, 'errors' => [], 'tokenMissing' => false];

        $token = config('planstack.github_token');
        if (empty($token)) {
            $result['tokenMissing'] = true;

            return $result;
        }

        [$owner, $name] = array_pad(explode('/', $repo, 2), 2, null);
        if (! $owner || ! $name) {
            $result['errors'][] = "{$repo}: ungültiges Repo-Format (erwartet owner/name)";

            return $result;
        }

        $since = $this->since($repo, $days);
        $client = $this->client((string) $token);
        $after = null;
        $size = self::PAGE_SIZE;
        $attempts = 0;

        while ($result['pages'] < $maxPages) {
            $page = $this->fetchPage($client, $owner, $name, $size, $after);

            if ($page['error'] !== null) {
                $result['errors'][] = "{$repo}: {$page['error']}";
                if (++$attempts >= self::PAGE_ATTEMPTS) {
                    break;
                }
                $size = max(1, intdiv($size, 2));

                continue;
            }

            $attempts = 0;
            $size = min(self::PAGE_SIZE, $size * 2);
            $result['pages']++;
            $reachedOld = false;

            foreach ($page['nodes'] as $node) {
                if (Carbon::parse($node['updatedAt'])->lt($since)) {
                    $reachedOld = true;
                    break;
                }
                $this->store($repo, $node);
                $result['prs']++;
            }

            if ($reachedOld || ! ($page['pageInfo']['hasNextPage'] ?? false)) {
                break;
            }
            $after = $page['pageInfo']['endCursor'] ?? null;
        }

        return $result;
    }

    private function since(string $repo, ?int $days): Carbon
    {
        if ($days !== null) {
            return now()->subDays($days);
        }

        $latest = PrInsightPullRequest::query()->where('repo', $repo)->max('gh_updated_at');

        return $latest !== null
            ? Carbon::parse($latest)->subMinutes(self::WATERMARK_OVERLAP_MINUTES)
            : now()->subDays((int) config('planstack.pr_insights.backfill_days', 60));
    }

    /**
     * @param  array<string, mixed>  $node
     */
    private function store(string $repo, array $node): void
    {
        $authorLogin = (string) (data_get($node, 'author.login') ?? 'ghost');
        $authorIsBot = $this->isBot($node['author'] ?? null);

        $commits = collect(data_get($node, 'commits.nodes', []))->pluck('commit')->filter()->values();
        $messages = $commits->pluck('message')->map(fn ($m) => (string) $m)->all();
        $commitTimes = $commits->pluck('committedDate')->filter()->values()->all();
        $lastCommit = $commits->last();
        $ciStates = collect(data_get($node, 'recentCommits.nodes', []))
            ->map(fn ($c) => $this->ciState(data_get($c, 'commit.statusCheckRollup.contexts.nodes')));

        $files = $this->fileStats(data_get($node, 'files.nodes', []));
        $requests = $this->reviewRequests(data_get($node, 'timelineItems.nodes', []));
        $readyAt = $this->readyAt($node);
        $diffLines = (int) $node['additions'] + (int) $node['deletions'];

        $pr = $this->classifier->classifyPullRequest($authorIsBot, $node['body'] ?? null, $node['headRefName'] ?? null, $messages);

        $title = (string) $node['title'];
        preg_match(self::JIRA_KEY, ($node['headRefName'] ?? '').' '.$title, $jira);

        DB::transaction(function () use ($repo, $node, $authorLogin, $authorIsBot, $commits, $commitTimes, $lastCommit, $ciStates, $files, $requests, $readyAt, $diffLines, $pr, $title, $jira, $messages) {
            $model = PrInsightPullRequest::query()->updateOrCreate(
                ['repo' => $repo, 'number' => (int) $node['number']],
                [
                    'title' => mb_substr($title, 0, 500),
                    'url' => (string) $node['url'],
                    'author_login' => $authorLogin,
                    'author_is_bot' => $authorIsBot,
                    'state' => (string) $node['state'],
                    'is_draft' => (bool) $node['isDraft'],
                    'head_ref' => mb_substr((string) ($node['headRefName'] ?? ''), 0, 255) ?: null,
                    'jira_key' => $jira[1] ?? null,
                    'gh_created_at' => $this->time($node['createdAt'] ?? null),
                    'gh_updated_at' => $this->time($node['updatedAt'] ?? null),
                    'ready_at' => $readyAt,
                    'merged_at' => $this->time($node['mergedAt'] ?? null),
                    'closed_at' => $this->time($node['closedAt'] ?? null),
                    'additions' => (int) $node['additions'],
                    'deletions' => (int) $node['deletions'],
                    'changed_files' => (int) $node['changedFiles'],
                    'test_files' => $files['testFiles'],
                    'test_additions' => $files['testAdditions'],
                    'prod_additions' => $files['prodAdditions'],
                    'commits_count' => (int) data_get($node, 'commits.totalCount', count($messages)),
                    'ai_commits' => $pr['aiCommits'],
                    'red_commits' => $ciStates->filter(fn ($state) => $state === 'FAILURE')->count(),
                    'commit_times' => $commitTimes,
                    'last_commit_at' => $this->time($lastCommit['committedDate'] ?? null),
                    'ci_state' => $ciStates->last(),
                    'pending_reviewers' => $this->pendingReviewers(data_get($node, 'reviewRequests.nodes', [])),
                    'review_requests' => $requests,
                    'ai_origin' => $pr['origin'],
                    'ai_signals' => $pr['signals'],
                    'is_revert' => str_starts_with($title, 'Revert "'),
                    'synced_at' => now(),
                ],
            );

            $model->reviews()->delete();

            $fingerprints = (array) config('planstack.pr_insights.review_fingerprints', []);
            foreach (data_get($node, 'reviews.nodes', []) as $review) {
                $login = (string) (data_get($review, 'author.login') ?? 'ghost');
                $isBot = $this->isBot($review['author'] ?? null);
                $submittedAt = $this->time($review['submittedAt'] ?? null);
                if ($submittedAt === null) {
                    continue; // noch ausstehende (pending) Review
                }

                $requestedAt = isset($requests[$login]) ? Carbon::parse($requests[$login]) : $readyAt;
                if ($requestedAt !== null && $requestedAt->gt($submittedAt)) {
                    $requestedAt = $readyAt !== null && $readyAt->lte($submittedAt) ? $readyAt : null;
                }

                $comments = data_get($review, 'comments.nodes', []);
                $isReply = $review['state'] === 'COMMENTED'
                    && trim((string) ($review['body'] ?? '')) === ''
                    && $comments !== []
                    && collect($comments)->every(fn ($c) => data_get($c, 'replyTo.id') !== null);
                $class = $this->classifier->classifyReview(
                    $isBot,
                    $review['body'] ?? null,
                    $comments,
                    $fingerprints,
                    $requestedAt?->diffInMinutes($submittedAt),
                    $diffLines,
                );

                $model->reviews()->create([
                    'node_id' => (string) $review['id'],
                    'author_login' => $login,
                    'author_is_bot' => $isBot,
                    'is_own' => $login === $authorLogin,
                    'is_reply' => $isReply,
                    'state' => (string) $review['state'],
                    'submitted_at' => $submittedAt,
                    'requested_at' => $requestedAt,
                    'body_length' => mb_strlen((string) ($review['body'] ?? '')),
                    'comments_count' => (int) data_get($review, 'comments.totalCount', count($comments)),
                    'followed_by_commit' => $commits->contains(fn ($c) => isset($c['committedDate']) && Carbon::parse($c['committedDate'])->gt($submittedAt)),
                    'ai_origin' => $class['origin'],
                    'ai_signals' => $class['signals'],
                ]);
            }
        });
    }

    /**
     * @param  array<int, array<string, mixed>>  $files
     * @return array{testFiles: int, testAdditions: int, prodAdditions: int}
     */
    private function fileStats(array $files): array
    {
        $stats = ['testFiles' => 0, 'testAdditions' => 0, 'prodAdditions' => 0];

        foreach ($files as $file) {
            $path = (string) ($file['path'] ?? '');
            if (preg_match(self::TEST_PATH, $path) === 1) {
                $stats['testFiles']++;
                $stats['testAdditions'] += (int) ($file['additions'] ?? 0);
            } elseif (preg_match(self::CODE_PATH, $path) === 1 && ! str_contains($path, '/migrations/')) {
                $stats['prodAdditions'] += (int) ($file['additions'] ?? 0);
            }
        }

        return $stats;
    }

    /**
     * Erste Review-Anfrage je Login.
     *
     * @param  array<int, array<string, mixed>>  $items
     * @return array<string, string>
     */
    private function reviewRequests(array $items): array
    {
        $requests = [];
        foreach ($items as $item) {
            $login = data_get($item, 'requestedReviewer.login');
            if (($item['__typename'] ?? null) === 'ReviewRequestedEvent' && $login && ! isset($requests[$login])) {
                $requests[$login] = (string) $item['createdAt'];
            }
        }

        return $requests;
    }

    /**
     * @param  array<string, mixed>  $node
     */
    private function readyAt(array $node): ?Carbon
    {
        $ready = collect(data_get($node, 'timelineItems.nodes', []))
            ->where('__typename', 'ReadyForReviewEvent')
            ->pluck('createdAt')
            ->last();

        if ($ready === null && ($node['isDraft'] ?? false)) {
            return null;
        }

        return $this->time($ready ?? ($node['createdAt'] ?? null));
    }

    /**
     * @param  array<int, array<string, mixed>>  $nodes
     * @return array<int, string>
     */
    private function pendingReviewers(array $nodes): array
    {
        return collect($nodes)
            ->map(fn ($n) => data_get($n, 'requestedReviewer.login') ?? (($slug = data_get($n, 'requestedReviewer.slug')) ? '@'.$slug : null))
            ->filter()
            ->values()
            ->all();
    }

    /**
     * CI-Zustand eines Commits aus den Einzel-Checks. Der Approval-Check ist bis zum
     * Approve rot und sagt nichts über den Code — er zählt nicht mit.
     */
    private function ciState(mixed $contexts): ?string
    {
        if (! is_array($contexts) || $contexts === []) {
            return null;
        }

        $ignored = (string) config('planstack.approval_check_name');
        $running = false;

        foreach ($contexts as $ctx) {
            $name = (string) ($ctx['name'] ?? $ctx['context'] ?? '');
            if (! is_array($ctx) || $name === $ignored || ($name !== '' && str_ends_with($ignored, '/ '.$name))) {
                continue;
            }
            if (($ctx['__typename'] ?? null) === 'CheckRun') {
                if (($ctx['status'] ?? null) !== 'COMPLETED') {
                    $running = true;
                } elseif (! in_array($ctx['conclusion'] ?? null, ['SUCCESS', 'NEUTRAL', 'SKIPPED'], true)) {
                    return 'FAILURE';
                }
            } elseif (in_array($ctx['state'] ?? null, ['FAILURE', 'ERROR'], true)) {
                return 'FAILURE';
            } elseif (in_array($ctx['state'] ?? null, ['PENDING', 'EXPECTED'], true)) {
                $running = true;
            }
        }

        return $running ? 'PENDING' : 'SUCCESS';
    }

    /**
     * @param  ?array<string, mixed>  $author
     */
    private function isBot(?array $author): bool
    {
        if ($author === null) {
            return false;
        }

        $login = (string) ($author['login'] ?? '');

        return ($author['__typename'] ?? null) === 'Bot'
            || str_ends_with($login, '[bot]')
            || in_array(strtolower($login), ['coderabbitai', 'copilot', 'renovate', 'dependabot', 'github-actions'], true);
    }

    private function time(?string $value): ?Carbon
    {
        return $value ? Carbon::parse($value)->utc() : null;
    }

    /**
     * @return array{nodes: array<int, array<string, mixed>>, pageInfo: array<string, mixed>, error: ?string}
     */
    private function fetchPage(PendingRequest $client, string $owner, string $name, int $first, ?string $after): array
    {
        $empty = ['nodes' => [], 'pageInfo' => []];

        try {
            $response = $client->post('/graphql', [
                'query' => self::QUERY,
                'variables' => ['owner' => $owner, 'repo' => $name, 'first' => $first, 'after' => $after],
            ]);
        } catch (ConnectionException $e) {
            return $empty + ['error' => $e->getMessage()];
        }

        if ($response->failed()) {
            return $empty + ['error' => "HTTP {$response->status()}"];
        }

        $conn = data_get($response->json(), 'data.repository.pullRequests');
        if (! is_array($conn) || ! is_array($conn['nodes'] ?? null)) {
            $messages = collect($response->json('errors', []))->pluck('message')->filter()->implode('; ');

            return $empty + ['error' => $messages !== '' ? $messages : 'keine PR-Daten (Repo unbekannt oder kein Zugriff?)'];
        }

        return ['nodes' => $conn['nodes'], 'pageInfo' => (array) ($conn['pageInfo'] ?? []), 'error' => null];
    }

    private function client(string $token): PendingRequest
    {
        return Http::baseUrl(rtrim((string) config('planstack.github_api'), '/'))
            ->acceptJson()
            ->withHeaders(['User-Agent' => 'planstack'])
            ->withToken($token)
            ->withOptions(['verify' => config('planstack.github_verify_ssl', true)])
            ->timeout(60);
    }
}
