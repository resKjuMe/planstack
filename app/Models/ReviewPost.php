<?php

namespace App\Models;

use App\Concerns\BroadcastsEntityChange;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * Ein am PR geposteter Stand einer Review-Iteration: aus Planstack heraus oder
 * vom Skill ps-review, als GitHub-Review oder als reiner Kommentar.
 */
class ReviewPost extends Model
{
    use BroadcastsEntityChange;

    public const SOURCE_PLANSTACK = 'planstack';

    public const SOURCE_SKILL = 'skill';

    public const KIND_REVIEW = 'review';

    public const KIND_COMMENT = 'comment';

    public const EVENTS = ['APPROVE', 'REQUEST_CHANGES', 'COMMENT'];

    protected $fillable = [
        'pull_request_review_id',
        'user_id',
        'source',
        'kind',
        'event',
        'github_id',
        'url',
        'commit_sha',
        'inline_comments',
        'findings_posted',
        'posted_at',
    ];

    protected function casts(): array
    {
        return [
            'github_id' => 'integer',
            'inline_comments' => 'integer',
            'findings_posted' => 'integer',
            'posted_at' => 'datetime',
        ];
    }

    /**
     * Gemeldet als der zugehörige `pull-request`.
     *
     * @return array{entity: string, id: int|null, organization_id: int|null}
     */
    public function entityChangeScope(): ?array
    {
        $pr = $this->review?->pullRequest;

        return ['entity' => 'pull-request', 'id' => $pr?->id, 'organization_id' => $pr?->organization_id];
    }

    public function review(): BelongsTo
    {
        return $this->belongsTo(PullRequestReview::class, 'pull_request_review_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return array<string, mixed>
     */
    public function toRow(PullRequestReview $review, PullRequest $pr): array
    {
        $same = fn (?string $a, ?string $b) => $a !== null && $b !== null && (Str::startsWith($a, $b) || Str::startsWith($b, $a));

        return [
            'id' => $this->id,
            'reviewId' => $review->id,
            'source' => $this->source,
            'kind' => $this->kind,
            'event' => $this->event,
            'url' => $this->url,
            'by' => $this->user?->name,
            'postedAt' => $this->posted_at->toIso8601String(),
            'commitSha' => $this->commit_sha,
            'reviewCommitSha' => $review->commit_sha,
            // Gepostet auf einem anderen Commit als dem geprüften bzw. dem aktuellen.
            'otherCommit' => $this->commit_sha !== null && $review->commit_sha !== null && ! $same($this->commit_sha, $review->commit_sha),
            'stale' => $this->commit_sha !== null && $pr->last_commit !== null && ! $same($this->commit_sha, $pr->last_commit),
            'inlineComments' => $this->inline_comments,
            'findingsPosted' => $this->findings_posted,
        ];
    }
}
