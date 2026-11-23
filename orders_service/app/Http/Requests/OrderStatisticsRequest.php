<?php

namespace App\Http\Requests;

use App\Statistics\Period;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** Period and filter of the order statistics. Both are optional. */
class OrderStatisticsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'period' => ['nullable', Rule::enum(Period::class)],
            'exclude_load_tests' => ['nullable', 'boolean'],
        ];
    }

    public function period(): Period
    {
        return Period::from($this->validated('period') ?? Period::All->value);
    }
}
