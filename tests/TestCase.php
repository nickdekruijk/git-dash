<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use RuntimeException;

abstract class TestCase extends BaseTestCase
{
    /**
     * RefreshDatabase empties the database it runs on. A cached config or a DB_* variable in the shell overrules
     * phpunit.xml and would point it at the local database, so stop before any test touches that.
     */
    protected function refreshApplication(): void
    {
        parent::refreshApplication();

        $connection = config('database.default');

        if (config("database.connections.{$connection}.database") !== ':memory:') {
            throw new RuntimeException("Tests only run on the in-memory database, not on [{$connection}]. Run php artisan config:clear and check for DB_* variables in the shell.");
        }
    }
}
