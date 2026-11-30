<?php

namespace App\Support\PrInsights;

use App\Models\PrInsightPullRequest;
use App\Models\PrInsightReview;
use Carbon\Carbon;
use Illuminate\Support\Collection;

/**
 * Auswertungen der PR-Insights: Live-Sicht, KI-Anteil, Reviews, Tests.
 * Bot-PRs (Renovate & Co.) zählen nirgends mit; Bot-Reviews nur in „nur KI-geprüft".
 */
class InsightsPresenter
{
    private const WEEKS = 8;

    private const WINDOW_DAYS = 30;

    private const RUBBER_STAMP_LINES = 300;

    private const RUBBER_STAMP_MINUTES = 5;

    private const UNTESTED_MIN_ADDITIONS = 50;

    private const LIST_LIMIT = 15;

    /**
     * @return array<string, mixed>
     */
    public function payload(): array
    {
        $since = now()->subWeeks(self::WEEKS)->startOfWeek();

        $prs = PrInsightPullRequest::query()
            ->where('author_is_bot', false)
            ->where(fn ($q) => $q->where('gh_created_at', '>=', $since)->orWhere('state', 'OPEN'))
            ->with('reviews')
            ->get();

        $window = now()->subDays(self::WINDOW_DAYS);
        $recent = $prs->filter(fn ($pr) => $pr->gh_created_at?->gte($window));
        $merged = $prs->filter(fn ($pr) => $pr->merged_at?->gte($window));

        $reviews = PrInsightReview::query()
            ->where('submitted_at', '>=', $window)
            ->where('is_own', false)
            ->where('is_reply', false)
            ->with('pullRequest')
            ->get()
            ->filter(fn ($r) => $r->pullRequest !== null && ! $r->pullRequest->author_is_bot);
        $humanReviews = $reviews->where('author_is_bot', false);

        return [
            'syncedAt' => PrInsightPullRequest::query()->max('synced_at'),
            'windowDays' => self::WINDOW_DAYS,
            'live' => $this->pin($this->withPinnedPeople($this->live($prs))),
            'weekly' => $this->weekly($prs, $since),
            'compare' => [
                'ai' => $this->bucket($recent->filter(fn ($pr) => $this->isAi($pr->ai_origin)), $merged->filter(fn ($pr) => $this->isAi($pr->ai_origin))),
                'none' => $this->bucket($recent->where('ai_origin', AiClassifier::NONE), $merged->where('ai_origin', AiClassifier::NONE)),
            ],
            'activity' => $this->pin($this->activity($window)),
            'authors' => $this->pin($this->authors($recent, $merged)),
            'reviewers' => $this->pin($this->reviewers($humanReviews)),
            'matrix' => $this->matrix($humanReviews),
            'rubberStamps' => $this->rubberStamps($humanReviews),
            'aiOnly' => $this->aiOnly($merged),
            'untested' => $this->untested($merged),
            'reverts' => $merged->where('is_revert', true)->sortByDesc('merged_at')->take(self::LIST_LIMIT)
                ->map(fn ($pr) => $this->prRef($pr) + ['mergedAt' => $pr->merged_at?->toIso8601String()])->values()->all(),
        ];
    }

    /**
     * Pro Person: offene PRs, offene Review-Anfragen und worauf die letzten 24 h entfielen.
     *
     * @param  Collection<int, PrInsightPullRequest>  $prs
     * @return array<int, array<string, mixed>>
     */
    private function live(Collection $prs): array
    {
        $dayAgo = now()->subDay();
        $twoWeeksAgo = now()->subDays(14);
        $open = $prs->where('state', 'OPEN');
        $people = [];

        $person = function (string $login) use (&$people) {
            $people[$login] ??= [
                'login' => $login,
                'name' => $this->displayName($login),
                'openPrs' => [],
                'pendingReviews' => [],
                'coding' => 0,
                'fixing' => 0,
                'reviews' => 0,
                'aiReviews' => 0,
                'lastActivityAt' => null,
            ];

            return $login;
        };
        $touch = function (string $login, ?Carbon $at) use (&$people) {
            if ($at !== null && ($people[$login]['lastActivityAt'] === null || $at->gt($people[$login]['lastActivityAt']))) {
                $people[$login]['lastActivityAt'] = $at;
            }
        };

        foreach ($open as $pr) {
            $login = $person($pr->author_login);
            $people[$login]['openPrs'][] = $this->prRef($pr) + [
                'draft' => $pr->is_draft,
                'jira' => $pr->jira_key,
                'ci' => $pr->ci_state,
                'lastCommitAt' => $pr->last_commit_at?->toIso8601String(),
                'pendingReviewers' => array_map(fn ($l) => str_starts_with($l, '@') ? $l : $this->displayName($l), $pr->pending_reviewers ?? []),
            ];
            $touch($login, $pr->last_commit_at);

            foreach ($pr->pending_reviewers ?? [] as $reviewer) {
                if (str_starts_with($reviewer, '@')) {
                    continue;
                }
                $since = ($pr->review_requests ?? [])[$reviewer] ?? null;
                $people[$person($reviewer)]['pendingReviews'][] = $this->prRef($pr) + [
                    'author' => $this->displayName($pr->author_login),
                    'since' => $since,
                ];
            }
        }

        foreach ($prs as $pr) {
            $foreignReviews = $pr->reviews->where('is_own', false)->where('is_reply', false)->where('author_is_bot', false);
            $firstForeign = $foreignReviews->min('submitted_at');

            foreach ($pr->commit_times ?? [] as $time) {
                $at = Carbon::parse($time);
                if ($at->lt($dayAgo)) {
                    continue;
                }
                $login = $person($pr->author_login);
                $people[$login][$firstForeign !== null && $at->gt($firstForeign) ? 'fixing' : 'coding']++;
                $touch($login, $at);
            }

            foreach ($foreignReviews as $review) {
                if ($review->submitted_at?->lt($dayAgo)) {
                    continue;
                }
                $login = $person($review->author_login);
                $people[$login]['reviews']++;
                $people[$login]['aiReviews'] += $this->isAi($review->ai_origin) ? 1 : 0;
                $touch($login, $review->submitted_at);
            }
        }

        return collect($people)
            ->filter(fn ($p) => $p['openPrs'] !== [] || $p['pendingReviews'] !== [] || $p['lastActivityAt']?->gte($twoWeeksAgo))
            ->map(function ($p) {
                $counts = ['coding' => $p['coding'], 'fixing' => $p['fixing'], 'review' => $p['reviews']];
                $p['focus'] = max($counts) > 0 ? array_search(max($counts), $counts, true) : null;
                $p['lastActivityAt'] = $p['lastActivityAt']?->toIso8601String();

                return $p;
            })
            ->sortByDesc('lastActivityAt')
            ->values()
            ->all();
    }

    /**
     * Tägliche Aktivität je Person: Commits vor bzw. nach der ersten fremden Review
     * (Coding/Fixen), Reviews und Antworten (Thread-Antworten, Kommentare im eigenen PR).
     *
     * @return array<int, array<string, mixed>>
     */
    private function activity(Carbon $window): array
    {
        $tz = 'Europe/Berlin';
        $start = $window->copy()->setTimezone($tz)->startOfDay();
        $days = [];
        for ($d = $start->copy(); $d->lte(now($tz)); $d->addDay()) {
            $days[$d->toDateString()] = ['date' => $d->toDateString(), 'weekend' => $d->isWeekend(), 'coding' => 0, 'fixing' => 0, 'review' => 0, 'replies' => 0];
        }

        $people = [];
        $add = function (string $login, Carbon $at, string $kind) use (&$people, $days, $tz) {
            $key = $at->copy()->setTimezone($tz)->toDateString();
            if (! isset($days[$key])) {
                return;
            }
            $people[$login] ??= $days;
            $people[$login][$key][$kind]++;
        };

        $prs = PrInsightPullRequest::query()
            ->where('author_is_bot', false)
            ->where('gh_updated_at', '>=', $window)
            ->with('reviews')
            ->get();

        foreach ($prs as $pr) {
            $firstForeign = $pr->reviews->where('is_own', false)->where('is_reply', false)->where('author_is_bot', false)->min('submitted_at');

            foreach ($pr->commit_times ?? [] as $time) {
                $at = Carbon::parse($time);
                $add($pr->author_login, $at, $firstForeign !== null && $at->gt($firstForeign) ? 'fixing' : 'coding');
            }

            foreach ($pr->reviews as $review) {
                if ($review->author_is_bot || $review->submitted_at === null) {
                    continue;
                }
                $add($review->author_login, $review->submitted_at, $review->is_own || $review->is_reply ? 'replies' : 'review');
            }
        }

        $merged = $prs->filter(fn ($pr) => $pr->merged_at?->gte($window))->countBy('author_login');

        return collect($people)
            ->map(function (array $byDay, string $login) use ($merged) {
                $series = array_values($byDay);
                $totals = [];
                foreach (['coding', 'fixing', 'review', 'replies'] as $kind) {
                    $totals[$kind] = array_sum(array_column($series, $kind));
                }

                return [
                    'login' => $login,
                    'name' => $this->displayName($login),
                    'days' => $series,
                    'totals' => $totals,
                    'mergedPrs' => (int) ($merged[$login] ?? 0),
                    'activeDays' => count(array_filter($series, fn ($d) => $d['coding'] + $d['fixing'] + $d['review'] + $d['replies'] > 0)),
                ];
            })
            ->sortByDesc(fn ($p) => array_sum($p['totals']))
            ->values()
            ->all();
    }

    /**
     * @param  Collection<int, PrInsightPullRequest>  $prs
     * @return array<int, array<string, mixed>>
     */
    private function weekly(Collection $prs, Carbon $since): array
    {
        $weeks = [];
        for ($week = $since->copy(); $week->lte(now()); $week->addWeek()) {
            $weeks[$week->format('o-W')] = ['label' => $week->format('d.m.'), 'sure' => 0, 'likely' => 0, 'none' => 0, 'withTests' => 0, 'total' => 0];
        }

        foreach ($prs as $pr) {
            $key = $pr->gh_created_at?->format('o-W');
            if ($key === null || ! isset($weeks[$key])) {
                continue;
            }
            $weeks[$key][$pr->ai_origin === AiClassifier::BOT ? 'none' : $pr->ai_origin]++;
            $weeks[$key]['total']++;
            $weeks[$key]['withTests'] += $pr->test_files > 0 ? 1 : 0;
        }

        return array_values($weeks);
    }

    /**
     * @param  Collection<int, PrInsightPullRequest>  $created
     * @param  Collection<int, PrInsightPullRequest>  $merged
     * @return array<string, mixed>
     */
    private function bucket(Collection $created, Collection $merged): array
    {
        $testAdditions = $created->sum('test_additions');
        $prodAdditions = $created->sum('prod_additions');

        return [
            'prs' => $created->count(),
            'merged' => $merged->count(),
            'medianLeadHours' => $this->median($merged->map(fn ($pr) => $this->leadHours($pr))),
            'crRounds' => $this->avg($merged->map(fn ($pr) => $this->changeRequests($pr))),
            'testShare' => $this->share($created->filter(fn ($pr) => $pr->test_files > 0)->count(), $created->count()),
            'testRatio' => $prodAdditions > 0 ? round($testAdditions / $prodAdditions, 2) : null,
            'redCommits' => $this->avg($created->pluck('red_commits')),
            'medianSize' => $this->median($created->map(fn ($pr) => $pr->additions + $pr->deletions)),
            'reverts' => $merged->where('is_revert', true)->count(),
        ];
    }

    /**
     * @param  Collection<int, PrInsightPullRequest>  $created
     * @param  Collection<int, PrInsightPullRequest>  $merged
     * @return array<int, array<string, mixed>>
     */
    private function authors(Collection $created, Collection $merged): array
    {
        return $created->groupBy('author_login')
            ->map(function (Collection $prs, string $login) use ($merged) {
                $own = $merged->where('author_login', $login);

                return [
                    'login' => $login,
                    'name' => $this->displayName($login),
                    'prs' => $prs->count(),
                    'sure' => $prs->where('ai_origin', AiClassifier::SURE)->count(),
                    'likely' => $prs->where('ai_origin', AiClassifier::LIKELY)->count(),
                    'aiCommitShare' => $this->share($prs->sum('ai_commits'), $prs->sum('commits_count')),
                    'medianLeadHours' => $this->median($own->map(fn ($pr) => $this->leadHours($pr))),
                    'crRounds' => $this->avg($own->map(fn ($pr) => $this->changeRequests($pr))),
                    'testShare' => $this->share($prs->filter(fn ($pr) => $pr->test_files > 0)->count(), $prs->count()),
                    'redCommits' => $this->avg($prs->pluck('red_commits')),
                    'medianSize' => $this->median($prs->map(fn ($pr) => $pr->additions + $pr->deletions)),
                ];
            })
            ->sortByDesc('prs')
            ->values()
            ->all();
    }

    /**
     * @param  Collection<int, PrInsightReview>  $reviews
     * @return array<int, array<string, mixed>>
     */
    private function reviewers(Collection $reviews): array
    {
        return $reviews->groupBy('author_login')
            ->map(function (Collection $rs, string $login) {
                $firstPerPr = $rs->groupBy('pr_insight_pull_request_id')
                    ->map(fn (Collection $g) => $g->sortBy('submitted_at')->first())
                    ->filter(fn ($r) => $r->requested_at !== null);
                $withComments = $rs->filter(fn ($r) => $r->comments_count > 0);

                return [
                    'login' => $login,
                    'name' => $this->displayName($login),
                    'reviews' => $rs->count(),
                    'prs' => $rs->pluck('pr_insight_pull_request_id')->unique()->count(),
                    'sure' => $rs->where('ai_origin', AiClassifier::SURE)->count(),
                    'likely' => $rs->where('ai_origin', AiClassifier::LIKELY)->count(),
                    'approved' => $rs->where('state', 'APPROVED')->count(),
                    'changesRequested' => $rs->where('state', 'CHANGES_REQUESTED')->count(),
                    'avgComments' => $this->avg($rs->pluck('comments_count')),
                    'medianResponseHours' => $this->median($firstPerPr->map(fn ($r) => $r->requested_at->diffInMinutes($r->submitted_at) / 60)),
                    'effectiveShare' => $this->share($withComments->where('followed_by_commit', true)->count(), $withComments->count()),
                    'signals' => $rs->pluck('ai_signals')->flatten()->countBy()->sortDesc()->take(3)->keys()->all(),
                ];
            })
            ->sortByDesc('reviews')
            ->values()
            ->all();
    }

    /**
     * @param  Collection<int, PrInsightReview>  $reviews
     * @return array{reviewers: array<int, string>, authors: array<int, string>, cells: array<string, array<string, int>>}
     */
    private function matrix(Collection $reviews): array
    {
        $cells = [];
        foreach ($reviews->unique(fn ($r) => $r->author_login.'#'.$r->pr_insight_pull_request_id) as $review) {
            $reviewer = $this->displayName($review->author_login);
            $author = $this->displayName($review->pullRequest->author_login);
            $cells[$reviewer][$author] = ($cells[$reviewer][$author] ?? 0) + 1;
        }

        $authorTotals = [];
        foreach ($cells as $row) {
            foreach ($row as $author => $n) {
                $authorTotals[$author] = ($authorTotals[$author] ?? 0) + $n;
            }
        }
        arsort($authorTotals);
        uksort($cells, fn ($a, $b) => array_sum($cells[$b]) <=> array_sum($cells[$a]));

        return ['reviewers' => $this->pinNames(array_keys($cells)), 'authors' => $this->pinNames(array_keys($authorTotals)), 'cells' => $cells];
    }

    /**
     * Approve ohne Kommentar auf großem Diff, wenige Minuten nach der Anfrage.
     *
     * @param  Collection<int, PrInsightReview>  $reviews
     * @return array<int, array<string, mixed>>
     */
    private function rubberStamps(Collection $reviews): array
    {
        return $reviews
            ->filter(fn ($r) => $r->state === 'APPROVED' && $r->comments_count === 0 && $r->body_length < 30 && $r->requested_at !== null)
            ->filter(fn ($r) => $r->pullRequest->additions + $r->pullRequest->deletions >= self::RUBBER_STAMP_LINES)
            ->filter(fn ($r) => $r->requested_at->diffInMinutes($r->submitted_at) <= self::RUBBER_STAMP_MINUTES)
            ->sortByDesc('submitted_at')
            ->take(self::LIST_LIMIT)
            ->map(fn ($r) => $this->prRef($r->pullRequest) + [
                'reviewer' => $this->displayName($r->author_login),
                'author' => $this->displayName($r->pullRequest->author_login),
                'lines' => $r->pullRequest->additions + $r->pullRequest->deletions,
                'minutes' => (int) round($r->requested_at->diffInMinutes($r->submitted_at)),
            ])
            ->values()
            ->all();
    }

    /**
     * KI-PR, bei dem jede fremde Review von einem Bot oder einer KI stammt.
     *
     * @param  Collection<int, PrInsightPullRequest>  $merged
     * @return array<int, array<string, mixed>>
     */
    private function aiOnly(Collection $merged): array
    {
        return $merged
            ->filter(fn ($pr) => $this->isAi($pr->ai_origin))
            ->filter(function ($pr) {
                $foreign = $pr->reviews->where('is_own', false)->where('is_reply', false);

                return $foreign->isNotEmpty() && $foreign->every(fn ($r) => $r->ai_origin !== AiClassifier::NONE);
            })
            ->sortByDesc('merged_at')
            ->take(self::LIST_LIMIT)
            ->map(fn ($pr) => $this->prRef($pr) + [
                'author' => $this->displayName($pr->author_login),
                'reviewers' => $pr->reviews->where('is_own', false)->pluck('author_login')->unique()->map(fn ($l) => $this->displayName($l))->values()->all(),
            ])
            ->values()
            ->all();
    }

    /**
     * @param  Collection<int, PrInsightPullRequest>  $merged
     * @return array<int, array<string, mixed>>
     */
    private function untested(Collection $merged): array
    {
        return $merged
            ->filter(fn ($pr) => $pr->test_files === 0 && $pr->prod_additions >= self::UNTESTED_MIN_ADDITIONS)
            ->sortByDesc('prod_additions')
            ->take(self::LIST_LIMIT)
            ->map(fn ($pr) => $this->prRef($pr) + [
                'author' => $this->displayName($pr->author_login),
                'prodAdditions' => $pr->prod_additions,
            ])
            ->values()
            ->all();
    }

    /**
     * @return array{number: int, title: string, url: string, ai: string, signals: array<int, string>}
     */
    private function prRef(PrInsightPullRequest $pr): array
    {
        return [
            'number' => $pr->number,
            'title' => $pr->title,
            'url' => $pr->url,
            'ai' => $pr->ai_origin,
            'signals' => $pr->ai_signals ?? [],
        ];
    }

    /**
     * Angepinnte Personen auch ohne Aktivität als (leere) Karte zeigen.
     *
     * @param  array<int, array<string, mixed>>  $people
     * @return array<int, array<string, mixed>>
     */
    private function withPinnedPeople(array $people): array
    {
        $present = array_map(fn ($p) => mb_strtolower($p['name']), $people);

        foreach ((array) config('planstack.pr_insights.pinned', []) as $name) {
            if (! in_array(mb_strtolower($name), $present, true)) {
                $people[] = [
                    'login' => $name, 'name' => $name, 'openPrs' => [], 'pendingReviews' => [],
                    'coding' => 0, 'fixing' => 0, 'reviews' => 0, 'aiReviews' => 0,
                    'lastActivityAt' => null, 'focus' => null,
                ];
            }
        }

        return $people;
    }

    /**
     * Angepinnte Personen (PR_INSIGHTS_PINNED) in ihrer Reihenfolge nach vorn.
     *
     * @param  array<int, array<string, mixed>>  $rows
     * @return array<int, array<string, mixed>>
     */
    private function pin(array $rows): array
    {
        $rows = array_map(fn ($row) => $row + ['pinned' => $this->pinRank($row['name']) !== PHP_INT_MAX], $rows);
        usort($rows, fn ($a, $b) => $this->pinRank($a['name']) <=> $this->pinRank($b['name']));

        return $rows;
    }

    /**
     * @param  array<int, string>  $names
     * @return array<int, string>
     */
    private function pinNames(array $names): array
    {
        usort($names, fn ($a, $b) => $this->pinRank($a) <=> $this->pinRank($b));

        return $names;
    }

    private function pinRank(string $name): int
    {
        $pinned = array_map('mb_strtolower', (array) config('planstack.pr_insights.pinned', []));
        $rank = array_search(mb_strtolower($name), $pinned, true);

        return $rank === false ? PHP_INT_MAX : $rank;
    }

    private function changeRequests(PrInsightPullRequest $pr): int
    {
        return $pr->reviews->where('is_own', false)->where('is_reply', false)->where('author_is_bot', false)->where('state', 'CHANGES_REQUESTED')->count();
    }

    private function leadHours(PrInsightPullRequest $pr): ?float
    {
        $start = $pr->ready_at ?? $pr->gh_created_at;

        return $start !== null && $pr->merged_at !== null ? $start->diffInMinutes($pr->merged_at) / 60 : null;
    }

    private function isAi(?string $origin): bool
    {
        return in_array($origin, [AiClassifier::SURE, AiClassifier::LIKELY, AiClassifier::BOT], true);
    }

    /** vorname-nachname_clockodo → Vorname Nachname */
    private function displayName(string $login): string
    {
        $base = preg_replace('/_[a-z0-9]+$/i', '', $login) ?? $login;

        return ucwords(str_replace('-', ' ', $base));
    }

    /**
     * @param  Collection<int, int|float|null>  $values
     */
    private function median(Collection $values): ?float
    {
        $sorted = $values->filter(fn ($v) => $v !== null)->sort()->values();
        $n = $sorted->count();
        if ($n === 0) {
            return null;
        }

        $mid = intdiv($n, 2);

        return round($n % 2 ? (float) $sorted[$mid] : ($sorted[$mid - 1] + $sorted[$mid]) / 2, 1);
    }

    /**
     * @param  Collection<int, int|float|null>  $values
     */
    private function avg(Collection $values): ?float
    {
        $values = $values->filter(fn ($v) => $v !== null);

        return $values->isEmpty() ? null : round((float) $values->avg(), 1);
    }

    private function share(int $part, int $total): ?int
    {
        return $total > 0 ? (int) round(100 * $part / $total) : null;
    }
}
