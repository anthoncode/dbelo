<?php

use App\Http\Controllers\AdminPaletteController;
use App\Http\Controllers\CheckoutController;
use App\Http\Controllers\ConverterController;
use App\Http\Controllers\DownloadController;
use App\Http\Controllers\DownloadLimitController;
use App\Http\Controllers\FeedController;
use App\Http\Controllers\GoogleAuthController;
use App\Http\Controllers\GoogleOneTapController;
use App\Http\Controllers\ImpersonationController;
use App\Http\Controllers\LegalController;
use App\Http\Controllers\OneClickUnsubscribeController;
use App\Http\Controllers\PackDownloadController;
use App\Http\Controllers\PassCheckoutController;
use App\Http\Controllers\PayPalWebhookController;
use App\Http\Controllers\SitemapController;
use App\Http\Controllers\SubscriptionController;
use App\Models\Sound;
use App\Support\Ads;
use Illuminate\Support\Facades\Route;

Route::livewire('/', 'pages::home')->name('home');

Route::get('sitemap.xml', SitemapController::class)->name('sitemap');

/*
| ads.txt.
|
| A route rather than a file in public/, because the content is a setting —
| and because a 404 here is not an error anybody sees: buyers simply treat
| the inventory as unauthorised and bid less. Served as plain text, and
| genuinely 404s when empty, so "not configured" and "configured with
| nothing" cannot be told apart by a crawler either.
*/
Route::get('ads.txt', function () {
    $contents = trim((string) Ads::text('ads_txt'));

    abort_if($contents === '', 404);

    return response($contents, 200, ['Content-Type' => 'text/plain; charset=UTF-8']);
})->name('ads.txt');

/*
| Public catalogue. Everyone can browse and listen; only the download
| route is gated, and the gate itself lives in DownloadController.
*/
/*
| The free audio converter.
|
| A PLAIN GET THAT RENDERS A PAGE, and there is deliberately nothing else:
| no upload route, no temporary disk, no queue, no cleanup, no throttle. The
| conversion runs in the visitor's browser through WebAssembly, so this
| server never receives their file.
|
| That is what makes the module safe to run anywhere — including on shared
| hosting, where a public transcoding service would be both technically
| fragile and, in most terms of service, forbidden.
|
| No entry is needed in App\Support\ReservedSlugs: it builds its list from
| the routes that actually exist, so registering this one already stops a
| CMS page from being given the slug "converter".
*/
Route::get('converter', [ConverterController::class, 'index'])
    ->name('converter');

/*
| One page per conversion people actually search for.
|
| A WHITELIST, NOT A PATTERN. App\Support\ConverterPairs holds twenty pairs
| and anything else 404s — answering /convert/anything-to-whatever with a
| generated page is how a site accumulates thousands of near-identical URLs
| that Google reads as spam rather than as coverage.
|
| The segment has a slash in it, so the {page} catch-all at the foot of this
| file can never swallow it.
*/
Route::get('convert/{pair}', [ConverterController::class, 'pair'])
    ->where('pair', '[a-z0-9]+-to-[a-z0-9]+')
    ->name('converter.pair');

Route::livewire('sounds', 'pages::sounds')->name('sounds.index');

/*
| The music catalogue.
|
| A route of its own rather than /sounds?type=music, and the reason is the
| page's own: a category tree answers "what is it" and a genre answers "what
| style is it", so the two halves of the catalogue need different sidebars,
| different headings and different titles. A query parameter cannot carry a
| <h1> or a canonical tag.
|
| It also keeps /music?genre=corporate available as an indexable page, which
| is the URL that competes for "corporate background music" — a search with
| real intent that /sounds could never answer.
|
| Registered right after /sounds so the two read as the pair they are. No
| entry needed in App\Support\ReservedSlugs: it builds its list from the
| routes that exist, so a CMS page can no longer be given the slug "music"
| the moment this line is here.
*/
Route::livewire('music', 'pages::music')->name('music.index');

/*
| Downloading.
|
| NO 'auth' MIDDLEWARE, on purpose. Whether a visitor without an account may
| take a file is a setting — Admin → Settings → Downloads — and a setting
| cannot be enforced by a middleware that decided the answer before the
| request reached the code that reads it. The gate is in DownloadController,
| where the plan, the free allowance and the licence are already checked.
|
| 'verified.setting' stays: it lets guests through by design and only bites
| a signed-in account that has not confirmed its address.
|
| 'throttle:downloads' stays, and it is the one that matters more now. The
| free allowance is a cookie and is meant to be resettable; this limiter and
| WatchTraffic are what stop a script walking the catalogue.
*/
Route::get('sounds/{sound}/download', DownloadController::class)
    ->middleware(['verified.setting', 'throttle:downloads'])
    ->name('sounds.download');

/*
| Where a download that did not happen lands.
|
| A real page rather than abort(429): somebody who just tried to take a
| sound is the most interested visitor the site will see all day, and the
| old answer was a grey error page with one sentence on it.
*/
Route::get('downloads/limit', DownloadLimitController::class)
    ->name('downloads.limit');

Route::livewire('sounds/{sound}/edit', 'pages::sounds.edit')
    ->middleware('auth')
    ->name('sounds.edit');

Route::livewire('sounds/{sound}', 'pages::sounds.show')->name('sounds.show');

/*
| The addresses this catalogue had before, and still has in Google.
|
| dbelo used to serve /items/<slug>/<id>. Those URLs are still indexed and
| still shown to people — Search Console records impressions on them — and
| every one of them now lands on a 404. That is the site's own search
| ranking being spent on an error page.
|
| ── WHY NOT ONE RULE IN THE REDIRECTS SCREEN ─────────────────────────────
|
| Because /items/* -> /sounds would send hundreds of different URLs to one
| generic page, which Google reads as a soft 404 and declines to pass
| anything through. It would fix the error and recover none of the ranking,
| which was the whole point.
|
| ── HOW THE OLD SLUG IS FOUND ────────────────────────────────────────────
|
| Exactly, then by prefix. The slugs were imported from stock libraries and
| the current ones carry the library's name on the end, so
|
|     /items/build-up-sounds-sound-effects/1043
|       ->  /sounds/build-up-sounds-sound-effects-motion-array
|
| The id is ignored on purpose: those numbers belong to whatever system the
| catalogue was imported from and match nothing here, so trusting them
| would send people to the wrong sound with great confidence.
|
| ── THE TWO KINDS OF REDIRECT, AND WHY THEY DIFFER ───────────────────────
|
| A match is 301, permanent: this page moved, carry its ranking across.
|
| No match is 302 and goes to a search for the words in the slug. It is a
| different page, not the same one moved, so telling Google it is permanent
| would be a lie that consolidates two unrelated things. A person who came
| looking for a sound still gets sounds instead of an error, which is the
| part that matters for them.
*/
Route::get('items/{slug}/{id?}', function (string $slug) {
    $sound = Sound::query()->where('status', 'published')->where('slug', $slug)->first()
        ?? Sound::query()->where('status', 'published')->where('slug', 'like', $slug.'-%')->orderBy('slug')->first();

    if ($sound) {
        return redirect()->route('sounds.show', $sound->slug, 301);
    }

    return redirect()->route('sounds.index', ['q' => str_replace('-', ' ', $slug)], 302);
})->where('slug', '[A-Za-z0-9\-]+')->name('legacy.items');

/*
| Contributors. The component itself checks canUpload() in mount(),
| so the role check lives next to the thing it protects.
*/
Route::livewire('library', 'pages::library')
    ->middleware('auth')
    ->name('library');

/*
| Collections.
|
| The directory first, then the single collection, and the order is not a
| style choice: a route with a static segment has to be registered before the
| one with the placeholder, or "collections" is matched as a slug and the
| index becomes a 404 for a collection nobody ever created.
|
| The directory shows only collections whose owner chose "Listed". Sharing a
| link is a different decision and does not put anything here — see
| Collection::scopeListed.
*/
Route::livewire('collections', 'pages::collections')
    ->name('collections.index');

Route::livewire('collections/{collection}', 'pages::collections.show')
    ->name('collections.show');

/*
| Packs.
|
| The same table as collections — a pack IS a collection with is_featured —
| but a different URL on purpose. /collections/{slug} serves somebody's
| private folder; /packs/{slug} is curated product, and it is the URL that
| has to rank for "podcast sound effects". The component scopes the lookup
| to featured + public, so a private collection 404s here rather than
| leaking through the other name.
|
| Static segment first so "packs" can never be swallowed by {pack}.
*/
Route::livewire('packs', 'pages::packs')->name('packs.index');

/*
| The whole pack as one zip.
|
| BEFORE packs/{pack}, because a route with a static tail still has to beat
| the placeholder that could swallow its first segment — and more to the
| point, registering it after would make "download" look like a pack slug
| on the day somebody mistypes the URL.
|
| No 'signed' middleware even though the link IS signed. The controller
| checks the signature itself so an expired one can redirect to the pack
| instead of answering 403: an expired link is almost always a person who
| left a tab open, and the pack page has a fresh button on it.
|
| 'throttle:downloads' is the same limiter the single download uses. It is
| close to useless against the distributed scraper we found — one request
| per address — but it is the thing that stops ONE address streaming forty
| archives in a minute, which is the failure this endpoint can actually
| cause on shared hosting.
*/
Route::get('packs/{pack}/download', PackDownloadController::class)
    ->middleware(['verified.setting', 'throttle:downloads'])
    ->name('packs.download');

Route::livewire('packs/{pack}', 'pages::packs.show')->name('packs.show');

/*
| Where PayPal tells us what happened.
|
| NO MIDDLEWARE AT ALL, and every piece of that is deliberate:
|
|   no 'auth'       a machine is posting, not a person
|   no 'verified'   same
|   no CSRF         exempted in bootstrap/app.php, where the reason is
|                   written next to the exemption
|   no throttle     PayPal retries a failed delivery for three days, and a
|                   429 is a failure. Rate-limiting the gateway is how an
|                   outage turns into three days of rejected events and a
|                   customer who paid and never got Pro.
|
| The protection is the SIGNATURE, checked inside the controller against
| PAYPAL_WEBHOOK_ID. Until that value is set the controller rejects
| everything, which is the correct direction for an unconfigured site.
|
| The path is fixed rather than configurable because PayPal stores it: it
| is registered once in their dashboard, and a URL that can change in a
| settings screen is a URL that silently stops matching what PayPal has.
| App\Services\PayPal and the admin screen both build it from app.url.
*/
Route::post('webhooks/paypal', PayPalWebhookController::class)
    ->name('webhooks.paypal');

/*
| Buying a plan.
|
| START IS POST. It creates a real subscription at PayPal, and a GET would
| be fetched by link prefetchers, by crawlers, and twice by anybody who
| double-clicks — each one a dangling unapproved subscription sitting in
| the PayPal account. The plan cards submit a form for this reason.
|
| RETURN AND CANCEL ARE GET, because PayPal redirects a browser to them and
| a redirect is always a GET. They are behind 'auth' all the same: the
| return page reads who is standing there and refuses a subscription whose
| custom_id belongs to somebody else.
|
| 'verified.setting' on start only. Somebody coming back from PayPal having
| paid must not be bounced to a verification notice — the money has moved
| and the page they need is the one that says so.
*/
Route::post('checkout/{plan}', [CheckoutController::class, 'start'])
    ->middleware(['auth', 'verified.setting'])
    ->name('checkout.start');

Route::get('checkout/return', [CheckoutController::class, 'return'])
    ->middleware('auth')
    ->name('checkout.return');

Route::get('checkout/cancel', [CheckoutController::class, 'cancel'])
    ->middleware('auth')
    ->name('checkout.cancel');

/*
| Buying a pass: the same three steps, a different PayPal API.
|
| Separate paths rather than a branch inside checkout/*, because the two
| flows differ in the one place a shared route could not express: a
| subscription is granted by PayPal's webhook, a pass is granted by our own
| capture call inside `return` below. A single controller holding both would
| be a file whose first rule is "never trust the return URL" and whose second
| is "the return URL is the authority".
|
| Same middleware reasoning as above: 'verified.setting' on start only.
| Somebody coming back from PayPal having paid must not be bounced to a
| verification notice — the money has moved and the page they need is the one
| that says so.
*/
Route::post('pass/{plan}', [PassCheckoutController::class, 'start'])
    ->middleware(['auth', 'verified.setting'])
    ->name('pass.start');

Route::get('pass/return', [PassCheckoutController::class, 'return'])
    ->middleware('auth')
    ->name('pass.return');

Route::get('pass/cancel', [PassCheckoutController::class, 'cancel'])
    ->middleware('auth')
    ->name('pass.cancel');

/*
| Ending a subscription.
|
| POST, because it changes something at PayPal and cannot be a link that a
| prefetcher or a crawler might follow. No 'verified.setting': somebody who
| wants to stop paying must never be blocked by an unrelated verification
| notice — that is the one direction in which friction looks like a trap.
*/
Route::post('subscription/cancel', [SubscriptionController::class, 'cancel'])
    ->middleware('auth')
    ->name('subscription.cancel');

Route::livewire('upload', 'pages::upload')
    ->middleware(['auth', 'verified.setting'])
    ->name('upload');

/*
| Admin panel. The role check lives inside each component's mount(), next
| to the thing it protects, rather than in a middleware far from it.
*/
Route::livewire('admin', 'pages::admin.dashboard')
    ->middleware('auth')
    ->name('admin.dashboard');

Route::livewire('admin/categories', 'pages::admin.categories')
    ->middleware('auth')
    ->name('admin.categories');

Route::livewire('admin/tags', 'pages::admin.tags')
    ->middleware('auth')
    ->name('admin.tags');

Route::livewire('admin/users', 'pages::admin.users')
    ->middleware('auth')
    ->name('admin.users');

Route::livewire('admin/users/{user}', 'pages::admin.users.show')
    ->middleware('auth')
    ->name('admin.users.show');

Route::get('admin/impersonate/{user}', [ImpersonationController::class, 'start'])
    ->middleware('auth')
    ->name('admin.impersonate');

Route::get('impersonate/stop', [ImpersonationController::class, 'stop'])
    ->middleware('auth')
    ->name('impersonate.stop');

/*
| Content. Pages and posts share one table, one editor and one list screen;
| the route name is what tells the components which of the two they are.
*/
Route::livewire('admin/pages', 'pages::admin.posts')
    ->middleware('auth')
    ->name('admin.pages');

Route::livewire('admin/pages/create', 'pages::admin.posts.edit')
    ->middleware('auth')
    ->name('admin.pages.create');

// Bound by id, not slug: a page and a post may legitimately share a slug.
Route::livewire('admin/pages/{post:id}/edit', 'pages::admin.posts.edit')
    ->middleware('auth')
    ->name('admin.pages.edit');

Route::livewire('admin/blog', 'pages::admin.posts')
    ->middleware('auth')
    ->name('admin.blog');

Route::livewire('admin/blog/create', 'pages::admin.posts.edit')
    ->middleware('auth')
    ->name('admin.blog.create');

Route::livewire('admin/blog/{post:id}/edit', 'pages::admin.posts.edit')
    ->middleware('auth')
    ->name('admin.blog.edit');

Route::livewire('admin/analytics', 'pages::admin.analytics')
    ->middleware('auth')
    ->name('admin.analytics');

Route::livewire('admin/sounds', 'pages::admin.sounds')
    ->middleware('auth')
    ->name('admin.sounds');

/*
| The URI nests under sounds, the ROUTE NAME deliberately does not.
|
| AdminNav::matches() lights a menu entry with a trailing wildcard, so a
| name of "admin.sounds.bulk" would light both "Sounds" and "Bulk upload"
| at once. The wildcard is there so a detail page keeps its list
| highlighted, which is right — these are simply two separate screens.
*/
Route::livewire('admin/sounds/bulk', 'pages::admin.sounds.bulk')
    ->middleware('auth')
    ->name('admin.bulk-upload');

Route::livewire('admin/queue', 'pages::admin.queue')
    ->middleware('auth')
    ->name('admin.queue');

Route::livewire('admin/storage', 'pages::admin.storage')
    ->middleware('auth')
    ->name('admin.storage');

Route::livewire('admin/activity', 'pages::admin.activity')
    ->middleware('auth')
    ->name('admin.activity');

Route::livewire('admin/errors', 'pages::admin.errors')
    ->middleware('auth')
    ->name('admin.errors');

Route::livewire('admin/diagnostics', 'pages::admin.diagnostics')
    ->middleware('auth')
    ->name('admin.diagnostics');

Route::livewire('admin/backups', 'pages::admin.backups')
    ->middleware('auth')
    ->name('admin.backups');

Route::livewire('admin/seo', 'pages::admin.seo')
    ->middleware('auth')
    ->name('admin.seo');

/*
| Security. A group rather than one screen, because watching and configuring
| are different activities done at different moments: these two are for
| watching. The settings — required 2FA, captcha, email verification — belong
| under Settings, where things get changed.
*/
Route::livewire('admin/security/access', 'pages::admin.security.access')
    ->middleware('auth')
    ->name('admin.security.access');

/*
| There is no security/sessions screen.
|
| It was built and then removed the same day. The user detail page already
| listed a person's open sessions and could close them — and that is where
| the question gets asked. Nobody investigating "somebody is in my account"
| opens a list of every session on the site to go looking; they open that
| person's page. A global list is mostly rows saying "Not signed in", which
| is every anonymous visitor, and answers nothing.
|
| Same rule that dropped the email log: what concerns one person belongs on
| that person's page.
*/

Route::livewire('admin/security/abuse', 'pages::admin.security.abuse')
    ->middleware('auth')
    ->name('admin.security.abuse');

/*
| Settings. One route per screen rather than one screen with tabs: a tab is
| a URL you cannot link somebody to, and "the setting is in Admin → Settings
| → General" is an instruction that should be a link.
*/
Route::livewire('admin/settings/general', 'pages::admin.settings.general')
    ->middleware('auth')
    ->name('admin.settings.general');

Route::livewire('admin/settings/homepage', 'pages::admin.settings.homepage')
    ->middleware('auth')
    ->name('admin.settings.homepage');

Route::livewire('admin/settings/security', 'pages::admin.settings.security')
    ->middleware('auth')
    ->name('admin.settings.security');

Route::livewire('admin/settings/email', 'pages::admin.settings.email')
    ->middleware('auth')
    ->name('admin.settings.email');

Route::livewire('admin/settings/appearance', 'pages::admin.settings.appearance')
    ->middleware('auth')
    ->name('admin.settings.appearance');

Route::livewire('admin/settings/ads', 'pages::admin.settings.ads')
    ->middleware('auth')
    ->name('admin.settings.ads');

Route::livewire('admin/settings/code', 'pages::admin.settings.code')
    ->middleware('auth')
    ->name('admin.settings.code');

Route::livewire('admin/settings/downloads', 'pages::admin.settings.downloads')
    ->middleware('auth')
    ->name('admin.settings.downloads');

Route::livewire('admin/settings/suggestions', 'pages::admin.settings.suggestions')
    ->middleware('auth')
    ->name('admin.settings.suggestions');

/*
| Storage — the R2 credentials and where new files go.
|
| Its own screen rather than a section of General, for the same reason
| Suggestions has one: it holds a secret, and a screen holding a secret has
| rules the others do not (nothing loaded into a Livewire property, a
| write-only field, a source label on every value).
|
| The reporting half lives at admin.storage, under Tools. This one SETS, that
| one SAYS — what is reachable, what is stored, what is missing.
*/
Route::livewire('admin/settings/storage', 'pages::admin.settings.storage')
    ->middleware('auth')
    ->name('admin.settings.storage');

/*
| Records for the ⌘K palette.
|
| SCREENS ARE NOT SERVED HERE. AdminNav::searchable() ships the whole screen
| list into the page, so "where is the ad setting" is answered in the browser
| before the word is finished — and stays answered when this endpoint is slow
| or when the database is the thing being investigated. This route only
| carries what has to be queried.
*/
Route::get('admin/palette', AdminPaletteController::class)
    ->middleware(['auth', 'throttle:search'])
    ->name('admin.palette');

/*
| Signing in with Google.
|
| Guest-only: an already signed-in visitor following this link would be sent
| to Google and back to be logged in as somebody they already are — or, worse,
| as somebody else, on a shared machine.
|
| The callback address is derived from this route name and shown on the
| settings screen to be copied into Google Cloud Console. It is never stored:
| APP_URL already decides it, and a second copy would disagree in silence.
*/
Route::middleware('guest')->group(function () {
    Route::get('auth/google/redirect', [GoogleAuthController::class, 'redirect'])
        ->name('auth.google.redirect');

    Route::get('auth/google/callback', [GoogleAuthController::class, 'callback'])
        ->name('auth.google.callback');

    /*
    | One Tap finishes here.
    |
    | A POST from our own page, not from Google: the prompt hands the
    | credential to a JavaScript callback and the page sends it on with the
    | ordinary CSRF token, through the ordinary middleware. Google's
    | documented server flow would post here directly from
    | accounts.google.com, which would mean exempting this route from CSRF
    | and exempting a cookie from encryption — three protections off and one
    | hand-rolled, to save a redirect nobody sees.
    |
    | Throttled because it is an unauthenticated endpoint that does public-key
    | work and can reach out to Google for its keys. Verification is cheap
    | and the cache is warm, but an open door that does cryptography on
    | request should still have a limit on it.
    */
    Route::post('auth/google/one-tap', GoogleOneTapController::class)
        ->middleware('throttle:20,1')
        ->name('auth.google.one-tap');
});

Route::livewire('admin/redirects', 'pages::admin.redirects')
    ->middleware('auth')
    ->name('admin.redirects');

Route::livewire('admin/subscribers', 'pages::admin.subscribers')
    ->middleware('auth')
    ->name('admin.subscribers');

Route::livewire('admin/campaigns', 'pages::admin.campaigns')
    ->middleware('auth')
    ->name('admin.campaigns');

Route::livewire('admin/campaigns/create', 'pages::admin.campaigns.edit')
    ->middleware('auth')
    ->name('admin.campaigns.create');

Route::livewire('admin/campaigns/{campaign:id}/edit', 'pages::admin.campaigns.edit')
    ->middleware('auth')
    ->name('admin.campaigns.edit');

Route::livewire('admin/search', 'pages::admin.search')
    ->middleware('auth')
    ->name('admin.search');

Route::livewire('admin/blog-categories', 'pages::admin.post-categories')
    ->middleware('auth')
    ->name('admin.post-categories');

Route::livewire('admin/blog-tags', 'pages::admin.post-tags')
    ->middleware('auth')
    ->name('admin.post-tags');

Route::livewire('admin/contributors', 'pages::admin.contributors')
    ->middleware('auth')
    ->name('admin.contributors');

Route::livewire('admin/claims', 'pages::admin.claims')
    ->middleware('auth')
    ->name('admin.claims');

Route::livewire('admin/licenses', 'pages::admin.licenses')
    ->middleware('auth')
    ->name('admin.licenses');

Route::livewire('admin/packs', 'pages::admin.packs')
    ->middleware('auth')
    ->name('admin.packs');

/*
| Plans. EDIT ONLY — see the note at the top of the component.
|
| No create route on purpose: a plan exists twice, here and inside PayPal,
| and a row without its PayPal twin is a plan nobody can pay for.
*/
Route::livewire('admin/plans', 'pages::admin.plans')
    ->middleware('auth')
    ->name('admin.plans');

Route::livewire('admin/subscriptions', 'pages::admin.subscriptions')
    ->middleware('auth')
    ->name('admin.subscriptions');

Route::livewire('admin/transactions', 'pages::admin.transactions')
    ->middleware('auth')
    ->name('admin.transactions');

Route::livewire('admin/coupons', 'pages::admin.coupons')
    ->middleware('auth')
    ->name('admin.coupons');

/*
| PayPal — status, not settings.
|
| The credentials are NOT editable from the panel and are not in the database.
| They live in .env, because Admin → Backups produces a downloadable dump of
| every table and a live payment secret riding along in it is somebody taking
| money in dbelo's name. config/services.php carries the full argument.
|
| What was actually missing was a way to see, from the panel, whether PayPal
| is connected and whether the plans here match the plans there. That is all
| this screen does — plus one read-only network call to ask for a token,
| which creates nothing and charges nothing even against live.
*/
Route::livewire('admin/paypal', 'pages::admin.paypal')
    ->middleware('auth')
    ->name('admin.paypal');

Route::livewire('admin/packs/{pack}', 'pages::admin.packs.edit')
    ->middleware('auth')
    ->name('admin.packs.edit');

Route::livewire('moderate', 'pages::moderate')
    ->middleware('auth')
    ->name('moderate');

Route::livewire('users', 'pages::users')
    ->middleware('auth')
    ->name('users');

/*
| There is no /dashboard.
|
| It was the Laravel starter kit's placeholder — a static view of three grey
| boxes — and because config/fortify.php still pointed 'home' at it, every
| login landed on an empty page while the real panel sat at /admin. Two
| addresses, one of them dead.
|
| The admin panel is /admin (route name admin.dashboard). A signed-in
| visitor who is not staff belongs in /library. If a user dashboard is ever
| built — their uploads and where each one stands, downloads this month
| against their plan, account details — it gets its own route then, with
| something on it.
*/

/*
| Legal. Plain Blade pages: no state, no interactivity, and they must stay
| readable even if JavaScript fails.
*/
/*
| The blog. The static segments are registered before blog/{post} so a post
| can never be shadowed by — or shadow — a category or tag listing.
*/
Route::get('blog/feed', FeedController::class)->name('blog.feed');
Route::livewire('blog', 'pages::blog')->name('blog');
Route::livewire('blog/category/{category}', 'pages::blog')->name('blog.category');
Route::livewire('blog/tag/{tag}', 'pages::blog')->name('blog.tag');
Route::livewire('blog/{post}', 'pages::blog.show')->name('blog.show');

/*
| Unsubscribe. Both verbs on purpose: Gmail's one-click button POSTs here
| and never loads the page, and honouring that POST is what keeps people
| pressing "unsubscribe" instead of "report spam".
*/
Route::livewire('unsubscribe/{token}', 'pages::unsubscribe')
    ->name('newsletter.unsubscribe');

Route::post('unsubscribe/{token}', OneClickUnsubscribeController::class)
    ->name('newsletter.unsubscribe.post');

/*
| The copyright complaint form. Public and unauthenticated on purpose:
| the people who need it are almost never dbelo users.
*/
Route::livewire('copyright', 'pages::copyright')->name('claims.create');

/*
| The legal pages.
|
| ── THREE OF THEM ARE NOW EDITABLE PAGES ─────────────────────────────────
|
| Terms, Privacy and the Contributor Agreement live in the CMS: same URLs,
| same route names, text edited in Admin → Pages like anything else. They
| are marked is_system, so the slug cannot be changed and the row cannot be
| deleted — which is what makes it safe for these four links, the footer,
| the sitemap and the Terms' own internal links to keep pointing here.
|
| The route names are kept deliberately. route('legal.terms') appears in
| the footer, the sitemap, the shell under every legal page and inside the
| copyright form; pointing them all at route('pages.show', 'terms') would
| have been a rename with no benefit and a dozen chances to miss one.
|
| These routes carry no {page} parameter, so the component works out which
| page it is serving from the route NAME — see App\Support\Legal::ROUTES.
| Registered here rather than left to the {page} catch-all at the foot of
| this file so the names survive and the URLs stay explicit.
|
| ── AND ONE OF THEM IS NOT A PAGE AT ALL ─────────────────────────────────
|
| /licenses stays with the controller, because it is not prose: it renders
| the licenses table — each licence's name, version, summary and what it
| permits — from the rows Admin → Licenses maintains. Turning it into text
| would freeze today's rows into a document and let the page drift from the
| licence actually attached to each sound, with nothing to notice it.
*/
Route::livewire('terms', 'pages::page')->name('legal.terms');
Route::livewire('privacy', 'pages::page')->name('legal.privacy');
Route::livewire('contributors', 'pages::page')->name('legal.contributor');

Route::get('licenses', [LegalController::class, 'licenses'])->name('legal.licenses');

require __DIR__.'/settings.php';

/*
|--------------------------------------------------------------------------
| Pages, at the root of the site
|--------------------------------------------------------------------------
|
| /about, /pricing — no prefix, so they read as part of the site rather than
| as something bolted on.
|
| THIS MUST STAY THE LAST ROUTE IN THE FILE. Laravel matches in registration
| order, so anything below it would never be reached. App\Support\ReservedSlugs
| stops a page from being given a slug that shadows a real section.
|
*/
Route::livewire('{page}', 'pages::page')
    ->where('page', '[a-z0-9]+(?:-[a-z0-9]+)*')
    ->name('pages.show');
