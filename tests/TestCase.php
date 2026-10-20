<?php

namespace Tests;

abstract class TestCase extends \Illuminate\Foundation\Testing\TestCase
{
    public function createApplication()
    {
        $app = parent::createApplication();
        $connection = $app['config']->get('database.default');
        $database = $app['config']->get("database.connections.{$connection}.database");
        $safeDatabase = ($connection === 'sqlite' && $database === ':memory:')
            || ($connection === 'mysql' && $database === 'tsl_business_tests'
                && $app['config']->get('database.connections.mysql.host') === '127.0.0.1'
                && (int) $app['config']->get('database.connections.mysql.port') === 33316);
        if (! $app->environment('testing') || ! $safeDatabase) {
            throw new \RuntimeException('Tests refuse to run outside in-memory SQLite or the explicit isolated MySQL test schema.');
        }

        return $app;
    }
}
