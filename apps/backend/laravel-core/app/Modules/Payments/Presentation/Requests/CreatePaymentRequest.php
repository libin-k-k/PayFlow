<?php

namespace App\Modules\Payments\Presentation\Requests;

use Illuminate\Foundation\Http\FormRequest;

class CreatePaymentRequest extends FormRequest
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
            'order_id' => ['required', 'string', 'max:36'],
            'payment_method' => ['required', 'string', 'in:CARD,UPI,NETBANKING,WALLET'],
            'provider_name' => ['required', 'string', 'min:2', 'max:48'],
        ];
    }
}
