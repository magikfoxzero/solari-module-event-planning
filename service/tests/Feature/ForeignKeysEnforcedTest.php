<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Guard: once the test database is migrated, foreign keys are enforced on the test connection, as
 * the app's database config asks (`foreign_key_constraints`) and as the live stack enforces them.
 *
 * Every module create migration disables them at the start of up() and enables them at its end;
 * from commit 2867c9c until 2026-11-30 the enable call sat in down()'s docblock, so after
 * migrating every suite ran with foreign keys OFF, on SQLite (PRAGMA foreign_keys = 0) and on
 * MySQL (foreign_key_checks = 0 for the session): a row pointing at nothing passed in the tests
 * and failed on the stack. This file is the same in every app's suite (core and each module
 * service); verification/bin/check_fk_migrations.py checks the migrations themselves.
 */
class ForeignKeysEnforcedTest extends TestCase
{
    use RefreshDatabase;

    public function test_foreign_keys_are_enforced_once_the_database_is_migrated(): void
    {
        $connection = DB::connection();
        $driver = $connection->getDriverName();
        $row = match ($driver) {
            'sqlite' => $connection->selectOne('PRAGMA foreign_keys'),
            'mysql', 'mariadb' => $connection->selectOne('SELECT @@SESSION.foreign_key_checks AS foreign_keys'),
            default => null,
        };
        if (! is_object($row)) {
            $this->markTestSkipped("no foreign-key switch to read on {$driver}");
        }

        $enforced = get_object_vars($row)['foreign_keys'] ?? null;
        $this->assertContains($enforced, [1, '1'], "foreign keys are off on the {$driver} test connection after migrating: "
            .'a migration disabled them and did not enable them again (verification/bin/check_fk_migrations.py)');
    }
}
