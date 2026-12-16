<?php

namespace App\Console\Commands;

use App\Support\ReviewPostBackfill;
use Illuminate\Console\Command;
use RuntimeException;

class BackfillReviewPosts extends Command
{
    /**
     * @var string
     */
    protected $signature = 'planstack:backfill-review-posts {--dry-run : Nur anzeigen, nichts speichern}';

    /**
     * @var string
     */
    protected $description = 'Schon am PR gepostete Review-Iterationen offener PRs aus GitHub nachtragen';

    public function handle(ReviewPostBackfill $backfill): int
    {
        try {
            $result = $backfill->run((bool) $this->option('dry-run'));
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->table(
            ['PR', 'Review', 'Quelle', 'Art', 'Event', 'Commit', 'Inline', 'Gepostet'],
            array_map(fn (array $r) => [$r['pr'], $r['review'], $r['source'], $r['kind'], $r['event'] ?? '–', substr((string) $r['commit_sha'], 0, 7), $r['inline_comments'], $r['posted_at']->toDateTimeString()], $result['rows']),
        );
        $verb = $this->option('dry-run') ? 'würden eingetragen' : 'eingetragen';
        $this->info("{$result['prs']} offene PR(s) geprüft, {$result['found']} Post(s) gefunden, {$result['created']} {$verb}, {$result['skipped']} übersprungen (schon bekannt oder ohne passendes Review).");
        if ($result['failures'] !== []) {
            $this->warn(count($result['failures']).' Fehler: '.implode('; ', $result['failures']));
        }

        return self::SUCCESS;
    }
}
