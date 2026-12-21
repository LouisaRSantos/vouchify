<?php

namespace Tests\Feature;

use Tests\TestCase;

class ExampleTest extends TestCase
{
    public function test_the_home_address_sends_visitors_to_the_login_page(): void
    {
        $this->get('/')->assertRedirect('/login');
    }
}
