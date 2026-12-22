<?php

namespace App\Console\Commands;

use App\Models\ActivityLog;
use App\Models\ErrorGroup;
use Carbon\CarbonInterface;
use Illuminate\Console\Command;

/**
 * Closes the problems that stopped happening.
 *
 *   php artisan errors:tidy              # report only
 *   php artisan errors:tidy --resolve    # actually close them
 *   php artisan errors:tidy --days=90 --resolve
 *
 * ── WHY THIS IS ALLOWED TO DECIDE, WHEN NOTHING ELSE IS ──────────────────
 *
 * The screen's rule is that an OPEN group is never thrown away, at any age,
 * because nobody looked at it and deleting an unexamined error decides on
 * the operator's behalf that it did not matter. That rule is right, and
 * this command does not break it — it does not delete anything.
 *
 * Resolving is the mildest disposition there is. It means "tell me if this
 * happens again", and a recurrence reopens the group by itself with the
 * Came back badge. So the worst this command can do to a problem that
 * mattered is make it announce itself the next time it occurs, which is
 * more than an open row buried on page six was ever going to do.
 *
 * The tension is still worth naming rather than hiding: a fault that
 * stopped because the feature it lived in is broken and unused looks
 * exactly like a fault that stopped because somebody fixed it. Both go
 * quiet. This command cannot tell them apart, and neither can the screen —
 * the difference is that the screen asks a person to look, and a list of
 * nine hundred rows guarantees nobody does.
 *
 * ── WHY IT REPORTS BY DEFAULT ────────────────────────────────────────────
 *
 * Because the first run on a real database is the one that tells you
 * whether thirty days is the right number, and a destructive default
 * spends that information instead of handing it over.
 */
class TidyErrorsCommand extends Command
{
    protected $signature = 'errors:tidy
                            {--days=30 : Days of silence before a group counts as over}
                            {--resolve : Actually close them}';

    protected $description = 'Resolve open error groups that have not happened in a long time';

    /**
     * A date column, said in words.
     *
     * The model casts last_seen_at to a date, but the analyser only sees
     * that from inside the model — from out here the attribute is a string
     * as far as it knows, and a ?-> on a string is a fatal error it is
     * right to refuse. Checking the type is the honest version of what the
     * cast was promising anyway, and it covers the row that has no date at
     * all.
     */
    private function when(mixed $moment): string
    {
        return $moment instanceof CarbonInterface
            ? $moment->diffForHumans()
            : 'never recorded';
    }

    public function handle(): int
    {
        $days = max(1, (int) $this->option('days'));

        /*
         * last_seen_at, and a null counts as stale.
         *
         * A row with no last_seen_at is older than the column that records
         * it; treating null as "recent" would pin exactly the oldest rows
         * open forever, which is the opposite of the point.
         */
        $stale = ErrorGroup::query()
            ->where('status', 'open')
            ->where(fn ($q) => $q
                ->where('last_seen_at', '<', now()->subDays($days))
                ->orWhereNull('last_seen_at'))
            ->orderBy('last_seen_at')
            ->get();

        if ($stale->isEmpty()) {
            $this->components->info("Nothing open has been quiet for {$days} days. Nothing to tidy.");

            return self::SUCCESS;
        }

        $this->components->info(sprintf(
            '%d open %s had no occurrence in the last %d days.',
            $stale->count(),
            $stale->count() === 1 ? 'problem' : 'problems',
            $days,
        ));

        foreach ($stale->take(15) as $group) {
            $this->line(sprintf(
                '  %s (%d×) — last seen %s',
                $group->shortClass(),
                $group->count,
                $this->when($group->last_seen_at),
            ));
        }

        if ($stale->count() > 15) {
            $this->line('  …and '.($stale->count() - 15).' more.');
        }

        if (! $this->option('resolve')) {
            $this->components->warn('Nothing was closed. Run again with --resolve.');

            return self::SUCCESS;
        }

        /*
         * One by one rather than a mass update, because resolve() is where
         * the rules live: it stamps who and when, and it clears
         * regressed_at so the NEXT regression is about this decision and
         * not still flagged for the one before it. A bulk UPDATE would set
         * the status and quietly skip both.
         */
        foreach ($stale as $group) {
            $group->resolve(audit: false);
        }

        // One entry for the sweep, not one per group.
        ActivityLog::record(
            'error.bulk.resolved',
            null,
            "{$stale->count()} problems resolved by errors:tidy after {$days} days of silence.",
        );

        $this->components->info("Closed {$stale->count()}. Any that happen again will reopen on their own.");

        return self::SUCCESS;
    }
}
