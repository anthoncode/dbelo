<?php

namespace App\Actions;

use App\Models\ActivityLog;
use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * The account a Google identity belongs to, creating it if new.
 *
 * ── WHY THIS IS NOT IN EITHER CONTROLLER ─────────────────────────────────
 *
 * Two doors now open with a Google identity: the redirect flow in
 * GoogleAuthController, and One Tap. Both have to decide the same three
 * things — is this identity known, does the address already have an account,
 * and what does a brand new one look like — and the linking branch is an
 * account takeover if it is ever got wrong.
 *
 * Written twice, the copy that gets fixed is whichever one the next bug
 * report happens to land in. So it is written once, here, and both doors
 * call it.
 *
 * THE VERIFICATION CHECK IS NOT HERE, on purpose. Each door proves the email
 * differently — Socialite reads a flag off a profile it fetched over TLS,
 * One Tap reads a claim out of a signed token it had to verify itself — so
 * each door proves it its own way and only calls this once it has. A shared
 * "is it verified?" here would be a single sentence standing in for two
 * different proofs, which is how one of them quietly stops being checked.
 */
class ResolveGoogleAccount
{
    public function forProfile(string $googleId, string $email, ?string $name = null): User
    {
        // Signed in here before with this same Google account.
        $user = User::where('oauth_provider', 'google')
            ->where('oauth_id', $googleId)
            ->first();

        if ($user) {
            return $user;
        }

        $user = User::where('email', $email)->first();

        if ($user) {
            // An existing password account, now also reachable through
            // Google. The password keeps working: taking it away would lock
            // them out of every device where they use it.
            $user->forceFill([
                'oauth_provider' => 'google',
                'oauth_id' => $googleId,
                'email_verified_at' => $user->email_verified_at ?? now(),
            ])->save();

            ActivityLog::record('user.oauth.linked', $user, 'Google account linked', ['provider' => 'google']);

            return $user;
        }

        /*
         * A brand new account.
         *
         * The password is random and nobody knows it, INCLUDING the user —
         * on purpose, and in preference to making the column nullable. A
         * null password means every Hash::check in the framework is one day
         * going to be handed a null, and PHP 8.4 deprecates that; a random
         * one is simply a password that will never be guessed. If they ever
         * want one, "Forgot your password?" sends it to the same Google
         * address they just proved they own, and the normal flow does the
         * rest.
         *
         * NOT ADDED TO THE NEWSLETTER, unlike the registration form. That
         * form carries a ticked box and records the exact wording shown, so
         * consent can be proven. Here there is no box and no wording — so
         * there is no consent, and adding them anyway would be the kind of
         * thing this project has been careful not to do.
         */
        /*
         * ── forceFill, AND THE BUG THAT MADE IT NECESSARY ────────────────
         *
         * This was User::create() with exactly these six fields, and three
         * of them never reached the database. User declares
         *
         *     #[Fillable(['name', 'username', 'email', 'password',
         *                 'avatar_path', 'bio', 'website'])]
         *
         * so email_verified_at, oauth_provider and oauth_id are not mass
         * assignable, and Eloquent discarded them WITHOUT RAISING ANYTHING.
         * The account was created, the person was signed in, and the three
         * columns that say how they got in were null.
         *
         * What that cost, in order of how long it took to notice:
         *
         *   - email_verified_at null means hasVerifiedEmail() is false, so a
         *     brand new Google account hit the "verify your email" gate on
         *     downloads — asking them to confirm an address Google had just
         *     confirmed. The docblock on the User class states that this
         *     flow stamps the column at creation. It did not.
         *   - oauth_provider and oauth_id null means the first branch of this
         *     method cannot find them next time. They fall through to the
         *     email branch, which forceFills the pair correctly — so it heals
         *     itself on the SECOND sign-in, which is precisely why nobody
         *     ever saw it.
         *
         * forceFill writes all six. It is the same instrument the linking
         * branch above already uses, for the same reason, and that branch
         * working was the other half of the disguise.
         */
        $user = new User;

        $user->forceFill([
            'name' => $name ?: Str::before($email, '@'),
            'email' => $email,
            'password' => Hash::make(Str::random(64)),
            'email_verified_at' => now(),
            'oauth_provider' => 'google',
            'oauth_id' => $googleId,
        ])->save();

        ActivityLog::record('user.oauth.registered', $user, 'Account created with Google', ['provider' => 'google']);

        return $user;
    }
}
