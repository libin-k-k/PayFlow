<?php

namespace App\Modules\Reconciliation\Presentation\Requests;

use Illuminate\Foundation\Http\FormRequest;

class RunReconciliationRequest extends FormRequest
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
            'provider_name' => ['required', 'string', 'min:2', 'max:48'],
            'records' => ['required', 'array'],
            'records.*.provider_reference' => ['required', 'string', 'max:100'],
            'records.*.amount_minor' => ['required', 'integer', 'min:1'],
            'records.*.status' => ['required', 'string', 'max:32'],
        ];
    }
}
