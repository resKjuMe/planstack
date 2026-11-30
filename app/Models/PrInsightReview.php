<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Eine GitHub-Review eines PR der PR-Insights. */
class PrInsightReview extends Model
{
    public $timestamps = false;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'author_is_bot' => 'boolean',
            'is_own' => 'boolean',
            'is_reply' => 'boolean',
            'followed_by_commit' => 'boolean',
            'submitted_at' => 'datetime',
            'requested_at' => 'datetime',
            'ai_signals' => 'array',
        ];
    }

    /** @return BelongsTo<PrInsightPullRequest, $this> */
    public function pullRequest(): BelongsTo
    {
        return $this->belongsTo(PrInsightPullRequest::class, 'pr_insight_pull_request_id');
    }
}
