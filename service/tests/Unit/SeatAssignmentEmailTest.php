<?php

namespace Tests\Unit;

use Illuminate\Foundation\Testing\RefreshDatabase;
use NewSolari\EventPlanning\Models\SeatAssignment;
use NewSolari\Identity\Models\IdentityPartition;
use NewSolari\Identity\Models\IdentityUser;
use NewSolari\People\Models\Person;
use NewSolari\People\Models\PersonEmail;
use Tests\TestCase;

/**
 * SeatAssignment::email (getEmailAttribute) read `$person->email`, a column people does not have
 * (addresses are in person_emails), so a seated person's email was always null (PHPStan level 5,
 * 2026-11-29). It is the person's primary email now; a guest keeps guest_email.
 */
class SeatAssignmentEmailTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_seated_persons_email_is_their_primary_email(): void
    {
        $partition = IdentityPartition::create(['record_id' => 'ep-seat-mail-p', 'name' => 'P', 'description' => 'x']);
        $user = IdentityUser::create([
            'record_id' => 'ep-seat-mail-u', 'partition_id' => $partition->record_id, 'username' => 'epseatmail',
            'email' => 'epseatmail@example.com', 'password_hash' => 'password', 'is_active' => true,
        ]);
        $person = Person::create([
            'record_id' => 'ep-seat-mail-person', 'first_name' => 'Ada', 'last_name' => 'Guest',
            'partition_id' => $partition->record_id, 'created_by' => $user->record_id,
        ]);
        foreach (['ada.work@example.com' => false, 'ada@example.com' => true] as $address => $primary) {
            PersonEmail::create([
                'record_id' => (string) \Str::uuid(), 'person_id' => $person->record_id, 'email_type' => 'personal',
                'email_address' => $address, 'is_primary' => $primary, 'created_by' => $user->record_id,
            ]);
        }

        $this->assertSame('ada@example.com', (new SeatAssignment(['person_id' => $person->record_id]))->email);
        $this->assertSame('guest@example.com', (new SeatAssignment(['guest_email' => 'guest@example.com']))->email);
    }
}
