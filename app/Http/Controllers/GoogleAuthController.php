<?php

namespace App\Http\Controllers;

use App\Actions\ResolveGoogleAccount;
use App\Support\Security;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Auth;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\SocialiteServiceProvider;
use Throwable;

/**
 * Signing in with Google.
 *
 * Two routes and one long comment, because almost everything that goes wrong
 * with social login goes wrong quietly and in this file.
 */
class GoogleAuthController extends Controller
{
    /**
     * Send the visitor to Google.
     */
    public function redirect(): RedirectResponse
    {
        abort_unless(Security::googleReady() && $this->installed(), 404);

        $this->configure();

        return Socialite::driver('google')->redirect();
    }

    /**
     * Back from Google, with a person attached — or not.
     */
    public function callback(): RedirectResponse
    {
        abort_unless(Security::googleReady() && $this->installed(), 404);

        $this->configure();

        try {
            $google = Socialite::driver('google')->user();
        } catch (Throwable $e) {
            report($e);

            return redirect()->route('login')
                ->withErrors(['email' => 'Google sign-in did not complete. Please try again, or use your password.']);
        }

        /*
         * THE CHECK THAT MATTERS.
         *
         * Below, an account whose email matches an existing one is linked to
         * it — which is convenient and correct, and is also an account
         * takeover the moment the email is not proven. Anybody can put any
         * address on an unverified account at some providers and then "sign
         * in as" whoever owns it here.
         *
         * Google does verify, and it says so in this flag. So the flag is
         * what we trust, not the fact that it is Google.
         */
        $verified = filter_var($google->user['email_verified'] ?? false, FILTER_VALIDATE_BOOL);

        if (! $verified || blank($google->getEmail())) {
            return redirect()->route('login')
                ->withErrors(['email' => 'That Google account has no confirmed email address, so it cannot be used to sign in here.']);
        }

        $user = app(ResolveGoogleAccount::class)->forProfile(
            googleId: (string) $google->getId(),
            email: (string) $google->getEmail(),
            name: $google->getName() ?: null,
        );

        /*
         * No suspension check here on purpose. EnsureAccountIsActive runs on
         * every web request and already enforces it on the very next one —
         * duplicating the rule would mean two places to keep in step, and the
         * copy in this file is the one that would be forgotten.
         */

        /*
         * TWO-FACTOR IS NOT BYPASSED.
         *
         * Signing in with Google proves control of a Google account. It does
         * not prove the second factor this person chose to put on this site
         * — and if it let them past, anybody who gets into their Google
         * account has just walked around the 2FA they enabled here. That
         * would make our own 2FA a lie.
         *
         * This is Fortify's own mechanism: park the id in the session and
         * hand over to the challenge screen.
         */
        if (filled($user->two_factor_secret ?? null)
            && (! array_key_exists('two_factor_confirmed_at', $user->getAttributes()) || filled($user->two_factor_confirmed_at))) {
            session(['login.id' => $user->getKey(), 'login.remember' => false]);

            return redirect()->route('two-factor.login');
        }

        Auth::login($user, remember: true);

        session()->regenerate();

        return redirect()->intended(
            $user->isAdmin() ? route('admin.dashboard') : route('library'),
        );
    }

    /**
     * Credentials handed to Socialite at the moment of use.
     *
     * Not laid over config at boot. The client secret is decrypted here and
     * nowhere else, so it exists in memory only on the two requests that
     * actually talk to Google rather than on every page view of the site.
     *
     * The redirect is DERIVED from the route, never stored — a second copy
     * in the settings table would be a second definition of something
     * APP_URL already decides, and it would disagree in silence.
     */
    private function configure(): void
    {
        config([
            'services.google' => [
                'client_id' => Security::text('google_client_id'),
                'client_secret' => Security::text('google_client_secret'),
                'redirect' => Security::googleCallback(),
            ],
        ]);
    }

    private function installed(): bool
    {
        return class_exists(SocialiteServiceProvider::class);
    }
}
