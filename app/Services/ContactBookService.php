<?php

namespace App\Services;

use App\Models\Contact;
use App\Models\DomainSettings;
use App\Models\Organization;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use libphonenumber\NumberParseException;
use libphonenumber\PhoneNumberFormat;
use libphonenumber\PhoneNumberUtil;

class ContactBookService
{
    /** @var array<string, string|null> */
    private array $countryCache = [];

    /**
     * Store/extract phone numbers using the domain's own country setting.
     * The system default country setting is deliberately ignored so a new
     * tenant is not silently treated as US.
     */
    public function countryForDomain(?string $domainUuid): ?string
    {
        if (! $domainUuid) {
            return null;
        }

        if (! array_key_exists($domainUuid, $this->countryCache)) {
            $country = DomainSettings::query()
                ->where('domain_uuid', $domainUuid)
                ->where('domain_setting_subcategory', 'country')
                ->where('domain_setting_enabled', 'true')
                ->value('domain_setting_value');

            $country = strtoupper(trim((string) $country));
            $this->countryCache[$domainUuid] = $country !== '' ? $country : null;
        }

        return $this->countryCache[$domainUuid];
    }

    public function normalizePhoneNumber(?string $phoneNumber, ?string $domainUuid = null): string
    {
        $phoneNumber = trim((string) $phoneNumber);

        if ($phoneNumber === '') {
            return '';
        }

        $hasPlus = str_starts_with($phoneNumber, '+');
        $country = $this->countryForDomain($domainUuid ?: session('domain_uuid'));

        if ($country !== null) {
            $util = PhoneNumberUtil::getInstance();

            try {
                $parsed = $util->parse($phoneNumber, $country);

                if ($util->isValidNumber($parsed)) {
                    return $util->format($parsed, PhoneNumberFormat::E164);
                }
            } catch (NumberParseException) {
                // Fall back to keeping the typed digits below.
            }
        }

        $digits = preg_replace('/\D+/', '', $phoneNumber);

        return $hasPlus ? '+' . $digits : $digits;
    }

    public function formatPhoneNumber(?string $phoneNumber, ?string $domainUuid = null): string
    {
        $phoneNumber = trim((string) $phoneNumber);

        if ($phoneNumber === '') {
            return '';
        }

        $country = $this->countryForDomain($domainUuid ?: session('domain_uuid'));

        // Without a country of its own, plain typed digits are shown as stored;
        // explicit international numbers can still be formatted by libphonenumber.
        if ($country === null && ! str_starts_with($phoneNumber, '+')) {
            return $phoneNumber;
        }

        return (string) (formatPhoneNumber(
            $phoneNumber,
            $country ?? PhoneNumberUtil::UNKNOWN_REGION,
            PhoneNumberFormat::NATIONAL
        ) ?: $phoneNumber);
    }

    public function save(array $data, ?Contact $contact = null): Contact
    {
        return DB::transaction(function () use ($data, $contact) {
            $domainUuid = session('domain_uuid');
            $userUuid = auth()->id();
            $contact ??= new Contact();
            $isNew = ! $contact->exists;

            $organizationUuid = $this->resolveOrganization($data, $domainUuid);

            $attributes = [
                'first_name' => $this->blankToNull($data['first_name'] ?? null),
                'last_name' => $this->blankToNull($data['last_name'] ?? null),
                'title' => $this->blankToNull($data['title'] ?? null),
                'department' => $this->blankToNull($data['department'] ?? null),
                'notes' => $this->blankToNull($data['notes'] ?? null),
                'organization_uuid' => $organizationUuid,
            ];

            if ($isNew) {
                $attributes['domain_uuid'] = $domainUuid;
                $attributes['owner_user_uuid'] = ($data['visibility'] ?? 'shared') === 'private' ? $userUuid : null;
            } elseif (array_key_exists('visibility', $data) && $data['visibility'] !== null) {
                $attributes['owner_user_uuid'] = $data['visibility'] === 'private' ? $userUuid : null;
            }

            $contact->fill($attributes)->save();

            $this->syncPhones($contact, $data['phones'] ?? [], $domainUuid);
            $this->syncEmails($contact, $data['emails'] ?? []);

            return $contact;
        });
    }

    public function delete(Collection $contacts): int
    {
        $deleted = 0;

        DB::transaction(function () use ($contacts, &$deleted) {
            foreach ($contacts as $contact) {
                if ($contact->delete()) {
                    $deleted++;
                }
            }
        });

        return $deleted;
    }

    private function resolveOrganization(array $data, string $domainUuid): ?string
    {
        $organizationUuid = $data['organization_uuid'] ?? null;
        $organizationName = trim((string) ($data['organization_name'] ?? ''));

        if ($organizationUuid) {
            $organization = Organization::query()
                ->where('domain_uuid', $domainUuid)
                ->where('organization_uuid', $organizationUuid)
                ->first();

            if (! $organization) {
                throw ValidationException::withMessages([
                    'organization_uuid' => [__('Company not found.')],
                ]);
            }

            return $organization->organization_uuid;
        }

        if ($organizationName === '') {
            return null;
        }

        $organization = Organization::query()
            ->where('domain_uuid', $domainUuid)
            ->whereRaw('LOWER(name) = ?', [mb_strtolower($organizationName)])
            ->first();

        $organization ??= Organization::create([
            'domain_uuid' => $domainUuid,
            'name' => $organizationName,
        ]);

        return $organization->organization_uuid;
    }

    private function syncPhones(Contact $contact, array $phones, string $domainUuid): void
    {
        $existing = $contact->phones()->get()->keyBy('phone_uuid');
        $kept = [];

        foreach ($phones as $phone) {
            if (! is_array($phone)) {
                continue;
            }

            $number = $this->normalizePhoneNumber($phone['phone_number'] ?? '', $domainUuid);

            if ($number === '') {
                continue;
            }

            $label = trim((string) ($phone['label'] ?? ''));
            $label = $label === '' ? 'work' : $label;
            $phoneUuid = $phone['phone_uuid'] ?? null;

            if ($phoneUuid && $existing->has($phoneUuid)) {
                $model = $existing->get($phoneUuid);
                $model->fill([
                    'phone_number' => $number,
                    'label' => $label,
                ])->save();
                $kept[] = $phoneUuid;

                continue;
            }

            $model = $contact->phones()->create([
                'phone_number' => $number,
                'label' => $label,
            ]);
            $kept[] = $model->phone_uuid;
        }

        if ($kept === []) {
            $contact->phones()->delete();
        } else {
            $contact->phones()->whereNotIn('phone_uuid', $kept)->delete();
        }
    }

    private function syncEmails(Contact $contact, array $emails): void
    {
        $existing = $contact->emails()->get()->keyBy('email_uuid');
        $kept = [];

        foreach ($emails as $email) {
            if (! is_array($email)) {
                continue;
            }

            $address = trim((string) ($email['email_address'] ?? ''));

            if ($address === '') {
                continue;
            }

            $label = trim((string) ($email['label'] ?? ''));
            $label = $label === '' ? 'work' : $label;
            $emailUuid = $email['email_uuid'] ?? null;

            if ($emailUuid && $existing->has($emailUuid)) {
                $model = $existing->get($emailUuid);
                $model->fill([
                    'email_address' => $address,
                    'label' => $label,
                ])->save();
                $kept[] = $emailUuid;

                continue;
            }

            $model = $contact->emails()->create([
                'email_address' => $address,
                'label' => $label,
            ]);
            $kept[] = $model->email_uuid;
        }

        if ($kept === []) {
            $contact->emails()->delete();
        } else {
            $contact->emails()->whereNotIn('email_uuid', $kept)->delete();
        }
    }

    private function blankToNull(mixed $value): ?string
    {
        $value = trim((string) ($value ?? ''));

        return $value === '' ? null : $value;
    }
}
