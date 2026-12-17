<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The page people land on after signing in.
 *
 * ── WHY THIS REPLACED DashboardTest ──────────────────────────────────────
 *
 * The starter kit shipped a dashboard, a route named `dashboard` and a test
 * for both. dbelo never had any of the three: config/fortify.php sends
 * people to '/library' instead, their own collection of sounds.
 *
 * So DashboardTest did not test a broken page — it called route('dashboard')
 * and died on `Route [dashboard] not defined` before reaching an assertion,
 * as did three more in Auth/. Six red tests for a page never built.
 *
 * Deleting it outright would have lost something real: whether the landing
 * page opens, and whether it is closed to strangers. Both are worth a test.
 * They just had to be asked about the page that exists.
 *
 * ── TWO LOCKS, AND THE TEST SEES THE OUTER ONE ───────────────────────────
 *
 * ⚡library.blade.php guards itself with `abort_unless(auth()->check(), 403)`,
 * but a signed-out visitor never reaches it: the route's `auth` middleware
 * answers first with a redirect to the login form. The 403 is the inner
 * lock, and it earns its place — it holds if the page is ever reached by a
 * path that does not carry that middleware.
 *
 * This asserts the redirect because that is what a person actually gets.
 * A test should describe the behaviour at the door, not the one behind it.
 *
 * The address is read from config('fortify.home') rather than written here,
 * because that is the single place this application decides where people
 * land. A test that hard-codes '/library' starts lying the day that value
 * changes, and lies by PASSING — the worst way for a test to be wrong.
 */
class LandingTest extends TestCase
{
    use RefreshDatabase;

    public function test_guests_are_sent_to_the_login_page(): void
    {
        $this->get(config('fortify.home'))->assertRedirect(route('login'));
    }

    public function test_signed_in_people_can_open_the_landing_page(): void
    {
        $this->actingAs(User::factory()->create())
            ->get(config('fortify.home'))
            ->assertOk();
    }
}
