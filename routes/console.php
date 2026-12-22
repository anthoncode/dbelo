<?php

use App\Console\Commands\FetchPayPalChargesCommand;
use App\Console\Commands\FetchPayPalEventsCommand;
use App\Console\Commands\RollupStatsCommand;
use App\Console\Commands\RunBackupCommand;
use App\Console\Commands\SendDigestCommand;
use App\Console\Commands\SendErrorDigestCommand;
use App\Jobs\QueueHeartbeat;
use App\Models\AbuseSignal;
use App\Models\ActivityLog;
use App\Models\CampaignSend;
use App\Models\ErrorDaily;
use App\Models\ErrorGroup;
use App\Models\LoginAttempt;
use App\Models\NotFound;
use App\Models\SearchDaily;
use App\Models\WebhookEvent;
use App\Services\Alerts;
use App\Services\BackupManager;
use App\Services\Diagnostics;
use App\Services\SecurityWatch;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

/*
| Hourly, and it decides for itself whether this is its hour. The day and
| time live in the database so they can be changed from the panel, which is
| the whole point of having a panel.
|
| Locally this needs `php artisan schedule:work` — dev.sh runs it.
*/
Schedule::command(SendDigestCommand::class)
    ->hourly()
    ->withoutOverlapping();

/*
| The analytics rollup. Hourly, recomputing the last three days each time so
| a late download, or an hour when the worker was down, corrects itself.
*/
Schedule::command(RollupStatsCommand::class)
    ->hourly()
    ->withoutOverlapping();

/*
| The queue heartbeat. Not a health check that asks whether the worker is
| running — it is work, and the only proof a worker exists is that work gets
| done. Two readings come out of it, and they are opposites:
|
|   it runs      → the cache is stamped, so the panel can say when the
|                  worker was last confirmed alive
|   it does not  → the heartbeats pile up in the jobs table, which gives the
|                  "oldest waiting job" alarm something to measure even on a
|                  quiet site where nothing else was dispatched
|
| Every five minutes, so a stopped worker is visible within one STALL_MINUTES
| window rather than whenever somebody happens to upload something.
*/
Schedule::job(new QueueHeartbeat)->everyFiveMinutes();

/*
| Collecting PayPal events that the webhook did not bring.
|
| The webhook endpoint is the designed path and it demonstrably works: an
| external POST to it answers 200 and lands a row. PayPal's own events still
| do not arrive — a BILLING.SUBSCRIPTION.ACTIVATED for a real subscription
| sits readable in their API while the endpoint never saw a request, and an
| explicit resend changed nothing.
|
| PayPal gives up retrying after three days. After that the event stays in
| their API for ever, unprocessed, and the money it represents is never
| recorded — not the first charge, and not any RENEWAL after it.
|
| So this goes and gets them. Every ten minutes rather than every minute:
| nothing here is urgent to the second (the buyer already has their plan,
| granted by the checkout return), and a scheduled API call that runs 1,440
| times a day to find nothing is rude to somebody else's service.
|
| withoutOverlapping because a slow run must not have a second one reading
| the same window behind it. The duplicate guard would hold, but two
| processes racing on the same events is a thing to avoid rather than
| survive.
*/
Schedule::command(FetchPayPalEventsCommand::class)
    ->everyTenMinutes()
    ->withoutOverlapping();

/*
| Reconciling charges against PayPal's own ledger.
|
| Different question from the one above. fetch-events asks "did an event
| get lost on the way here?"; this asks "did a charge happen that produced
| no event at all?" — which is not hypothetical: the first real
| subscription charge produced none, because PAYMENT.SALE.COMPLETED was not
| ticked on the webhook at the time, so PayPal never generated it. Nothing
| was lost; the event does not exist, and no amount of collecting finds it.
|
| A payment system that can only be checked by the same path that writes it
| cannot be checked at all. This is the independent read.
|
| Nightly over a short window, because it is an audit and not a mechanism:
| the money is already recorded by then in every ordinary case, and a week
| of overlap is plenty to catch a day the other two paths both missed. It
| only ADDS missing rows and never touches existing ones.
*/
Schedule::command(FetchPayPalChargesCommand::class, ['--days' => 7])
    ->dailyAt('04:10')
    ->withoutOverlapping();

/*
| Pruning the activity log.
|
| Retention is tiered by category — security and billing entries are kept
| for years, routine content edits for months — and the tiers live on the
| model in ActivityLog::prunable(). See app/Support/ActivityCatalog.php for
| why one number for the whole table is wrong in both directions at once.
|
| Daily and at a quiet hour: it is a DELETE over a date range, and running
| it while people are working is asking for lock contention on the one table
| every admin action writes to.
*/
/*
| ── WHY THE PRUNING RUNS IN-PROCESS AND NOT AS A COMMAND ────────────────
|
| Schedule::command() does not call the command. It builds a shell line and
| FORKS A NEW PHP PROCESS for it. On this host that fork is the failure:
|
|   ProcessStartFailedException: The command "'/opt/cpanel/ea-php83/root/
|   usr/bin/php' 'artisan' model:prune --model='App\Models\ErrorGroup'
|   > '/dev/null' 2>&1" failed.
|
| Failed to START. It never ran. CloudLinux caps how many processes an
| account may have at once, and between 03:20 and 03:50 this scheduler asks
| for three more — next to the nightly backup, and alongside a queue worker
| that cron starts every single minute of the day. Past the cap the fork is
| simply refused.
|
| The cost of that was not an error nobody read. It was the pruning SILENTLY
| NOT HAPPENING, which is how error_groups reached 564 MB of a 620 MB
| database before anyone noticed — the one table whose job is to tell you
| when something is wrong.
|
| Artisan::call() runs the same command inside the process already running.
| Nothing is forked, so nothing can refuse it.
|
| WHAT IT COSTS: isolation. A fatal inside one prune would take the rest of
| the scheduler run with it, which a separate process would have contained.
| The try/catch buys that back — report it and let the next one run.
|
| A BLOCK CLOSURE, NEVER AN ARROW FUNCTION. See the note further down about
| CallbackEvent reading a `false` return as a failed task: an arrow function
| hands back whatever its expression returned, and this one must hand back
| nothing at all.
*/
$prune = function (string ...$models): void {
    try {
        Artisan::call('model:prune', ['--model' => $models]);
    } catch (Throwable $e) {
        report($e);
    }
};

Schedule::call(function () use ($prune): void {
    $prune(ActivityLog::class);
})
    ->name('prune-activity-log')
    ->dailyAt('03:20')
    ->withoutOverlapping();

/*
| Pruning error groups.
|
| Only ever removes what somebody already dispositioned — resolved or muted —
| and only once it has been quiet for six months. An OPEN group is never
| pruned however old it is: nobody looked at it, and deleting an unexamined
| error is deciding on the operator's behalf that it did not matter.
|
| The daily counts go with it through the foreign key's cascade.
*/
Schedule::call(function () use ($prune): void {
    $prune(ErrorGroup::class);
})
    ->name('prune-error-groups')
    ->dailyAt('03:30')
    ->withoutOverlapping();

/*
| Pruning the tables that fill up with records nobody will ever read.
|
| Five of them, and none holds anything a person decided or a customer paid
| for. The retention for each is on its own model, next to the reason:
|
|   NotFound      bot-scanned paths after a month; dispositioned ones after
|                 six. An OPEN 404 is never pruned at any age.
|   SearchDaily   a year of day-by-day detail. The term and its lifetime
|                 count live on `searches` and stay forever.
|   ErrorDaily    six months, matching the groups. The cascade only clears
|                 these when a whole group goes, and an open group never does.
|   WebhookEvent  settled events after ninety days — far past PayPal's
|                 three-day retry window. Pending and failed are kept.
|   CampaignSend  per-recipient rows after a year. The campaign keeps its
|                 totals.
|
| DELIBERATELY NOT HERE: downloads and searches. Both grow forever and both
| are the business rather than its exhaust — the free re-download window and
| the whole of Analytics read the first, and the second is one row per term
| no matter how many times it is typed. Deleting either is a product
| decision, not housekeeping, and it does not belong in a job that runs at
| 03:50 while nobody is watching.
|
| Written now, while every one of these tables is nearly empty. A retention
| rule added the day a table becomes a problem is a retention rule written
| under pressure, against data somebody has started to rely on.
*/
Schedule::call(function () use ($prune): void {
    /*
     * One call with five models, exactly as before — and that is a real
     * decision, not a transcription. model:prune stops at the first model
     * that throws, so anything listed after it is never pruned. That is how
     * CampaignSend, last in this list, hid a broken prunable() query for two
     * months while the four above it ran fine every night.
     *
     * Kept as one call because the alternative is five forks, which is the
     * problem this whole block exists to avoid. The try/catch around
     * Artisan::call still reports the failure.
     */
    $prune(
        NotFound::class,
        SearchDaily::class,
        ErrorDaily::class,
        WebhookEvent::class,
        CampaignSend::class,
    );
})
    ->name('prune-logs')
    ->dailyAt('03:50')
    ->withoutOverlapping();

/*
| What broke today, in one email.
|
| AT 08:20, NOT AT 03:00. A summary of yesterday read at breakfast is acted
| on; one that lands at three in the morning is read at breakfast anyway,
| after sitting under whatever else arrived overnight. The hour is chosen
| for the person, not for the server.
|
| TWENTY-SIX HOURS, NOT TWENTY-FOUR. If the run is late — a missed cron, a
| host too busy to fork — a twenty-four hour window silently drops whatever
| fell in the gap, and the one morning that happens is not a morning anybody
| wants a shorter email. The overlap repeats at most a couple of groups.
|
| In-process, like the pruning above and for the same reason: this host
| refuses to fork a second PHP under load, and a digest that only fails on
| busy days is a digest that fails exactly when it is needed.
*/
Schedule::call(function (): void {
    try {
        Artisan::call(SendErrorDigestCommand::class, ['--hours' => 26]);
    } catch (Throwable $e) {
        report($e);
    }
})
    ->name('error-digest')
    ->dailyAt('08:20')
    ->withoutOverlapping();

/*
| Proof that the scheduler itself is alive.
|
| Nothing else can tell you. When schedule:work stops, the analytics rollup,
| the log pruning and the digest all simply stop happening — no exception, no
| failed job, no line in any log. A stamp every five minutes is the only
| evidence that exists, and Diagnostics reads it.
|
| A closure rather than a job: a job would need the queue worker to also be
| alive, and then a stale stamp would have two possible causes instead of one.
*/
/*
| A BLOCK, NOT AN ARROW FUNCTION, AND THAT IS THE WHOLE POINT.
|
| This was `fn () => Cache::put(...)`, and an arrow function returns its
| expression. Cache::put() returns a boolean, so the closure returned a
| boolean — and CallbackEvent decides a scheduled task's fate like this:
|
|     $this->exitCode = $response === false ? 1 : 0;
|
| So whenever the cache store answered false, the scheduler recorded a
| FAILED TASK with nothing thrown, nothing in laravel.log, and nothing that
| reproduced when the same line was run by hand. It reported a failure every
| five minutes for three weeks under a message that named no task at all.
|
| A body with no return gives null, and null === false is false. The stamp
| still gets written; the store's opinion about the write simply stops being
| read as a verdict on the task.
|
| THE GENERAL RULE, worth knowing before writing the next one of these: a
| scheduled closure must not end on an expression whose value it does not
| mean as a status. `fn () => $service->doThing()` is a trap whenever
| doThing() can return false.
*/
Schedule::call(function () {
    Cache::put(Diagnostics::SCHEDULER_STAMP, time(), now()->addDay());
})
    ->everyFiveMinutes()
    ->name('diagnostics-heartbeat');

/*
| Security.
|
| SecurityWatch looks for shapes that are invisible one row at a time — one
| address trying many accounts, one account attacked from many addresses, one
| account downloading from several places at once. None of those can be seen
| by a per-request rate limit, because every individual request in them is
| perfectly ordinary.
|
| Hourly rather than continuously: these are 24-hour windows, so checking
| more often would find the same pattern again and again, and the grouping
| would be the only thing doing any work.
*/
/*
 * name() BEFORE withoutOverlapping(), not after.
 *
 * A closure has no name of its own, so withoutOverlapping() has nothing to
 * build a mutex key from and throws THE MOMENT THE SCHEDULE IS DEFINED —
 * not when it runs. And this file is loaded by every single artisan
 * command, so getting the order wrong here does not break the scheduler,
 * it breaks `artisan`. Every command. Including migrate.
 */
/*
 * A block for the same reason as the heartbeat above, even though this one
 * is safe today.
 *
 * scan() returns an int, and `0 === false` is false under strict comparison,
 * so a quiet hour does not currently register as a failed task. That is the
 * kind of safety that holds until somebody changes a return type — and the
 * failure it would produce is the one that just cost three weeks: a task
 * reported as broken with nothing thrown and nothing in the log.
 *
 * The return value is dropped on purpose. If the number of signals raised
 * ever needs reporting, it belongs in a log line inside scan(), not in a
 * value the scheduler will read as a verdict.
 */
Schedule::call(function () {
    app(SecurityWatch::class)->scan();
})
    ->name('security-scan')
    ->hourly()
    ->withoutOverlapping();

/*
| Pruning the access log and old abuse signals. Same rule as everywhere else
| in this project: only what somebody already dispositioned, and never an
| open item.
*/
Schedule::call(function () use ($prune): void {
    $prune(LoginAttempt::class, AbuseSignal::class);
})
    ->name('prune-security-log')
    ->dailyAt('03:40')
    ->withoutOverlapping();

/*
| Backups.
|
| --only-db, always. The audio is deliberately not in the nightly archive:
| it is hundreds of times the size of the database, most nights none of it
| has changed, and a nightly zip of it would fill the disk it is stored on
| and stop the one backup that was working. Audio leaves through
| Admin → Backups, by hand, in selections a person chooses.
|
| Hourly, and the command decides whether this is its hour — daily, weekly,
| monthly or off, at an hour chosen in Admin → Backups. The schedule cannot
| hold that itself: it is built once when the console boots, and a setting
| changed a minute later would be ignored until the process restarted.
|
| Rotation is ours too, not spatie's. Its cleanup thins by age; what was
| asked for is a flat count — keep the newest three, the newest push the
| oldest out. Two different promises, and a strategy trying to keep both
| keeps neither.
*/
Schedule::command(RunBackupCommand::class)->hourly()->withoutOverlapping();

/*
| "Nothing has been backed up for too long."
|
| A SEPARATE CHECK, and the more important of the two. The command above
| reports its own crashes — but a command that crashes and a command that
| silently never runs look identical from the outside, and the second is the
| more common failure by a wide margin: a scheduler that stopped, a cron
| entry lost in a deploy, a queue worker nobody restarted. Only something
| that looks at the FILES can tell you that.
|
| Same principle as the Backups screen: the files are the record, never a
| table claiming what the files contain.
|
| 26 hours rather than 24, so a daily backup running a few minutes late is
| not an alarm. Alerts::backupOverdue holds a one-a-day cooldown of its own —
| this runs hourly, and twenty-four identical emails before breakfast is how
| an alert folder becomes a filter rule.
|
| ->name() BEFORE ->withoutOverlapping(). For a closure the name is required
| and the exception is thrown at DEFINITION time, which means it fires for
| every artisan command — including `migrate`. That cost hours once already.
*/
Schedule::call(function () {
    $newest = collect(app(BackupManager::class)->backups())
        ->reject(fn ($b) => $b['safety'])
        ->max(fn ($b) => $b['at']->timestamp);

    $hours = $newest
        ? (int) round((time() - $newest) / 3600)
        : 999;

    if ($hours > 26) {
        app(Alerts::class)->backupOverdue($hours);
    }
})
    ->name('backup-overdue')
    ->hourly();
