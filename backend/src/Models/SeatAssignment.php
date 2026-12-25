<?php

namespace NewSolari\EventPlanning\Models;

use NewSolari\Core\Entity\BaseEntity;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SeatAssignment extends BaseEntity
{
    protected $table = 'seat_assignments';

    public const RSVP_STATUSES = [
        'pending' => 'Pending',
        'confirmed' => 'Confirmed',
        'declined' => 'Declined',
        'tentative' => 'Tentative',
    ];

    protected $fillable = [
        'partition_id',
        'seat_table_id',
        'person_id',
        'guest_name',
        'guest_email',
        'seat_number',
        'seat_x',
        'seat_y',
        'custom_position',
        'dietary_requirements',
        'accessibility_needs',
        'notes',
        'rsvp_status',
        'checked_in',
        'checked_in_at',
    ];

    protected $casts = [
        'seat_number' => 'integer',
        'seat_x' => 'float',
        'seat_y' => 'float',
        'custom_position' => 'boolean',
        'checked_in' => 'boolean',
        'checked_in_at' => 'datetime',
    ];

    protected $validations = [
        'record_id' => 'nullable|string|max:36',
        'partition_id' => 'sometimes|string|max:36|exists:identity_partitions,record_id',
        'seat_table_id' => 'required|string|max:36|exists:seat_tables,record_id',
        'person_id' => 'nullable|string|max:36|exists:people,record_id',
        'guest_name' => 'nullable|string|max:255',
        'guest_email' => 'nullable|email|max:255',
        'seat_number' => 'required|integer|min:1',
        'seat_x' => 'nullable|numeric',
        'seat_y' => 'nullable|numeric',
        'custom_position' => 'boolean',
        'dietary_requirements' => 'nullable|string|max:500',
        'accessibility_needs' => 'nullable|string|max:500',
        'notes' => 'nullable|string',
        'rsvp_status' => 'nullable|string|in:pending,confirmed,declined,tentative',
        'checked_in' => 'boolean',
        'checked_in_at' => 'nullable|date',
    ];

    protected $appends = [
        'display_name',
    ];

    /** What is written about the guest who sits there; the guest's name is the plan's own. */
    public const GUEST_DETAILS = ['guest_email', 'dietary_requirements', 'accessibility_needs', 'notes'];

    /** Set by hideGuestDetails(). */
    protected bool $guestDetailsHidden = false;

    /**
     * Leave what is written about the guest out of this assignment's serialisation, for a viewer who may
     * neither read the person they are nor change the plan (LinkedRecords::hideUnreadable()).
     */
    public function hideGuestDetails(): void
    {
        $this->guestDetailsHidden = true;
    }

    /**
     * @return array<string, mixed>
     */
    #[\Override]
    public function attributesToArray(): array
    {
        return ($this->guestDetailsHidden ? array_fill_keys(self::GUEST_DETAILS, null) : []) + parent::attributesToArray();
    }

    /**
     * Get the table that owns this assignment.
     *
     * @return BelongsTo<SeatTable, $this>
     */
    public function seatTable(): BelongsTo
    {
        return $this->belongsTo(SeatTable::class, 'seat_table_id', 'record_id');
    }

    /**
     * Get the linked person.
     *
     * @return BelongsTo<\NewSolari\People\Models\Person, $this>
     */
    public function person(): BelongsTo
    {
        return $this->belongsTo(\NewSolari\People\Models\Person::class, 'person_id', 'record_id');
    }

    /**
     * Get display name (either from person or guest_name).
     */
    public function getDisplayNameAttribute(): string
    {
        // Person has no display_name (no column, no accessor): `$person->display_name ?? ...`
        // always fell through to the first and last name
        if ($this->person_id) {
            $person = $this->person; // loaded here when it is not yet
            if ($person) {
                return $person->first_name . ' ' . $person->last_name;
            }
        }

        return $this->guest_name ?? 'Unassigned';
    }

    /**
     * Get email (either from person or guest_email): a person's primary email. People keep their
     * addresses in person_emails; `$person->email` read a column people does not have, so this
     * was null for every seated person (PHPStan level 5, 2026-11-29).
     */
    public function getEmailAttribute(): ?string
    {
        if ($this->person_id) {
            $person = $this->person;
            if ($person) {
                return $person->getPrimaryEmail()?->email_address;
            }
        }

        return $this->guest_email;
    }

    /**
     * Mark guest as checked in.
     */
    public function checkIn(): void
    {
        $this->checked_in = true;
        $this->checked_in_at = now();
        $this->save();
    }

    /**
     * Undo check-in.
     */
    public function undoCheckIn(): void
    {
        $this->checked_in = false;
        $this->checked_in_at = null;
        $this->save();
    }

    /**
     * Update RSVP status.
     */
    public function updateRsvpStatus(string $status): void
    {
        if (array_key_exists($status, self::RSVP_STATUSES)) {
            $this->rsvp_status = $status;
            $this->save();
        }
    }
}
