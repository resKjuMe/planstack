<?php

namespace Tests\Feature;

use App\Models\Organization;
use App\Models\PullRequest;
use App\Models\PullRequestReview;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ReviewPostBackfillTest extends TestCase
{
    use RefreshDatabase;

    private Organization $organization;

    protected function setUp(): void
    {
        parent::setUp();

        $this->organization = Organization::factory()->create();
        config(['planstack.github_token' => 'test-token', 'planstack.github_api' => 'https://api.github.com']);
    }

    private function member(string $name): User
    {
        $user = User::factory()->create(['name' => $name]);
        $user->organization_id = $this->organization->id;
        $user->save();

        return $user;
    }

    private function review(PullRequest $pr, User $reviewer, string $sha, string $finishedAt): PullRequestReview
    {
        return $pr->reviews()->create([
            'reviewer_id' => $reviewer->id,
            'review_started_at' => now()->parse($finishedAt)->subMinutes(10),
            'review_finished_at' => $finishedAt,
            'decision' => 'REQUEST_CHANGES',
            'commit_sha' => $sha,
        ]);
    }

    public function test_posts_from_planstack_and_ps_review_are_assigned_to_their_iteration(): void
    {
        $me = $this->member('Ich Selbst');
        $pr = PullRequest::create([
            'organization_id' => $this->organization->id, 'repository' => 'clockodo-intern/main', 'pull_request_id' => 31,
            'title' => 'PR 31', 'branch' => 'feature/31', 'target_branch' => 'main', 'last_commit' => 'ccc', 'state' => 'OPEN',
        ]);
        $first = $this->review($pr, $me, 'aaa', '2026-12-10 10:00:00');
        $second = $this->review($pr, $me, 'bbb', '2026-12-12 10:00:00');
        Http::fake([
            'api.github.com/repos/clockodo-intern/main/pulls/31/comments*' => Http::response([
                ['id' => 1, 'pull_request_review_id' => 501], ['id' => 2, 'pull_request_review_id' => 501],
            ]),
            'api.github.com/repos/clockodo-intern/main/pulls/31/reviews*' => Http::response([
                ['id' => 501, 'state' => 'CHANGES_REQUESTED', 'commit_id' => 'aaa', 'submitted_at' => '2026-12-10T11:00:00Z', 'html_url' => 'https://github.com/r/501',
                    'user' => ['login' => 'ich-selbst_clockodo'], 'body' => "TLDR.\n\n**Findings:** 2 · **Kritisch:** 0 · **Wichtig:** 1 · **Hinweis:** 1"],
                ['id' => 502, 'state' => 'COMMENTED', 'commit_id' => 'ccc', 'submitted_at' => '2026-12-13T09:00:00Z', 'html_url' => 'https://github.com/r/502',
                    'user' => ['login' => 'planstack-bot'], 'body' => "Bitte korrigiere die folgenden Punkte.\n\n### 1. X (Wichtig)\n\n— Ich Selbst"],
                ['id' => 503, 'state' => 'APPROVED', 'commit_id' => 'ccc', 'submitted_at' => '2026-12-13T10:00:00Z', 'user' => ['login' => 'kollege_clockodo'], 'body' => 'LGTM'],
            ]),
            'api.github.com/repos/clockodo-intern/main/issues/31/comments*' => Http::response([
                ['id' => 900, 'created_at' => '2026-12-12T12:00:00Z', 'html_url' => 'https://github.com/c/900', 'user' => ['login' => 'ich-selbst_clockodo'], 'body' => '**Findings:** 0 · **Kritisch:** 0'],
            ]),
        ]);

        $this->artisan('planstack:backfill-review-posts', ['--dry-run' => true])->assertSuccessful();
        $this->assertSame(0, $first->posts()->count() + $second->posts()->count());

        $this->artisan('planstack:backfill-review-posts')->assertSuccessful();
        $this->artisan('planstack:backfill-review-posts')->assertSuccessful();

        $skill = $first->posts()->sole();
        $this->assertSame(['skill', 'review', 'REQUEST_CHANGES', 'aaa', 2, $me->id], [$skill->source, $skill->kind, $skill->event, $skill->commit_sha, $skill->inline_comments, $skill->user_id]);
        $this->assertSame([[900, 'comment', 'bbb'], [502, 'review', 'ccc']], $second->posts()->get()->sortBy('posted_at')
            ->map(fn ($p) => [$p->github_id, $p->kind, $p->commit_sha])->values()->all());
        $this->assertSame($me->id, $second->posts()->where('github_id', 502)->sole()->user_id);
    }
}
