<?php

namespace App\Modules\Merchant\Presentation\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class UpsertWebhookEndpointRequest extends FormRequest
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
            'url' => ['required', 'string', 'max:500', 'url'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $url = (string) $this->input('url');
            $parts = parse_url($url);
            if (! is_array($parts) || isset($parts['user']) || isset($parts['pass'])) {
                $validator->errors()->add('url', 'The webhook URL must not include credentials.');

                return;
            }

            $scheme = strtolower((string) ($parts['scheme'] ?? ''));
            $allowHttp = ! app()->environment('production');
            if ($scheme !== 'https' && ! ($allowHttp && $scheme === 'http')) {
                $validator->errors()->add('url', 'The webhook URL must use HTTPS.');
            }
        });
    }
}
