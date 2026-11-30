<?php

namespace App\Http\Requests\Email;

use App\Services\Email\EmailManagementSettings;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;

class ConnectionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->isSystemUser() ?? false;
    }

    protected function prepareForValidation(): void
    {
        $domains = $this->input('domains', '');
        $this->merge(['domains' => is_string($domains) ? array_values(array_filter(preg_split('/[\s,]+/', strtolower(trim($domains))))) : $domains]);
    }

    public function rules(): array
    {
        return [
            'enabled' => ['required', 'boolean'],
            'url' => ['nullable', 'string', 'max:255', function ($attribute, $value, $fail) {
                if ($value && ! app(EmailManagementSettings::class)->validUrl($value)) {
                    $fail('Use an HTTPS server address without a path, query, or embedded credentials.');
                }
            }],
            'api_key' => ['nullable', 'string', 'min:16', 'max:255', 'regex:/^[A-Za-z0-9_-]+$/'],
            'domains' => ['array', 'max:10'],
            'domains.*' => ['required', 'string', 'max:253', 'regex:/^(?:[a-z0-9](?:[a-z0-9-]*[a-z0-9])?\.)+[a-z]{2,63}$/'],
            'default_quota_mb' => ['required', 'integer', 'min:1', 'lte:max_quota_mb'],
            'max_quota_mb' => ['required', 'integer', 'min:1', 'max:1048576'],
        ];
    }

    protected function failedValidation(Validator $validator): void
    {
        throw new HttpResponseException(redirect()->back()->withErrors($validator)->withInput($this->except(['api_key'])));
    }
}
