<?php

namespace NewSolari\EventPlanning\Requests;

use Illuminate\Foundation\Http\FormRequest;
use NewSolari\EventPlanning\Models\SeatAssignment;

class UpdateSeatAssignmentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, string|list<string|\Illuminate\Contracts\Validation\ValidationRule|\Illuminate\Validation\Rules\Exists>>
     */
    public function rules(): array
    {
        return [
            // a table of this seat plan: it was never checked, so an assignment could be moved
            // to another plan's table
            'seat_table_id' => ['sometimes', 'string', 'max:36', LinkedRecordRules::tableOfSeatPlan($this)],
            // a person the caller can read (the response loads the person; see LinkedRecordRules)
            'person_id' => ['nullable', 'string', 'max:36', ...LinkedRecordRules::unlessUnchanged(
                $this->input('person_id'),
                SeatAssignment::where('record_id', (string) $this->route('assignmentId'))->value('person_id'),
                LinkedRecordRules::person(LinkedRecordRules::user($this), LinkedRecordRules::planPartition($this)))],
            'guest_name' => 'nullable|string|max:255',
            'guest_email' => 'nullable|email|max:255',
            'seat_number' => 'sometimes|integer|min:1',
            'dietary_requirements' => 'nullable|string',
            'accessibility_needs' => 'nullable|string',
            'notes' => 'nullable|string',
            // not nullable: the column is NOT NULL (default 'pending'), so a null passed validation
            // and failed at the UPDATE, a 500. The SPA never sends null (SeatAssignmentCreateInput:
            // rsvp_status?: RsvpStatus); leave the key out to keep the status. Creation still takes
            // null as 'pending' (StoreSeatAssignmentRequest, storeSeatAssignment()).
            'rsvp_status' => 'sometimes|string|in:pending,confirmed,declined,tentative',
        ];
    }
}
