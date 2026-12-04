<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        $database = $_ENV['DB_DATABASE'] ?? $_SERVER['DB_DATABASE'] ?? getenv('DB_DATABASE');

        if ($database !== 'pedidos_saas_test') {
            throw new \RuntimeException('Tests require the isolated pedidos_saas_test database.');
        }

        parent::setUp();
    }
}
