<?php

namespace App\Services;

use App\Models\Contact;
use App\Support\Localization\LocaleRegistry;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use libphonenumber\PhoneNumberFormat;
use libphonenumber\PhoneNumberUtil;
use RuntimeException;
use Throwable;

/**
 * Copies a domain's legacy FusionPBX address book (v_contacts and children)
 * into the native contact tables. Legacy tables are read-only here.
 *
 * New primary keys reuse the legacy UUIDs, so the importer is repeatable:
 * rows already present are left alone unless --refresh is requested.
 */
class LegacyContactImporter
{
    public const BATCH_SIZE = 500;

    private const FIELD_MAX_LENGTH = 255;

    /** Words in a legacy phone label that make the number a mobile number. */
    private const MOBILE_LABEL_WORDS = [
        'mobile', 'movel', 'celular', 'cel', 'cell',
        'whatsapp', 'whats', 'whatssap', 'whatsap', 'zap',
        'claro', 'vivo', 'tim', 'oi',
    ];

    private const REQUIRED_TABLES = [
        'v_domains',
        'v_contacts',
        'v_contact_phones',
        'v_contact_emails',
        'v_contact_addresses',
        'contacts',
        'contact_phones',
        'contact_emails',
        'contact_addresses',
        'organizations',
    ];

    /** Legacy tables that are reported as not imported, in display order. */
    private const NOT_IMPORTED_TABLES = [
        'v_contact_relations',
        'v_contact_urls',
        'v_contact_notes',
        'v_contact_groups',
        'v_contact_attachments',
        'v_contact_users',
        'v_contact_settings',
        'v_contact_times',
    ];

    private const CONTACT_CONTENT_FIELDS = [
        'first_name',
        'last_name',
        'title',
        'notes',
        'organization_uuid',
    ];

    private const PHONE_CONTENT_FIELDS = [
        'phoneable_type',
        'phoneable_id',
        'phone_number',
        'label',
    ];

    private const EMAIL_CONTENT_FIELDS = [
        'emailable_type',
        'emailable_id',
        'email_address',
        'label',
    ];

    private const ADDRESS_CONTENT_FIELDS = [
        'domain_uuid',
        'addressable_type',
        'addressable_id',
        'label',
        'street',
        'extended',
        'city',
        'region',
        'postal_code',
        'country_code',
    ];

    private array $stats = [];

    private string $domainUuid = '';

    private string $country = '';

    private bool $dryRun = false;

    private bool $refresh = false;

    /** @var array<string, string> Organization UUID by lower-cased name. */
    private array $organizationCache = [];

    /** @var array<string, int> */
    private array $phoneLabelCounts = [];

    /** @var array<string, int> */
    private array $phoneKeyCounts = [];

    /** @var array<string, int> */
    private array $emailKeyCounts = [];

    /** @var array<string, bool> */
    private array $nonEmptyEmailKeys = [];

    /**
     * Import one domain's legacy contacts.
     *
     * @return array<string, mixed> Report data; same report for dry-run and real runs.
     *
     * @throws RuntimeException When a precondition fails or a batch fails.
     */
    public function run(string $domain, ?string $countryOption = null, bool $dryRun = false, bool $refresh = false): array
    {
        $this->resetState();
        $this->dryRun = $dryRun;
        $this->refresh = $refresh;

        $domainInput = trim($domain);
        if ($domainInput === '') {
            throw new RuntimeException(__('The --domain option is required (domain name or UUID).'));
        }

        $this->assertRequiredTables();

        $domainRow = $this->findDomain($domainInput);
        if (! $domainRow) {
            throw new RuntimeException(__('Domain not found: :domain', ['domain' => $domainInput]));
        }
        $this->domainUuid = (string) $domainRow->domain_uuid;

        $domainCountry = $this->settingValue('country');
        $countryInput = $countryOption === null ? null : strtoupper(trim($countryOption));
        $supported = $this->supportedRegions();

        if ($countryInput !== null) {
            if ($countryInput === '' || ! in_array($countryInput, $supported, true)) {
                throw new RuntimeException(__('Unsupported country code: :country. Pass --country=XX (ISO 3166-1 alpha-2).', ['country' => $countryInput]));
            }
            $this->country = $countryInput;
            $countrySource = '--country';

            if ($domainCountry !== null) {
                $domainCountryUpper = strtoupper($domainCountry);
                if ($domainCountryUpper !== $countryInput) {
                    $this->stats['warnings'][] = __('The --country option (:country) differs from the domain setting (:setting); using :country.', [
                        'country' => $countryInput,
                        'setting' => $domainCountryUpper,
                    ]);
                }
            }
        } else {
            if ($domainCountry === null) {
                throw new RuntimeException(__('No country configured for this domain. Pass --country=XX (ISO 3166-1 alpha-2).'));
            }
            $domainCountryUpper = strtoupper($domainCountry);
            if (! in_array($domainCountryUpper, $supported, true)) {
                throw new RuntimeException(__('Unsupported country setting for this domain: :country. Pass --country=XX (ISO 3166-1 alpha-2).', ['country' => $domainCountry]));
            }
            $this->country = $domainCountryUpper;
            $countrySource = 'domain setting';
        }

        $this->stats['country'] = $this->country;
        $this->stats['country_source'] = $countrySource;
        $this->stats['mode'] = $dryRun ? 'dry-run' : ($refresh ? 'refresh' : 'real');

        $this->stats['read'] = [
            'contacts' => DB::table('v_contacts')->where('domain_uuid', $this->domainUuid)->count(),
            'phones' => DB::table('v_contact_phones')->where('domain_uuid', $this->domainUuid)->count(),
            'emails' => DB::table('v_contact_emails')->where('domain_uuid', $this->domainUuid)->count(),
            'addresses' => DB::table('v_contact_addresses')->where('domain_uuid', $this->domainUuid)->count(),
        ];

        $this->stats['phones']['orphans'] = $this->countOrphans('v_contact_phones');
        $this->stats['emails']['orphans'] = $this->countOrphans('v_contact_emails');
        $this->stats['addresses']['orphans'] = $this->countOrphans('v_contact_addresses');
        $this->stats['not_imported'] = $this->notImportedCounts();

        $this->loadNoteLabels();

        $batchNumber = 0;
        $lastContactUuid = null;

        while (true) {
            $query = DB::table('v_contacts')->where('domain_uuid', $this->domainUuid);
            if ($lastContactUuid !== null) {
                $query->where('contact_uuid', '>', $lastContactUuid);
            }

            $contacts = $query->orderBy('contact_uuid')->limit(self::BATCH_SIZE)->get();
            if ($contacts->isEmpty()) {
                break;
            }

            $batchNumber++;
            $lastContactUuid = (string) $contacts->last()->contact_uuid;
            $contactIds = $contacts->pluck('contact_uuid')->map(fn ($id) => (string) $id)->all();

            $phones = $this->childrenByContact('v_contact_phones', 'contact_phone_uuid', $contactIds);
            $emails = $this->childrenByContact('v_contact_emails', 'contact_email_uuid', $contactIds);
            $addresses = $this->childrenByContact('v_contact_addresses', 'contact_address_uuid', $contactIds);

            try {
                if ($this->dryRun) {
                    $this->processBatch($contacts, $phones, $emails, $addresses);
                } else {
                    DB::transaction(function () use ($contacts, $phones, $emails, $addresses) {
                        $this->processBatch($contacts, $phones, $emails, $addresses);
                    });
                }
            } catch (Throwable $e) {
                throw new RuntimeException(__('Batch :batch failed: :error', [
                    'batch' => $batchNumber,
                    'error' => $this->sanitizeError($e),
                ]));
            }

            if (count($contactIds) < self::BATCH_SIZE) {
                break;
            }
        }

        $this->finalizeStats();

        return $this->publicReport();
    }

    private function resetState(): void
    {
        $this->stats = [
            'country' => '',
            'country_source' => '',
            'mode' => '',
            'warnings' => [],
            'read' => ['contacts' => 0, 'phones' => 0, 'emails' => 0, 'addresses' => 0],
            'contacts' => [
                'created' => 0,
                'existing' => 0,
                'updated' => 0,
                'unchanged' => 0,
                'skipped_no_identity' => 0,
                'skipped_no_identity_uuids' => [],
                'conflicts' => 0,
                'conflict_uuids' => [],
                'notes_with_extra_fields' => 0,
                'truncated_fields' => 0,
            ],
            'organizations' => [
                'created' => 0,
                'reused' => 0,
                'linked_contacts' => 0,
            ],
            'phones' => [
                'created' => 0,
                'existing' => 0,
                'updated' => 0,
                'unchanged' => 0,
                'normalized' => 0,
                'invalid_kept' => 0,
                'empty_skipped' => 0,
                'skipped_contact' => 0,
                'orphans' => 0,
                'extensions_ignored' => 0,
                'labels' => ['work' => 0, 'mobile' => 0, 'fax' => 0],
                'repeated_numbers' => 0,
                'phones_beyond_first' => 0,
                'phones_in_repeated' => 0,
                'conflicts' => 0,
                'conflict_uuids' => [],
                'top_labels' => [],
            ],
            'emails' => [
                'created' => 0,
                'existing' => 0,
                'updated' => 0,
                'unchanged' => 0,
                'empty_skipped' => 0,
                'skipped_contact' => 0,
                'orphans' => 0,
                'invalid' => 0,
                'repeated_addresses' => 0,
                'rows_beyond_first' => 0,
                'generic_values' => false,
                'conflicts' => 0,
                'conflict_uuids' => [],
            ],
            'addresses' => [
                'created' => 0,
                'existing' => 0,
                'updated' => 0,
                'unchanged' => 0,
                'skipped' => 0,
                'skipped_contact' => 0,
                'orphans' => 0,
                'conflicts' => 0,
                'conflict_uuids' => [],
            ],
            'not_imported' => [],
            'note_labels' => [],
        ];

        $this->domainUuid = '';
        $this->country = '';
        $this->dryRun = false;
        $this->refresh = false;
        $this->organizationCache = [];
        $this->phoneLabelCounts = [];
        $this->phoneKeyCounts = [];
        $this->emailKeyCounts = [];
        $this->nonEmptyEmailKeys = [];
    }

    private function assertRequiredTables(): void
    {
        $missing = [];
        foreach (self::REQUIRED_TABLES as $table) {
            if (! Schema::hasTable($table)) {
                $missing[] = $table;
            }
        }

        if ($missing !== []) {
            throw new RuntimeException(__('Missing required tables: :tables', ['tables' => implode(', ', $missing)]));
        }
    }

    private function findDomain(string $value): ?object
    {
        $domain = DB::table('v_domains')->where('domain_name', $value)->first();
        if ($domain) {
            return $domain;
        }

        // Avoid casting a non-UUID string to PostgreSQL's uuid type.
        if (Str::isUuid($value)) {
            return DB::table('v_domains')->where('domain_uuid', $value)->first();
        }

        return null;
    }

    /**
     * Read a domain's own enabled country setting without running an import.
     * Used by --all-domains to decide whether the domain setting overrides the
     * --country fallback.
     */
    public function domainCountrySetting(string $domain): ?string
    {
        $row = $this->findDomain(trim($domain));
        if (! $row) {
            return null;
        }

        $previous = $this->domainUuid;
        $this->domainUuid = (string) $row->domain_uuid;
        try {
            return $this->settingValue('country');
        } finally {
            $this->domainUuid = $previous;
        }
    }

    /**
     * A domain's own enabled setting. The system default setting is never used
     * here: a missing per-domain country must abort instead of importing with
     * the wrong country.
     */
    private function settingValue(string $subcategory): ?string
    {
        if (! Schema::hasTable('v_domain_settings')) {
            return null;
        }

        $rows = DB::table('v_domain_settings')
            ->where('domain_uuid', $this->domainUuid)
            ->where('domain_setting_subcategory', $subcategory)
            ->get();

        foreach ($rows as $row) {
            if (! $this->isTruthy($row->domain_setting_enabled ?? null)) {
                continue;
            }
            $value = trim((string) ($row->domain_setting_value ?? ''));
            if ($value !== '') {
                return $value;
            }
        }

        return null;
    }

    /**
     * @return array<int, string>
     */
    private function supportedRegions(): array
    {
        return array_map('strtoupper', PhoneNumberUtil::getInstance()->getSupportedRegions());
    }

    private function loadNoteLabels(): void
    {
        $language = $this->settingValue('language');
        $locale = app(LocaleRegistry::class)->resolve($language);
        $previous = app()->getLocale();

        app()->setLocale($locale);
        try {
            $this->stats['note_labels'] = [
                'nickname' => __('Nickname'),
                'prefix' => __('Prefix'),
                'suffix' => __('Suffix'),
                'role' => __('Role'),
                'category' => __('Category'),
                'website' => __('Website'),
            ];
        } finally {
            app()->setLocale($previous);
        }
    }

    private function isTruthy(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }

        if (is_numeric($value)) {
            return (float) $value !== 0.0;
        }

        $normalized = strtolower(trim((string) $value));

        return in_array($normalized, ['1', 'true', 't', 'yes', 'y', 'on'], true);
    }

    private function countOrphans(string $childTable): int
    {
        return DB::table($childTable . ' as child')
            ->where('child.domain_uuid', $this->domainUuid)
            ->whereNotExists(function ($query) {
                $query->select(DB::raw(1))
                    ->from('v_contacts as parent')
                    ->whereColumn('parent.contact_uuid', 'child.contact_uuid')
                    ->where('parent.domain_uuid', $this->domainUuid);
            })
            ->count();
    }

    /**
     * @return array<string, int>
     */
    private function notImportedCounts(): array
    {
        $counts = [];
        foreach (self::NOT_IMPORTED_TABLES as $table) {
            $counts[$table] = Schema::hasTable($table)
                ? DB::table($table)->where('domain_uuid', $this->domainUuid)->count()
                : 0;
        }

        return $counts;
    }

    /**
     * @param  array<int, string>  $contactIds
     * @return array<string, array<int, object>>
     */
    private function childrenByContact(string $table, string $keyColumn, array $contactIds): array
    {
        if ($contactIds === []) {
            return [];
        }

        $rows = DB::table($table)
            ->where('domain_uuid', $this->domainUuid)
            ->whereIn('contact_uuid', $contactIds)
            ->orderBy('contact_uuid')
            ->orderBy($keyColumn)
            ->get();

        $grouped = [];
        foreach ($rows as $row) {
            $grouped[(string) $row->contact_uuid][] = $row;
        }

        return $grouped;
    }

    /**
     * @param  iterable<object>  $contacts
     * @param  array<string, array<int, object>>  $phones
     * @param  array<string, array<int, object>>  $emails
     * @param  array<string, array<int, object>>  $addresses
     */
    private function processBatch(iterable $contacts, array $phones, array $emails, array $addresses): void
    {
        foreach ($contacts as $contact) {
            $this->processContact($contact, $phones, $emails, $addresses);
        }
    }

    /**
     * @param  array<string, array<int, object>>  $phones
     * @param  array<string, array<int, object>>  $emails
     * @param  array<string, array<int, object>>  $addresses
     */
    private function processContact(object $legacy, array $phones, array $emails, array $addresses): void
    {
        $contactUuid = (string) $legacy->contact_uuid;

        $given = trim((string) ($legacy->contact_name_given ?? ''));
        $middle = trim((string) ($legacy->contact_name_middle ?? ''));
        $family = trim((string) ($legacy->contact_name_family ?? ''));
        $organizationName = trim((string) ($legacy->contact_organization ?? ''));

        if ($given === '' && $family === '' && $organizationName === '') {
            $this->stats['contacts']['skipped_no_identity']++;
            $this->stats['contacts']['skipped_no_identity_uuids'][] = $contactUuid;
            $this->countSkippedChildren($contactUuid, $phones, $emails, $addresses);
            return;
        }

        $existing = DB::table('contacts')->where('contact_uuid', $contactUuid)->first();
        if ($existing && (string) ($existing->domain_uuid ?? '') !== $this->domainUuid) {
            $this->stats['contacts']['conflicts']++;
            $this->stats['contacts']['conflict_uuids'][] = $contactUuid;
            $this->countSkippedChildren($contactUuid, $phones, $emails, $addresses);
            return;
        }

        $organizationUuid = null;
        if ($organizationName !== '') {
            $organizationName = $this->fitField($organizationName);
            $organizationUuid = $this->resolveOrganization($organizationName);
            $this->stats['organizations']['linked_contacts']++;
        }

        $firstName = $given;
        if ($middle !== '' && preg_match('/[\p{L}\p{N}]/u', $middle)) {
            $firstName = trim($given . ' ' . $middle);
        }
        $firstName = preg_replace('/\s+/u', ' ', trim($firstName));

        $firstName = $this->nullableField($firstName);
        $lastName = $this->nullableField($family);
        $title = $this->nullableField(trim((string) ($legacy->contact_title ?? '')));
        $notes = $this->buildNotes($legacy);

        $createdAt = $this->legacyDate($legacy->insert_date ?? null) ?? Carbon::now();
        $updatedAt = $this->legacyDate($legacy->update_date ?? null) ?? $createdAt;

        $mapped = [
            'contact_uuid' => $contactUuid,
            'domain_uuid' => $this->domainUuid,
            'organization_uuid' => $organizationUuid,
            'owner_user_uuid' => null,
            'first_name' => $firstName,
            'last_name' => $lastName,
            'title' => $title,
            'notes' => $notes,
            'created_at' => $createdAt,
            'updated_at' => $updatedAt,
        ];

        if (! $existing) {
            if (! $this->dryRun) {
                DB::table('contacts')->insert($mapped);
            }
            $this->stats['contacts']['created']++;
        } else {
            $this->stats['contacts']['existing']++;
            if ($this->refresh) {
                if ($this->rowDiffers($existing, $mapped, self::CONTACT_CONTENT_FIELDS)) {
                    if (! $this->dryRun) {
                        $update = array_intersect_key($mapped, array_flip(self::CONTACT_CONTENT_FIELDS));
                        $update['updated_at'] = Carbon::now();
                        DB::table('contacts')
                            ->where('contact_uuid', $contactUuid)
                            ->where('domain_uuid', $this->domainUuid)
                            ->update($update);
                    }
                    $this->stats['contacts']['updated']++;
                } else {
                    $this->stats['contacts']['unchanged']++;
                }
            }
        }

        $this->processPhones($contactUuid, $phones[$contactUuid] ?? []);
        $this->processEmails($contactUuid, $emails[$contactUuid] ?? []);
        $this->processAddresses($contactUuid, $addresses[$contactUuid] ?? []);
    }

    private function countSkippedChildren(
        string $contactUuid,
        array $phones,
        array $emails,
        array $addresses
    ): void {
        $this->stats['phones']['skipped_contact'] += count($phones[$contactUuid] ?? []);
        $this->stats['emails']['skipped_contact'] += count($emails[$contactUuid] ?? []);
        $count = count($addresses[$contactUuid] ?? []);
        $this->stats['addresses']['skipped'] += $count;
        $this->stats['addresses']['skipped_contact'] += $count;
    }

    private function nullableField(?string $value): ?string
    {
        $value = trim((string) $value);

        return $value === '' ? null : $this->fitField($value);
    }

    private function fitField(string $value, ?int $maxLength = null): string
    {
        $maxLength ??= self::FIELD_MAX_LENGTH;
        if (mb_strlen($value) > $maxLength) {
            $this->stats['contacts']['truncated_fields']++;

            return mb_substr($value, 0, $maxLength);
        }

        return $value;
    }

    private function buildNotes(object $legacy): ?string
    {
        $lines = [];

        $note = trim((string) ($legacy->contact_note ?? ''));
        if ($note !== '') {
            $lines[] = $note;
        }

        $labels = $this->stats['note_labels'];
        $extras = [
            'contact_nickname' => 'nickname',
            'contact_name_prefix' => 'prefix',
            'contact_name_suffix' => 'suffix',
            'contact_role' => 'role',
            'contact_category' => 'category',
            'contact_url' => 'website',
        ];

        $hasExtraField = false;
        foreach ($extras as $column => $labelKey) {
            $value = trim((string) ($legacy->{$column} ?? ''));
            if ($value === '') {
                continue;
            }
            $hasExtraField = true;
            $lines[] = ($labels[$labelKey] ?? $labelKey) . ': ' . $value;
        }

        if ($hasExtraField) {
            $this->stats['contacts']['notes_with_extra_fields']++;
        }

        return $lines === [] ? null : implode("\n", $lines);
    }

    private function legacyDate(mixed $value): mixed
    {
        if ($value instanceof \DateTimeInterface) {
            return $value->format('Y-m-d H:i:s');
        }

        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }

    private function resolveOrganization(string $name): string
    {
        $key = mb_strtolower($name);

        if (isset($this->organizationCache[$key])) {
            $this->stats['organizations']['reused']++;

            return $this->organizationCache[$key];
        }

        $existing = DB::table('organizations')
            ->where('domain_uuid', $this->domainUuid)
            ->whereRaw('LOWER(name) = ?', [$key])
            ->first();

        if ($existing) {
            $this->organizationCache[$key] = (string) $existing->organization_uuid;
            $this->stats['organizations']['reused']++;

            return $this->organizationCache[$key];
        }

        $uuid = (string) Str::uuid();
        if (! $this->dryRun) {
            $now = Carbon::now();
            DB::table('organizations')->insert([
                'organization_uuid' => $uuid,
                'domain_uuid' => $this->domainUuid,
                'name' => $name,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        $this->organizationCache[$key] = $uuid;
        $this->stats['organizations']['created']++;

        return $uuid;
    }

    private function rowDiffers(object $existing, array $mapped, array $fields): bool
    {
        foreach ($fields as $field) {
            $current = $existing->{$field} ?? null;
            $wanted = $mapped[$field] ?? null;

            if ($current === null && $wanted === null) {
                continue;
            }

            if ((string) $current !== (string) $wanted) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<int, object>  $rows
     */
    private function processPhones(string $contactUuid, array $rows): void
    {
        foreach ($rows as $legacy) {
            $phoneUuid = (string) ($legacy->contact_phone_uuid ?? '');
            $digits = preg_replace('/\D+/', '', (string) ($legacy->phone_number ?? ''));

            if ($digits === '') {
                $this->stats['phones']['empty_skipped']++;
                continue;
            }

            $existing = DB::table('contact_phones')->where('phone_uuid', $phoneUuid)->first();
            if ($existing && ! $this->phoneBelongsToContact($existing, $contactUuid)) {
                $this->stats['phones']['conflicts']++;
                $this->stats['phones']['conflict_uuids'][] = $phoneUuid;
                continue;
            }

            if (trim((string) ($legacy->phone_extension ?? '')) !== '') {
                $this->stats['phones']['extensions_ignored']++;
            }

            $international = false;
            $countryCodeDigits = '';
            $rawCountryCode = trim((string) ($legacy->phone_country_code ?? ''));
            if ($rawCountryCode !== '' && is_numeric($rawCountryCode)) {
                $numeric = (float) $rawCountryCode;
                if ($numeric > 0 && floor($numeric) === $numeric) {
                    $international = true;
                    $countryCodeDigits = ltrim((string) (int) $numeric, '0');
                }
            }

            $parseInput = $international
                ? '+' . $countryCodeDigits . ltrim($digits, '0')
                : $digits;

            $valid = false;
            try {
                $util = PhoneNumberUtil::getInstance();
                $number = $util->parse($parseInput, $this->country);
                $valid = $util->isValidNumber($number);
            } catch (Throwable) {
                $valid = false;
            }

            $storedNumber = $digits;
            if ($valid) {
                $formatted = formatPhoneNumber($parseInput, $this->country, PhoneNumberFormat::E164);
                if (is_string($formatted) && str_starts_with($formatted, '+')) {
                    $storedNumber = $formatted;
                } else {
                    $valid = false;
                }
            }

            if ($valid) {
                $this->stats['phones']['normalized']++;
            } else {
                $this->stats['phones']['invalid_kept']++;
            }

            $label = $this->phoneLabel($legacy);
            $this->stats['phones']['labels'][$label]++;

            $originalLabel = trim((string) ($legacy->phone_label ?? ''));
            $this->phoneLabelCounts[$originalLabel] = ($this->phoneLabelCounts[$originalLabel] ?? 0) + 1;
            $this->phoneKeyCounts[$storedNumber] = ($this->phoneKeyCounts[$storedNumber] ?? 0) + 1;

            $createdAt = $this->legacyDate($legacy->insert_date ?? null) ?? Carbon::now();
            $updatedAt = $this->legacyDate($legacy->update_date ?? null) ?? $createdAt;

            $mapped = [
                'phone_uuid' => $phoneUuid,
                'phoneable_type' => Contact::class,
                'phoneable_id' => $contactUuid,
                'phone_number' => $storedNumber,
                'label' => $label,
                'created_at' => $createdAt,
                'updated_at' => $updatedAt,
            ];

            if (! $existing) {
                if (! $this->dryRun) {
                    DB::table('contact_phones')->insert($mapped);
                }
                $this->stats['phones']['created']++;
            } else {
                $this->stats['phones']['existing']++;
                if ($this->refresh) {
                    if ($this->rowDiffers($existing, $mapped, self::PHONE_CONTENT_FIELDS)) {
                        if (! $this->dryRun) {
                            $update = array_intersect_key($mapped, array_flip(self::PHONE_CONTENT_FIELDS));
                            $update['updated_at'] = Carbon::now();
                            DB::table('contact_phones')->where('phone_uuid', $phoneUuid)->update($update);
                        }
                        $this->stats['phones']['updated']++;
                    } else {
                        $this->stats['phones']['unchanged']++;
                    }
                }
            }
        }
    }

    private function phoneBelongsToContact(object $existing, string $contactUuid): bool
    {
        return ($existing->phoneable_type ?? null) === Contact::class
            && (string) ($existing->phoneable_id ?? '') === $contactUuid;
    }

    private function phoneLabel(object $legacy): string
    {
        if ($this->isTruthy($legacy->phone_type_fax ?? null)) {
            return 'fax';
        }

        $label = Str::ascii((string) ($legacy->phone_label ?? ''));
        $words = preg_split('/[^a-z]+/', mb_strtolower($label), -1, PREG_SPLIT_NO_EMPTY);

        foreach ($words as $word) {
            if (in_array($word, self::MOBILE_LABEL_WORDS, true)) {
                return 'mobile';
            }
        }

        return 'work';
    }

    /**
     * @param  array<int, object>  $rows
     */
    private function processEmails(string $contactUuid, array $rows): void
    {
        foreach ($rows as $legacy) {
            $emailUuid = (string) ($legacy->contact_email_uuid ?? '');
            $address = trim((string) ($legacy->email_address ?? ''));

            if ($address === '') {
                $this->stats['emails']['empty_skipped']++;
                continue;
            }

            $existing = DB::table('contact_emails')->where('email_uuid', $emailUuid)->first();
            if ($existing && ! $this->emailBelongsToContact($existing, $contactUuid)) {
                $this->stats['emails']['conflicts']++;
                $this->stats['emails']['conflict_uuids'][] = $emailUuid;
                continue;
            }

            $key = mb_strtolower($address);
            $this->nonEmptyEmailKeys[$key] = true;

            if (filter_var($address, FILTER_VALIDATE_EMAIL) === false) {
                $this->stats['emails']['invalid']++;
                continue;
            }
            $this->emailKeyCounts[$key] = ($this->emailKeyCounts[$key] ?? 0) + 1;

            $createdAt = $this->legacyDate($legacy->insert_date ?? null) ?? Carbon::now();
            $updatedAt = $this->legacyDate($legacy->update_date ?? null) ?? $createdAt;

            $mapped = [
                'email_uuid' => $emailUuid,
                'emailable_type' => Contact::class,
                'emailable_id' => $contactUuid,
                'email_address' => $address,
                'label' => 'work',
                'created_at' => $createdAt,
                'updated_at' => $updatedAt,
            ];

            if (! $existing) {
                if (! $this->dryRun) {
                    DB::table('contact_emails')->insert($mapped);
                }
                $this->stats['emails']['created']++;
            } else {
                $this->stats['emails']['existing']++;
                if ($this->refresh) {
                    if ($this->rowDiffers($existing, $mapped, self::EMAIL_CONTENT_FIELDS)) {
                        if (! $this->dryRun) {
                            $update = array_intersect_key($mapped, array_flip(self::EMAIL_CONTENT_FIELDS));
                            $update['updated_at'] = Carbon::now();
                            DB::table('contact_emails')->where('email_uuid', $emailUuid)->update($update);
                        }
                        $this->stats['emails']['updated']++;
                    } else {
                        $this->stats['emails']['unchanged']++;
                    }
                }
            }
        }
    }

    private function emailBelongsToContact(object $existing, string $contactUuid): bool
    {
        return ($existing->emailable_type ?? null) === Contact::class
            && (string) ($existing->emailable_id ?? '') === $contactUuid;
    }

    /**
     * @param  array<int, object>  $rows
     */
    private function processAddresses(string $contactUuid, array $rows): void
    {
        foreach ($rows as $legacy) {
            $addressUuid = (string) ($legacy->contact_address_uuid ?? '');

            $street = trim((string) ($legacy->address_street ?? ''));
            $extended = trim((string) ($legacy->address_extended ?? ''));
            $community = trim((string) ($legacy->address_community ?? ''));
            $city = trim((string) ($legacy->address_locality ?? ''));
            $region = trim((string) ($legacy->address_region ?? ''));
            $postalCode = trim((string) ($legacy->address_postal_code ?? ''));
            $addressCountry = trim((string) ($legacy->address_country ?? ''));

            if ($street === '' && $extended === '' && $community === ''
                && $city === '' && $region === '' && $postalCode === '' && $addressCountry === '') {
                $this->stats['addresses']['skipped']++;
                continue;
            }

            $existing = DB::table('contact_addresses')->where('address_uuid', $addressUuid)->first();
            if ($existing && ! $this->addressBelongsToContact($existing, $contactUuid)) {
                $this->stats['addresses']['conflicts']++;
                $this->stats['addresses']['conflict_uuids'][] = $addressUuid;
                continue;
            }

            $extendedParts = array_values(array_filter([$extended, $community], fn ($part) => $part !== ''));
            $countryCode = preg_match('/^[A-Za-z]{2}$/', $addressCountry)
                ? strtoupper($addressCountry)
                : $this->country;

            $createdAt = $this->legacyDate($legacy->insert_date ?? null) ?? Carbon::now();
            $updatedAt = $this->legacyDate($legacy->update_date ?? null) ?? $createdAt;

            $mapped = [
                'address_uuid' => $addressUuid,
                'domain_uuid' => $this->domainUuid,
                'addressable_type' => Contact::class,
                'addressable_id' => $contactUuid,
                'label' => 'main',
                'street' => $street === '' ? null : $street,
                'extended' => $extendedParts === [] ? null : implode(', ', $extendedParts),
                'city' => $city === '' ? null : $city,
                'region' => $region === '' ? null : $region,
                'postal_code' => $postalCode === '' ? null : $postalCode,
                'country_code' => $countryCode,
                'created_at' => $createdAt,
                'updated_at' => $updatedAt,
            ];

            if (! $existing) {
                if (! $this->dryRun) {
                    DB::table('contact_addresses')->insert($mapped);
                }
                $this->stats['addresses']['created']++;
            } else {
                $this->stats['addresses']['existing']++;
                if ($this->refresh) {
                    if ($this->rowDiffers($existing, $mapped, self::ADDRESS_CONTENT_FIELDS)) {
                        if (! $this->dryRun) {
                            $update = array_intersect_key($mapped, array_flip(self::ADDRESS_CONTENT_FIELDS));
                            $update['updated_at'] = Carbon::now();
                            DB::table('contact_addresses')->where('address_uuid', $addressUuid)->update($update);
                        }
                        $this->stats['addresses']['updated']++;
                    } else {
                        $this->stats['addresses']['unchanged']++;
                    }
                }
            }
        }
    }

    private function addressBelongsToContact(object $existing, string $contactUuid): bool
    {
        return (string) ($existing->domain_uuid ?? '') === $this->domainUuid
            && ($existing->addressable_type ?? null) === Contact::class
            && (string) ($existing->addressable_id ?? '') === $contactUuid;
    }

    private function finalizeStats(): void
    {
        $repeatedNumbers = 0;
        $beyondFirst = 0;
        $involved = 0;
        foreach ($this->phoneKeyCounts as $count) {
            if ($count > 1) {
                $repeatedNumbers++;
                $beyondFirst += $count - 1;
                $involved += $count;
            }
        }
        $this->stats['phones']['repeated_numbers'] = $repeatedNumbers;
        $this->stats['phones']['phones_beyond_first'] = $beyondFirst;
        $this->stats['phones']['phones_in_repeated'] = $involved;

        $repeatedEmails = 0;
        $emailRowsBeyondFirst = 0;
        foreach ($this->emailKeyCounts as $count) {
            if ($count > 1) {
                $repeatedEmails++;
                $emailRowsBeyondFirst += $count - 1;
            }
        }
        $this->stats['emails']['repeated_addresses'] = $repeatedEmails;
        $this->stats['emails']['rows_beyond_first'] = $emailRowsBeyondFirst;
        $this->stats['emails']['generic_values'] = count($this->nonEmptyEmailKeys) === 1;

        $labels = [];
        foreach ($this->phoneLabelCounts as $label => $count) {
            $labels[] = ['label' => (string) $label, 'count' => $count];
        }
        usort($labels, function (array $a, array $b) {
            return $b['count'] <=> $a['count'] ?: strcmp($a['label'], $b['label']);
        });
        $this->stats['phones']['top_labels'] = array_slice($labels, 0, 10);
    }

    /**
     * @return array<string, mixed>
     */
    private function publicReport(): array
    {
        $report = $this->stats;
        unset($report['note_labels']);

        return $report;
    }

    private function sanitizeError(Throwable $e): string
    {
        $message = $e->getMessage();
        $message = preg_replace('/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i', '[redacted email]', $message);
        $message = preg_replace('/\+?\d{7,}/', '[redacted number]', $message);
        $message = preg_replace('/\s+/', ' ', (string) $message);

        return Str::limit(trim((string) $message), 500);
    }
}
