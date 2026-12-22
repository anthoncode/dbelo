<?php

namespace App\Console\Commands;

use App\Models\NotFound;
use Illuminate\Console\Command;

/**
 * Files the broken URLs that were never broken links.
 *
 *   php artisan redirects:tidy                        # report only
 *   php artisan redirects:tidy --ignore               # file them
 *   php artisan redirects:tidy --max-hits=20 --ignore
 *
 * ── THE RULE, AND WHY IT IS THIS ONE ─────────────────────────────────────
 *
 * Two conditions, both required:
 *
 *   NOTHING LINKS TO IT. The screen already says it: a referrer means a
 *   link, and something out there will keep sending people until it is
 *   fixed. A row with no referrer has nobody pointing at it; the request
 *   was typed, guessed, or copied from a list of some other site's URLs.
 *
 *   AND FEW PEOPLE ASKED. A path a hundred people hit is a real problem
 *   whatever the referrer says — it is the one row on the screen most
 *   likely to be worth a redirect, and a tidy-up that swept it away would
 *   be destroying the only thing the screen is for.
 *
 * Neither condition alone is safe. A real moved page keeps its referrer
 * for a while and then loses it, so "no referrer" by itself eventually
 * eats real links; and "few hits" by itself eats the long tail of genuine
 * typos somebody could still fix.
 *
 * ── WHY IGNORING IS NOT DELETING, AND WHY IT COULD BE ────────────────────
 *
 * This marks rows as ignored. They leave the list at once, the nightly
 * prune removes them later, and anything that asks for the URL again is
 * still counted on the row that stays.
 *
 * Worth knowing for the day somebody wants a harder version: a 404 is not
 * like an error group. Forgetting one loses nothing, because the next
 * request records it again from scratch. The caution here is about the
 * operator's attention, not about the data.
 */
class TidyNotFoundsCommand extends Command
{
    protected $signature = 'redirects:tidy
                            {--max-hits=100 : Leave anything asked for more often than this}
                            {--with-referrer : Include rows that something still links to}
                            {--ignore : Actually file them}';

    protected $description = 'File the broken URLs that nothing links to and nobody asks for';

    public function handle(): int
    {
        $maxHits = max(1, (int) $this->option('max-hits'));
        $includeLinked = (bool) $this->option('with-referrer');

        $query = NotFound::query()
            ->where('status', 'open')
            ->where('hits', '<=', $maxHits)
            ->when(! $includeLinked, fn ($q) => $q->whereNull('referrer'));

        $total = (clone $query)->count();
        $openTotal = NotFound::where('status', 'open')->count();

        if ($total === 0) {
            $this->components->info("Nothing to file: no open URL under {$maxHits} hits fits.");

            return self::SUCCESS;
        }

        $this->components->info(sprintf(
            '%d of %d open %s fit: %sasked for %d times or fewer.',
            $total,
            $openTotal,
            $openTotal === 1 ? 'URL' : 'URLs',
            $includeLinked ? '' : 'nothing links to them, and ',
            $maxHits,
        ));

        foreach ((clone $query)->orderByDesc('hits')->limit(10)->get() as $miss) {
            $this->line("  /{$miss->path}  ({$miss->hits}×)");
        }

        if ($total > 10) {
            $this->line('  …and '.($total - 10).' more.');
        }

        /*
         * The loudest row that will SURVIVE, printed on purpose.
         *
         * The number that matters when choosing --max-hits is not what is
         * being filed, it is what sits just above the line: if that row is
         * obviously rubbish the threshold is too low, and if it is
         * obviously a real page the threshold is about right.
         */
        $nextUp = NotFound::where('status', 'open')
            ->where('hits', '>', $maxHits)
            ->orderBy('hits')
            ->first();

        if ($nextUp) {
            $this->newLine();
            $this->line("  Just above the line, and kept: /{$nextUp->path} ({$nextUp->hits}×)");
        }

        $this->newLine();

        if (! $this->option('ignore')) {
            $this->components->warn('Nothing was filed. Run again with --ignore.');

            return self::SUCCESS;
        }

        $filed = $query->update(['status' => 'ignored']);

        cache()->forget('admin.nav.counts');

        $this->components->info("Filed {$filed}. They have left the list; anything still asking for them is still counted.");

        return self::SUCCESS;
    }
}
