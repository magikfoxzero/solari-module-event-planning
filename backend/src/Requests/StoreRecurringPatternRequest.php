<?php

namespace NewSolari\EventPlanning\Requests;

use NewSolari\Core\Http\Requests\BaseApiFormRequest;

class StoreRecurringPatternRequest extends BaseApiFormRequest
{
    /** The hours an occurrence of a pattern may last (event_template.duration_hours); the generator refuses a stored duration outside them. */
    public const DURATION_HOURS_MIN = 0.5;

    public const DURATION_HOURS_MAX = 24;

    /**
     * The shape of event_template: the keys the pattern expansion reads, with their types
     * (EventInstanceGeneratorService::buildEventInstance()/createEventFromPattern(), and
     * CalendarService::formatRecurringEvent() for color), and no other key. The template is
     * stored whole (a JSON column) and the SPA resends it on edit, so an unknown key or a wrong
     * type was kept for good: updateRecurringPattern() took any array ('nullable|array'), and
     * here only the listed keys were checked. A title that is not text broke every expansion
     * (str_replace on it), a start_time Carbon cannot parse threw on generate.
     * Shared by store and EventPlanningController::updateRecurringPattern().
     *
     * @var array<string, string|list<string>>
     */
    public const EVENT_TEMPLATE_RULES = [
        'event_template' => 'nullable|array:title,description,start_time,end_time,duration_hours,event_type,location,color,tags',
        'event_template.title' => 'nullable|string|max:255',
        'event_template.description' => 'nullable|string',
        'event_template.start_time' => 'nullable|date_format:H:i',
        'event_template.end_time' => 'nullable|date_format:H:i',
        'event_template.duration_hours' => 'nullable|numeric|min:'.self::DURATION_HOURS_MIN.'|max:'.self::DURATION_HOURS_MAX,
        'event_template.event_type' => 'nullable|string|max:50',
        'event_template.location' => 'nullable|string|max:255',
        // a CSS colour the calendar paints the occurrences with ('#8b5cf6')
        'event_template.color' => ['nullable', 'string', 'max:7', 'regex:/^#[0-9A-Fa-f]{3}([0-9A-Fa-f]{3})?$/'],
        'event_template.tags' => 'nullable|string',
    ];

    /** @var array<string, string> */
    public const EVENT_TEMPLATE_MESSAGES = [
        'event_template.array' => 'The event template must be an object with only these keys: title, description, start_time, end_time, duration_hours, event_type, location, color, tags.',
        'event_template.color.regex' => 'The event template color must be a hex colour such as #3b82f6.',
    ];

    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, string|list<string>>
     */
    public function rules(): array
    {
        return [
            'name' => 'required|string|max:255',
            'recurrence_type' => 'required|string|in:none,daily,weekly,monthly,yearly,custom',
            'interval_value' => 'integer|min:1|max:365',
            'days_of_week' => 'nullable|array',
            'days_of_week.*' => 'integer|min:0|max:6',
            'day_of_month' => \NewSolari\EventPlanning\Models\RecurringEventPattern::DAY_OF_MONTH_RULE, // never with a week_of_month
            'week_of_month' => \NewSolari\EventPlanning\Models\RecurringEventPattern::WEEK_OF_MONTH_RULE, // 1-5, -1: the last
            'month_of_year' => 'nullable|integer|min:1|max:12',
            // 'YYYY-MM-DD' only: a number passes `date` and the model stores it as 1970 (2026-11-29)
            'start_date' => 'required|date|date_format:Y-m-d',
            'end_date' => 'nullable|date|date_format:Y-m-d|after_or_equal:start_date',
            'max_occurrences' => 'nullable|integer|min:1|max:365',
            ...self::EVENT_TEMPLATE_RULES,
        ];
    }

    /**
     * Get custom messages for validator errors.
     */
    public function messages(): array
    {
        return [
            'recurrence_type.in' => 'Recurrence type must be one of: none, daily, weekly, monthly, yearly, custom',
            'days_of_week.*.min' => 'Day of week must be between 0 (Sunday) and 6 (Saturday)',
            'days_of_week.*.max' => 'Day of week must be between 0 (Sunday) and 6 (Saturday)',
            'end_date.after_or_equal' => 'End date must be on or after the start date',
            'day_of_month.prohibits' => \NewSolari\EventPlanning\Models\RecurringEventPattern::DAY_AND_WEEK_OF_MONTH_MESSAGE,
            ...self::EVENT_TEMPLATE_MESSAGES,
        ];
    }
}
