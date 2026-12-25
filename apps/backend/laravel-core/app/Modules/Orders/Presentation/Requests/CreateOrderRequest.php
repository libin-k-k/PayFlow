<?php

namespace App\Modules\Orders\Presentation\Requests;

use Illuminate\Foundation\Http\FormRequest;

class CreateOrderRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return [
            'merchant_order_id' => ['required', 'string', 'min:2', 'max:100'],
            'amount_minor' => ['required', 'integer', 'min:100'],
            'currency' => ['required', 'string', 'size:3'],
            'customer_email' => ['nullable', 'email', 'max:160'],
            'description' => ['nullable', 'string', 'max:255'],
        ];
    }
}
