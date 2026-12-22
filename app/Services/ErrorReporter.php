<?php

namespace App\Services;

use App\Models\ErrorDaily;
use App\Models\ErrorGroup;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Session\TokenMismatchException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\Console\Exception\CommandNotFoundException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/**
 * Turns thrown exceptions into rows somebody can act on.
 *
 * Three rules govern everything in here, in order:
 *
 *   1. NEVER THROW. A handler that fails is an infinite loop: the failure
 *      raises an exception, which is reported, which fails. Everything is
 *      wrapped, and the fallback is the log file — which is also why the
 *      file log stays. A table cannot record the error that happens while
 *      the database is down, and that is exactly when you need it most.
 *
 *   2. GROUP ON WRITE. One row per distinct problem. Four thousand copies of
 *      the same stack trace is a table nobody reads and a screen that gets
 *      slower every day.
 *
 *   3. RECORD ONLY REAL ERRORS. A 404, a failed validation, an expired
 *      session and a rate-limit rejection are the application working. Let
 *      those in and the twenty rows that matter drown.
 */
class ErrorReporter
{
    /**
     * Not errors. These are the application behaving correctly, and every
     * one of them is already handled somewhere better: 404s feed the
     * redirects screen, validation goes back to the form, a 429 means the
     * throttle did its job.
     */
    private const IGNORED = [
        ValidationException::class,
        AuthenticationException::class,
        AuthorizationException::class,
        TokenMismatchException::class,
        ModelNotFoundException::class,
        ThrottleRequestsException::class,
        /*
         * A mistyped artisan command is a typo, not a fault.
         *
         * Symfony throws this before any application code runs, so there is
         * nothing to fix and nobody to tell — the person who typed it is
         * already reading the error, with a list of near matches under it.
         * Left in, every slip at the terminal becomes a row somebody has to
         * decide about later, and the screen is only useful while every row
         * on it is worth a decision.
         */
        CommandNotFoundException::class,
    ];

    /** Longest stack trace kept. Past this it is scroll, not information. */
    private const TRACE_LIMIT = 20000;

    /**
     * Storm guard.
     *
     * A loop that throws must not become a hundred thousand UPDATEs on the
     * one table you will need to read afterwards. Occurrences accumulate in
     * the cache and are flushed at most once per fingerprint per this many
     * seconds, carrying the accumulated delta with them.
     */
    private const FLUSH_SECONDS = 10;

    public function report(Throwable $e): void
    {
        try {
            if (! $this->shouldReport($e)) {
                return;
            }

            $fingerprint = $this->fingerprint($e);

            // Count every occurrence, write rarely. The counter is cheap;
            // the row update is not.
            $pending = $this->buffer($fingerprint);

            if (! Cache::add("error.flush.{$fingerprint}", true, self::FLUSH_SECONDS)) {
                return;
            }

            Cache::forget("error.pending.{$fingerprint}");

            $this->persist($e, $fingerprint, max(1, $pending));
        } catch (Throwable $inner) {
            /*
             * The one place in the application that must never rethrow.
             * Straight to the file log, with no framework in the way — if
             * the database is what broke, anything cleverer breaks too.
             */
            Log::error('ErrorReporter failed', [
                'reporting' => $e::class,
                'because' => $inner->getMessage(),
            ]);
        }
    }

    private function shouldReport(Throwable $e): bool
    {
        foreach (self::IGNORED as $ignored) {
            if ($e instanceof $ignored) {
                return false;
            }
        }

        /*
         * Any 4xx is the client's problem, not a fault. Written as a rule
         * rather than a longer class list so an HTTP exception nobody
         * anticipated still lands on the right side of the line.
         */
        if ($e instanceof HttpExceptionInterface && $e->getStatusCode() < 500) {
            return false;
        }

        /*
         * Laravel's own anonymous report of a failed scheduled task.
         *
         * It reads "Scheduled command [] failed with exit code [1]." — the
         * brackets empty because $event->command is the shell string and a
         * closure or queued job has none. Every Schedule::call() and
         * Schedule::job() in the application therefore fingerprints
         * identically, at the same vendor line, into one group that cannot
         * say which task broke.
         *
         * App\Listeners\RecordScheduledTaskFailure listens to the same
         * event, reads the task's name, expression and exit code from it,
         * and reports a ScheduledTaskFailure that says all of it. Both fire
         * for one failure, so without this the screen would grow two groups
         * per incident — the useful one and the one that wasted an
         * afternoon.
         *
         * MATCHED ON THE MESSAGE ALONE, and that is not laziness.
         *
         * The first version of this also required `instanceof
         * RuntimeException`, because that is what the framework looked like
         * it built. It builds a plain \Exception, and RuntimeException
         * EXTENDS Exception rather than the other way round — so the test
         * was false every time and the filter did nothing while reading as
         * though it worked. The group went on growing past six hundred
         * events with this code in place.
         *
         * There is no class worth testing here: the exception is
         * constructed inline by ScheduleRunCommand and has no identity of
         * its own. The message is the only reliable signature, and it is
         * specific enough that nothing else in the application can collide
         * with it.
         *
         * A task that THROWS is untouched by this. Its real exception has
         * its own message and still gets its own group, which is exactly
         * what you want to read.
         *
         * If that listener is ever removed, remove this with it — otherwise
         * scheduled tasks fail in silence, which is worse than failing
         * anonymously.
         */
        if (preg_match('/^Scheduled command \[.*\] failed with exit code/', $e->getMessage()) === 1) {
            return false;
        }

        return true;
    }

    /** @return int occurrences accumulated since the last flush */
    private function buffer(string $fingerprint): int
    {
        $key = "error.pending.{$fingerprint}";

        // add() first so the key exists with a TTL; increment on a missing
        // key returns false on some stores and would silently lose the count.
        if (Cache::add($key, 1, 300)) {
            return 1;
        }

        return (int) (Cache::increment($key) ?: 1);
    }

    /**
     * What makes two occurrences the same problem.
     *
     * class + normalised message + the first frame that belongs to us.
     *
     * The frame matters: the same exception class thrown from two different
     * places is two different bugs, and merging them sends you to the wrong
     * file. Vendor frames are skipped for the mirror image of that reason —
     * every database error would otherwise fingerprint to the same line
     * inside the PDO wrapper.
     */
    public function fingerprint(Throwable $e): string
    {
        $frame = $this->firstAppFrame($e);

        return sha1(implode('|', [
            $e::class,
            $this->normalise($e->getMessage()),
            $frame['file'] ?? '',
            $frame['line'] ?? '',
        ]));
    }

    /**
     * Strip the parts of a message that change every time.
     *
     * This is the detail the whole feature stands on. Without it,
     * "User 431 not found" and "User 892 not found" are two groups, and a
     * thousand of them are a thousand groups — which is a log file again,
     * only slower.
     */
    private function normalise(string $message): string
    {
        $message = str_replace(base_path(), '', $message);

        /*
         * ── THE STATEMENT IS NOT THE FAULT ───────────────────────────────
         *
         * Laravel appends the whole query to a QueryException message:
         *
         *   SQLSTATE[HY000] [1203] User ... has more than
         *   'max_user_connections' active connections
         *   (Connection: mysql, SQL: select * from `sounds` where `slug` = ?)
         *
         * A server that has run out of connections refuses whichever
         * statement happened to be in flight. The statement therefore says
         * nothing about WHAT WENT WRONG and everything about who was
         * unlucky — but it lands in the fingerprint all the same, and files
         * one group per query instead of one per problem.
         *
         * Stripping numbers was not enough to catch this: the table names,
         * the column names and the string literals all survive, and they
         * are what differs.
         *
         * ── IT COST MORE THAN NOISE ──────────────────────────────────────
         *
         * 14,500 new groups in a single day, and the damage went further
         * than an unreadable screen. The storm guard holds occurrences back
         * PER FINGERPRINT; giving every event a unique one disabled it
         * completely. Each error became its own INSERT — against the very
         * database that had just run out of connections. The tracker was
         * feeding the outage it was reporting.
         *
         * Cut here, before the rules below run, so the numbers inside a
         * statement we are about to discard are never normalised at all.
         */
        $message = preg_replace('/\s*\(Connection: .*$/s', '', $message) ?? $message;

        /*
         * ── NEITHER IS THE RESPONSE BODY ─────────────────────────────────
         *
         * The same disease as the SQL above, caught a month later wearing a
         * different coat. PayPalClient appends the provider's raw answer:
         *
         *   PayPal GET /v{n}/billing/subscriptions/I-TJHUMCCN{n}U{n}F/transactions
         *   failed [{n}] RESOURCE_NOT_FOUND: The specified resource does not
         *   exist. → (body) [INVALID_RESOURCE_ID ... "debug_id":"a3f91c2e4b7d8"]
         *
         * Every PayPal response carries a debug_id that is unique PER
         * REQUEST. It is genuinely useful when you are reading one error —
         * it is what their support asks for — but it must never reach the
         * fingerprint, because it guarantees that the same fault filed twice
         * becomes two groups.
         *
         * That is what made "Resolved" meaningless on this screen: a
         * recurrence could not reopen its group, because it never landed in
         * the same group. It filed a new one. The "came back" counter read
         * zero while the same error came back weekly.
         *
         * The body is still STORED on the group — only the fingerprint is
         * computed without it.
         */
        $message = preg_replace('/\s*→ \(body\).*$/s', '', $message) ?? $message;

        return trim(preg_replace(
            [
                /*
                 * Provider resource identifiers: PayPal's I-… subscriptions,
                 * P-… plans, WH-… webhooks, and anything else shaped that
                 * way. They survive every rule below — not a uuid, not
                 * hexadecimal, not a bare number — so one group was being
                 * filed per subscription. Three subscriptions, three groups,
                 * for one bug.
                 */
                '/\b[A-Z]{1,3}-[0-9A-Z]{8,}\b/',                                   // provider ids
                '/[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}/i', // uuid
                '/\b[0-9a-f]{16,}\b/i',                                            // hashes, tokens
                '/[\w.+-]+@[\w-]+\.[\w.]+/',                                       // emails
                '/\b\d+\b/',                                                       // any number
                '/\s+/',
            ],
            ['{id}', '{uuid}', '{hash}', '{email}', '{n}', ' '],
            $message,
        ) ?? $message);
    }

    /**
     * The first stack frame inside app/ — where OUR code went wrong.
     *
     * @return array{file: ?string, line: ?int}
     */
    private function firstAppFrame(Throwable $e): array
    {
        $appPath = base_path('app');

        foreach ($e->getTrace() as $frame) {
            if (isset($frame['file']) && str_starts_with($frame['file'], $appPath)) {
                return ['file' => $this->relative($frame['file']), 'line' => $frame['line'] ?? null];
            }
        }

        // Thrown from a view, a route file or vendor code with nothing of
        // ours below it. Its own location is still better than nothing.
        return ['file' => $this->relative($e->getFile()), 'line' => $e->getLine()];
    }

    private function relative(string $path): string
    {
        return ltrim(str_replace(base_path(), '', $path), '/\\');
    }

    private function persist(Throwable $e, string $fingerprint, int $delta): void
    {
        $frame = $this->firstAppFrame($e);
        $now = now();

        $group = ErrorGroup::firstOrNew(['fingerprint' => $fingerprint]);

        /*
         * A regression: it came back after somebody said it was fixed.
         *
         * This is the most valuable thing the screen can tell you, and it is
         * only knowable here — at the moment a new occurrence lands on a
         * group that was resolved before it.
         */
        $regressed = $group->exists && $group->status === 'resolved';

        if ($regressed) {
            $group->status = 'open';
            $group->regressed_at = $now;
        }

        $group->fill([
            'level' => $e instanceof \Error ? 'critical' : 'error',
            'class' => $e::class,
            'message' => Str::limit($e->getMessage(), 2000),
            'file' => $frame['file'],
            'line' => $frame['line'],
            'last_seen_at' => $now,
            'last_context' => $this->context(),
            'last_trace' => Str::limit($this->trace($e), self::TRACE_LIMIT),
        ]);

        $group->first_seen_at ??= $now;
        $group->count = ($group->count ?? 0) + $delta;
        $group->status ??= 'open';

        $group->save();

        ErrorDaily::add($group->id, $delta);

        /*
         * Telling somebody their fix did not work — after the response.
         *
         * defer() and not a direct call, because this is the one class that
         * must never make things worse: a mail transport that hangs would
         * hang the request that was already failing, and it would do it at
         * the moment the site is least able to afford it. Deferred, the
         * visitor is gone before the socket is opened.
         *
         * Not the queue either. The queue is the database, and an error
         * reporter cannot assume the database is healthy — that is the
         * state it most exists for.
         *
         * Alerts::errorRegressed() swallows its own failures, so the worst
         * case is a line in the log instead of an email.
         */
        if ($regressed) {
            defer(fn () => app(Alerts::class)->errorRegressed($group));
        }
    }

    /**
     * Enough to reproduce it, and nothing that could be a credential.
     *
     * Request input is NOT captured. It is the single most useful thing an
     * error tracker can hold and also the single most likely place for a
     * password, a card number or a token to end up — in a table that is read
     * by more people and kept far longer than almost any other. The URL, the
     * route and the user are enough to reproduce nearly everything, and they
     * cannot leak a secret.
     *
     * @return array<string, mixed>
     */
    private function context(): array
    {
        if (app()->runningInConsole()) {
            return [
                'source' => 'console',
                'command' => implode(' ', array_slice($_SERVER['argv'] ?? [], 1)) ?: null,
            ];
        }

        $request = request();

        return array_filter([
            'source' => 'web',
            'method' => $request->method(),
            'url' => Str::limit($request->fullUrl(), 500),
            'route' => $request->route()?->getName(),
            'user_id' => auth()->id(),
            'ip' => $request->ip(),
            'agent' => Str::limit((string) $request->userAgent(), 300),
        ], fn ($value) => $value !== null);
    }

    /**
     * The trace, with the project path stripped and the chain of previous
     * exceptions kept.
     *
     * The previous exception is usually the real one: "SQLSTATE…" wrapped in
     * a QueryException wrapped in whatever the framework rethrew. Dropping
     * the chain throws away the sentence that names the actual fault.
     */
    private function trace(Throwable $e): string
    {
        $parts = [];
        $current = $e;
        $depth = 0;

        while ($current !== null && $depth < 4) {
            $parts[] = ($depth === 0 ? '' : "\nCaused by: ")
                .$current::class.': '.$current->getMessage()
                ."\nat ".$this->relative($current->getFile()).':'.$current->getLine()
                ."\n".$current->getTraceAsString();

            $current = $current->getPrevious();
            $depth++;
        }

        return str_replace(base_path(), '', implode("\n", $parts));
    }
}
