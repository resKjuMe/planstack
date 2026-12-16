<?php

namespace App\Support;

use App\Enums\PullRequestState;
use App\Models\PullRequest;
use App\Models\PullRequestReview;
use App\Models\ReviewPost;
use App\Models\User;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Trägt nachträglich ein, welche Review-Iterationen offener PRs schon am PR
 * gepostet wurden: GitHub-Reviews und Kommentare, die an ihrem Text als Post aus
 * Planstack (Einleitung) oder aus ps-review (Zahlenzeile) erkennbar sind.
 */
class ReviewPostBackfill
{
    /**
     * @return array{prs: int, found: int, created: int, skipped: int, failures: list<string>, rows: list<array<string, mixed>>}
     */
    public function run(bool $dryRun = false): array
    {
        $token = config('planstack.github_token');
        if (empty($token)) {
            throw new RuntimeException('Kein GITHUB_TOKEN konfiguriert.');
        }
        $client = Http::baseUrl(rtrim((string) config('planstack.github_api'), '/'))
            ->acceptJson()
            ->withHeaders(['User-Agent' => 'planstack'])
            ->withOptions(['verify' => config('planstack.github_verify_ssl', true)])
            ->withToken((string) $token)
            ->timeout(20)
            ->retry(2, 250, throw: false);

        $result = ['prs' => 0, 'found' => 0, 'created' => 0, 'skipped' => 0, 'failures' => [], 'rows' => []];
        $pullRequests = PullRequest::query()
            ->where('state', PullRequestState::OPEN)
            ->whereHas('reviews', fn ($q) => $q->finished())
            ->with(['reviews' => fn ($q) => $q->finished()->with('posts')])
            ->get();

        foreach ($pullRequests as $pr) {
            $result['prs']++;
            try {
                $candidates = $this->candidates($client, $pr);
            } catch (RuntimeException $e) {
                $result['failures'][] = "{$pr->repository}#{$pr->pull_request_id}: {$e->getMessage()}";

                continue;
            }
            $known = $pr->reviews->flatMap->posts->pluck('github_id')->filter()->all();

            foreach ($candidates as $candidate) {
                $result['found']++;
                $review = $this->iterationFor($pr, $candidate);
                if ($review === null || in_array($candidate['github_id'], $known, true)) {
                    $result['skipped']++;

                    continue;
                }
                $row = [
                    'pull_request_review_id' => $review->id,
                    'user_id' => $candidate['user']?->id,
                    'source' => $candidate['source'],
                    'kind' => $candidate['kind'],
                    'event' => $candidate['event'],
                    'github_id' => $candidate['github_id'],
                    'url' => $candidate['url'],
                    'commit_sha' => $candidate['commit_sha'] ?? $review->commit_sha,
                    'inline_comments' => $candidate['inline_comments'],
                    'findings_posted' => null,
                    'posted_at' => $candidate['posted_at'],
                ];
                $result['rows'][] = ['pr' => "{$pr->repository}#{$pr->pull_request_id}", 'review' => $review->id, ...$row];
                if (! $dryRun) {
                    $review->posts()->create($row);
                }
                $known[] = $candidate['github_id'];
                $result['created']++;
            }
        }

        return $result;
    }

    /**
     * @return Collection<int, array{kind: string, source: string, event: ?string, github_id: int, url: ?string, commit_sha: ?string, inline_comments: int, posted_at: Carbon, user: ?User}>
     */
    private function candidates(PendingRequest $client, PullRequest $pr): Collection
    {
        $base = "repos/{$pr->repository}";
        $inline = $this->pages($client, "{$base}/pulls/{$pr->pull_request_id}/comments")->countBy('pull_request_review_id');

        $reviews = $this->pages($client, "{$base}/pulls/{$pr->pull_request_id}/reviews")
            ->map(function (array $r) use ($pr, $inline) {
                $source = $this->sourceOf((string) ($r['body'] ?? ''));

                return $source === null || empty($r['submitted_at']) ? null : [
                    'kind' => ReviewPost::KIND_REVIEW,
                    'source' => $source,
                    'event' => match ($r['state'] ?? null) {
                        'APPROVED' => 'APPROVE',
                        'CHANGES_REQUESTED' => 'REQUEST_CHANGES',
                        default => 'COMMENT',
                    },
                    'github_id' => (int) $r['id'],
                    'url' => $r['html_url'] ?? null,
                    'commit_sha' => $r['commit_id'] ?? null,
                    'inline_comments' => (int) ($inline[$r['id']] ?? 0),
                    'posted_at' => Carbon::parse($r['submitted_at']),
                    'user' => $this->userOf($pr, $source, (string) ($r['body'] ?? ''), data_get($r, 'user.login')),
                ];
            });

        $comments = $this->pages($client, "{$base}/issues/{$pr->pull_request_id}/comments")
            ->map(fn (array $c) => $this->sourceOf((string) ($c['body'] ?? '')) !== ReviewPost::SOURCE_SKILL ? null : [
                'kind' => ReviewPost::KIND_COMMENT,
                'source' => ReviewPost::SOURCE_SKILL,
                'event' => null,
                'github_id' => (int) $c['id'],
                'url' => $c['html_url'] ?? null,
                'commit_sha' => null,
                'inline_comments' => 0,
                'posted_at' => Carbon::parse($c['created_at']),
                'user' => PullRequest::resolveAuthor($pr->organization_id, data_get($c, 'user.login')),
            ]);

        return $reviews->concat($comments)->filter()->values();
    }

    /** Planstack-Post an der Einleitung, ps-review an der Zahlenzeile „Findings · Kritisch“. */
    private function sourceOf(string $body): ?string
    {
        $intros = [__('pull_requests.post_intro', [], 'de'), __('pull_requests.post_intro', [], 'en')];
        if (Str::startsWith(ltrim($body), $intros)) {
            return ReviewPost::SOURCE_PLANSTACK;
        }

        return preg_match('/\*\*Findings:\*\*\s*\d+\s*·\s*\*\*Kritisch:\*\*/u', $body) === 1 ? ReviewPost::SOURCE_SKILL : null;
    }

    /** Planstack postet mit dem Organisations-Token und unterschreibt mit „— Name“. */
    private function userOf(PullRequest $pr, string $source, string $body, ?string $login): ?User
    {
        if ($source === ReviewPost::SOURCE_SKILL) {
            return PullRequest::resolveAuthor($pr->organization_id, $login);
        }
        $last = Str::afterLast(rtrim($body), "\n");
        if (! Str::startsWith($last, '— ')) {
            return null;
        }

        return User::query()->where('organization_id', $pr->organization_id)->where('name', trim(Str::after($last, '— ')))->first();
    }

    /**
     * Iteration, zu der der Post gehört: das zuletzt davor abgeschlossene Review,
     * bevorzugt auf demselben Commit und von derselben Person.
     *
     * @param  array{commit_sha: ?string, posted_at: Carbon, user: ?User}  $candidate
     */
    private function iterationFor(PullRequest $pr, array $candidate): ?PullRequestReview
    {
        $before = $pr->reviews
            ->filter(fn (PullRequestReview $r) => $r->review_finished_at !== null && $r->review_finished_at->lte($candidate['posted_at']))
            ->sortByDesc(fn (PullRequestReview $r) => [$r->review_finished_at->getTimestamp(), $r->id]);
        $sha = $candidate['commit_sha'];
        $sameCommit = $sha === null ? collect() : $before->filter(fn (PullRequestReview $r) => $r->commit_sha !== null
            && (Str::startsWith($sha, $r->commit_sha) || Str::startsWith($r->commit_sha, $sha)));
        $pool = $sameCommit->isNotEmpty() ? $sameCommit : $before;
        $user = $candidate['user'];

        return ($user ? $pool->firstWhere('reviewer_id', $user->id) : null) ?? $pool->first();
    }

    /**
     * @return Collection<int, array<string, mixed>>
     */
    private function pages(PendingRequest $client, string $path): Collection
    {
        $items = collect();
        for ($page = 1; $page <= 10; $page++) {
            $response = $client->get($path, ['per_page' => 100, 'page' => $page]);
            if (! $response->successful()) {
                throw new RuntimeException("GitHub {$response->status()} für {$path}");
            }
            $chunk = $response->json();
            $items = $items->concat($chunk);
            if (count($chunk) < 100) {
                break;
            }
        }

        return $items;
    }
}
