<?php

namespace Tests\Feature;

// use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ExampleTest extends TestCase
{
    /**
     * The home page sends a guest to the login page, and the login page renders.
     */
    public function test_the_home_page_sends_guests_to_the_login_page(): void
    {
        $this->get('/')->assertRedirect(route('login'));

        $this->withoutVite()->get(route('login'))->assertOk();
    }
}
