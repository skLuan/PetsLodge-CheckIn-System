<?php

namespace Tests\Feature;

use Tests\TestCase;

class ExampleTest extends TestCase
{
    /**
     * The landing route sends clients straight to the phone-entry page.
     * (Breeze's stock test expected a 200 welcome page that no longer exists.)
     */
    public function test_the_root_url_redirects_to_check_in(): void
    {
        $this->get('/')->assertRedirect('/check-in');
    }

    public function test_the_check_in_page_loads(): void
    {
        $this->get('/check-in')->assertOk();
    }
}
