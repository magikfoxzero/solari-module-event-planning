<?php

namespace Tests\Unit;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use NewSolari\EventPlanning\Models\EventPlanNode;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * A node's resolved record names the record by its record_id, also for a record type that has an `id` column
 * too: record_id first, then id. The installed modules' records have no id column, so a stand-in type (a model
 * of its own in the morph map, over a temporary table) has both (MUT-8 "Who can reach a method", 2026-12-12:
 * "every record type this service can resolve has no id column" does not make the order's mutant equivalent).
 */
class EventPlanNodeResolvedIdTest extends TestCase
{
    use RefreshDatabase;

    /** @var array<string, class-string> */
    private array $morphMap = [];

    protected function tearDown(): void
    {
        Relation::morphMap($this->morphMap, false);
        parent::tearDown();
    }

    #[Test]
    public function test_a_record_with_an_id_column_is_named_by_its_record_id(): void
    {
        $table = 'ep_standin_dual_ids';
        DB::statement(DB::getDriverName() === 'mysql' ? "drop temporary table if exists `{$table}`" : "drop table if exists \"{$table}\"");
        Schema::create($table, static function (Blueprint $t): void {
            $t->temporary();
            $t->string('record_id', 36)->primary();
            $t->string('id', 36);
            $t->string('name')->nullable();
        });
        DB::table($table)->insert(['record_id' => 'rec-dual-1', 'id' => 'legacy-7', 'name' => 'Dual']);
        $this->morphMap = Relation::morphMap();
        Relation::morphMap(['ep_standin_dual' => EventPlanNodeResolvedIdStandIn::class]);

        $node = new EventPlanNode;
        $node->entity_type = 'ep_standin_dual';
        $node->entity_id = 'rec-dual-1';

        $resolved = $node->getResolvedEntityAttribute();
        $this->assertNotNull($resolved);
        $this->assertSame('rec-dual-1', $resolved['record_id']);
        $this->assertSame('ep_standin_dual', $resolved['type']);
    }
}

/** A record with both a record_id (its key) and an id column. */
class EventPlanNodeResolvedIdStandIn extends Model
{
    protected $table = 'ep_standin_dual_ids';

    protected $primaryKey = 'record_id';

    public $incrementing = false;

    protected $keyType = 'string';

    public $timestamps = false;
}
