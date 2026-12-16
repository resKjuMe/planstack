<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Je Review-Iteration, wann, wie und auf welchem Commit sie am PR gepostet wurde.
        Schema::create('review_posts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('pull_request_review_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('source', 20);
            $table->string('kind', 20);
            $table->string('event', 20)->nullable();
            $table->unsignedBigInteger('github_id')->nullable();
            $table->string('url', 500)->nullable();
            $table->string('commit_sha', 40)->nullable();
            $table->unsignedSmallInteger('inline_comments')->default(0);
            $table->unsignedSmallInteger('findings_posted')->nullable();
            $table->timestamp('posted_at');
            $table->timestamps();

            $table->index(['pull_request_review_id', 'posted_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('review_posts');
    }
};
