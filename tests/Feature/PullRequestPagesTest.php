<?php

namespace Tests\Feature;

use App\Enums\TaskStatus;
use App\Models\Organization;
use App\Models\Project;
use App\Models\PullRequest;
use App\Models\PullRequestReview;
use App\Models\ReviewFinding;
use App\Models\Task;
use App\Models\User;
use App\Support\PsReviewSkill;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class PullRequestPagesTest extends TestCase
{
    use RefreshDatabase;

    private Organization $organization;

    protected function setUp(): void
    {
        parent::setUp();

        $this->organization = Organization::factory()->create();
    }

    private function member(string $name, ?Organization $organization = null): User
    {
        $user = User::factory()->create(['name' => $name]);
        $user->organization_id = ($organization ?? $this->organization)->id;
        $user->save();

        return $user;
    }

    private function pullRequest(int $number, array $attributes = []): PullRequest
    {
        return PullRequest::create(array_merge([
            'organization_id' => $this->organization->id,
            'repository' => 'clockodo-intern/main',
            'pull_request_id' => $number,
            'title' => "PR {$number}",
            'branch' => "feature/{$number}",
            'target_branch' => 'main',
            'last_commit' => 'aaa',
        ], $attributes));
    }

    private function review(PullRequest $pullRequest, User $reviewer, array $attributes = []): void
    {
        $review = $pullRequest->reviews()->create(array_merge([
            'reviewer_id' => $reviewer->id,
            'review_started_at' => now()->subMinutes(10),
            'review_finished_at' => now(),
            'decision' => 'APPROVE',
            'criticality' => 50,
            'ai_reviewability' => 50,
            'commit_sha' => 'aaa',
        ], $attributes));

        $review->findingItems()->create(['level' => 'HINT', 'type' => 'SUMMARY', 'title' => 'Nit', 'message' => '**fett**']);
    }

    public function test_lists_open_pull_requests_reviewed_by_me_by_default(): void
    {
        $me = $this->member('Ich Selbst');
        $other = $this->member('Jemand Anderes');

        $this->review($mine = $this->pullRequest(1), $me);
        $this->review($this->pullRequest(2, ['state' => 'MERGED']), $me);
        $this->review($this->pullRequest(3), $other);

        $this->actingAs($me)
            ->get(route('pull-requests.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('PullRequestsIndex', false)
                ->where('filters', ['state' => 'open', 'role' => 'reviewed'])
                ->has('pullRequests', 1)
                ->where('pullRequests.0.id', $mine->id)
                ->where('pullRequests.0.review.needScore', 2500)
                ->where('pullRequests.0.review.stale', false));
    }

    public function test_filters_by_state_and_authored_role(): void
    {
        $me = $this->member('Ich Selbst');
        $other = $this->member('Jemand Anderes');

        $this->pullRequest(1, ['author_id' => $me->id, 'state' => 'MERGED']);
        $this->review($this->pullRequest(2, ['author_id' => $other->id]), $me);

        $this->actingAs($me)
            ->get(route('pull-requests.index', ['role' => 'authored', 'state' => 'all']))
            ->assertInertia(fn (Assert $page) => $page
                ->has('pullRequests', 1)
                ->where('pullRequests.0.number', 1)
                ->where('pullRequests.0.review', null));
    }

    public function test_foreign_role_lists_reviewed_pull_requests_of_others(): void
    {
        $me = $this->member('Ich Selbst');
        $other = $this->member('Jemand Anderes');

        $this->review($this->pullRequest(1, ['author_id' => $me->id]), $me);
        $this->review($this->pullRequest(2, ['author_id' => $other->id]), $me);
        $this->review($this->pullRequest(3, ['author_id' => null]), $me);
        $this->pullRequest(4, ['author_id' => $other->id]);

        $this->actingAs($me)
            ->get(route('pull-requests.index', ['role' => 'foreign']))
            ->assertInertia(fn (Assert $page) => $page
                ->where('filters.role', 'foreign')
                ->has('pullRequests', 2)
                ->where('pullRequests', fn ($rows) => collect($rows)->pluck('number')->sort()->values()->all() === [2, 3]));
    }

    public function test_marks_the_review_stale_after_a_new_push(): void
    {
        $me = $this->member('Ich Selbst');
        $this->review($this->pullRequest(1, ['last_commit' => 'bbb']), $me);

        $this->actingAs($me)
            ->get(route('pull-requests.index'))
            ->assertInertia(fn (Assert $page) => $page->where('pullRequests.0.review.stale', true));
    }

    public function test_detail_page_shows_reviews_with_rendered_findings(): void
    {
        $me = $this->member('Ich Selbst');
        $pullRequest = $this->pullRequest(7);
        $this->review($pullRequest, $me);

        $this->actingAs($me)
            ->get(route('pull-requests.show', $pullRequest))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('PullRequestShow', false)
                ->where('pullRequest.number', 7)
                ->has('reviews', 1)
                ->where('reviews.0.reviewer', 'Ich Selbst')
                ->where('reviews.0.findings.0.messageHtml', "<p><strong>fett</strong></p>\n"));
    }

    public function test_a_running_review_is_shown_next_to_the_last_finished_one(): void
    {
        $me = $this->member('Ich Selbst');
        $pullRequest = $this->pullRequest(1);
        $this->review($pullRequest, $me, ['criticality' => 80, 'po_review_likelihood' => 90]);
        $pullRequest->reviews()->create(['reviewer_id' => $me->id, 'review_started_at' => now()]);

        $this->actingAs($me)
            ->get(route('pull-requests.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('pullRequests.0.review.criticality', 80)
                ->where('pullRequests.0.review.poReviewLikelihood', 90)
                ->where('pullRequests.0.review.status', 'finished')
                ->where('pullRequests.0.running.reviewer', 'Ich Selbst'));
    }

    public function test_a_running_fix_of_the_latest_review_is_listed(): void
    {
        $me = $this->member('Ich Selbst');
        $fixing = $this->pullRequest(1);
        $this->review($fixing, $me, ['fix_requested_by_id' => $me->id, 'fix_requested_at' => now()->subMinutes(5), 'fix_started_at' => now()->subMinutes(4)]);
        $abandoned = $this->pullRequest(2);
        $this->review($abandoned, $me, ['fix_requested_at' => now()->subHours(4), 'fix_started_at' => now()->subHours(3)]);
        $finished = $this->pullRequest(3);
        $this->review($finished, $me, ['fix_requested_at' => now()->subMinutes(5), 'fix_started_at' => now()->subMinutes(4), 'fix_finished_at' => now()]);

        $this->actingAs($me)
            ->get(route('pull-requests.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->has('pullRequests', 3)
                ->where('pullRequests', fn ($rows) => collect($rows)->mapWithKeys(fn ($row) => [$row['number'] => $row['fixing']['requestedBy'] ?? $row['fixing']])->all() == [1 => 'Ich Selbst', 2 => null, 3 => null]));
    }

    public function test_a_first_review_in_progress_lists_the_pull_request_without_rating(): void
    {
        $me = $this->member('Ich Selbst');
        $this->pullRequest(1)->reviews()->create(['reviewer_id' => $me->id, 'review_started_at' => now()]);

        $this->actingAs($me)
            ->get(route('pull-requests.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->has('pullRequests', 1)
                ->where('pullRequests.0.review', null)
                ->whereNot('pullRequests.0.running', null));
    }

    public function test_an_unfinished_review_older_than_two_hours_counts_as_abandoned(): void
    {
        $me = $this->member('Ich Selbst');
        $pullRequest = $this->pullRequest(1);
        $pullRequest->reviews()->create(['reviewer_id' => $me->id, 'review_started_at' => now()->subHours(3)]);

        $this->actingAs($me)
            ->get(route('pull-requests.index'))
            ->assertInertia(fn (Assert $page) => $page->where('pullRequests.0.running', null));

        $this->actingAs($me)
            ->get(route('pull-requests.show', $pullRequest))
            ->assertInertia(fn (Assert $page) => $page
                ->where('reviews.0.status', 'abandoned')
                ->where('reviews.0.findings', []));
    }

    public function test_an_unfinished_review_followed_by_a_finished_one_no_longer_counts_as_running(): void
    {
        $me = $this->member('Ich Selbst');
        $pullRequest = $this->pullRequest(1);
        $pullRequest->reviews()->create(['reviewer_id' => $me->id, 'review_started_at' => now()->subMinutes(30)]);
        $this->review($pullRequest, $me);

        $this->actingAs($me)
            ->get(route('pull-requests.index'))
            ->assertInertia(fn (Assert $page) => $page->where('pullRequests.0.running', null));

        $this->actingAs($me)
            ->get(route('pull-requests.show', $pullRequest))
            ->assertInertia(fn (Assert $page) => $page
                ->where('reviews.0.status', 'finished')
                ->where('reviews.1.status', 'abandoned'));
    }

    public function test_list_marks_my_github_decision_and_own_pull_requests(): void
    {
        $me = $this->member('Ich Selbst');
        $approved = $this->pullRequest(1);
        $this->review($approved, $me);
        $approved->approvals()->create(['login' => 'ich-selbst_clockodo', 'state' => 'APPROVED']);
        $own = $this->pullRequest(2, ['author_id' => $me->id]);
        $this->review($own, $me);

        $this->actingAs($me)
            ->get(route('pull-requests.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('pullRequests', fn ($rows) => collect($rows)->firstWhere('number', 1)['mine'] === ['githubDecision' => 'APPROVED', 'isAuthor' => false]
                    && collect($rows)->firstWhere('number', 2)['mine'] === ['githubDecision' => null, 'isAuthor' => true]));
    }

    public function test_list_and_detail_show_the_approvals(): void
    {
        $me = $this->member('Ich Selbst');
        $vera = $this->member('Vera Rolf');
        $pullRequest = $this->pullRequest(1, ['approval_groups' => [['label' => 'Backend', 'team' => 'backend-dev', 'approved' => 1, 'required' => 2]]]);
        $this->review($pullRequest, $me);
        $pullRequest->approvals()->create(['login' => 'vera-rolf_clockodo', 'user_id' => $vera->id, 'state' => 'APPROVED', 'commit_sha' => 'old']);

        $this->actingAs($me)
            ->get(route('pull-requests.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('pullRequests.0.approvals.approved', 1)
                ->where('pullRequests.0.approvals.groups.0.required', 2)
                ->where('pullRequests.0.approvals.fulfilled', false));

        $this->actingAs($me)
            ->get(route('pull-requests.show', $pullRequest))
            ->assertInertia(fn (Assert $page) => $page
                ->where('pullRequest.approvals.reviewers.0.name', 'Vera Rolf')
                ->where('pullRequest.approvals.reviewers.0.outdated', true));
    }

    public function test_detail_offers_converting_a_changes_request_that_is_not_from_ps_review(): void
    {
        $me = $this->member('Ich Selbst');
        $vera = $this->member('Vera Rolf');
        $pullRequest = $this->pullRequest(1);
        $this->review($pullRequest, $me, ['decision' => 'REQUEST_CHANGES', 'commit_sha' => 'aaa']);
        $pullRequest->approvals()->create(['login' => 'ich-selbst_clockodo', 'user_id' => $me->id, 'state' => 'CHANGES_REQUESTED', 'commit_sha' => 'aaa', 'submitted_at' => now()]);
        $pullRequest->approvals()->create(['login' => 'vera-rolf_clockodo', 'user_id' => $vera->id, 'state' => 'CHANGES_REQUESTED', 'commit_sha' => 'aaa', 'submitted_at' => now()->subHour()]);

        $this->actingAs($me)
            ->get(route('pull-requests.show', $pullRequest))
            ->assertInertia(fn (Assert $page) => $page
                ->has('pullRequest.foreignChangesRequested', 1)
                ->where('pullRequest.foreignChangesRequested.0.login', 'vera-rolf_clockodo')
                ->where('pullRequest.foreignChangesRequested.0.name', 'Vera Rolf'));

        $this->review($pullRequest, $me, ['decision' => 'REQUEST_CHANGES', 'converted_from_login' => 'vera-rolf_clockodo', 'review_started_at' => now()]);

        $this->actingAs($me)
            ->get(route('pull-requests.show', $pullRequest))
            ->assertInertia(fn (Assert $page) => $page
                ->has('pullRequest.foreignChangesRequested', 0)
                ->where('reviews.0.convertedFrom', 'vera-rolf_clockodo'));
    }

    private function node(int $number, array $attributes = []): array
    {
        return array_merge([
            'number' => $number, 'state' => 'OPEN', 'mergedAt' => null, 'closedAt' => null,
            'title' => "PR {$number}", 'headRefOid' => 'ccc', 'additions' => 3, 'deletions' => 1, 'changedFiles' => 1,
            'commitCount' => ['totalCount' => 1], 'comments' => ['totalCount' => 0],
        ], $attributes);
    }

    public function test_sync_of_reviewed_pull_requests_covers_only_the_open_ones_of_the_list(): void
    {
        config(['planstack.github_token' => 'test-token', 'planstack.github_api' => 'https://api.github.com']);
        $me = $this->member('Ich Selbst');
        $other = $this->member('Jemand Anderes');

        $this->review($mine = $this->pullRequest(1), $me);
        $this->review($this->pullRequest(2, ['state' => 'MERGED']), $me);
        $this->review($this->pullRequest(3), $other);

        Http::fake(['api.github.com/graphql' => Http::response(['data' => ['repository' => [
            'pr1' => $this->node(1, ['state' => 'MERGED', 'mergedAt' => '2026-10-27T09:00:00Z']),
        ]]])]);

        $this->actingAs($me)
            ->post(route('pull-requests.sync', ['role' => 'reviewed', 'state' => 'open']))
            ->assertRedirect(route('pull-requests.index', ['state' => 'open', 'role' => 'reviewed']))
            ->assertSessionHas('status');

        $this->assertSame('MERGED', $mine->refresh()->state->value);
        Http::assertSentCount(1);
        Http::assertSent(fn ($request) => str_contains($request['query'], 'pr1:')
            && ! str_contains($request['query'], 'pr2:')
            && ! str_contains($request['query'], 'pr3:'));
    }

    public function test_sync_of_authored_pull_requests_adds_unknown_ones_and_closes_vanished_ones(): void
    {
        config(['planstack.github_token' => 'test-token', 'planstack.github_api' => 'https://api.github.com']);
        $me = $this->member('Ich Selbst');
        $known = $this->pullRequest(4, ['author_id' => $me->id]);
        $vanished = $this->pullRequest(5, ['author_id' => $me->id]);

        Http::fake(fn ($request) => str_contains($request['query'], 'search(')
            ? Http::response(['data' => ['search' => [
                'pageInfo' => ['hasNextPage' => false, 'endCursor' => null],
                'nodes' => [
                    $this->node(4, ['title' => 'PR 4 neu', 'repository' => ['nameWithOwner' => 'clockodo-intern/main'], 'author' => ['login' => 'ich-selbst_clockodo'], 'headRefName' => 'feature/4', 'baseRefName' => 'main', 'body' => '', 'createdAt' => '2026-10-20T08:00:00Z']),
                    $this->node(9, ['repository' => ['nameWithOwner' => 'clockodo-intern/app'], 'author' => ['login' => 'ich-selbst_clockodo'], 'headRefName' => 'feature/9', 'baseRefName' => 'develop', 'body' => 'Text', 'createdAt' => '2026-10-26T08:00:00Z']),
                ],
            ]]])
            : Http::response(['data' => ['repository' => [
                'pr5' => $this->node(5, ['state' => 'CLOSED', 'closedAt' => '2026-10-27T09:00:00Z']),
            ]]]));

        $this->actingAs($me)
            ->post(route('pull-requests.sync', ['role' => 'authored', 'state' => 'open']))
            ->assertSessionHas('status');

        Http::assertSent(fn ($request) => ($request['variables']['q'] ?? null) === 'is:pr is:open author:ich-selbst_clockodo');
        $this->assertSame('PR 4 neu', $known->refresh()->title);
        $this->assertSame('CLOSED', $vanished->refresh()->state->value);

        $created = PullRequest::query()->where('repository', 'clockodo-intern/app')->where('pull_request_id', 9)->sole();
        $this->assertSame($me->id, $created->author_id);
        $this->assertSame('feature/9', $created->branch);
        $this->assertSame('develop', $created->target_branch);
        $this->assertSame($this->organization->id, $created->organization_id);
    }

    public function test_the_author_toggles_the_shared_flag(): void
    {
        $me = $this->member('Ich Selbst');
        $pullRequest = $this->pullRequest(1, ['author_id' => $me->id]);

        $this->actingAs($me)->post(route('pull-requests.share', $pullRequest))->assertRedirect();
        $pullRequest->refresh();
        $this->assertNotNull($pullRequest->shared_at);
        $this->assertSame($me->id, $pullRequest->shared_by_id);

        $this->actingAs($me)->post(route('pull-requests.share', $pullRequest))->assertRedirect();
        $this->assertNull($pullRequest->refresh()->shared_at);
    }

    public function test_grouping_is_saved_on_the_user(): void
    {
        $me = $this->member('Ich Selbst');

        $this->actingAs($me)->get(route('pull-requests.index'))
            ->assertInertia(fn (Assert $page) => $page->where('grouped', true));

        $this->actingAs($me)->post(route('pull-requests.grouping'), ['grouped' => false])->assertRedirect();
        $this->assertFalse($me->refresh()->pull_requests_grouped);

        $this->actingAs($me)->get(route('pull-requests.index'))
            ->assertInertia(fn (Assert $page) => $page->where('grouped', false));
    }

    public function test_hidden_pull_requests_leave_only_my_lists(): void
    {
        $me = $this->member('Ich Selbst');
        $colleague = $this->member('Kollegin');
        $pullRequest = $this->pullRequest(1, ['author_id' => $me->id, 'shared_at' => now()]);
        $this->pullRequest(2, ['author_id' => $me->id]);

        $this->actingAs($me)->post(route('pull-requests.hide', $pullRequest))->assertRedirect();

        $this->actingAs($me)->get(route('pull-requests.index', ['role' => 'authored']))
            ->assertInertia(fn (Assert $page) => $page
                ->has('pullRequests', 1)
                ->where('pullRequests.0.number', 2)
                ->where('hiddenCount', 1));
        $this->actingAs($me)->get(route('pull-requests.index', ['role' => 'authored', 'hidden' => 1]))
            ->assertInertia(fn (Assert $page) => $page
                ->where('filters.hidden', true)
                ->has('pullRequests', 1)
                ->where('pullRequests.0.number', 1));
        $this->actingAs($me)->get(route('pull-requests.show', $pullRequest))
            ->assertInertia(fn (Assert $page) => $page->where('pullRequest.hidden', true));
        $this->actingAs($colleague)->get(route('pull-requests.index', ['role' => 'shared']))
            ->assertInertia(fn (Assert $page) => $page->has('pullRequests', 1)->where('hiddenCount', 0));

        $this->actingAs($me)->post(route('pull-requests.hide', $pullRequest))->assertRedirect();
        $this->actingAs($me)->get(route('pull-requests.index', ['role' => 'authored']))
            ->assertInertia(fn (Assert $page) => $page->has('pullRequests', 2)->where('hiddenCount', 0));
    }

    public function test_only_the_author_can_share(): void
    {
        $author = $this->member('Autor');
        $other = $this->member('Jemand Anderes');
        $pullRequest = $this->pullRequest(1, ['author_id' => $author->id]);

        $this->actingAs($other)->post(route('pull-requests.share', $pullRequest))->assertForbidden();
        $this->assertNull($pullRequest->refresh()->shared_at);
    }

    public function test_shared_lists_all_shared_pull_requests_of_the_organization(): void
    {
        $me = $this->member('Ich Selbst');
        $colleague = $this->member('Kollegin');
        $this->pullRequest(1, ['author_id' => $colleague->id, 'shared_at' => now()]);
        $this->pullRequest(2, ['author_id' => $colleague->id]);
        $foreign = Organization::factory()->create();
        PullRequest::create([
            'organization_id' => $foreign->id, 'repository' => 'x/y', 'pull_request_id' => 3,
            'title' => 'Fremd', 'branch' => 'b', 'target_branch' => 'main', 'shared_at' => now(),
        ]);

        $this->actingAs($me)
            ->get(route('pull-requests.index', ['role' => 'shared']))
            ->assertInertia(fn (Assert $page) => $page
                ->where('filters.role', 'shared')
                ->has('pullRequests', 1)
                ->where('pullRequests.0.number', 1)
                ->where('pullRequests.0.shared', true));
    }

    public function test_list_and_detail_count_findings_that_need_a_po_decision(): void
    {
        $me = $this->member('Ich Selbst');
        $pullRequest = $this->pullRequest(1);
        $this->review($pullRequest, $me);
        $pullRequest->latestReview()->first()->findingItems()->create([
            'level' => 'IMPORTANT', 'type' => 'SUMMARY', 'requires_po_decision' => true, 'title' => 'Fachregel', 'message' => 'Offen.',
        ]);

        $this->actingAs($me)
            ->get(route('pull-requests.index'))
            ->assertInertia(fn (Assert $page) => $page->where('pullRequests.0.review.poDecisions', 1));

        $this->actingAs($me)
            ->get(route('pull-requests.show', $pullRequest))
            ->assertInertia(fn (Assert $page) => $page->where('reviews.0.poDecisions', 1));
    }

    public function test_list_shows_the_latest_started_review_when_reviews_overlap(): void
    {
        $me = $this->member('Ich Selbst');
        $pullRequest = $this->pullRequest(1);
        $this->review($pullRequest, $me, ['review_started_at' => now()->subMinutes(20), 'review_finished_at' => now(), 'findings' => 3]);
        $this->review($pullRequest, $me, ['review_started_at' => now()->subMinutes(5), 'review_finished_at' => now()->subMinutes(2), 'findings' => 0]);
        $newest = $pullRequest->reviews()->latest('review_started_at')->first();

        $this->actingAs($me)
            ->get(route('pull-requests.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('pullRequests.0.review.id', $newest->id)
                ->where('pullRequests.0.review.findings', 0));

        $this->actingAs($me)
            ->get(route('pull-requests.show', $pullRequest))
            ->assertInertia(fn (Assert $page) => $page->where('reviews.0.id', $newest->id));
    }

    public function test_list_and_detail_resolve_the_planstack_task_from_the_title(): void
    {
        $me = $this->member('Ich Selbst');
        $project = Project::factory()->create(['organization_id' => $this->organization->id, 'created_by_id' => $me->id, 'alias' => 'CYA']);
        $task = Task::factory()->create(['project_id' => $project->id, 'created_by_id' => $me->id, 'name' => 'A1C', 'summary' => 'Aufräumen', 'jira_key' => 'MN-77', 'status' => TaskStatus::IN_PROGRESS]);
        $foreign = Project::factory()->create(['alias' => 'XYZ']);
        Task::factory()->create(['project_id' => $foreign->id, 'name' => 'B2']);

        $pullRequest = $this->pullRequest(1, ['author_id' => $me->id, 'title' => 'CYA-A1c: Toten Code entfernen']);
        $this->pullRequest(2, ['author_id' => $me->id, 'title' => 'XYZ-B2: Fremdes Projekt']);
        $this->pullRequest(3, ['author_id' => $me->id, 'title' => 'MN-1234: Jira-Ticket']);

        $this->actingAs($me)
            ->get(route('pull-requests.index', ['role' => 'authored']))
            ->assertInertia(fn (Assert $page) => $page
                ->has('pullRequests', 3)
                ->where('pullRequests', fn ($rows) => collect($rows)->firstWhere('number', 1)['task'] === [
                    'key' => 'CYA-A1c',
                    'url' => route('projects.tasks.show', [$project, $task]),
                    'status' => $task->fresh()->orgStatus->label,
                    'summary' => 'Aufräumen',
                    'jiraKey' => 'MN-77',
                    'tone' => 'active',
                ]
                    && collect($rows)->firstWhere('number', 2)['task'] === null
                    && collect($rows)->firstWhere('number', 3)['task'] === null));

        $this->actingAs($me)
            ->get(route('pull-requests.show', $pullRequest))
            ->assertInertia(fn (Assert $page) => $page->where('pullRequest.task.key', 'CYA-A1c'));
    }

    public function test_detail_page_of_another_organization_is_not_found(): void
    {
        $pullRequest = $this->pullRequest(7);
        $stranger = $this->member('Eve Fremd', Organization::factory()->create());

        $this->actingAs($stranger)
            ->get(route('pull-requests.show', $pullRequest))
            ->assertNotFound();
    }

    /** @return array{0: PullRequest, 1: PullRequestReview} */
    private function reviewWithPoFinding(User $reviewer, array $prAttributes = []): array
    {
        $pullRequest = $this->pullRequest(31, $prAttributes);
        $this->review($pullRequest, $reviewer, ['decision' => 'REQUEST_CHANGES', 'findings' => 2]);
        $review = $pullRequest->reviews()->sole();
        $review->findingItems()->create([
            'level' => 'IMPORTANT', 'type' => 'SUMMARY', 'requires_po_decision' => true, 'title' => 'Fachregel', 'message' => 'Offen.',
        ]);

        return [$pullRequest, $review];
    }

    /** @return list<array{id: int, decision: string, note: string}> */
    private function decisions(PullRequestReview $review, string $poNote): array
    {
        return $review->findingItems()->get()->map(fn ($f) => [
            'id' => $f->id,
            'decision' => $f->requires_po_decision ? 'FIX' : 'SKIP',
            'note' => $f->requires_po_decision ? $poNote : '',
        ])->all();
    }

    public function test_requesting_a_fix_records_the_decisions_per_finding(): void
    {
        $me = $this->member('Ich Selbst');
        [$pullRequest, $review] = $this->reviewWithPoFinding($me);

        $this->actingAs($me)
            ->get(route('pull-requests.show', $pullRequest))
            ->assertInertia(fn (Assert $page) => $page
                ->where('reviews.0.fixUrl', route('pull-requests.fix', [$pullRequest, $review]))
                ->where('reviews.0.fix', null));

        $this->actingAs($me)
            ->post(route('pull-requests.fix', [$pullRequest, $review]), ['findings' => $this->decisions($review, 'Bestandsdaten bleiben.'), 'instructions' => '  Bitte Tests ergänzen.  '])
            ->assertRedirect();

        $review->refresh();
        $this->assertSame('requested', $review->fixStatus());
        $this->assertSame('Bitte Tests ergänzen.', $review->fix_instructions);
        $this->assertSame($me->id, $review->fix_requested_by_id);
        $po = $review->findingItems()->where('requires_po_decision', true)->sole();
        $this->assertSame('FIX', $po->fix_decision->value);
        $this->assertSame('Bestandsdaten bleiben.', $po->fix_note);
        $this->assertSame('SKIP', $review->findingItems()->where('requires_po_decision', false)->sole()->fix_decision->value);

        $this->actingAs($me)
            ->get(route('pull-requests.show', $pullRequest))
            ->assertInertia(fn (Assert $page) => $page
                ->where('reviews.0.fix.status', 'requested')
                ->where('reviews.0.fix.requestedBy', 'Ich Selbst')
                ->where('reviews.0.fixInstructions', 'Bitte Tests ergänzen.'));
    }

    public function test_a_po_finding_needs_a_recorded_decision(): void
    {
        $me = $this->member('Ich Selbst');
        [$pullRequest, $review] = $this->reviewWithPoFinding($me);

        $this->actingAs($me)
            ->post(route('pull-requests.fix', [$pullRequest, $review]), ['findings' => $this->decisions($review, '  ')])
            ->assertSessionHasErrors('findings.1.note');

        $this->assertNull($review->fresh()->fix_requested_at);
    }

    public function test_saving_decisions_without_start_keeps_the_fix_run_untouched(): void
    {
        $me = $this->member('Ich Selbst');
        [$pullRequest, $review] = $this->reviewWithPoFinding($me);
        $review->findingItems()->update(['fix_outcome' => 'FIXED']);

        $this->actingAs($me)
            ->post(route('pull-requests.fix', [$pullRequest, $review]), ['findings' => $this->decisions($review, ''), 'instructions' => 'Nur Backend.', 'start' => false])
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        $review->refresh();
        $this->assertNull($review->fixStatus());
        $this->assertSame('Nur Backend.', $review->fix_instructions);
        $this->assertSame('SKIP', $review->findingItems()->where('requires_po_decision', false)->sole()->fix_decision->value);
        $po = $review->findingItems()->where('requires_po_decision', true)->sole();
        $this->assertSame('FIX', $po->fix_decision->value);
        $this->assertSame('FIXED', $po->fix_outcome->value);
    }

    public function test_a_po_finding_fixed_as_suggested_needs_no_note(): void
    {
        $me = $this->member('Ich Selbst');
        [$pullRequest, $review] = $this->reviewWithPoFinding($me);
        $findings = array_map(
            fn (array $f) => $f['decision'] === 'SKIP' ? $f : ['decision' => 'SUGGESTED', 'note' => 'wird verworfen'] + $f,
            $this->decisions($review, '')
        );

        $this->actingAs($me)
            ->post(route('pull-requests.fix', [$pullRequest, $review]), ['findings' => $findings])
            ->assertRedirect();

        $po = $review->findingItems()->where('requires_po_decision', true)->sole();
        $this->assertSame('SUGGESTED', $po->fix_decision->value);
        $this->assertNull($po->fix_note);
        $this->assertSame('requested', $review->fresh()->fixStatus());
    }

    public function test_a_fix_needs_a_decision_for_every_finding(): void
    {
        $me = $this->member('Ich Selbst');
        [$pullRequest, $review] = $this->reviewWithPoFinding($me);

        $this->actingAs($me)
            ->post(route('pull-requests.fix', [$pullRequest, $review]), ['findings' => array_slice($this->decisions($review, 'ok'), 0, 1)])
            ->assertSessionHasErrors('findings');
    }

    public function test_only_the_latest_review_of_an_open_pull_request_is_fixable(): void
    {
        $me = $this->member('Ich Selbst');
        [$pullRequest, $review] = $this->reviewWithPoFinding($me, ['state' => 'MERGED']);

        $this->actingAs($me)
            ->get(route('pull-requests.show', $pullRequest))
            ->assertInertia(fn (Assert $page) => $page->where('reviews.0.fixUrl', null));

        $this->actingAs($me)
            ->post(route('pull-requests.fix', [$pullRequest, $review]), ['findings' => $this->decisions($review, 'ok')])
            ->assertStatus(409);

        $pullRequest->update(['state' => 'OPEN']);
        $this->review($pullRequest, $me, ['review_finished_at' => now()->addMinute()]);

        $this->actingAs($me)
            ->post(route('pull-requests.fix', [$pullRequest, $review]), ['findings' => $this->decisions($review, 'ok')])
            ->assertStatus(409);
    }

    public function test_requesting_a_fix_in_another_organization_is_not_found(): void
    {
        $me = $this->member('Ich Selbst');
        [$pullRequest, $review] = $this->reviewWithPoFinding($me);
        $stranger = $this->member('Eve Fremd', Organization::factory()->create());

        $this->actingAs($stranger)
            ->post(route('pull-requests.fix', [$pullRequest, $review]), ['findings' => $this->decisions($review, 'ok')])
            ->assertNotFound();
    }

    public function test_fixing_a_single_finding_requests_a_fix_for_just_that_finding(): void
    {
        $me = $this->member('Ich Selbst');
        [$pullRequest, $review] = $this->reviewWithPoFinding($me);
        $nit = $review->findingItems()->where('requires_po_decision', false)->sole();
        $nit->update(['fix_decision' => 'SKIP', 'fix_outcome' => 'SKIPPED']);
        $po = $review->findingItems()->where('requires_po_decision', true)->sole();

        $this->actingAs($me)
            ->get(route('pull-requests.show', $pullRequest))
            ->assertInertia(fn (Assert $page) => $page
                ->where('reviews.0.findings.0.fixUrl', route('pull-requests.finding-fix', [$pullRequest, $review, $po])));

        $this->actingAs($me)
            ->post(route('pull-requests.finding-fix', [$pullRequest, $review, $po]), ['decision' => 'FIX', 'note' => ''])
            ->assertSessionHasErrors('note');

        $this->actingAs($me)
            ->post(route('pull-requests.finding-fix', [$pullRequest, $review, $po]), ['decision' => 'FIX', 'note' => 'Bestandsdaten bleiben.'])
            ->assertRedirect();

        $this->assertSame('requested', $review->fresh()->fixStatus());
        $this->assertSame('FIX', $po->fresh()->fix_decision->value);
        $this->assertSame('Bestandsdaten bleiben.', $po->fresh()->fix_note);
        $this->assertSame('SKIPPED', $nit->fresh()->fix_outcome->value);
    }

    public function test_fixing_a_single_po_finding_as_suggested_needs_no_note(): void
    {
        $me = $this->member('Ich Selbst');
        [$pullRequest, $review] = $this->reviewWithPoFinding($me);
        $po = $review->findingItems()->where('requires_po_decision', true)->sole();

        $this->actingAs($me)
            ->post(route('pull-requests.finding-fix', [$pullRequest, $review, $po]), ['decision' => 'SUGGESTED', 'note' => ''])
            ->assertRedirect();

        $this->assertSame('requested', $review->fresh()->fixStatus());
        $this->assertSame('SUGGESTED', $po->fresh()->fix_decision->value);
        $this->assertNull($po->fresh()->fix_note);
    }

    public function test_the_summary_is_split_into_tldr_and_sections(): void
    {
        $me = $this->member('Ich Selbst');
        [$pullRequest, $review] = $this->reviewWithPoFinding($me);
        $review->update(['summary' => "## TLDR\n\nKurz.\n\n## Ticket-Abgleich (MN-1)\n\nnichts\n\n## Leer\n\n## CI\n\ngrün"]);

        $this->actingAs($me)
            ->get(route('pull-requests.show', $pullRequest))
            ->assertInertia(fn (Assert $page) => $page
                ->where('reviews.0.tldrHtml', "<p>Kurz.</p>\n")
                ->where('reviews.0.summarySections.0.title', 'Ticket-Abgleich (MN-1)')
                ->where('reviews.0.summarySections.0.html', "<p>nichts</p>\n")
                ->where('reviews.0.summarySections.1.title', 'CI')
                ->count('reviews.0.summarySections', 2));
    }

    public function test_the_last_short_tldr_sentence_becomes_the_headline(): void
    {
        $me = $this->member('Ich Selbst');
        [$pullRequest, $review] = $this->reviewWithPoFinding($me);
        $review->update(['summary' => "## TLDR\n\nDiff identisch zu `f32c81d`. Drei Hinweise, keine Blocker."]);

        $this->actingAs($me)
            ->get(route('pull-requests.show', $pullRequest))
            ->assertInertia(fn (Assert $page) => $page
                ->where('reviews.0.tldrHeadlineHtml', 'Drei Hinweise, keine Blocker.')
                ->where('reviews.0.tldrHtml', "<p>Diff identisch zu <code>f32c81d</code>.</p>\n"));

        $review->update(['summary' => "## TLDR\n\nNur ein Satz."]);

        $this->actingAs($me)
            ->get(route('pull-requests.show', $pullRequest))
            ->assertInertia(fn (Assert $page) => $page
                ->where('reviews.0.tldrHeadlineHtml', null)
                ->where('reviews.0.tldrHtml', "<p>Nur ein Satz.</p>\n"));
    }

    public function test_a_review_with_an_older_skill_version_is_marked_outdated(): void
    {
        $me = $this->member('Ich Selbst');
        [$pullRequest, $review] = $this->reviewWithPoFinding($me);

        $this->actingAs($me)
            ->get(route('pull-requests.show', $pullRequest))
            ->assertInertia(fn (Assert $page) => $page
                ->where('psReviewSkill.version', PsReviewSkill::version())
                ->where('psReviewSkill.downloadUrl', route('skill.ps-review.download'))
                ->where('reviews.0.skillVersion', null)
                ->where('reviews.0.skillOutdated', true));

        $review->update(['skill_version' => PsReviewSkill::version()]);

        $this->actingAs($me)
            ->get(route('pull-requests.show', $pullRequest))
            ->assertInertia(fn (Assert $page) => $page->where('reviews.0.skillOutdated', false));
    }

    public function test_adopting_a_suggestion_saves_it_as_solution_without_starting_a_fix(): void
    {
        $me = $this->member('Ich Selbst');
        [$pullRequest, $review] = $this->reviewWithPoFinding($me);
        $po = $review->findingItems()->where('requires_po_decision', true)->sole();
        $po->update(['message' => "Offen.\n\n**Vorschlag:**\n- **A (60 %):** Vorbelegen\n- **B (50 %):** Rückfall behalten"]);

        $this->actingAs($me)
            ->get(route('pull-requests.show', $pullRequest))
            ->assertInertia(fn (Assert $page) => $page
                ->where('reviews.0.findings.0.suggestions.1.letter', 'B')
                ->where('reviews.0.findings.0.suggestions.1.percent', 50)
                ->where('reviews.0.findings.0.suggestions.1.text', 'Rückfall behalten'));

        $this->actingAs($me)
            ->post(route('pull-requests.finding-fix', [$pullRequest, $review, $po]), ['decision' => 'FIX', 'note' => 'Vorschlag B: Rückfall behalten', 'start' => false])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->assertNull($review->fresh()->fixStatus());
        $this->assertSame('FIX', $po->fresh()->fix_decision->value);
        $this->assertSame('Vorschlag B: Rückfall behalten', $po->fresh()->fix_note);
    }

    public function test_skipping_a_single_finding_records_the_reason_in_the_pr_body_and_removes_it(): void
    {
        config(['planstack.github_token' => 'test-token', 'planstack.github_api' => 'https://api.github.com']);
        Http::fake([
            'api.github.com/repos/clockodo-intern/main/pulls/31' => Http::sequence()
                ->push(['body' => "Beschreibung\n\n🤖 Generated with [Claude Code](https://claude.com/claude-code)"])
                ->push(['number' => 31]),
        ]);
        $me = $this->member('Ich Selbst');
        [$pullRequest, $review] = $this->reviewWithPoFinding($me);
        $review->update(['findings_hint' => 1, 'findings_important' => 1]);
        $nit = $review->findingItems()->where('requires_po_decision', false)->sole();

        $this->actingAs($me)
            ->post(route('pull-requests.finding-fix', [$pullRequest, $review, $nit]), ['decision' => 'SKIP', 'note' => ' '])
            ->assertSessionHasErrors('note');
        Http::assertNothingSent();

        $this->actingAs($me)
            ->post(route('pull-requests.finding-fix', [$pullRequest, $review, $nit]), ['decision' => 'SKIP', 'note' => 'Bewusst so belassen.'])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        Http::assertSent(fn ($request) => $request->method() === 'PATCH'
            && str_contains($request['body'], "## Review-Entscheidungen\n\n### Nicht umgesetzt\n\n- **Nit** (Hinweis): Bewusst so belassen. — Ich Selbst")
            && str_ends_with($request['body'], '🤖 Generated with [Claude Code](https://claude.com/claude-code)'));
        $this->assertNull($nit->fresh());
        $review->refresh();
        $this->assertSame(1, $review->findings);
        $this->assertSame(0, $review->findings_hint);
        $this->assertSame(1, $review->findings_important);
        $this->assertStringContainsString('Bewusst so belassen.', $pullRequest->fresh()->description);
    }

    public function test_a_finding_stays_when_github_rejects_the_pr_body(): void
    {
        config(['planstack.github_token' => 'test-token', 'planstack.github_api' => 'https://api.github.com']);
        Http::fake(['api.github.com/*' => Http::response([], 403)]);
        $me = $this->member('Ich Selbst');
        [$pullRequest, $review] = $this->reviewWithPoFinding($me);
        $nit = $review->findingItems()->where('requires_po_decision', false)->sole();

        $this->actingAs($me)
            ->post(route('pull-requests.finding-fix', [$pullRequest, $review, $nit]), ['decision' => 'SKIP', 'note' => 'Bewusst so belassen.'])
            ->assertSessionHasErrors('note');

        $this->assertNotNull($nit->fresh());
        $this->assertSame(2, $review->fresh()->findings);
    }

    public function test_rejecting_a_finding_deletes_it_without_touching_the_pr_body(): void
    {
        Http::fake();
        $me = $this->member('Ich Selbst');
        [$pullRequest, $review] = $this->reviewWithPoFinding($me);
        $review->update(['findings_hint' => 1, 'findings_important' => 1]);
        $nit = $review->findingItems()->where('requires_po_decision', false)->sole();
        $description = $pullRequest->description;

        $this->actingAs($me)
            ->get(route('pull-requests.show', $pullRequest))
            ->assertInertia(fn (Assert $page) => $page
                ->where('reviews.0.findings.1.rejectUrl', route('pull-requests.finding-reject', [$pullRequest, $review, $nit])));

        $this->actingAs($me)
            ->delete(route('pull-requests.finding-reject', [$pullRequest, $review, $nit]))
            ->assertRedirect();

        Http::assertNothingSent();
        $this->assertNull($nit->fresh());
        $review->refresh();
        $this->assertSame(1, $review->findings);
        $this->assertSame(0, $review->findings_hint);
        $this->assertSame(1, $review->findings_important);
        $this->assertSame($description, $pullRequest->fresh()->description);
    }

    public function test_rejecting_a_finding_of_another_organization_is_not_found(): void
    {
        $me = $this->member('Ich Selbst');
        [$pullRequest, $review] = $this->reviewWithPoFinding($me);
        $nit = $review->findingItems()->where('requires_po_decision', false)->sole();
        $stranger = $this->member('Eve Fremd', Organization::factory()->create());

        $this->actingAs($stranger)
            ->delete(route('pull-requests.finding-reject', [$pullRequest, $review, $nit]))
            ->assertNotFound();

        $this->assertNotNull($nit->fresh());
    }

    public function test_a_finding_of_another_review_is_not_found(): void
    {
        $me = $this->member('Ich Selbst');
        [$pullRequest, $review] = $this->reviewWithPoFinding($me);
        $this->review($other = $this->pullRequest(32), $me);
        $foreign = $other->reviews()->sole()->findingItems()->sole();

        $this->actingAs($me)
            ->post(route('pull-requests.finding-fix', [$pullRequest, $review, $foreign]), ['decision' => 'FIX'])
            ->assertNotFound();
    }

    /** @return array{0: PullRequest, 1: PullRequestReview, 2: ReviewFinding, 3: ReviewFinding} */
    private function reviewToPost(User $reviewer): array
    {
        [$pullRequest, $review] = $this->reviewWithPoFinding($reviewer);
        $nit = $review->findingItems()->where('requires_po_decision', false)->sole();
        $rule = $review->findingItems()->where('requires_po_decision', true)->sole();
        $rule->update(['message' => "Regel fehlt.\n\n- **A (70 %):** Regel im Service prüfen\n- **B (30 %):** Regel im Formular prüfen"]);

        return [$pullRequest, $review, $nit, $rule];
    }

    public function test_posting_findings_sends_a_review_requesting_changes(): void
    {
        config(['planstack.github_token' => 'test-token', 'planstack.github_api' => 'https://api.github.com']);
        Http::fake(['api.github.com/repos/clockodo-intern/main/pulls/31/reviews' => Http::response(['id' => 77, 'commit_id' => 'aaa', 'html_url' => 'https://github.com/clockodo-intern/main/pull/31#pullrequestreview-1'])]);
        $me = $this->member('Ich Selbst');
        [$pullRequest, $review, $nit, $rule] = $this->reviewToPost($me);

        $this->actingAs($me)
            ->get(route('pull-requests.show', $pullRequest))
            ->assertInertia(fn (Assert $page) => $page->where('reviews.0.postUrl', route('pull-requests.post', [$pullRequest, $review])));

        $this->actingAs($me)
            ->post(route('pull-requests.post', [$pullRequest, $review]), [
                'findings' => [
                    ['id' => $nit->id, 'skip' => true, 'option' => null, 'comment' => 'egal'],
                    ['id' => $rule->id, 'skip' => false, 'option' => 'B', 'comment' => '  Bitte mit Test.  '],
                ],
                'body' => 'Sonst passt es.',
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors()
            ->assertSessionHas('posted_review_url', 'https://github.com/clockodo-intern/main/pull/31#pullrequestreview-1');

        Http::assertSentCount(1);
        Http::assertSent(fn ($request) => $request->method() === 'POST'
            && $request['event'] === 'REQUEST_CHANGES'
            && ! isset($request['comments'])
            && str_starts_with($request['body'], "Bitte korrigiere die folgenden Punkte.\n\nSonst passt es.\n\n### 1. Fachregel (Wichtig)\n\nBitte mit Test.\n\n**Favorisierte Lösung (Vorschlag B):** Regel im Formular prüfen")
            && str_contains($request['body'], "<details><summary>Befund aus dem Review</summary>\n\nRegel fehlt.\n\n</details>")
            && ! str_contains($request['body'], 'Nit')
            && str_ends_with($request['body'], '— Ich Selbst'));

        $post = $review->posts()->sole();
        $this->assertSame(['planstack', 'review', 'REQUEST_CHANGES', 77, 'aaa', 0, 1, $me->id], [
            $post->source, $post->kind, $post->event, $post->github_id, $post->commit_sha, $post->inline_comments, $post->findings_posted, $post->user_id,
        ]);
    }

    public function test_the_posted_iteration_is_shown_with_review_and_commit(): void
    {
        $me = $this->member('Ich Selbst');
        [$pullRequest, $review] = $this->reviewWithPoFinding($me, ['last_commit' => 'bbb']);
        $review->posts()->create([
            'user_id' => $me->id, 'source' => 'skill', 'kind' => 'review', 'event' => 'REQUEST_CHANGES',
            'url' => 'https://github.com/x', 'commit_sha' => 'aaa', 'inline_comments' => 2, 'posted_at' => now(),
        ]);

        $this->actingAs($me)->get(route('pull-requests.show', $pullRequest))
            ->assertInertia(fn (Assert $page) => $page
                ->where('reviews.0.posts.0.reviewId', $review->id)
                ->where('reviews.0.posts.0.reviewCommitSha', 'aaa')
                ->where('reviews.0.posts.0.commitSha', 'aaa')
                ->where('reviews.0.posts.0.otherCommit', false)
                ->where('reviews.0.posts.0.stale', true)
                ->where('reviews.0.posts.0.by', 'Ich Selbst')
                ->where('reviews.0.posts.0.inlineComments', 2));
        $this->actingAs($me)->get(route('pull-requests.index', ['role' => 'reviewed']))
            ->assertInertia(fn (Assert $page) => $page->where('pullRequests.0.review.posts.0.source', 'skill')->where('pullRequests.0.mine.isReviewer', true));
    }

    public function test_findings_with_a_line_are_posted_on_the_code_and_fall_back_to_the_body(): void
    {
        config(['planstack.github_token' => 'test-token', 'planstack.github_api' => 'https://api.github.com']);
        Http::fake(['api.github.com/repos/clockodo-intern/main/pulls/31/reviews' => Http::sequence()
            ->push(['message' => 'Line could not be resolved'], 422)
            ->push(['message' => 'Can not request changes on your own pull request'], 422)
            ->push(['html_url' => 'https://github.com/x'])]);
        $me = $this->member('Ich Selbst');
        [$pullRequest, $review, $nit] = $this->reviewToPost($me);
        $nit->update(['file' => 'app/Foo.php', 'line' => 12]);

        $this->actingAs($me)
            ->post(route('pull-requests.post', [$pullRequest, $review]), [
                'findings' => $review->findingItems()->get()->map(fn ($f) => ['id' => $f->id, 'skip' => false, 'option' => null, 'comment' => "Zu {$f->title}"])->all(),
            ])
            ->assertSessionHasNoErrors();

        $sent = Http::recorded()->map(fn ($pair) => $pair[0]);
        $this->assertCount(3, $sent);
        $this->assertSame('REQUEST_CHANGES', $sent[0]['event']);
        $this->assertSame([['path' => 'app/Foo.php', 'line' => 12, 'side' => 'RIGHT', 'body' => "**Nit** (Hinweis)\n\nZu Nit\n\n<details><summary>Befund aus dem Review</summary>\n\n**fett**\n\n</details>"]], $sent[0]['comments']);
        $this->assertSame('aaa', $sent[0]['commit_id']);
        $this->assertStringContainsString('Anmerkungen direkt am Code: 1', $sent[0]['body']);
        $this->assertStringNotContainsString('Zu Nit', $sent[0]['body']);
        $this->assertSame('REQUEST_CHANGES', $sent[1]['event']);
        $this->assertArrayNotHasKey('comments', $sent[1]->data());
        $this->assertStringContainsString("`app/Foo.php:12`\n\nZu Nit", $sent[1]['body']);
        $this->assertSame('COMMENT', $sent[2]['event']);
        $post = $review->posts()->sole();
        $this->assertSame(['COMMENT', 0, 'aaa'], [$post->event, $post->inline_comments, $post->commit_sha]);
    }

    public function test_a_finding_can_be_posted_without_a_comment(): void
    {
        config(['planstack.github_token' => 'test-token', 'planstack.github_api' => 'https://api.github.com']);
        Http::fake(['api.github.com/*' => Http::response(['html_url' => 'https://github.com/x'])]);
        $me = $this->member('Ich Selbst');
        [$pullRequest, $review, $nit, $rule] = $this->reviewToPost($me);

        $this->actingAs($me)
            ->post(route('pull-requests.post', [$pullRequest, $review]), ['findings' => [
                ['id' => $nit->id, 'skip' => true],
                ['id' => $rule->id, 'skip' => false, 'option' => null, 'comment' => '  '],
            ]])
            ->assertSessionHasNoErrors();

        Http::assertSent(fn ($request) => str_contains($request['body'], "### 1. Fachregel (Wichtig)\n\n<details><summary>Befund aus dem Review</summary>\n\nRegel fehlt.\n\n</details>"));
    }

    public function test_an_unknown_solution_or_nothing_to_post_is_rejected(): void
    {
        config(['planstack.github_token' => 'test-token', 'planstack.github_api' => 'https://api.github.com']);
        Http::fake();
        $me = $this->member('Ich Selbst');
        [$pullRequest, $review, $nit, $rule] = $this->reviewToPost($me);
        $post = fn (array $findings) => $this->actingAs($me)->post(route('pull-requests.post', [$pullRequest, $review]), ['findings' => $findings]);

        $post([
            ['id' => $nit->id, 'skip' => false, 'option' => null, 'comment' => ''],
            ['id' => $rule->id, 'skip' => false, 'option' => 'C', 'comment' => ''],
        ])->assertSessionHasErrors('findings.1.option')->assertSessionDoesntHaveErrors('findings.0.comment');

        $post([
            ['id' => $nit->id, 'skip' => true],
            ['id' => $rule->id, 'skip' => true],
        ])->assertSessionHasErrors('findings');

        Http::assertNothingSent();
    }

    public function test_a_merged_pull_request_cannot_be_posted(): void
    {
        $me = $this->member('Ich Selbst');
        [$pullRequest, $review, $nit, $rule] = $this->reviewToPost($me);
        $pullRequest->update(['state' => 'MERGED']);

        $this->actingAs($me)
            ->post(route('pull-requests.post', [$pullRequest, $review]), ['findings' => [
                ['id' => $nit->id, 'skip' => false, 'comment' => 'x'],
                ['id' => $rule->id, 'skip' => true],
            ]])
            ->assertStatus(409);
    }
}
