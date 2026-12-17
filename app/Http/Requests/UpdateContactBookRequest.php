<?php

namespace App\Http\Requests;

use App\Models\Contact;
use App\Models\Organization;
use App\Services\ContactBookService;
use App\Support\Localization\ValidationMessages;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;

class UpdateContactBookRequest extends FormRequest
{
    public function authorize(): bool
    {
        if (! Auth::check() || ! userCheckPermission('contact_view') || ! userCheckPermission('contact_edit')) {
            return false;
        }

        $contactUuid = $this->route('contact');
        abort_unless($contactUuid, 404);

        Contact::visibleToUser(session('domain_uuid'), (string) auth()->id())
            ->where('contact_uuid', $contactUuid)
            ->firstOrFail();

        return true;
    }

    public function rules(): array
    {
        return [
            'first_name' => ['nullable', 'string', 'max:255'],
            'last_name' => ['nullable', 'string', 'max:255'],
            'organization_uuid' => ['nullable', 'uuid'],
            'organization_name' => ['nullable', 'string', 'max:255'],
            'title' => ['nullable', 'string', 'max:255'],
            'department' => ['nullable', 'string', 'max:255'],
            'notes' => ['nullable', 'string'],
            'visibility' => ['nullable', Rule::in(['shared', 'private'])],
            'phones' => ['nullable', 'array', 'max:10'],
            'phones.*.phone_uuid' => ['nullable', 'uuid'],
            'phones.*.phone_number' => ['required', 'string', 'max:255'],
            'phones.*.label' => ['nullable', 'string', 'max:50'],
            'emails' => ['nullable', 'array', 'max:10'],
            'emails.*.email_uuid' => ['nullable', 'uuid'],
            'emails.*.email_address' => ['required', 'email', 'max:255'],
            'emails.*.label' => ['nullable', 'string', 'max:50'],
        ];
    }

    public function messages(): array
    {
        return ValidationMessages::common();
    }

    public function attributes(): array
    {
        return [
            'first_name' => __('First name'),
            'last_name' => __('Last name'),
            'organization_uuid' => __('Company'),
            'organization_name' => __('Company'),
            'title' => __('Job title'),
            'department' => __('Department'),
            'notes' => __('Notes'),
            'visibility' => __('Visibility'),
            'phones' => __('Phones'),
            'phones.*.phone_number' => __('Phone number'),
            'phones.*.label' => __('Label'),
            'emails' => __('Emails'),
            'emails.*.email_address' => __('Email'),
            'emails.*.label' => __('Label'),
        ];
    }

    public function withValidator($validator): void
    {
        $validator->after(function ($validator) {
            $firstName = trim((string) $this->input('first_name', ''));
            $lastName = trim((string) $this->input('last_name', ''));
            $organizationUuid = $this->input('organization_uuid');
            $organizationName = trim((string) $this->input('organization_name', ''));

            if ($firstName === '' && $lastName === '' && ! $organizationUuid && $organizationName === '') {
                $validator->errors()->add(
                    'first_name',
                    __('A contact requires a first name, last name, or company.')
                );
            }

            if ($organizationUuid && ! Organization::query()
                ->where('domain_uuid', session('domain_uuid'))
                ->where('organization_uuid', $organizationUuid)
                ->exists()) {
                $validator->errors()->add('organization_uuid', __('Company not found.'));
            }

            $this->validateUniquePhoneNumbers($validator);
        });
    }

    protected function validateUniquePhoneNumbers($validator): void
    {
        $phones = $this->input('phones', []);

        if (! is_array($phones)) {
            return;
        }

        $service = app(ContactBookService::class);
        $domainUuid = session('domain_uuid');
        $seen = [];

        foreach ($phones as $index => $phone) {
            if (! is_array($phone)) {
                continue;
            }

            $raw = trim((string) ($phone['phone_number'] ?? ''));

            if ($raw === '') {
                continue;
            }

            $normalized = $service->normalizePhoneNumber($raw, $domainUuid);

            if ($normalized === '' || $normalized === '+') {
                $validator->errors()->add(
                    'phones.' . $index . '.phone_number',
                    __('The :attribute field is required.', ['attribute' => __('Phone number')])
                );

                continue;
            }

            if (isset($seen[$normalized])) {
                $validator->errors()->add(
                    'phones.' . $index . '.phone_number',
                    __('Duplicate phone number.')
                );

                continue;
            }

            $seen[$normalized] = true;
        }
    }
}
