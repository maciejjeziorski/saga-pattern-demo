<?php

namespace Tests\Feature;

use Tests\TestCase;

class HomePageTest extends TestCase
{
    public function test_the_home_page_names_the_service(): void
    {
        $this->get('/')->assertOk()->assertSee('Payments Service');
    }
}
