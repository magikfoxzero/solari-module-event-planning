<?php

namespace NewSolari\EventPlanning\Requests;

use Illuminate\Foundation\Http\FormRequest;

class StoreSeatPlanRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, string|list<string|\Illuminate\Contracts\Validation\ValidationRule>>
     */
    public function rules(): array
    {
        return [
            'name' => 'required|string|max:255',
            'description' => 'nullable|string',
            'layout_type' => 'nullable|string|in:banquet,theater,classroom,conference,custom',
            'canvas_state' => 'nullable|array',
            // a file the caller can read (showSeatPlan returns the file row; see LinkedRecordRules)
            'floor_plan_image_id' => ['nullable', 'string', 'max:36',
                LinkedRecordRules::file(LinkedRecordRules::user($this), LinkedRecordRules::planPartition($this))],
        ];
    }
}
