<?php

namespace App\Http\Requests;

use App\Statistics\Period;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** Period of the payment statistics. Optional. */
class PaymentStatisticsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['period' => ['nullable', Rule::enum(Period::class)]];
    }

    public function period(): Period
    {
        return Period::from($this->validated('period') ?? Period::All->value);
    }
}
