<?php

namespace App\Console\Commands;

use App\Support\PrInsights\GitHubInsightsSync;
use Illuminate\Console\Command;

class SyncPrInsights extends Command
{
    /**
     * @var string
     */
    protected $signature = 'planstack:sync-pr-insights
        {--repo= : Nur dieses Repo (owner/name) statt der konfigurierten}
        {--days= : Rückblick in Tagen erzwingen (Backfill)}
        {--max-pages=20 : Höchstzahl GraphQL-Seiten à 10 PRs je Repo}';

    /**
     * @var string
     */
    protected $description = 'PRs, Commits und Reviews der PR-Insights-Repos von GitHub holen und nach KI-Spuren einstufen';

    public function handle(GitHubInsightsSync $sync): int
    {
        $repos = $this->option('repo') ? [$this->option('repo')] : (array) config('planstack.pr_insights.repos', []);
        $days = $this->option('days') !== null ? (int) $this->option('days') : null;
        $exit = self::SUCCESS;

        foreach ($repos as $repo) {
            $result = $sync->syncRepo($repo, $days, max(1, (int) $this->option('max-pages')));

            if ($result['tokenMissing']) {
                $this->error('Kein GITHUB_TOKEN konfiguriert.');

                return self::FAILURE;
            }

            $this->info("{$repo}: {$result['prs']} PR(s) auf {$result['pages']} Seite(n) abgeglichen.");
            if ($result['errors'] !== []) {
                $this->warn(implode('; ', array_unique($result['errors'])));
                $exit = self::FAILURE;
            }
        }

        return $exit;
    }
}
