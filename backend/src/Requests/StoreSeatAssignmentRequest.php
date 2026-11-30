<?php

namespace NewSolari\EventPlanning\Requests;

use Illuminate\Foundation\Http\FormRequest;

class StoreSeatAssignmentRequest extends FormRequest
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
            'seat_table_id' => ['required', 'string', 'max:36', LinkedRecordRules::tableOfSeatPlan($this)],
            // a person the caller can read (the response loads the person; see LinkedRecordRules)
            'person_id' => ['nullable', 'string', 'max:36',
                LinkedRecordRules::person(LinkedRecordRules::user($this), LinkedRecordRules::planPartition($this))],
            'guest_name' => 'nullable|string|max:255|required_without:person_id',
            'guest_email' => 'nullable|email|max:255',
            'seat_number' => 'required|integer|min:1',
            'dietary_requirements' => 'nullable|string',
            'accessibility_needs' => 'nullable|string',
            'notes' => 'nullable|string',
            'rsvp_status' => 'nullable|string|in:pending,confirmed,declined,tentative',
        ];
    }

    public function messages(): array
    {
        return [
            'guest_name.required_without' => 'Either a person must be selected or a guest name must be provided.',
        ];
    }
}
