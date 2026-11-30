<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Rohdaten der PR-Insights: alle PRs und Reviews der konfigurierten Repos direkt
 * von GitHub, unabhängig davon, ob jemand ps-review nutzt.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pr_insight_pull_requests', function (Blueprint $table) {
            $table->id();
            $table->string('repo', 120);
            $table->unsignedInteger('number');
            $table->string('title', 500);
            $table->string('url', 500);
            $table->string('author_login', 100)->index();
            $table->boolean('author_is_bot')->default(false);
            $table->string('state', 10);
            $table->boolean('is_draft')->default(false);
            $table->string('head_ref', 255)->nullable();
            $table->string('jira_key', 30)->nullable();
            $table->timestamp('gh_created_at')->nullable()->index();
            $table->timestamp('gh_updated_at')->nullable()->index();
            $table->timestamp('ready_at')->nullable();
            $table->timestamp('merged_at')->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->unsignedInteger('additions')->default(0);
            $table->unsignedInteger('deletions')->default(0);
            $table->unsignedInteger('changed_files')->default(0);
            $table->unsignedInteger('test_files')->default(0);
            $table->unsignedInteger('test_additions')->default(0);
            $table->unsignedInteger('prod_additions')->default(0);
            $table->unsignedInteger('commits_count')->default(0);
            $table->unsignedInteger('ai_commits')->default(0);
            $table->unsignedInteger('red_commits')->default(0);
            $table->json('commit_times')->nullable();
            $table->timestamp('last_commit_at')->nullable();
            $table->string('ci_state', 20)->nullable();
            $table->json('pending_reviewers')->nullable();
            $table->json('review_requests')->nullable();
            $table->string('ai_origin', 10);
            $table->json('ai_signals')->nullable();
            $table->boolean('is_revert')->default(false);
            $table->timestamp('synced_at')->nullable();
            $table->unique(['repo', 'number']);
        });

        Schema::create('pr_insight_reviews', function (Blueprint $table) {
            $table->id();
            $table->foreignId('pr_insight_pull_request_id')->constrained()->cascadeOnDelete();
            $table->string('node_id', 100)->unique();
            $table->string('author_login', 100)->index();
            $table->boolean('author_is_bot')->default(false);
            $table->boolean('is_own')->default(false);
            $table->boolean('is_reply')->default(false);
            $table->string('state', 20);
            $table->timestamp('submitted_at')->nullable()->index();
            $table->timestamp('requested_at')->nullable();
            $table->unsignedInteger('body_length')->default(0);
            $table->unsignedInteger('comments_count')->default(0);
            $table->boolean('followed_by_commit')->default(false);
            $table->string('ai_origin', 10);
            $table->json('ai_signals')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pr_insight_reviews');
        Schema::dropIfExists('pr_insight_pull_requests');
    }
};
