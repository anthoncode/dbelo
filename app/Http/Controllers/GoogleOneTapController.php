<?php

namespace App\Http\Controllers;

use App\Actions\ResolveGoogleAccount;
use App\Support\Security;
use Firebase\JWT\JWK;
use Firebase\JWT\JWT;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Google One Tap: the prompt that offers to sign somebody in without taking
 * them anywhere.
 *
 * ── WHY THIS IS NOT THE REDIRECT FLOW WITH A DIFFERENT HAT ───────────────
 *
 * GoogleAuthController sends the visitor to Google and reads the answer back
 * over a channel it opened itself, so Socialite can vouch for where the
 * profile came from. One Tap hands the browser a signed token and the
 * browser hands it to us. Nothing about that arrival proves anything: the
 * token is a string a page gave us, and until its signature is checked it
 * deserves exactly as much trust as a query parameter.
 *
 * So everything below is about earning that trust before a session exists.
 *
 * ── WHY THE BROWSER POSTS THIS, AND NOT GOOGLE ───────────────────────────
 *
 * Google's documented server flow posts the credential straight to a URL of
 * ours from accounts.google.com, which means the request arrives without our
 * CSRF token — so the route would have to be exempted from Laravel's CSRF
 * middleware, and a cookie Google sets in JavaScript would have to be
 * exempted from cookie encryption, and the protection would be replaced by a
 * double-submit check written here.
 *
 * Three safety mechanisms switched off and one hand-rolled is a bad trade
 * for a feature nobody asked to be fast. One Tap also offers a JavaScript
 * callback, so the page receives the credential and posts it to us itself,
 * with the ordinary CSRF token on it, through the ordinary middleware.
 * Nothing is exempted and nothing is re-implemented.
 */
class GoogleOneTapController extends Controller
{
    /** Google's public keys, by which every token it issues can be checked. */
    private const JWKS_URL = 'https://www.googleapis.com/oauth2/v3/certs';

    /**
     * Both spellings are correct and Google uses both.
     *
     * Accepting only one of them produces a sign-in that works until the day
     * it does not, for no reason anybody can see.
     */
    private const ISSUERS = ['accounts.google.com', 'https://accounts.google.com'];

    public function __invoke(Request $request, ResolveGoogleAccount $accounts): JsonResponse
    {
        abort_unless(Security::oneTapReady(), 404);

        // Already signed in — the prompt should not have been shown at all,
        // but a stale tab is enough to produce this.
        if (Auth::check()) {
            return response()->json(['status' => 'already']);
        }

        $request->validate(['credential' => ['required', 'string', 'max:4096']]);

        try {
            $claims = $this->verify((string) $request->input('credential'));
        } catch (Throwable $e) {
            /*
             * Reported, not shown.
             *
             * A failure here is either a misconfiguration of ours or somebody
             * posting a token that is not what it claims to be, and the
             * visitor can do nothing with either. What they get is the normal
             * sign-in page; what we get is the exception.
             */
            report($e);

            return response()->json(['status' => 'failed'], 422);
        }

        /*
         * THE CHECK THAT MATTERS, and the same one the redirect flow makes.
         *
         * Below, an account whose email matches an existing one is linked to
         * it. That is convenient and correct, and it is an account takeover
         * the moment the address is not proven — so the proof is required
         * here, in this door, before the shared resolver is ever called.
         */
        $verified = filter_var($claims['email_verified'] ?? false, FILTER_VALIDATE_BOOL);
        $email = (string) ($claims['email'] ?? '');

        if (! $verified || blank($email)) {
            return response()->json(['status' => 'unverified'], 422);
        }

        $user = $accounts->forProfile(
            googleId: (string) $claims['sub'],
            email: $email,
            name: isset($claims['name']) ? (string) $claims['name'] : null,
        );

        /*
         * TWO-FACTOR IS NOT BYPASSED.
         *
         * Signing in with Google proves control of a Google account. It does
         * not prove the second factor this person chose to put on this site
         * — and if it let them past, anybody who gets into their Google
         * account has just walked around the 2FA they enabled here.
         *
         * Fortify's own mechanism: park the id in the session and send the
         * browser to the challenge screen. The reply carries the address
         * rather than a session, because this request came from fetch and a
         * redirect in its response would be followed invisibly.
         */
        if (filled($user->two_factor_secret ?? null)
            && (! array_key_exists('two_factor_confirmed_at', $user->getAttributes()) || filled($user->two_factor_confirmed_at))) {
            session(['login.id' => $user->getKey(), 'login.remember' => false]);

            return response()->json(['status' => 'two-factor', 'to' => route('two-factor.login')]);
        }

        Auth::login($user, remember: true);

        /*
         * A new session id for the newly authenticated person, exactly as
         * the redirect flow does it. Without this the id that existed while
         * they were a stranger keeps working while they are a user, which is
         * the whole shape of session fixation.
         */
        session()->regenerate();

        return response()->json([
            'status' => 'ok',
            'to' => $user->isAdmin() ? route('admin.dashboard') : route('library'),
        ]);
    }

    /**
     * Read the token, having first established that Google wrote it and that
     * it was written for us.
     *
     * @return array<string, mixed>
     */
    private function verify(string $credential): array
    {
        try {
            $claims = $this->decode($credential, fresh: false);
        } catch (Throwable $e) {
            /*
             * One retry with the keys re-fetched, and only one.
             *
             * Google rotates its signing keys, and a cached set an hour old
             * can be a set that no longer contains the key this token was
             * signed with. That failure is indistinguishable from a forged
             * token until the keys are refreshed, so it is worth exactly one
             * look — and never a loop, which would turn a bad token into a
             * request flood aimed at Google.
             */
            $claims = $this->decode($credential, fresh: true);
        }

        $audience = Security::text('google_client_id');

        /*
         * WHO IT WAS FOR.
         *
         * A token signed by Google is not a token for this site. Without
         * this check, an ID token issued to any other Google application —
         * including one the attacker owns and can mint tokens from at will —
         * verifies perfectly and signs its bearer in here as whoever it
         * names.
         */
        if (! hash_equals($audience, (string) ($claims['aud'] ?? ''))) {
            throw new \RuntimeException('One Tap token was issued for a different client.');
        }

        if (! in_array((string) ($claims['iss'] ?? ''), self::ISSUERS, true)) {
            throw new \RuntimeException('One Tap token was not issued by Google.');
        }

        if (blank($claims['sub'] ?? null)) {
            throw new \RuntimeException('One Tap token names no account.');
        }

        return $claims;
    }

    /**
     * Decode against Google's published keys. Signature and expiry are the
     * library's job; everything the library cannot know is checked above.
     *
     * @return array<string, mixed>
     */
    private function decode(string $credential, bool $fresh): array
    {
        $keys = JWK::parseKeySet($this->jwks($fresh));

        return (array) JWT::decode($credential, $keys);
    }

    /**
     * @return array<string, mixed>
     */
    private function jwks(bool $fresh): array
    {
        if ($fresh) {
            Cache::forget('google.one-tap.jwks');
        }

        return Cache::remember('google.one-tap.jwks', now()->addHour(), function (): array {
            $response = Http::timeout(5)->get(self::JWKS_URL);

            // Never cache a failure: an empty key set would turn one bad
            // minute into an hour of refused sign-ins.
            throw_unless($response->successful(), new \RuntimeException('Could not read Google\'s signing keys.'));

            return $response->json();
        });
    }
}
