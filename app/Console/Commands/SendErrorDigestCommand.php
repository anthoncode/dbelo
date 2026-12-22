<?php

namespace App\Console\Commands;

use App\Models\ErrorGroup;
use App\Services\Alerts;
use Illuminate\Console\Command;

/**
 * One email a day for the problems that appeared today.
 *
 *   php artisan errors:digest
 *   php artisan errors:digest --hours=24 --dry-run
 *
 * ── WHY A DIGEST AND NOT AN EMAIL PER ERROR ──────────────────────────────
 *
 * Because the alternative was measured. In December a broken fingerprint
 * turned one fault into 14,500 separate groups in a day; per-event mail
 * would have sent 14,500 emails, all of them produced by the incident the
 * operator most needed to read about. Any cap low enough to survive that is
 * also low enough to hide an ordinary bad morning.
 *
 * A digest has no such failure mode: a thousand new groups is one email
 * saying there are a thousand, which is both the truth and readable.
 *
 * ── WHY IT IS SILENT ON A QUIET DAY ──────────────────────────────────────
 *
 * Nothing new means nothing sent. A daily "all clear" is the message people
 * filter first, and once the filter exists it catches the one that says
 * something too.
 *
 * What that costs is honest to name: silence cannot be told apart from a
 * broken mail transport. Two other things cover that — the test button on
 * the settings screen, and the backup-overdue alert, which fires precisely
 * when nothing is arriving from here either.
 */
class SendErrorDigestCommand extends Command
{
    protected $signature = 'errors:digest
                            {--hours=24 : How far back counts as "today"}
                            {--dry-run : Show what would be sent, send nothing}';

    protected $description = 'Email a summary of the errors first seen today';

    public function handle(Alerts $alerts): int
    {
        $hours = max(1, (int) $this->option('hours'));

        /*
         * first_seen_at, not last_seen_at. The question this email answers
         * is "what is NEW", and a group from March that happened again this
         * morning is not news — it is the thing you already decided to live
         * with. Sorting by count puts the loudest first, because with ten
         * lines in the email that is the order worth having.
         */
        $fresh = ErrorGroup::query()
            ->where('first_seen_at', '>=', now()->subHours($hours))
            /*
             * Only what is still waiting on somebody.
             *
             * A group that appeared this morning and was resolved by lunch
             * is a decision already taken, and repeating it back at eight
             * the next morning is how a summary earns the filter that
             * eventually hides the line that mattered. Status, not age, is
             * what makes a row worth an email.
             */
            ->where('status', 'open')
            ->orderByDesc('count')
            ->get();

        $open = ErrorGroup::where('status', 'open')->count();

        if ($fresh->isEmpty()) {
            $this->components->info("Nothing new and still open in the last {$hours} hours. No email sent.");

            return self::SUCCESS;
        }

        $this->components->info(sprintf(
            '%d new %s in the last %d hours; %d open in total.',
            $fresh->count(),
            $fresh->count() === 1 ? 'problem' : 'problems',
            $hours,
            $open,
        ));

        foreach ($fresh->take(10) as $group) {
            $this->line("  {$group->shortClass()} ({$group->count}×) — ".($group->location() ?? '?'));
        }

        if ($this->option('dry-run')) {
            $this->components->warn('Dry run: nothing was sent.');

            return self::SUCCESS;
        }

        $sent = $alerts->errorDigest($fresh, $open);

        $this->components->info($sent
            ? 'Digest sent to the admin address.'
            : 'Not sent — the daily summary is switched off, or no admin address is set.');

        return self::SUCCESS;
    }
}
