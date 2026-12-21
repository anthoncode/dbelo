<?php

use App\Http\Middleware\BlockIps;
use App\Http\Middleware\CheckSiteStatus;
use App\Http\Middleware\EnsureAccountIsActive;
use App\Http\Middleware\RecordVisit;
use App\Http\Middleware\RequireVerifiedEmail;
use App\Http\Middleware\VerifyCaptcha;
use App\Http\Middleware\WatchTraffic;
use App\Services\ErrorReporter;
use App\Services\RedirectResolver;
use App\Support\CloudflareIps;
use App\Support\DatabaseDown;
use App\Support\Homepage;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

// No `use Throwable;` here. This file has no namespace, so importing a
// root class is a no-op that PHP warns about — the same trap as the ⚡
// single-file components. The type hint below resolves globally already.

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        /*
        | ── WHO IS ALLOWED TO REWRITE THE CLIENT'S ADDRESS ───────────────
        |
        | A tunnel (herd share / Expose, ngrok) runs ON THIS MACHINE and
        | forwards to the local web server from 127.0.0.1, passing the real
        | visitor's address and the original https scheme in X-Forwarded-*
        | headers. Untrusted, Laravel ignores those headers: every visitor
        | looks like 127.0.0.1, and — the part that breaks PayPal —
        | isSecure() is false, so route() generates `http://` links for a
        | site being served over https. PayPal is then handed an http
        | return_url for an https page.
        |
        | ── WHY NOT at: '*' ──────────────────────────────────────────────
        |
        | Because '*' means "believe X-Forwarded-For from anybody", and in
        | this application the client address is a security decision, not a
        | log field: BlockIps refuses addresses, WatchTraffic rate-limits by
        | address, and downloads are counted per address. Trusting the
        | header globally would let any visitor claim to be any address —
        | spoofing past a block, poisoning somebody else's rate limit, or
        | inflating a download count. Several hours went into those counters
        | being honest; this would undo it in one line.
        |
        | ── THE TWO PROXIES THAT ARE REAL ───────────────────────────────
        |
        | LOCALHOST IS THE TUNNEL. A request that really arrives from
        | 127.0.0.1 came from a process already on this machine, and the
        | only thing that forwards from there is the tunnel client.
        |
        | CLOUDFLARE IS PRODUCTION. With the site behind the orange cloud
        | every request reaches this server from Cloudflare, and the
        | visitor's own address survives only in X-Forwarded-For. Naming
        | the published ranges keeps that header believable from the one
        | proxy that is really in front, and from nobody else — which is
        | the same rule as above, applied to a second machine rather than
        | relaxed. CloudflareIps holds the list, where it came from, and
        | what it deliberately does not protect against.
        |
        | The ranges are harmless before the proxy is switched on: nothing
        | arrives from those addresses until it is.
        */
        $middleware->trustProxies(at: [
            '127.0.0.1',
            '::1',
            ...CloudflareIps::all(),
        ]);

        // Runs on every web request: enforces suspensions on sessions that
        // were already open, and keeps last_seen_at current.
        $middleware->web(append: [
            // First in the list on purpose: a refused address should cost as
            // little as possible, and every middleware after this one is work
            // that a flood is making the server do.
            BlockIps::class,
            EnsureAccountIsActive::class,
            // After the suspension check, not before: bypassing the closed
            // door requires being an admin, and a suspended admin should
            // have stopped being one a middleware earlier.
            CheckSiteStatus::class,
            // Checks the anti-robot token on the handful of POSTs that carry
            // one. Appended to the whole group rather than added to each
            // form, because Fortify owns three of those four routes — see
            // VerifyCaptcha for the list and the reasoning.
            VerifyCaptcha::class,
            // Terminable: it runs after the response has been sent, so
            // counting a visit never costs the visitor a millisecond.
            RecordVisit::class,
            // Also terminable: counting requests happens after the response,
            // so neither a visitor nor an attacker waits for it.
            WatchTraffic::class,
        ]);

        /*
        | Named, not appended: unlike the three above, this one applies to
        | exactly two routes. A gate that runs everywhere in order to do
        | nothing almost everywhere is a gate whose real scope nobody can
        | read off the route file.
        */
        $middleware->alias([
            'verified.setting' => RequireVerifiedEmail::class,
        ]);

        // Gmail and Yahoo POST to the List-Unsubscribe URL from their own
        // servers, with no session and no CSRF token. The random token in the
        // URL is the credential, and the route does nothing but unsubscribe
        // the address it names — so this exception costs nothing and keeps
        // the one-click button working.
        /*
        | PayPal posts here from its own servers, with no session and no
        | token — the same shape as the unsubscribe route above, and for the
        | same reason: a machine is talking to us, not a browser.
        |
        | The credential is NOT the absence of CSRF, it is the signature.
        | PayPalWebhookController asks PayPal to verify every body before it
        | acts on a single field, and rejects everything when
        | PAYPAL_WEBHOOK_ID is unset. Exempting this path without that check
        | in place would be handing anybody who can POST JSON the ability to
        | grant themselves Pro — which is why the two were written in the
        | same commit and must never be separated.
        */
        $middleware->validateCsrfTokens(except: [
            'unsubscribe/*',
            'webhooks/paypal',
        ]);

        /*
        | The notification bar's "I closed this" cookie.
        |
        | Every other cookie this app sets is encrypted, and should stay that
        | way. This one is written by JavaScript the instant somebody clicks
        | the close button, and the browser cannot produce Laravel's
        | encrypted format — so left in the default set it would be
        | discarded, unread, on the very next request. The bar would come
        | straight back and the close button would look broken.
        |
        | Nothing is lost by exempting it: it holds a hash of the message and
        | nothing else. No identifier, no account, nothing worth forging —
        | the worst a tampered value can do is hide a banner from the person
        | who tampered with it.
        */
        $middleware->encryptCookies(except: [
            Homepage::BAR_COOKIE,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );

        /*
        | Errors, grouped, into a table the panel can read.
        |
        | Reporting here rather than replacing the log: `report` ADDS a
        | reporter, so storage/logs/laravel.log keeps receiving everything.
        | That redundancy is the point — a database table cannot record the
        | error that happens while the database is down, and that is exactly
        | when you need to know.
        |
        | ErrorReporter never throws. A reporting callback that fails is an
        | infinite loop, so everything inside it is wrapped and the fallback
        | is the file.
        |
        | Sentry, if it is ever worth paying for, hooks this same place and
        | sits alongside rather than replacing any of it.
        */
        $exceptions->report(function (Throwable $e) {
            app(ErrorReporter::class)->report($e);
        });

        /*
        | Redirects.
        |
        | Hooked to the 404 rather than run as middleware, which buys two
        | things. It costs nothing on a working request — the redirects table
        | is only consulted once Laravel has already decided nothing matches.
        | And a rule can never shadow a live route, because a live route
        | never gets here. That is what makes the screen safe to hand to
        | someone: the worst a wrong rule can do is misroute a URL that was
        | already broken.
        |
        | Returning null falls through to the normal 404 page, which is what
        | happens for every path we have no rule for — after recording it.
        */
        $exceptions->render(function (NotFoundHttpException $e, Request $request) {
            if ($request->expectsJson()) {
                return null;
            }

            return app(RedirectResolver::class)->handle($request, $e);
        });

        /*
        | The database is not answering.
        |
        | ── WHY THIS OVERRIDES APP_DEBUG ──────────────────────────────────
        |
        | Every other exception keeps the debug page, and should: a stack
        | trace is the fastest way to find a bug in your own code. A refused
        | connection is not a bug in your own code, and the trace is forty
        | frames of framework internals wrapped around one useful sentence
        | that is already in the first line. Nothing is lost by replacing it
        | — the strip at the bottom of the page carries that sentence, plus
        | the host, the port and the database name.
        |
        | ── WHY 503 AND NOT 500 ───────────────────────────────────────────
        |
        | Because it is true, and because Google reads it. A temporary
        | outage answering 500 can cost pages out of the index; 503 with
        | Retry-After is the documented way to say "busy, come back". For a
        | site whose whole catalogue lives behind that one connection, that
        | difference is the difference between an hour of downtime and a
        | month of recovery.
        |
        | DatabaseDown::matches() is deliberately narrow — connection codes
        | only. A typo in a column name still gets the full trace, because
        | hiding that behind a calm page is how a real bug survives weeks.
        */
        $exceptions->render(function (Throwable $e, Request $request) {
            if (! DatabaseDown::matches($e)) {
                return null;
            }

            $headers = ['Retry-After' => DatabaseDown::RETRY_AFTER];

            if ($request->expectsJson()) {
                return response()->json([
                    'message' => 'The service is temporarily unavailable.',
                ], 503, $headers);
            }

            /*
            | response()->view(), not abort() or the errors/503 convention:
            | this page takes a variable, and it must be rendered without
            | going near anything that reads the database — which is why it
            | is its own view and not the site layout.
            */
            return response()->view('errors.database', [
                'detail' => DatabaseDown::detail($e),
            ], 503, $headers);
        });
    })->create();
