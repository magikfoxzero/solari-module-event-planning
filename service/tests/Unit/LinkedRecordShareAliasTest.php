<?php

namespace Tests\Unit;

use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use NewSolari\EventPlanning\Requests\LinkedRecordRules;
use NewSolari\Identity\Models\IdentityPartition;
use NewSolari\Identity\Models\IdentityUser;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * A budget, person or file someone shared with the user is a record she may link, under the singular share
 * type (budget, person, file) also where no module maps its aliases: with no morph map entry the share type is
 * the first alias listed (RecordAccess::shareType()), so each rule lists the singular first. The installed modules
 * map both aliases to the model, which hid the order (MUT-8 "Who can reach a method", 2026-12-12: an environment a
 * test sets up is never equivalence).
 */
class LinkedRecordShareAliasTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function test_a_shared_record_is_linkable_under_its_singular_share_type_without_a_morph_map(): void
    {
        $p = 'partition-ep-alias';
        IdentityPartition::create(['record_id' => $p, 'name' => 'Alias', 'is_active' => true]);
        $users = [];
        foreach (['owner', 'member'] as $name) {
            $users[$name] = IdentityUser::create([
                'record_id' => "user-ep-alias-{$name}", 'partition_id' => $p, 'username' => "epalias{$name}",
                'email' => "epalias{$name}@example.com", 'password_hash' => 'password', 'is_active' => true,
            ]);
            $users[$name]->partitions()->attach($p);
        }
        $rows = [
            'budget' => ['budgets', ['name' => 'Shared budget']],
            'person' => ['people', ['first_name' => 'Shared', 'last_name' => 'Person']],
            'file' => ['files', [
                'original_filename' => 'shared.png', 'file_size' => 10, 'file_type' => 'image', 'file_extension' => 'png',
                'mime_type' => 'image/png', 'storage_path' => 'files/shared.png', 'storage_disk' => 'local', 'file_hash' => md5('shared'),
                'uploaded_by' => $users['owner']->record_id,
            ]],
        ];
        foreach ($rows as $type => [$table, $columns]) {
            DB::table($table)->insert($columns + [
                'record_id' => "{$type}-ep-alias", 'partition_id' => $p, 'is_public' => false,
                'created_by' => $users['owner']->record_id, 'deleted' => 0, 'created_at' => now(), 'updated_at' => now(),
            ]);
            DB::table('record_shares')->insert([
                'record_id' => (string) Str::uuid(), 'shareable_type' => $type, 'shareable_id' => "{$type}-ep-alias",
                'shared_with_user_id' => $users['member']->record_id, 'permission' => 'read', 'shared_by' => $users['owner']->record_id,
                'partition_id' => $p, 'created_by' => $users['owner']->record_id, 'deleted' => 0, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        $map = Relation::morphMap();
        try {
            Relation::morphMap([], false);
            $refused = [];
            foreach (array_keys($rows) as $type) {
                $rule = LinkedRecordRules::{$type}($users['member'], $p);
                if (Validator::make(['id' => "{$type}-ep-alias"], ['id' => [$rule]])->fails()) {
                    $refused[] = $type;
                }
            }
        } finally {
            Relation::morphMap($map, false);
        }
        $this->assertSame([], $refused);

        // control: without the share the record is refused
        DB::table('record_shares')->delete();
        $this->assertTrue(Validator::make(['id' => 'budget-ep-alias'], ['id' => [LinkedRecordRules::budget($users['member'], $p)]])->fails());
    }
}
