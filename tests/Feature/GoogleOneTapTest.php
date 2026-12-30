<?php

namespace Tests\Feature;

use App\Models\Setting;
use App\Models\User;
use Firebase\JWT\JWT;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Google One Tap.
 *
 * ── WHAT THESE TESTS ARE REALLY FOR ──────────────────────────────────────
 *
 * One Tap signs somebody in from a string a web page handed us. Every
 * protection around that is invisible when it works and catastrophic when it
 * does not, and none of it shows up in manual testing: a forged token and a
 * genuine one both look like a panel that appeared.
 *
 * So the signature, the audience and the verified-email claim are all tested
 * against tokens this file signs itself, with a key pair it generates and
 * publishes as though it were Google's.
 */
class GoogleOneTapTest extends TestCase
{
    use RefreshDatabase;

    private const CLIENT_ID = '1234567890-abcdef.apps.googleusercontent.com';

    /**
     * Initialised, not merely declared.
     *
     * openssl_pkey_export() takes its second argument BY REFERENCE, and PHP
     * refuses to take a reference to a typed property that has never been
     * given a value — "cannot access uninitialized non-nullable property".
     * The declaration looks complete and is not.
     */
    private string $privateKey = '';

    protected function setUp(): void
    {
        parent::setUp();

        // Nothing in these tests may reach the real internet. The retry path
        // re-fetches the key set, and without this it would do so for real.
        Http::preventStrayRequests();

        $key = openssl_pkey_new([
            'private_key_bits' => 2048,
            'private_key_type' => OPENSSL_KEYTYPE_RSA,
        ]);

        openssl_pkey_export($key, $this->privateKey);

        $details = openssl_pkey_get_details($key);

        $jwks = ['keys' => [[
            'kty' => 'RSA',
            'alg' => 'RS256',
            'use' => 'sig',
            'kid' => 'test-key',
            'n' => $this->base64Url($details['rsa']['n']),
            'e' => $this->base64Url($details['rsa']['e']),
        ]]];

        // Published where the controller looks for Google's keys, so a token
        // signed below verifies exactly as a real one would.
        Cache::put('google.one-tap.jwks', $jwks, now()->addHour());

        Http::fake(['www.googleapis.com/*' => Http::response($jwks)]);
    }

    private function base64Url(string $binary): string
    {
        return rtrim(strtr(base64_encode($binary), '+/', '-_'), '=');
    }

    private function enableOneTap(): void
    {
        Setting::put('security.google.enabled', true, 'security');
        Setting::put('security.google.client_id', self::CLIENT_ID, 'security');
        Setting::put('security.google.client_secret', 'a-secret', 'security', true);
        Setting::put('security.google.one_tap', true, 'security');
    }

    /** @param array<string, mixed> $overrides */
    private function token(array $overrides = []): string
    {
        return JWT::encode(array_merge([
            'iss' => 'https://accounts.google.com',
            'aud' => self::CLIENT_ID,
            'sub' => '110000000000000000001',
            'email' => 'marco@example.com',
            'email_verified' => true,
            'name' => 'Marco Q',
            'iat' => time() - 10,
            'exp' => time() + 3600,
        ], $overrides), $this->privateKey, 'RS256', 'test-key');
    }

    /**
     * NOT named post().
     *
     * Illuminate\Foundation\Testing\TestCase already has a public post(),
     * and a private method of the same name in a subclass is a fatal error
     * before a single test runs — "access level to post() must be public".
     * The same trap as hydrateDrafts on the moderation screen: never take a
     * name the framework already owns.
     */
    private function sendCredential(string $credential): TestResponse
    {
        return $this->postJson(route('auth.google.one-tap'), ['credential' => $credential]);
    }

    /* ═══════════════════ Is it even offered ═══════════════════ */

    public function test_the_prompt_is_absent_until_it_is_switched_on(): void
    {
        $this->get(route('home'))->assertDontSee('accounts.google.com/gsi/client');
    }

    public function test_the_prompt_appears_for_a_signed_out_visitor_once_enabled(): void
    {
        $this->enableOneTap();

        $this->get(route('home'))
            ->assertSee('accounts.google.com/gsi/client')
            ->assertSee(self::CLIENT_ID);
    }

    public function test_a_signed_in_visitor_never_loads_the_google_script(): void
    {
        $this->enableOneTap();

        // Loading it would gain them nothing and track them for the
        // privilege, so it is absent rather than hidden.
        $this->actingAs(User::factory()->create())
            ->get(route('home'))
            ->assertDontSee('accounts.google.com/gsi/client');
    }

    public function test_the_endpoint_does_not_exist_while_the_feature_is_off(): void
    {
        $this->sendCredential($this->token())->assertNotFound();
    }

    /* ═══════════════════ The token ═══════════════════ */

    public function test_a_valid_token_signs_the_person_in_and_creates_the_account(): void
    {
        $this->enableOneTap();

        $this->sendCredential($this->token())
            ->assertOk()
            ->assertJsonPath('status', 'ok');

        $this->assertAuthenticated();

        $user = User::where('email', 'marco@example.com')->firstOrFail();

        $this->assertSame('google', $user->oauth_provider);
        $this->assertSame('110000000000000000001', $user->oauth_id);
        $this->assertNotNull($user->email_verified_at);
    }

    /**
     * The check without which the whole thing is an open door.
     *
     * A token signed by Google is not a token for this site. An ID token
     * issued to any other Google application — including one an attacker
     * owns and can mint tokens from at will — carries a perfect signature,
     * and only the audience says who it was meant for.
     */
    public function test_a_token_minted_for_another_application_is_refused(): void
    {
        $this->enableOneTap();

        $this->sendCredential($this->token(['aud' => 'someone-elses-app.apps.googleusercontent.com']))
            ->assertStatus(422);

        $this->assertGuest();
        $this->assertDatabaseCount('users', 0);
    }

    public function test_a_token_from_somewhere_other_than_google_is_refused(): void
    {
        $this->enableOneTap();

        $this->sendCredential($this->token(['iss' => 'https://accounts.example.com']))
            ->assertStatus(422);

        $this->assertGuest();
    }

    public function test_an_unverified_address_cannot_sign_in(): void
    {
        $this->enableOneTap();

        /*
         * The linking branch below trusts the address to find an existing
         * account, so an unproven address is an account takeover waiting for
         * somebody to type a victim's email into a provider that does not
         * check.
         */
        $this->sendCredential($this->token(['email_verified' => false]))
            ->assertStatus(422);

        $this->assertGuest();
        $this->assertDatabaseCount('users', 0);
    }

    public function test_a_token_that_is_not_a_token_is_refused(): void
    {
        $this->enableOneTap();

        $this->sendCredential('not-a-jwt-at-all')->assertStatus(422);

        $this->assertGuest();
    }

    public function test_an_expired_token_is_refused(): void
    {
        $this->enableOneTap();

        $this->sendCredential($this->token(['exp' => time() - 60, 'iat' => time() - 3600]))
            ->assertStatus(422);

        $this->assertGuest();
    }

    /* ═══════════════════ Which account it lands on ═══════════════════ */

    public function test_an_existing_password_account_is_linked_rather_than_duplicated(): void
    {
        $this->enableOneTap();

        $existing = User::factory()->create(['email' => 'marco@example.com']);

        $this->sendCredential($this->token())->assertOk();

        $this->assertDatabaseCount('users', 1);
        $this->assertAuthenticatedAs($existing->fresh());

        $existing->refresh();
        $this->assertSame('google', $existing->oauth_provider);

        // The password keeps working: removing it would lock them out of
        // every device where they use it.
        $this->assertNotNull($existing->password);
    }

    public function test_signing_in_twice_does_not_make_a_second_account(): void
    {
        $this->enableOneTap();

        $this->sendCredential($this->token())->assertOk();
        Auth::logout();
        $this->sendCredential($this->token())->assertOk();

        $this->assertDatabaseCount('users', 1);
    }
}
