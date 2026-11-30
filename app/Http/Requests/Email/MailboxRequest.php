<?php

namespace App\Http\Requests\Email;

use App\Services\Email\EmailManagementSettings;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

class MailboxRequest extends FormRequest
{
    public function authorize(): bool
    {
        return app(EmailManagementSettings::class)->enabled() && Gate::allows('manage-email-mailboxes');
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('local_part'))) {
            $this->merge(['local_part' => strtolower(trim((string) $this->input('local_part')))]);
        }
        if (is_string($this->input('domain'))) {
            $this->merge(['domain' => strtolower(trim((string) $this->input('domain')))]);
        }
    }

    public function rules(): array
    {
        $creating = $this->isMethod('post');

        return [
            'name' => ['required', 'string', 'max:255'],
            'local_part' => [$creating ? 'required' : 'prohibited', 'string', 'max:64', 'regex:/^[a-z0-9](?:[a-z0-9._-]*[a-z0-9])?$/', 'not_regex:/\.\./'],
            'domain' => [$creating ? 'required' : 'prohibited', 'string', Rule::in(app(EmailManagementSettings::class)->domains())],
            'quota_mb' => ['required', 'integer', $creating ? 'min:1' : 'min:0', 'max:'.($creating ? app(EmailManagementSettings::class)->values()['max_quota_mb'] : 1048576)],
            'active' => ['required', 'integer', Rule::in([0, 1, 2])],
            'password' => [$creating ? 'required' : 'nullable', 'string', 'max:128', 'confirmed', Password::min(12)->mixedCase()->numbers()->symbols()],
            'force_pw_update' => ['sometimes', 'boolean'],
        ];
    }

    public function attributes(): array
    {
        return ['local_part' => 'email username', 'quota_mb' => 'storage allowance'];
    }

    protected function failedValidation(Validator $validator): void
    {
        throw new HttpResponseException(redirect()->back()->withErrors($validator)->withInput($this->except(['password', 'password_confirmation', 'api_key'])));
    }
}
