<?php

namespace NewSolari\EventPlanning\Requests;

use Illuminate\Foundation\Http\FormRequest;
use NewSolari\EventPlanning\Models\SeatPlan;

class UpdateSeatPlanRequest extends FormRequest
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
            'name' => 'sometimes|string|max:255',
            'description' => 'nullable|string',
            'layout_type' => 'nullable|string|in:banquet,theater,classroom,conference,custom',
            'canvas_state' => 'nullable|array',
            // a file the caller can read (showSeatPlan returns the file row; see LinkedRecordRules)
            'floor_plan_image_id' => ['nullable', 'string', 'max:36', ...LinkedRecordRules::unlessUnchanged(
                $this->input('floor_plan_image_id'),
                SeatPlan::where('record_id', (string) $this->route('planId'))->value('floor_plan_image_id'),
                LinkedRecordRules::file(LinkedRecordRules::user($this), LinkedRecordRules::planPartition($this)))],
        ];
    }
}
