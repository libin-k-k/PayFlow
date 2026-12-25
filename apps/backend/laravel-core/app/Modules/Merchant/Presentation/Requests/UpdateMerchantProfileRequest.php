<?php

namespace App\Modules\Merchant\Presentation\Requests;

use Illuminate\Foundation\Http\FormRequest;

class UpdateMerchantProfileRequest extends FormRequest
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
            'business_name' => ['required', 'string', 'min:2', 'max:160'],
            'email' => ['required', 'email', 'max:160'],
        ];
    }
}
