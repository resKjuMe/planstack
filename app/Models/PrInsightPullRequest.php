<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Ein GitHub-PR der PR-Insights (Sync: GitHubInsightsSync). */
class PrInsightPullRequest extends Model
{
    public $timestamps = false;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'author_is_bot' => 'boolean',
            'is_draft' => 'boolean',
            'is_revert' => 'boolean',
            'gh_created_at' => 'datetime',
            'gh_updated_at' => 'datetime',
            'ready_at' => 'datetime',
            'merged_at' => 'datetime',
            'closed_at' => 'datetime',
            'last_commit_at' => 'datetime',
            'synced_at' => 'datetime',
            'commit_times' => 'array',
            'pending_reviewers' => 'array',
            'review_requests' => 'array',
            'ai_signals' => 'array',
        ];
    }

    /** @return HasMany<PrInsightReview, $this> */
    public function reviews(): HasMany
    {
        return $this->hasMany(PrInsightReview::class);
    }
}
