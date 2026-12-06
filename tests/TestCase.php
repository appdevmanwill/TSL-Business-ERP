<?php

namespace Tests;

use Illuminate\Foundation\Application;
use Illuminate\Testing\ParallelTesting;

abstract class TestCase extends \Illuminate\Foundation\Testing\TestCase
{
    public function createApplication()
    {
        $app = parent::createApplication();
        $connection = $app['config']->get('database.default');
        $database = $app['config']->get("database.connections.{$connection}.database");
        $safeDatabase = ($connection === 'sqlite' && $database === ':memory:')
            || ($connection === 'mysql' && $app->environment('testing') && $this->isolatedMysql($app));
        if (! $app->environment('testing') || ! $safeDatabase) {
            throw new \RuntimeException('Tests refuse to run outside in-memory SQLite or the explicit isolated MySQL test schema.');
        }

        // Storage::fake clears its directory on each call. Separate PHP test
        // processes must never delete another suite's synthetic attachments.
        $app->make(ParallelTesting::class)
            ->resolveTokenUsing(static fn (): string => (string) getmypid());

        return $app;
    }

    private function isolatedMysql(Application $app): bool
    {
        $mysql = $app['db']->connection('mysql');
        $config = $mysql->getConfig();
        if ($config['database'] !== 'tsl_business_tests' || $config['host'] !== '127.0.0.1' || ! empty($config['unix_socket'])) {
            return false;
        }
        $port = (int) $config['port'];
        if ($port === 33316) {
            return true;
        }
        if ($port !== 33317 || $config['username'] !== 'tsl_qa_runner' || getenv('TSL_TEST_DISPOSABLE_MYSQL') !== '1') {
            return false;
        }

        $server = $mysql->selectOne('SELECT DATABASE() AS db, CURRENT_USER() AS account, @@port AS port, @@log_bin AS binlog');

        return $server->db === 'tsl_business_tests' && $server->account === 'tsl_qa_runner@127.0.0.1'
            && (int) $server->port === 33317 && (int) $server->binlog === 0;
    }
}
