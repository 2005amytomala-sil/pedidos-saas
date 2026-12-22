<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

/**
 * Guardia de la base de pruebas (hallazgo H27, docs/informe/06-cierre.md).
 *
 * En contenedores, Compose inyecta DB_DATABASE=<base de la app> como variable
 * de entorno REAL: PHP la carga en $_SERVER, y Laravel lee $_SERVER antes que
 * $_ENV. Por eso no basta con mirar $_ENV (la guardia anterior lo hacía y dejó
 * que RefreshDatabase vaciara la base de desarrollo). Dos comprobaciones:
 *
 *  1. Antes de arrancar Laravel: $_SERVER, $_ENV y getenv() deben decir los
 *     tres la base de pruebas (phpunit.xml la fuerza con <server> y <env>).
 *  2. Antes de los traits (RefreshDatabase, LazilyRefreshDatabase...): la base
 *     que Laravel VA A USAR de verdad (config ya cargada) debe ser la de pruebas.
 *
 * Si algo falla, se lanza una excepción antes de tocar ninguna base.
 */
abstract class TestCase extends BaseTestCase
{
    private const TEST_DATABASE = 'pedidos_saas_test';

    protected function setUp(): void
    {
        $sources = [
            '$_SERVER' => $_SERVER['DB_DATABASE'] ?? null,
            '$_ENV' => $_ENV['DB_DATABASE'] ?? null,
            'getenv()' => getenv('DB_DATABASE') === false ? null : getenv('DB_DATABASE'),
        ];

        foreach ($sources as $source => $value) {
            if ($value !== self::TEST_DATABASE) {
                throw new \RuntimeException(sprintf(
                    'Tests require the isolated %s database (DB_DATABASE in %s is "%s"). Nothing was executed.',
                    self::TEST_DATABASE, $source, (string) $value
                ));
            }
        }

        parent::setUp();
    }

    /**
     * Se ejecuta con la aplicación ya arrancada y ANTES de RefreshDatabase.
     */
    protected function setUpTraits()
    {
        $connection = config('database.default');
        $database = config("database.connections.{$connection}.database");

        if ($database !== self::TEST_DATABASE) {
            throw new \RuntimeException(sprintf(
                'Tests require the isolated %s database (Laravel would use "%s" on connection "%s"). Nothing was executed.',
                self::TEST_DATABASE, (string) $database, (string) $connection
            ));
        }

        return parent::setUpTraits();
    }
}
