<?php

namespace App\Http\Controllers;

use App\Enums\FindingFixDecision;
use App\Enums\PullRequestState;
use App\Models\PullRequest;
use App\Models\PullRequestApproval;
use App\Models\PullRequestReview;
use App\Models\ReviewFinding;
use App\Models\User;
use App\Support\FindingSuggestions;
use App\Support\GitHubLogin;
use App\Support\PsReviewSkill;
use App\Support\PullRequestAvatars;
use App\Support\PullRequestCommits;
use App\Support\PullRequestReviewPost;
use App\Support\PullRequestRows;
use App\Support\PullRequestSkippedFindings;
use App\Support\PullRequestStateSync;
use App\Support\PullRequestTaskRefs;
use App\Support\TicketMatch;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;
use RuntimeException;

/**
 * Pull Requests aus ps-review: die eigenen (reviewt oder geschrieben), per
 * Default nur offene, sortiert nach Handlungsbedarf (clientseitig).
 */
class PullRequestController extends Controller
{
    private const STATES = ['open', 'merged', 'closed', 'all'];

    private const ROLES = ['foreign', 'reviewed', 'authored', 'shared'];

    private const LIMIT = 500;

    public function index(Request $request): InertiaResponse
    {
        $user = $request->user();
        [$state, $role, $hidden] = $this->filters($request);

        $pullRequests = $this->listQuery($user, $role, $state, $hidden)
            ->with(['author', 'latestReview.fixRequestedBy', 'runningReview.reviewer', 'approvals.user', 'checkedBy' => fn ($q) => $q->whereKey($user->id)])
            ->withCount('reviews')
            ->latest('updated_at')
            ->limit(self::LIMIT)
            ->get();

        PullRequestRows::withPoCounts($pullRequests);
        $tasks = PullRequestTaskRefs::forPullRequests($pullRequests, $user);
        $avatars = PullRequestAvatars::for($user, $pullRequests);

        return Inertia::render('PullRequestsIndex', [
            'filters' => ['state' => $state, 'role' => $role, 'hidden' => $hidden],
            'filterUrls' => [
                'state' => collect(self::STATES)->mapWithKeys(fn ($s) => [$s => route('pull-requests.index', ['state' => $s, 'role' => $role, 'hidden' => $hidden ?: null])]),
                'role' => collect(self::ROLES)->mapWithKeys(fn ($r) => [$r => route('pull-requests.index', ['state' => $state, 'role' => $r, 'hidden' => $hidden ?: null])]),
                'hidden' => route('pull-requests.index', ['state' => $state, 'role' => $role, 'hidden' => $hidden ? null : 1]),
            ],
            'hiddenCount' => $hidden ? $pullRequests->count() : $this->listQuery($user, $role, $state, true)->count(),
            'pullRequests' => $pullRequests->map(fn (PullRequest $pr) => [
                ...$this->pullRequestRow($pr),
                'task' => $tasks[$pr->id] ?? null,
                'avatar' => $avatars[$pr->id] ?? null,
                'reviewsCount' => $pr->reviews_count,
                'approvals' => $this->approvals($pr),
                'mine' => $this->viewerState($pr, $user),
                'check' => $this->checkState($pr),
                'checkUrl' => route('pull-requests.check', $pr),
                'review' => $pr->latestReview ? $this->reviewRow($pr->latestReview, $pr) : null,
                'running' => $pr->runningReview ? [
                    'startedAt' => $pr->runningReview->review_started_at?->toIso8601String(),
                    'reviewer' => $pr->runningReview->reviewer?->name,
                ] : null,
                'fixing' => $this->fixing($pr->latestReview),
            ])->values(),
            'grouped' => $user->pull_requests_grouped,
            'groupingUrl' => route('pull-requests.grouping'),
            'syncUrl' => route('pull-requests.sync', ['state' => $state, 'role' => $role, 'hidden' => $hidden ?: null]),
            'skillDownloadUrl' => route('skill.ps-review.download'),
            'flash' => ['status' => session('status'), 'error' => session('error')],
            'strings' => __('pull_requests'),
        ]);
    }

    /**
     * Gleicht nur offene PRs mit GitHub ab: „reviewt“ die der aktuellen Liste,
     * „geschrieben“ alle eigenen, auch die Planstack noch nicht kennt.
     */
    public function sync(Request $request, PullRequestStateSync $sync): RedirectResponse
    {
        $user = $request->user();
        [$state, $role, $hidden] = $this->filters($request);
        $back = redirect()->route('pull-requests.index', ['state' => $state, 'role' => $role, 'hidden' => $hidden ?: null]);

        if ($role === 'authored') {
            $result = $sync->syncAuthored($user);
        } else {
            $open = $this->listQuery($user, $role, $state, $hidden)->where('state', 'OPEN')->limit(self::LIMIT)->get();
            if ($open->isEmpty()) {
                return $back->with('status', __('flash.pull_request_sync_none'));
            }
            $result = $sync->sync($open);
        }

        if ($result['tokenMissing']) {
            return $back->with('error', __('flash.pr_sync_no_token'));
        }

        $message = __('flash.pull_request_sync_summary', ['updated' => $result['prs'], 'created' => $result['created']]);
        if ($result['errors'] > 0) {
            return $back->with('error', $message.' · '.__('flash.pr_sync_errors', ['count' => $result['errors']]).': '.implode('; ', $result['failures']));
        }

        return $back->with('status', $message);
    }

    /**
     * Merkt am Nutzer, ob die Liste gruppiert oder flach angezeigt wird.
     */
    public function grouping(Request $request): RedirectResponse
    {
        $validated = $request->validate(['grouped' => ['required', 'boolean']]);
        $request->user()->update(['pull_requests_grouped' => $validated['grouped']]);

        return back();
    }

    /**
     * Markiert einen eigenen PR als „Shared Review“ (für die ganze Organisation
     * sichtbar) bzw. hebt die Markierung auf.
     */
    public function toggleShare(Request $request, PullRequest $pullRequest): RedirectResponse
    {
        $user = $request->user();
        abort_unless($pullRequest->organization_id === $user->organization_id, 404);
        abort_unless($this->viewerState($pullRequest, $user)['isAuthor'], 403);

        $shared = $pullRequest->shared_at === null;
        $pullRequest->update([
            'shared_at' => $shared ? now() : null,
            'shared_by_id' => $shared ? $user->id : null,
        ]);

        return back();
    }

    /**
     * Blendet einen PR in den eigenen Listen aus bzw. wieder ein.
     */
    public function toggleHidden(Request $request, PullRequest $pullRequest): RedirectResponse
    {
        $user = $request->user();
        abort_unless($pullRequest->organization_id === $user->organization_id, 404);

        if ($pullRequest->hiddenBy()->detach($user->id) === 0) {
            $pullRequest->hiddenBy()->attach($user->id, ['created_at' => now()]);
        }

        return back();
    }

    /**
     * Manuell geprüft: ungeprüft bzw. veraltet → geprüft auf dem aktuellen
     * Commit, geprüft → zurückgenommen.
     */
    public function toggleChecked(Request $request, PullRequest $pullRequest): RedirectResponse
    {
        $user = $request->user();
        abort_unless($pullRequest->organization_id === $user->organization_id, 404);

        $pullRequest->load(['checkedBy' => fn ($q) => $q->whereKey($user->id)]);
        if ($this->checkState($pullRequest) === 'done') {
            $pullRequest->checkedBy()->detach($user->id);
        } else {
            $pullRequest->checkedBy()->syncWithoutDetaching([$user->id => ['commit_sha' => $pullRequest->last_commit, 'checked_at' => now()]]);
        }

        return back();
    }

    /**
     * Hält die Entscheidungen aus dem Fix-Dialog je Befund fest und fordert den
     * Fix-Lauf an; ausgeführt wird er lokal von ps-review (claudetask:).
     */
    public function requestFix(Request $request, PullRequest $pullRequest, PullRequestReview $review): RedirectResponse
    {
        $user = $request->user();
        abort_unless($pullRequest->organization_id === $user->organization_id, 404);
        abort_unless($review->pull_request_id === $pullRequest->id, 404);
        abort_unless($this->isFixable($pullRequest, $review), 409);

        $findings = $review->findingItems()->get()->keyBy('id');
        $data = $request->validate([
            'findings' => ['required', 'array', 'size:'.$findings->count()],
            'findings.*.id' => ['required', 'integer', 'distinct', Rule::in($findings->keys()->all())],
            'findings.*.decision' => ['required', Rule::enum(FindingFixDecision::class)],
            'findings.*.note' => ['nullable', 'string', 'max:5000'],
            'instructions' => ['nullable', 'string', 'max:5000'],
            'start' => ['sometimes', 'boolean'],
        ]);
        $start = $data['start'] ?? true;
        $instructions = trim((string) ($data['instructions'] ?? ''));

        // PO-Befunde lassen sich nur mit festgehaltener Entscheidung fixen (oder wie vorgeschlagen).
        $missing = collect($start ? $data['findings'] : [])
            ->filter(fn (array $f) => $findings[$f['id']]->requires_po_decision && FindingFixDecision::from($f['decision'])->needsPoNote() && trim((string) ($f['note'] ?? '')) === '')
            ->keys()
            ->mapWithKeys(fn (int $index) => ["findings.{$index}.note" => __('pull_requests.fix_po_note_required')]);
        if ($missing->isNotEmpty()) {
            throw ValidationException::withMessages($missing->all());
        }

        DB::transaction(function () use ($review, $findings, $data, $user, $start, $instructions) {
            foreach ($data['findings'] as $item) {
                // „Wie vorgeschlagen“ trägt keine Anmerkung.
                $note = $item['decision'] === FindingFixDecision::SUGGESTED->value ? '' : trim((string) ($item['note'] ?? ''));
                $findings[$item['id']]->update([
                    'fix_decision' => $item['decision'],
                    'fix_note' => $note === '' ? null : $note,
                ] + ($start ? ['fix_outcome' => null, 'fix_outcome_note' => null] : []));
            }

            $review->update(['fix_instructions' => $instructions === '' ? null : $instructions]);

            // Nur speichern: Fix-Lauf bleibt unberührt.
            if (! $start) {
                return;
            }

            $review->update([
                'fix_requested_by_id' => $user->id,
                'fix_requested_at' => now(),
                'fix_started_at' => null,
                'fix_finished_at' => null,
                'fix_commit_sha' => null,
            ]);
        });

        return back();
    }

    /**
     * Einzelner Befund: „Fixen“ (frei oder wie vorgeschlagen) reiht ihn in den Fix-Lauf ein, „Nicht fixen“
     * hält die Begründung im PR-Body fest und nimmt ihn aus dem Review.
     */
    public function requestFindingFix(Request $request, PullRequest $pullRequest, PullRequestReview $review, ReviewFinding $finding, PullRequestSkippedFindings $skipped): RedirectResponse
    {
        $user = $request->user();
        abort_unless($pullRequest->organization_id === $user->organization_id, 404);
        abort_unless($review->pull_request_id === $pullRequest->id && $finding->pull_request_review_id === $review->id, 404);
        abort_unless($this->isFixable($pullRequest, $review), 409);

        $data = $request->validate([
            'decision' => ['required', Rule::enum(FindingFixDecision::class)],
            'note' => ['nullable', 'string', 'max:5000'],
            'start' => ['sometimes', 'boolean'],
        ]);
        $start = $data['start'] ?? true;
        $note = trim((string) ($data['note'] ?? ''));
        $decision = FindingFixDecision::from($data['decision']);
        if ($decision === FindingFixDecision::SUGGESTED) {
            $note = '';
        }
        $skip = $decision === FindingFixDecision::SKIP;

        if ($note === '' && ($skip || ($finding->requires_po_decision && $decision->needsPoNote()))) {
            throw ValidationException::withMessages(['note' => __($finding->requires_po_decision ? 'pull_requests.fix_po_note_required' : 'pull_requests.fix_skip_reason_required')]);
        }

        // Nur als Lösung speichern: kein Fix-Lauf, „Nicht fixen“ geht nur mit Lauf-Dialog.
        if (! $start) {
            abort_if($skip, 422);
            $finding->update(['fix_decision' => $decision, 'fix_note' => $note === '' ? null : $note]);

            return back();
        }

        if ($skip) {
            try {
                $body = $skipped->record($pullRequest, $finding, $note, $user);
            } catch (RuntimeException $e) {
                throw ValidationException::withMessages(['note' => $e->getMessage()]);
            }

            DB::transaction(function () use ($pullRequest, $review, $finding, $body) {
                $pullRequest->update(['description' => $body]);
                $this->removeFinding($review, $finding);
            });

            return back();
        }

        DB::transaction(function () use ($review, $finding, $decision, $note, $user) {
            $finding->update(['fix_decision' => $decision, 'fix_note' => $note === '' ? null : $note, 'fix_outcome' => null, 'fix_outcome_note' => null]);

            // Ein schon angeforderter Lauf nimmt den Befund mit; sonst startet ein neuer.
            if ($review->fixStatus() !== 'requested') {
                $review->update([
                    'fix_requested_by_id' => $user->id,
                    'fix_requested_at' => now(),
                    'fix_started_at' => null,
                    'fix_finished_at' => null,
                    'fix_commit_sha' => null,
                    'fix_instructions' => null,
                ]);
            }
        });

        return back();
    }

    /**
     * „Ablehnen“: Befund ohne Fix und ohne Vermerk im PR-Body aus dem Review löschen.
     */
    public function rejectFinding(Request $request, PullRequest $pullRequest, PullRequestReview $review, ReviewFinding $finding): RedirectResponse
    {
        abort_unless($pullRequest->organization_id === $request->user()->organization_id, 404);
        abort_unless($review->pull_request_id === $pullRequest->id && $finding->pull_request_review_id === $review->id, 404);
        abort_unless($this->isFixable($pullRequest, $review), 409);

        DB::transaction(fn () => $this->removeFinding($review, $finding));

        return back();
    }

    private function removeFinding(PullRequestReview $review, ReviewFinding $finding): void
    {
        $counter = 'findings_'.strtolower($finding->level->value);
        $review->update([
            'findings' => max(0, $review->findings - 1),
            $counter => max(0, (int) $review->{$counter} - 1),
        ]);
        $finding->delete();
    }

    /**
     * Postet die ausgewählten Befunde mit eigenen Kommentaren und favorisierter
     * Lösung als Review mit Bitte um Korrektur auf GitHub.
     */
    public function postReview(Request $request, PullRequest $pullRequest, PullRequestReview $review, PullRequestReviewPost $poster): RedirectResponse
    {
        $user = $request->user();
        abort_unless($pullRequest->organization_id === $user->organization_id, 404);
        abort_unless($review->pull_request_id === $pullRequest->id, 404);
        abort_unless($this->isPostable($pullRequest, $review), 409);

        $findings = $review->findingItems()->get()->keyBy('id');
        $data = $request->validate([
            'findings' => ['required', 'array', 'size:'.$findings->count()],
            'findings.*.id' => ['required', 'integer', 'distinct', Rule::in($findings->keys()->all())],
            'findings.*.skip' => ['required', 'boolean'],
            'findings.*.option' => ['nullable', 'string', 'max:8'],
            'findings.*.comment' => ['nullable', 'string', 'max:5000'],
            'body' => ['nullable', 'string', 'max:5000'],
        ]);

        $items = [];
        $errors = [];
        foreach ($data['findings'] as $index => $entry) {
            if ($entry['skip']) {
                continue;
            }
            $finding = $findings[$entry['id']];
            $comment = trim((string) ($entry['comment'] ?? ''));
            $option = null;
            if (($entry['option'] ?? null) !== null) {
                $option = collect(FindingSuggestions::parse($finding->message)['options'] ?? [])
                    ->first(fn (array $o) => ($o['letter'] ?? 'ONE') === $entry['option']);
                if ($option === null) {
                    $errors["findings.{$index}.option"] = __('pull_requests.post_option_unknown');

                    continue;
                }
            }
            $items[] = ['finding' => $finding, 'comment' => $comment, 'option' => $option];
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
        if ($items === []) {
            throw ValidationException::withMessages(['findings' => __('pull_requests.post_nothing')]);
        }

        try {
            $url = $poster->post($pullRequest, $review, $items, (string) ($data['body'] ?? ''), $user);
        } catch (RuntimeException $e) {
            throw ValidationException::withMessages(['body' => $e->getMessage()]);
        }

        return back()->with('posted_review_url', $url);
    }

    public function show(Request $request, PullRequest $pullRequest): InertiaResponse
    {
        $user = $request->user();
        abort_unless($pullRequest->organization_id === $user->organization_id, 404);

        $pullRequest->load(['author', 'approvals.user', 'reviews' => fn ($q) => $q->latest('review_started_at')->latest('id'), 'reviews.reviewer', 'reviews.fixRequestedBy', 'reviews.findingItems']);

        return Inertia::render('PullRequestShow', [
            'pullRequest' => [
                ...$this->pullRequestRow($pullRequest),
                'task' => PullRequestTaskRefs::forPullRequests([$pullRequest], $user)[$pullRequest->id] ?? null,
                'descriptionHtml' => $this->md((string) $pullRequest->description),
                'commits' => $pullRequest->commits,
                'comments' => $pullRequest->comments,
                'reviewComments' => $pullRequest->review_comments,
                'lastCommit' => $pullRequest->last_commit,
                'mergedAt' => $pullRequest->merged_at?->toIso8601String(),
                'closedAt' => $pullRequest->closed_at?->toIso8601String(),
                'approvals' => $this->approvals($pullRequest),
                'foreignChangesRequested' => $pullRequest->state === PullRequestState::OPEN ? $this->foreignChangesRequested($pullRequest) : [],
                'hidden' => $pullRequest->hiddenBy()->whereKey($user->id)->exists(),
                'hideUrl' => route('pull-requests.hide', $pullRequest),
            ],
            'reviews' => $pullRequest->reviews->map(fn (PullRequestReview $review) => [
                ...$this->reviewRow($review, $pullRequest),
                'reviewer' => $review->reviewer?->name,
                'summaryHtml' => $this->md((string) $review->summary),
                ...$this->summarySections((string) $review->summary),
                'commitSha' => $review->commit_sha,
                'strictness' => $review->strictness,
                'thoroughness' => $review->thoroughness,
                'model' => $review->model,
                'skillVersion' => $review->skill_version,
                'skillOutdated' => PsReviewSkill::isOutdated($review->skill_version),
                'convertedFrom' => $review->converted_from_login,
                'fix' => $review->fixStatus() === null ? null : [
                    'status' => $review->fixStatus(),
                    'requestedAt' => $review->fix_requested_at?->toIso8601String(),
                    'requestedBy' => $review->fixRequestedBy?->name,
                    'startedAt' => $review->fix_started_at?->toIso8601String(),
                    'finishedAt' => $review->fix_finished_at?->toIso8601String(),
                    'commitSha' => $review->fix_commit_sha,
                ],
                'fixInstructions' => $review->fix_instructions,
                'fixUrl' => ($fixable = $this->isFixable($pullRequest, $review)) ? route('pull-requests.fix', [$pullRequest, $review]) : null,
                'postUrl' => $this->isPostable($pullRequest, $review) ? route('pull-requests.post', [$pullRequest, $review]) : null,
                'findings' => $review->findingItems
                    ->sortBy(fn (ReviewFinding $f) => [array_search($f->level->value, ['CRITICAL', 'IMPORTANT', 'HINT'], true), $f->file, $f->line])
                    ->map(fn (ReviewFinding $f) => [
                        'id' => $f->id,
                        'fixUrl' => $fixable ? route('pull-requests.finding-fix', [$pullRequest, $review, $f]) : null,
                        'rejectUrl' => $fixable ? route('pull-requests.finding-reject', [$pullRequest, $review, $f]) : null,
                        'level' => $f->level->value,
                        'type' => $f->type->value,
                        'requiresPoDecision' => $f->requires_po_decision,
                        'file' => $f->file,
                        'line' => $f->line,
                        'fileUrl' => $f->file
                            ? "https://github.com/{$pullRequest->repository}/blob/".($review->commit_sha ?: $pullRequest->branch)."/{$f->file}".($f->line ? "#L{$f->line}" : '')
                            : null,
                        'title' => $f->title,
                        ...$this->message($f->message),
                        'confidence' => $f->confidence,
                        'confidenceReason' => $f->confidence_reason,
                        'fixDecision' => $f->fix_decision?->value,
                        'fixNote' => $f->fix_note,
                        'fixOutcome' => $f->fix_outcome?->value,
                        'fixOutcomeNote' => $f->fix_outcome_note,
                    ])->values(),
            ])->values(),
            // Der GitHub-Abruf soll den ersten Seitenaufbau nicht bremsen.
            'commitHistory' => Inertia::defer(fn () => app(PullRequestCommits::class)->for($pullRequest)),
            'backUrl' => route('pull-requests.index'),
            'postedReviewUrl' => session('posted_review_url'),
            'psReviewSkill' => ['version' => PsReviewSkill::version(), 'downloadUrl' => route('skill.ps-review.download')],
            'strings' => __('pull_requests'),
        ]);
    }

    /**
     * Fixbar ist nur das neueste abgeschlossene Review eines offenen PR mit
     * Befunden, solange kein Fix-Lauf dafür läuft.
     */
    private function isFixable(PullRequest $pullRequest, PullRequestReview $review): bool
    {
        if ($pullRequest->state !== PullRequestState::OPEN || ! $review->isFinished() || $review->findings < 1 || $review->fixStatus() === 'running') {
            return false;
        }

        $latestId = $pullRequest->reviews()->finished()->latest('review_started_at')->latest('id')->value('id');

        return $latestId === $review->id;
    }

    /**
     * Posten geht wie Fixen nur fürs neueste abgeschlossene Review eines offenen
     * PR mit Befunden, ein laufender Fix-Lauf stört dabei nicht.
     */
    private function isPostable(PullRequest $pullRequest, PullRequestReview $review): bool
    {
        if ($pullRequest->state !== PullRequestState::OPEN || ! $review->isFinished() || $review->findings < 1) {
            return false;
        }

        return $pullRequest->reviews()->finished()->latest('review_started_at')->latest('id')->value('id') === $review->id;
    }

    /**
     * Laufender Fix-Lauf des neuesten Reviews; ohne Abschluss nach
     * ABANDONED_AFTER_HOURS gilt er als liegengeblieben.
     */
    private function fixing(?PullRequestReview $review): ?array
    {
        if ($review?->fixStatus() !== 'running' || $review->fix_started_at->lt(now()->subHours(PullRequestReview::ABANDONED_AFTER_HOURS))) {
            return null;
        }

        return [
            'startedAt' => $review->fix_started_at->toIso8601String(),
            'requestedBy' => $review->fixRequestedBy?->name,
        ];
    }

    /**
     * @return array{0: string, 1: string, 2: bool} Status, Rolle, nur ausgeblendete
     */
    private function filters(Request $request): array
    {
        return [
            in_array($request->input('state'), self::STATES, true) ? $request->input('state') : 'open',
            in_array($request->input('role'), self::ROLES, true) ? $request->input('role') : 'reviewed',
            $request->boolean('hidden'),
        ];
    }

    private function listQuery(User $user, string $role, string $state, bool $hidden = false): Builder
    {
        $hiddenByMe = fn (Builder $q) => $q->whereKey($user->id);

        return PullRequest::query()
            ->where('organization_id', $user->organization_id)
            ->when($hidden, fn (Builder $q) => $q->whereHas('hiddenBy', $hiddenByMe), fn (Builder $q) => $q->whereDoesntHave('hiddenBy', $hiddenByMe))
            ->when(in_array($role, ['reviewed', 'foreign'], true), fn (Builder $q) => $q->whereHas('reviews', fn (Builder $r) => $r->where('reviewer_id', $user->id)))
            ->when($role === 'foreign', fn (Builder $q) => $q->where(fn (Builder $a) => $a->whereNull('author_id')->orWhere('author_id', '!=', $user->id)))
            ->when($role === 'authored', fn (Builder $q) => $q->where('author_id', $user->id))
            ->when($role === 'shared', fn (Builder $q) => $q->whereNotNull('shared_at'))
            ->when($state !== 'all', fn (Builder $q) => $q->where('state', strtoupper($state)));
    }

    private function pullRequestRow(PullRequest $pr): array
    {
        return PullRequestRows::row($pr);
    }

    /**
     * Eigene GitHub-Entscheidung zum PR und ob man selbst der Autor ist (dann
     * lässt GitHub kein Approve zu).
     */
    private function viewerState(PullRequest $pr, User $user): array
    {
        $login = PullRequest::loginFor($user);

        return [
            'githubDecision' => $pr->approvals
                ->first(fn (PullRequestApproval $a) => $a->user_id === $user->id || strcasecmp($a->login, $login) === 0)
                ?->state,
            'isAuthor' => $pr->author_id === $user->id || strcasecmp((string) $pr->author_login, $login) === 0,
        ];
    }

    /**
     * Erwartet `checkedBy` auf den Betrachter eingeschränkt geladen.
     *
     * @return 'none'|'done'|'outdated'
     */
    private function checkState(PullRequest $pr): string
    {
        $check = $pr->checkedBy->first()?->pivot;
        if ($check === null) {
            return 'none';
        }

        return $check->commit_sha === $pr->last_commit ? 'done' : 'outdated';
    }

    private function approvals(PullRequest $pr): array
    {
        return PullRequestRows::approvals($pr);
    }

    /**
     * Changes-Requested-Reviews, die nicht aus ps-review stammen und noch nicht
     * übernommen wurden. Als ps-review gilt ein Review desselben Nutzers auf
     * demselben Commit (von ps-review gepostet).
     *
     * @return array<int, array{login: string, name: string, submittedAt: ?string}>
     */
    private function foreignChangesRequested(PullRequest $pr): array
    {
        $finished = $pr->reviews->filter(fn (PullRequestReview $r) => $r->isFinished());

        return $pr->approvals
            ->where('state', PullRequestApproval::CHANGES_REQUESTED)
            ->reject(fn (PullRequestApproval $a) => $finished->contains(fn (PullRequestReview $r) => ($a->user_id !== null && $r->reviewer_id === $a->user_id && $r->commit_sha !== null && $r->commit_sha === $a->commit_sha)
                || ($r->converted_from_login !== null && strcasecmp($r->converted_from_login, $a->login) === 0
                    && ($a->submitted_at === null || $r->review_started_at?->gte($a->submitted_at)))))
            ->map(fn (PullRequestApproval $a) => [
                'login' => $a->login,
                'name' => $a->user?->name ?? GitHubLogin::displayName($a->login),
                'submittedAt' => $a->submitted_at?->toIso8601String(),
            ])->values()->all();
    }

    private function reviewRow(PullRequestReview $review, PullRequest $pr): array
    {
        return PullRequestRows::review($review, $pr);
    }

    /**
     * Vorschläge im A/B/C-Format kommen getrennt vom übrigen Text.
     *
     * @return array{messageHtml: string, messageSections: list<array{label: string, html: string}>, messageAfterHtml: ?string, suggestions: list<array{letter: ?string, percent: ?int, text: string, titleHtml: ?string, html: string}>}
     */
    private function message(string $message): array
    {
        $parsed = FindingSuggestions::parse($message);
        $sections = fn (string $text) => array_map(
            fn (array $s) => ['label' => $s['label'], 'html' => $this->md($s['text'])],
            FindingSuggestions::sections($text) ?? [],
        );
        if ($parsed === null) {
            return ['messageHtml' => $this->md($message), 'messageSections' => $sections($message), 'messageAfterHtml' => null, 'suggestions' => []];
        }

        return [
            'messageHtml' => $this->md($parsed['before']),
            'messageSections' => $sections($parsed['before']),
            'messageAfterHtml' => $parsed['after'] === '' ? null : $this->md($parsed['after']),
            'suggestions' => array_map(function (array $o) {
                $headline = FindingSuggestions::headline($o['text']);

                return [
                    ...$o,
                    'titleHtml' => $headline['title'] === null ? null : Str::inlineMarkdown($headline['title'], ['html_input' => 'strip', 'allow_unsafe_links' => false]),
                    'html' => $this->md($headline['text']),
                ];
            }, $parsed['options']),
        ];
    }

    /**
     * Zusammenfassung an den `## `-Überschriften zerlegt: TLDR separat, übrige Abschnitte einzeln.
     *
     * @return array{tldrHeadlineHtml: ?string, tldrHtml: ?string, summarySections: list<array{title: string, html: string}>}
     */
    private function summarySections(string $summary): array
    {
        $tldr = null;
        $headline = null;
        $sections = [];
        foreach (preg_split('/^(?=##\s)/mu', trim($summary)) as $part) {
            if (! preg_match('/^##\s+(.+)\R?/u', $part, $m)) {
                if (trim($part) !== '') {
                    $sections[] = ['title' => '', 'html' => $this->md($part)];
                }

                continue;
            }
            $body = trim(substr($part, strlen($m[0])));
            if (strcasecmp(trim($m[1]), 'TLDR') === 0) {
                [$headline, $body] = $this->tldrHeadline($body);
                $tldr = $body === '' ? null : $this->md($body);
            } elseif ($body !== '') {
                $ticket = preg_match('/^Ticket-Abgleich/iu', trim($m[1]));
                $sections[] = [
                    'title' => trim($m[1]),
                    'html' => $this->md($ticket ? TicketMatch::asBullets($body) : $body),
                    'ticket' => $ticket ? $this->ticketMatch(trim($m[1]), $body) : null,
                ];
            }
        }

        return ['tldrHeadlineHtml' => $headline, 'tldrHtml' => $tldr, 'summarySections' => $sections];
    }

    /**
     * Letzter kurzer Satz des TLDR als Kernaussage (z. B. „Drei Hinweise, keine Blocker.“), Rest bleibt TLDR.
     *
     * @return array{0: ?string, 1: string}
     */
    private function tldrHeadline(string $tldr): array
    {
        // Nicht aus Listen, Tabellen oder Code reißen.
        if (preg_match('/(?:^|\n)\s*(?:[-*+]\s|\||>|\d+\.\s|```)[^\n]*$/u', $tldr)) {
            return [null, $tldr];
        }
        if (! preg_match('/^(.*[.!?:)])\s+(?:\*\*)?([^\n.!?*]{3,90}[.!?])(?:\*\*)?\s*$/su', $tldr, $m) || substr_count($m[2], '`') % 2 !== 0) {
            return [null, $tldr];
        }

        return [Str::inlineMarkdown($m[2], ['html_input' => 'strip', 'allow_unsafe_links' => false]), trim($m[1])];
    }

    /**
     * Ticket-Abgleich gegliedert für die zweispaltige Karte; null, wenn der Abschnitt frei formuliert ist.
     *
     * @return array{key: ?string, less: list<array{leadHtml: ?string, html: string}>, more: list<array{leadHtml: ?string, html: string}>, noteHtml: ?string}|null
     */
    private function ticketMatch(string $title, string $body): ?array
    {
        $groups = TicketMatch::parse($body);
        if ($groups === null) {
            return null;
        }
        $inline = fn (string $text) => Str::inlineMarkdown($text, ['html_input' => 'strip', 'allow_unsafe_links' => false]);
        $items = fn (array $list) => array_map(fn (array $item) => [
            'leadHtml' => $item['lead'] === null ? null : $inline($item['lead']),
            'html' => $inline($item['text']),
        ], $list);

        return [
            'key' => preg_match('/\b[A-Z][A-Z0-9]+-\d+\b/', $title, $m) ? $m[0] : null,
            'less' => $items($groups['less']),
            'more' => $items($groups['more']),
            'noteHtml' => $groups['note'] === null ? null : $this->md($groups['note']),
        ];
    }

    private function md(string $content): string
    {
        return Str::markdown($content, [
            'html_input' => 'strip',
            'allow_unsafe_links' => false,
            'renderer' => ['soft_break' => "<br>\n"],
        ]);
    }
}
