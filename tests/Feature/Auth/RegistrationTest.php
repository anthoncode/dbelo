<?php

namespace Tests\Feature\Auth;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Fortify\Features;
use Tests\TestCase;

class RegistrationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->skipUnlessFortifyHas(Features::registration());
    }

    public function test_registration_screen_can_be_rendered(): void
    {
        $response = $this->get(route('register'));

        $response->assertOk();
    }

    public function test_new_users_can_register(): void
    {
        $response = $this->post(route('register.store'), [
            'name' => 'John Doe',
            'email' => 'test@example.com',
            'password' => 'password',
            'password_confirmation' => 'password',
        ]);

        /*
         * NOT config('fortify.home') — registering and signing in do not
         * land in the same place, and assuming they did is what broke this
         * test a moment ago.
         *
         * dbelo's User implements MustVerifyEmail, so a brand-new account is
         * sent to the verification notice first and only reaches the library
         * once the address is confirmed. That order is the thing worth
         * asserting here: it is the difference between an account somebody
         * can be emailed at and one that is a typo.
         */
        $response->assertSessionHasNoErrors()
            ->assertRedirect(route('verification.notice'));

        $this->assertAuthenticated();
    }
}
