<?php

namespace App\Http\Requests;

use App\Enums\OrderStatus;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** Page and filters of the list of all orders. Every parameter is optional. */
class ListOrdersRequest extends FormRequest
{
    public const PAGE_SIZES = [5, 10, 20, 50, 100];

    public const DEFAULT_PAGE_SIZE = 20;

    /** The customer email of every order the load test creates (web_service/load_test.py). */
    public const LOAD_TEST_EMAIL = 'load@example.com';

    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'page' => ['nullable', 'integer', 'min:1', 'max:1000000'],
            'per_page' => ['nullable', 'integer', Rule::in(self::PAGE_SIZES)],
            'order_id' => ['nullable', 'string', 'max:36'],
            'customer_name' => ['nullable', 'string', 'max:255'],
            'customer_email' => ['nullable', 'string', 'max:255'],
            'status' => ['nullable', Rule::enum(OrderStatus::class)],
            'total_min' => ['nullable', 'numeric', 'min:0', 'max:1000000000'],
            'total_max' => ['nullable', 'numeric', 'min:0', 'max:1000000000'],
            'created_from' => ['nullable', 'date'],
            'created_to' => ['nullable', 'date'],
            'exclude_load_tests' => ['nullable', 'boolean'],
        ];
    }
}
