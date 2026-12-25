<?php

namespace Tests\Unit;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use NewSolari\EventPlanning\Models\EventPlan;
use NewSolari\EventPlanning\Models\EventPlanNode;
use NewSolari\Identity\Models\IdentityPartition;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * What a canvas node says about the record it links: the record itself (id, name, type) while it
 * can be read; nothing once the node is told to hide it (a viewer who may not read it), when the
 * record is gone, or when its type cannot be looked up here (no model, no table) - and then the
 * label says "<Type> (Unknown)" instead of the record's name. A label the user set always wins.
 * A record is named by the first name field it fills (name, title, ...) with text, a number or a
 * Stringable, else "<Type> #<the first 8 characters of its id>".
 */
class EventPlanNodeLinkedRecordTest extends TestCase
{
    use RefreshDatabase;

    private EventPlan $plan;

    protected function setUp(): void
    {
        parent::setUp();
        $partition = IdentityPartition::create(['record_id' => 'partition-ep-node-rec', 'name' => 'P', 'is_active' => true]);
        $this->plan = EventPlan::create([
            'record_id' => (string) Str::uuid(), 'partition_id' => $partition->record_id, 'title' => 'Plan',
            'status' => 'planning', 'is_public' => false, 'created_by' => 'user-ep-node-rec',
        ]);
        DB::table('people')->insert([
            'record_id' => 'person-ep-node-rec', 'first_name' => 'Linked', 'last_name' => 'Person',
            'partition_id' => $partition->record_id, 'created_by' => 'user-ep-node-rec', 'is_public' => false,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function node(string $type, string $entityId, ?string $label = null): EventPlanNode
    {
        return EventPlanNode::create([
            'record_id' => (string) Str::uuid(), 'event_plan_id' => $this->plan->record_id, 'partition_id' => $this->plan->partition_id,
            'entity_type' => $type, 'entity_id' => $entityId, 'x' => 0, 'y' => 0, 'label_override' => $label,
        ]);
    }

    #[Test]
    public function test_a_readable_record_is_named_and_a_hidden_one_is_not(): void
    {
        $node = $this->node('person', 'person-ep-node-rec');

        $this->assertSame('person-ep-node-rec', $node->resolveEntity()?->getAttribute('record_id'));
        $resolved = $node->getResolvedEntityAttribute();
        $this->assertNotNull($resolved);
        $this->assertSame('person-ep-node-rec', $resolved['record_id']);
        $this->assertSame('person', $resolved['type']);
        $this->assertNotSame('', $resolved['name']);
        $this->assertSame($resolved['name'], $node->getDisplayLabelAttribute());
        $this->assertNotSame('Person (Unknown)', $node->getDisplayLabelAttribute());

        $node->hideLinkedEntity();
        $this->assertNull($node->resolveEntity());
        $this->assertNull($node->getResolvedEntityAttribute());
        $this->assertSame('Person (Unknown)', $node->getDisplayLabelAttribute());
        $this->assertSame('person-ep-node-rec', $node->entity_id, 'the link itself stays');
    }

    #[Test]
    public function test_a_record_that_cannot_be_found_or_looked_up_is_unknown(): void
    {
        foreach ([
            'a record that is gone' => ['person', 'person-ep-node-gone', 'Person (Unknown)'],
            'a type with no model here' => ['spaceship', 'spaceship-1', 'Spaceship (Unknown)'],
            'a type whose table this service lacks' => ['hypothesis', 'hypothesis-1', 'Hypothesis (Unknown)'],
        ] as $case => [$type, $id, $label]) {
            $node = $this->node($type, $id);
            $this->assertNull($node->resolveEntity(), $case);
            $this->assertNull($node->getResolvedEntityAttribute(), $case);
            $this->assertSame($label, $node->getDisplayLabelAttribute(), $case);
        }
    }

    /** R19: the record is also asked for inside a write's transaction, which a deadlock has rolled back. */
    #[Test]
    public function test_a_deadlock_on_the_record_is_told_and_another_failure_is_an_unknown_record(): void
    {
        $node = $this->node('person', 'person-ep-node-rec');
        $failure = 'no such column';
        DB::connection()->beforeExecuting(static function (string $query) use (&$failure): void {
            if ($failure !== '' && str_contains($query, 'people')) {
                throw new QueryException('test', $query, [], new \RuntimeException($failure));
            }
        });

        $this->assertNull($node->resolveEntity());

        $failure = 'Deadlock found when trying to get lock; try restarting transaction';
        try {
            $node->resolveEntity();
            $this->fail('the deadlock was swallowed');
        } catch (QueryException $e) {
            $this->assertStringContainsString('Deadlock', $e->getMessage());
        } finally {
            $failure = '';
        }
    }

    #[Test]
    public function test_a_label_the_user_set_wins(): void
    {
        $this->assertSame('Venue lead', $this->node('person', 'person-ep-node-rec', 'Venue lead')->getDisplayLabelAttribute());
        $this->assertSame('Venue lead', $this->node('person', 'person-ep-node-gone', 'Venue lead')->getDisplayLabelAttribute());
    }

    #[Test]
    public function test_a_record_is_named_by_its_name_field_else_by_type_and_short_id(): void
    {
        DB::table('budgets')->insert([
            'record_id' => 'budget-ep-node-rec', 'name' => 'Gala budget', 'partition_id' => $this->plan->partition_id,
            'created_by' => 'user-ep-node-rec', 'is_public' => false, 'deleted' => 0, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('files')->insert([
            'record_id' => 'file-ep-node-rec-123', 'original_filename' => 'floor.png', 'file_size' => 10, 'file_type' => 'image',
            'file_extension' => 'png', 'mime_type' => 'image/png', 'storage_path' => 'files/floor.png', 'storage_disk' => 'local',
            'file_hash' => md5('floor'), 'uploaded_by' => 'user-ep-node-rec', 'partition_id' => $this->plan->partition_id,
            'created_by' => 'user-ep-node-rec', 'is_public' => false, 'deleted' => 0, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->assertSame('Gala budget', $this->node('budget', 'budget-ep-node-rec')->getDisplayLabelAttribute());
        // a file has none of the name fields: its type and the first 8 characters of its id
        $file = $this->node('file', 'file-ep-node-rec-123');
        $this->assertSame('File #file-ep-', $file->getDisplayLabelAttribute());
        $this->assertSame('File #file-ep-', $file->getResolvedEntityAttribute()['name'] ?? null);
    }

    /**
     * A name field holding a number or a Stringable names the record by its text; one holding
     * anything else (an array, a plain object) is passed over for the next field, never turned into
     * text (getEntityDisplayName(); MUT8-INV, 2026-12-08: no test named a record by a number).
     */
    #[Test]
    public function test_a_number_or_a_stringable_names_the_record_and_other_values_are_passed_over(): void
    {
        $node = $this->node('budget', 'budget-ep-node-num');
        $name = fn (array $attributes): string => (new \ReflectionMethod(EventPlanNode::class, 'getEntityDisplayName'))
            ->invoke($node, (new class extends Model {})->forceFill($attributes));
        $stringable = new class implements \Stringable
        {
            public function __toString(): string
            {
                return 'Hall B';
            }
        };

        $this->assertSame('2026', $name(['name' => 2026]));
        $this->assertSame('1.5', $name(['title' => 1.5]));
        $this->assertSame('Hall B', $name(['display_name' => $stringable]));
        $this->assertSame('Real title', $name(['name' => ['not', 'text'], 'title' => 'Real title']));
        $this->assertSame('Real title', $name(['name' => new \stdClass, 'title' => 'Real title']));
        $this->assertSame('Budget #budget-e', $name(['name' => ['not', 'text']]));
    }
}
