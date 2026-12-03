<?php

namespace NewSolari\EventPlanning\Models;

use NewSolari\Core\Entity\BaseEntity;
use NewSolari\Core\Support\ArrayShape;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SeatTable extends BaseEntity
{
    /**
     * A deleted table's guests go with it (SoftDeleteCascade). They stayed live until 2026-12-02:
     * guests of no table, which the seat plan's assigned_count still counted.
     *
     * @var list<string>
     */
    protected static array $cascadeOnDelete = ['assignments'];

    protected $table = 'seat_tables';

    public const TABLE_TYPES = [
        'round' => 'Round',
        'rectangular' => 'Rectangular',
        'square' => 'Square',
        'custom' => 'Custom',
    ];

    public const DEFAULT_CAPACITIES = [
        'round' => 8,
        'rectangular' => 10,
        'square' => 4,
        'custom' => 8,
    ];

    public const DEFAULT_DIMENSIONS = [
        'round' => ['width' => 120, 'height' => 120],
        'rectangular' => ['width' => 200, 'height' => 80],
        'square' => ['width' => 100, 'height' => 100],
        'custom' => ['width' => 150, 'height' => 150],
    ];

    protected $fillable = [
        'partition_id',
        'seat_plan_id',
        'name',
        'table_number',
        'table_type',
        'capacity',
        'x',
        'y',
        'rotation',
        'width',
        'height',
        'color',
        'custom_seat_positions',
        'notes',
    ];

    protected $casts = [
        'table_number' => 'integer',
        'capacity' => 'integer',
        'x' => 'float',
        'y' => 'float',
        'rotation' => 'float',
        'width' => 'float',
        'height' => 'float',
        'custom_seat_positions' => 'array',
    ];

    protected $validations = [
        'record_id' => 'nullable|string|max:36',
        'partition_id' => 'sometimes|string|max:36|exists:identity_partitions,record_id',
        'seat_plan_id' => 'required|string|max:36|exists:seat_plans,record_id',
        'name' => 'required|string|max:255',
        'table_number' => 'nullable|integer|min:1',
        'table_type' => 'nullable|string|in:round,rectangular,square,custom',
        'capacity' => 'required|integer|min:1|max:100',
        'x' => 'required|numeric',
        'y' => 'required|numeric',
        'rotation' => 'nullable|numeric|min:0|max:360',
        'width' => 'nullable|numeric|min:0',
        'height' => 'nullable|numeric|min:0',
        'color' => 'nullable|string|max:20',
        'custom_seat_positions' => 'nullable|array',
        'notes' => 'nullable|string',
    ];

    protected $appends = [
        'assigned_count',
        'available_seats',
    ];

    /**
     * An update's validated fields with every cleared one (null) of a NOT NULL column replaced by
     * what store gives a table sent without it (EventPlanningController::storeSeatTable(): the
     * type's capacity and size, x and y 100, no rotation, the grey), and the capacity as an int:
     * UpdateSeatTableRequest takes null for them, and the UPDATE then failed (a 500), as a plan's
     * cleared timezone did (EventPlan::booted()). $currentType: the table's type, for a capacity
     * or size cleared without a new type.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public static function withDefaults(array $data, string $currentType): array
    {
        $type = array_key_exists('table_type', $data) ? $data['table_type'] : $currentType;
        $type = is_string($type) && array_key_exists($type, self::DEFAULT_CAPACITIES) ? $type : 'round';
        if (array_key_exists('table_type', $data)) {
            $data['table_type'] = $type;
        }

        $defaults = [
            'capacity' => self::DEFAULT_CAPACITIES[$type],
            'x' => 100,
            'y' => 100,
            'rotation' => 0,
            'width' => self::DEFAULT_DIMENSIONS[$type]['width'],
            'height' => self::DEFAULT_DIMENSIONS[$type]['height'],
            'color' => '#e5e7eb',
        ];
        foreach ($defaults as $key => $value) {
            if (array_key_exists($key, $data) && $data[$key] === null) {
                $data[$key] = $value;
            }
        }

        if (array_key_exists('capacity', $data)) {
            $capacity = filter_var($data['capacity'], FILTER_VALIDATE_INT); // the rule is `integer`: 5 or "5"
            if ($capacity !== false) {
                $data['capacity'] = $capacity;
            }
        }

        return $data;
    }

    /**
     * Get the seat plan that owns this table.
     *
     * @return BelongsTo<SeatPlan, $this>
     */
    public function seatPlan(): BelongsTo
    {
        return $this->belongsTo(SeatPlan::class, 'seat_plan_id', 'record_id');
    }

    /**
     * Get the seat assignments for this table.
     *
     * @return HasMany<SeatAssignment, $this>
     */
    public function assignments(): HasMany
    {
        return $this->hasMany(SeatAssignment::class, 'seat_table_id', 'record_id')
            ->orderBy('seat_number');
    }

    /**
     * Get assigned count.
     */
    public function getAssignedCountAttribute(): int
    {
        return $this->assignments->count();
    }

    /**
     * Get available seats count.
     */
    public function getAvailableSeatsAttribute(): int
    {
        return max(0, $this->capacity - $this->assigned_count);
    }

    /**
     * Check if table is full.
     */
    public function getIsFullAttribute(): bool
    {
        return $this->assigned_count >= $this->capacity;
    }

    /**
     * Get next available seat number.
     */
    public function getNextAvailableSeatNumber(): ?int
    {
        $assignedSeats = $this->assignments->pluck('seat_number')->toArray();

        for ($i = 1; $i <= $this->capacity; $i++) {
            if (!in_array($i, $assignedSeats)) {
                return $i;
            }
        }

        return null;
    }

    /**
     * Get assigned guests.
     *
     * @return array<int, array{seat_number: int, name: string, rsvp_status: string|null, checked_in: bool}>
     */
    public function getAssignedGuestsAttribute(): array
    {
        return $this->assignments->map(function (SeatAssignment $assignment) {
            return [
                'seat_number' => $assignment->seat_number,
                'name' => $assignment->display_name,
                'rsvp_status' => $assignment->rsvp_status,
                'checked_in' => $assignment->checked_in,
            ];
        })->all(); // the arrays as built (toArray() is typed mixed for them)
    }

    /**
     * Get display name for table.
     */
    public function getDisplayNameAttribute(): string
    {
        if ($this->table_number) {
            return "Table {$this->table_number}: {$this->name}";
        }
        return $this->name;
    }

    /**
     * Update custom position for a specific seat number.
     */
    public function setSeatPosition(int $seatNumber, float $x, float $y): void
    {
        $positions = $this->custom_seat_positions ?? [];
        $positions[(string) $seatNumber] = ['x' => $x, 'y' => $y];
        $this->custom_seat_positions = $positions;
        $this->save();
    }

    /**
     * Reset position for a specific seat number.
     */
    public function resetSeatPosition(int $seatNumber): void
    {
        $positions = $this->custom_seat_positions ?? [];
        unset($positions[(string) $seatNumber]);
        $this->custom_seat_positions = empty($positions) ? null : $positions;
        $this->save();
    }

    /**
     * Reset all custom seat positions.
     */
    public function resetAllSeatPositions(): void
    {
        $this->custom_seat_positions = null;
        $this->save();
    }

    /**
     * Get custom position for a seat number, if set: the {x, y} setSeatPosition() stores (our
     * data, so a malformed one is a logged 500).
     *
     * @return array{x: float, y: float}|null
     */
    public function getCustomSeatPosition(int $seatNumber): ?array
    {
        $position = ArrayShape::objectOrNull($this->custom_seat_positions ?? [], $seatNumber);
        if ($position === null) {
            return null;
        }

        return ['x' => ArrayShape::number($position, 'x'), 'y' => ArrayShape::number($position, 'y')];
    }

    /**
     * Check if any seats have custom positions.
     */
    public function hasCustomPositions(): bool
    {
        return !empty($this->custom_seat_positions);
    }
}
