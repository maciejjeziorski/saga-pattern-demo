<?php

namespace App\Tests;

use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;

final class HomePageTest extends KernelTestCase
{
    public function testItShowsTheServiceName(): void
    {
        $response = self::bootKernel()->handle(Request::create('/'));

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('Warehouse Service', (string) $response->getContent());
    }
}
