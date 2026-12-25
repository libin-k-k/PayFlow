<?php

namespace App\Modules\Platform\Presentation\Requests;

use Illuminate\Foundation\Http\FormRequest;

class EvaluateRiskRequest extends FormRequest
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
            'merchant_id' => ['required', 'string', 'max:36'],
            'amount_minor' => ['required', 'integer', 'min:1', 'max:999999999999'],
            'currency' => ['required', 'string', 'size:3'],
            'ip_address' => ['nullable', 'ip'],
            'customer_email' => ['nullable', 'email', 'max:160'],
        ];
    }
}
