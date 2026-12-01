<?php

namespace App\Http\Requests\Analytics;

use App\Domain\Analytics\Support\AnalyticsDateRange;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class AnalyticsDateRangeRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'preset' => ['nullable', 'string', Rule::in(AnalyticsDateRange::presets())],
            'from' => ['nullable', 'date_format:Y-m-d', 'required_if:preset,custom'],
            'to' => ['nullable', 'date_format:Y-m-d', 'required_if:preset,custom', 'after_or_equal:from'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:50'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            $preset = $this->input('preset', AnalyticsDateRange::PRESET_LAST_7_DAYS);
            if ($preset !== AnalyticsDateRange::PRESET_CUSTOM) {
                return;
            }

            try {
                AnalyticsDateRange::resolve([
                    'preset' => AnalyticsDateRange::PRESET_CUSTOM,
                    'from' => $this->input('from'),
                    'to' => $this->input('to'),
                ], 'Asia/Colombo');
            } catch (\InvalidArgumentException $e) {
                $validator->errors()->add('from', $e->getMessage());
            }
        });
    }

    /**
     * @return array{preset?: string|null, from?: string|null, to?: string|null}
     */
    public function dateInput(): array
    {
        return [
            'preset' => $this->input('preset'),
            'from' => $this->input('from'),
            'to' => $this->input('to'),
        ];
    }
}
