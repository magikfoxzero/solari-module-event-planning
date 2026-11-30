<?php

namespace NewSolari\EventPlanning\Requests;

use NewSolari\Core\Http\Requests\BaseApiFormRequest;
use NewSolari\Core\Support\ArrayShape;
use NewSolari\Core\Support\DataOrigin;
use NewSolari\Core\Support\WallClock;
use NewSolari\EventPlanning\Models\EventPlan;

class StoreEventPlanRequest extends BaseApiFormRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, string|list<string|\Illuminate\Contracts\Validation\ValidationRule>>
     */
    public function rules(): array
    {
        return [
            'title' => 'required|string|max:255',
            'description' => 'nullable|string',
            'event_type' => 'nullable|string|max:50',
            'status' => 'sometimes|in:'.implode(',', array_keys(EventPlan::STATUSES)),
            // calendar dates, 'YYYY-MM-DD' only: `date` alone takes 20261210 (strtotime), which
            // the model's date cast stores as a UNIX timestamp, 1970-08-23 (2026-11-29)
            'start_date' => 'nullable|date|date_format:Y-m-d',
            'end_date' => 'nullable|date|date_format:Y-m-d|after_or_equal:start_date',
            'start_time' => 'nullable|date_format:H:i',
            'end_time' => 'nullable|date_format:H:i',
            // a zone name PHP knows (any text was taken until 2026-11-30): the plan's wall clocks are in it
            'timezone' => 'nullable|string|'.WallClock::ZONE_RULE,
            'venue_place_id' => 'nullable|string|max:36',
            'venue' => 'nullable|string|max:255',
            'organizer_entity_id' => 'nullable|string|max:36',
            'expected_guests' => 'nullable|integer|min:0',
            // a budget the caller can read, in this partition (see LinkedRecordRules)
            'budget_id' => ['nullable', 'string', 'max:36',
                LinkedRecordRules::budget($this->attributes->get('authenticated_user'), $this->currentPartitionId())],
            'default_view' => 'sometimes|in:'.implode(',', EventPlan::DEFAULT_VIEWS),
            'is_public' => 'sometimes|boolean',
            'notes' => 'nullable|string',
        ];
    }

    /**
     * The times of a one-day plan too (after_or_equal compares only the dates): DateOrder, the
     * same check update makes against the stored values. A JSON list body has no fields: 422.
     *
     * @return list<callable>
     */
    public function after(): array
    {
        return [fn (\Illuminate\Validation\Validator $validator) => DateOrder::check(
            $validator, ArrayShape::asObject($this->all(), DataOrigin::Input))];
    }

    /**
     * Get custom messages for validator errors.
     */
    public function messages(): array
    {
        return [
            'title.required' => 'An event plan title is required.',
            'end_date.after_or_equal' => 'End date must be on or after start date.',
        ];
    }
}
