<?php

namespace Tests\Unit;

use NewSolari\EventPlanning\Models\SeatTable;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * SeatTable::withDefaults() is public: called on a table as on the class, it answers the same (MUT-8 "Who can reach
 * a method", 2026-12-12: a test can call a public method directly). Called on the class, a protected withDefaults()
 * would still answer through Model::__callStatic(); called on a table, Model::__call() would hand it to the query
 * builder, which has no such method.
 */
class SeatTableWithDefaultsOnATableTest extends TestCase
{
    #[Test]
    public function test_a_table_gives_the_same_defaults_as_the_class(): void
    {
        $data = ['table_type' => 'square', 'capacity' => null, 'x' => null, 'color' => '#000000'];
        $expected = ['table_type' => 'square', 'capacity' => 4, 'x' => 100, 'color' => '#000000'];

        $this->assertSame($expected, SeatTable::withDefaults($data, 'round'));
        $this->assertSame($expected, (new SeatTable)->withDefaults($data, 'round'));
    }
}
