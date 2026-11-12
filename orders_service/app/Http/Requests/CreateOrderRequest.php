<?php

namespace App\Http\Requests;

use App\Data\CreateOrderData;
use App\Data\ProductLine;
use App\Support\Money;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class CreateOrderRequest extends FormRequest
{
    public function rules(): array
    {
        $price = ['required', 'numeric', 'decimal:0,2', 'min:0', 'max:1000000'];

        return [
            'customer_name' => ['required', 'string', 'max:255'],
            'customer_email' => ['required', 'email', 'max:255'],
            'products' => ['required', 'array', 'list', 'min:1', 'max:100'],
            'products.*.product' => ['required', 'string', 'max:255'],
            'products.*.count' => ['required', 'integer', 'min:1', 'max:1000'],
            'products.*.unit_price' => $price,
            'delivery_price' => $price,
            'total_price' => $price,
        ];
    }

    /** The client's total must equal the sum of the lines plus delivery. */
    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            $expected = Money::toCents($this->input('delivery_price'));
            foreach ($this->input('products') as $line) {
                $expected += (int) $line['count'] * Money::toCents($line['unit_price']);
            }

            if ($expected !== Money::toCents($this->input('total_price'))) {
                $validator->errors()->add(
                    'total_price',
                    sprintf('The total price must be %.2f.', Money::fromCents($expected)),
                );
            }
        }];
    }

    public function toData(): CreateOrderData
    {
        $input = $this->validated();

        return new CreateOrderData(
            $input['customer_name'],
            $input['customer_email'],
            array_map(
                fn (array $line) => new ProductLine(
                    $line['product'],
                    (int) $line['count'],
                    Money::toCents($line['unit_price']),
                ),
                $input['products'],
            ),
            Money::toCents($input['delivery_price']),
            Money::toCents($input['total_price']),
        );
    }
}
