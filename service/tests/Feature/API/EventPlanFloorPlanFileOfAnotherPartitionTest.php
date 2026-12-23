<?php

namespace Tests\Feature\API;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use NewSolari\EventPlanning\Models\EventPlan;
use NewSolari\EventPlanning\Models\SeatPlan;
use NewSolari\Identity\Models\IdentityPartition;
use NewSolari\Identity\Models\IdentityUser;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * A seat plan's floor_plan_image_id names a file of the plan's own partition, for a system user too
 * (D-HOME, 2026-12-22). Only a system user can work outside their home partition;
 * LinkedRecordRules::file() also accepted a file of that home partition, because "/api/files/upload
 * stores a file in the uploader's home partition". It does not: a file is stored in the partition the
 * request works in (FilesPlugin::newFilePartition()). A file of another partition is now refused as a
 * file that does not exist is, as a budget or a person of another partition always was.
 */
class EventPlanFloorPlanFileOfAnotherPartitionTest extends TestCase
{
    use RefreshDatabase;

    private const HOME = 'partition-ep-fp-home';

    private const WORK = 'partition-ep-fp-work';

    private IdentityUser $root;

    protected function setUp(): void
    {
        parent::setUp();
        foreach ([self::HOME => 'Home', self::WORK => 'Work'] as $id => $name) {
            IdentityPartition::create(['record_id' => $id, 'name' => $name, 'is_active' => true]);
        }
        $this->root = IdentityUser::create([
            'record_id' => 'user-ep-fp-root', 'partition_id' => self::HOME, 'username' => 'epfproot',
            'email' => 'epfproot@example.com', 'password_hash' => 'password', 'is_active' => true,
        ]);
        $this->root->setSystemUser(true);
        $this->file('file-fp-home', self::HOME, false);
        $this->file('file-fp-home-public', self::HOME, true);
        $this->file('file-fp-work', self::WORK, false);
    }

    private function file(string $id, string $partition, bool $public): void
    {
        DB::table('files')->insert([
            'record_id' => $id, 'original_filename' => "{$id}.png", 'file_size' => 10, 'file_type' => 'image',
            'file_extension' => 'png', 'mime_type' => 'image/png', 'storage_path' => "files/{$partition}/{$id}.png", 'storage_disk' => 'local',
            'file_hash' => md5($id), 'uploaded_by' => $this->root->record_id, 'is_public' => $public, 'partition_id' => $partition,
            'created_by' => $this->root->record_id, 'deleted' => 0, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /** The seat-plan routes of a new event plan of $partition. */
    private function seatPlansOfAPlanIn(string $partition): string
    {
        $plan = EventPlan::create([
            'record_id' => "ep-fp-{$partition}", 'partition_id' => $partition, 'title' => 'Plan', 'status' => 'planning',
            'is_public' => false, 'created_by' => $this->root->record_id,
        ]);

        return "/api/event-plans/{$plan->record_id}/seat-plans";
    }

    #[Test]
    public function test_a_new_seat_plan_links_no_file_of_another_partition(): void
    {
        $base = $this->seatPlansOfAPlanIn(self::WORK);
        $store = fn (string $file) => $this->authenticateAs($this->root, self::WORK)
            ->postJson($base, ['name' => 'Seating', 'floor_plan_image_id' => $file]);

        $missing = $store('file-that-does-not-exist');
        $this->assertSame(422, $missing->status(), $missing->getContent());
        $this->assertNotEmpty($missing->json('errors.floor_plan_image_id'));
        foreach (['file-fp-home', 'file-fp-home-public'] as $file) {
            $refused = $store($file);
            $this->assertSame(422, $refused->status(), "{$file}: ".$refused->getContent());
            $this->assertSame($missing->json(), $refused->json(), "{$file} is answered as a missing file");
        }
        $this->assertSame(0, SeatPlan::withoutGlobalScopes()->count(), 'nothing is stored');

        $stored = $store('file-fp-work');
        $this->assertSame(201, $stored->status(), $stored->getContent());
        $this->assertSame('file-fp-work', SeatPlan::withoutGlobalScopes()->sole()->floor_plan_image_id);
    }

    #[Test]
    public function test_a_seat_plan_is_not_changed_to_a_file_of_another_partition(): void
    {
        $base = $this->seatPlansOfAPlanIn(self::WORK);
        $seatPlan = SeatPlan::create([
            'record_id' => 'ep-fp-seating', 'partition_id' => self::WORK, 'event_plan_id' => 'ep-fp-'.self::WORK,
            'name' => 'Seating', 'layout_type' => 'banquet',
        ]);
        $save = fn (string $file) => $this->authenticateAs($this->root, self::WORK)
            ->putJson("{$base}/{$seatPlan->record_id}", ['name' => 'Changed', 'floor_plan_image_id' => $file]);

        $missing = $save('file-that-does-not-exist');
        $this->assertSame(422, $missing->status(), $missing->getContent());
        $this->assertNotEmpty($missing->json('errors.floor_plan_image_id'));
        foreach (['file-fp-home', 'file-fp-home-public'] as $file) {
            $refused = $save($file);
            $this->assertSame(422, $refused->status(), "{$file}: ".$refused->getContent());
            $this->assertSame($missing->json(), $refused->json(), "{$file} is answered as a missing file");
        }
        $stored = SeatPlan::withoutGlobalScopes()->sole();
        $this->assertSame(['Seating', null], [$stored->name, $stored->floor_plan_image_id]);

        $this->assertSame(200, $save('file-fp-work')->status());
        $this->assertSame('file-fp-work', SeatPlan::withoutGlobalScopes()->sole()->floor_plan_image_id);
    }

    /** Without a selected partition they work in their home one: its plan takes its files only. */
    #[Test]
    public function test_without_a_selected_partition_it_is_the_home_plans_file(): void
    {
        $base = $this->seatPlansOfAPlanIn(self::HOME);
        $store = fn (string $file) => $this->authenticateAs($this->root)
            ->postJson($base, ['name' => 'Seating', 'floor_plan_image_id' => $file]);

        $this->assertSame(422, $store('file-fp-work')->status());
        $stored = $store('file-fp-home');
        $this->assertSame(201, $stored->status(), $stored->getContent());
        $this->assertSame('file-fp-home', SeatPlan::withoutGlobalScopes()->sole()->floor_plan_image_id);
    }

    /**
     * A plan that does not exist has no partition to look in, and no partition is selected
     * (LinkedRecordRules::planPartition(): null): the rule refuses every file (422), before the plan's own
     * 404 (coordinator's ruling on REVIEW-HOME L1). With a partition selected, a file there is found first
     * and the plan is the 404.
     */
    #[Test]
    public function test_a_missing_plan_without_a_selected_partition_refuses_every_file(): void
    {
        $store = fn (string $file, ?string $partition) => $this->authenticateAs($this->root, $partition)
            ->postJson('/api/event-plans/plan-that-is-not-there/seat-plans', ['name' => 'Seating', 'floor_plan_image_id' => $file]);

        foreach (['file-fp-home', 'file-fp-work', 'file-that-does-not-exist'] as $file) {
            $refused = $store($file, null);
            $this->assertSame(422, $refused->status(), "{$file}: ".$refused->getContent());
            $this->assertNotEmpty($refused->json('errors.floor_plan_image_id'));
        }
        $this->assertSame(404, $store('file-fp-work', self::WORK)->status());
        $this->assertSame(0, SeatPlan::withoutGlobalScopes()->count());
    }
}
