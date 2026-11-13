<?php

namespace Tests\Feature;

use Tests\TestCase;

class HomePageTest extends TestCase
{
    public function testTheHomePageNamesTheService(): void
    {
        $this->get('/')->assertOk()->assertSee('Payments Service');
    }
}
