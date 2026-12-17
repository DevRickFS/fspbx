<?php

namespace Tests\Unit;

use App\Models\Contact;
use App\Services\LegacyContactImporter;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

class ImportLegacyContactsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
            'logging.default' => 'null',
        ]);
        DB::purge('sqlite');
        DB::reconnect('sqlite');

        $this->createSchema();
    }

    protected function tearDown(): void
    {
        DB::purge('sqlite');
        parent::tearDown();
    }

    private function createSchema(): void
    {
        Schema::create('v_domains', function (Blueprint $table) {
            $table->uuid('domain_uuid')->primary();
            $table->string('domain_name')->nullable();
        });

        Schema::create('v_domain_settings', function (Blueprint $table) {
            $table->uuid('domain_setting_uuid')->primary();
            $table->uuid('domain_uuid');
            $table->string('domain_setting_category')->nullable();
            $table->string('domain_setting_subcategory')->nullable();
            $table->text('domain_setting_value')->nullable();
            $table->boolean('domain_setting_enabled')->default(true);
        });

        Schema::create('v_default_settings', function (Blueprint $table) {
            $table->uuid('default_setting_uuid')->primary();
            $table->string('default_setting_category')->nullable();
            $table->string('default_setting_subcategory')->nullable();
            $table->text('default_setting_value')->nullable();
            $table->boolean('default_setting_enabled')->default(true);
        });

        Schema::create('v_contacts', function (Blueprint $table) {
            $table->uuid('contact_uuid')->primary();
            $table->uuid('domain_uuid')->index();
            $table->uuid('contact_parent_uuid')->nullable();
            $table->text('contact_type')->nullable();
            $table->text('contact_organization')->nullable();
            $table->text('contact_name_prefix')->nullable();
            $table->text('contact_name_given')->nullable();
            $table->text('contact_name_middle')->nullable();
            $table->text('contact_name_family')->nullable();
            $table->text('contact_name_suffix')->nullable();
            $table->text('contact_nickname')->nullable();
            $table->text('contact_title')->nullable();
            $table->text('contact_role')->nullable();
            $table->text('contact_category')->nullable();
            $table->text('contact_url')->nullable();
            $table->text('contact_time_zone')->nullable();
            $table->text('contact_note')->nullable();
            $table->timestamp('last_mod_date')->nullable();
            $table->uuid('last_mod_user')->nullable();
            $table->timestamp('insert_date')->nullable();
            $table->uuid('insert_user')->nullable();
            $table->timestamp('update_date')->nullable();
            $table->uuid('update_user')->nullable();
        });

        Schema::create('v_contact_phones', function (Blueprint $table) {
            $table->uuid('contact_phone_uuid')->primary();
            $table->uuid('domain_uuid')->index();
            $table->uuid('contact_uuid')->index();
            $table->text('phone_label')->nullable();
            $table->decimal('phone_type_voice')->nullable();
            $table->decimal('phone_type_fax')->nullable();
            $table->decimal('phone_type_video')->nullable();
            $table->decimal('phone_type_text')->nullable();
            $table->text('phone_speed_dial')->nullable();
            $table->decimal('phone_country_code')->nullable();
            $table->text('phone_number')->nullable();
            $table->text('phone_extension')->nullable();
            $table->decimal('phone_primary')->nullable();
            $table->text('phone_description')->nullable();
            $table->timestamp('insert_date')->nullable();
            $table->uuid('insert_user')->nullable();
            $table->timestamp('update_date')->nullable();
            $table->uuid('update_user')->nullable();
        });

        Schema::create('v_contact_emails', function (Blueprint $table) {
            $table->uuid('contact_email_uuid')->primary();
            $table->uuid('domain_uuid')->index();
            $table->uuid('contact_uuid')->index();
            $table->text('email_label')->nullable();
            $table->decimal('email_primary')->nullable();
            $table->text('email_address')->nullable();
            $table->text('email_description')->nullable();
            $table->timestamp('insert_date')->nullable();
            $table->uuid('insert_user')->nullable();
            $table->timestamp('update_date')->nullable();
            $table->uuid('update_user')->nullable();
        });

        Schema::create('v_contact_addresses', function (Blueprint $table) {
            $table->uuid('contact_address_uuid')->primary();
            $table->uuid('domain_uuid')->index();
            $table->uuid('contact_uuid')->index();
            $table->text('address_type')->nullable();
            $table->text('address_label')->nullable();
            $table->decimal('address_primary')->nullable();
            $table->text('address_street')->nullable();
            $table->text('address_extended')->nullable();
            $table->text('address_community')->nullable();
            $table->text('address_locality')->nullable();
            $table->text('address_region')->nullable();
            $table->text('address_postal_code')->nullable();
            $table->text('address_country')->nullable();
            $table->text('address_latitude')->nullable();
            $table->text('address_longitude')->nullable();
            $table->text('address_description')->nullable();
            $table->timestamp('insert_date')->nullable();
            $table->uuid('insert_user')->nullable();
            $table->timestamp('update_date')->nullable();
            $table->uuid('update_user')->nullable();
        });

        Schema::create('v_contact_relations', function (Blueprint $table) {
            $table->uuid('contact_relation_uuid')->primary();
            $table->uuid('domain_uuid')->index();
            $table->uuid('contact_uuid')->nullable();
        });

        Schema::create('v_contact_urls', function (Blueprint $table) {
            $table->uuid('contact_url_uuid')->primary();
            $table->uuid('domain_uuid')->index();
            $table->uuid('contact_uuid')->nullable();
        });

        Schema::create('contacts', function (Blueprint $table) {
            $table->uuid('contact_uuid')->primary();
            $table->uuid('domain_uuid')->index();
            $table->uuid('organization_uuid')->nullable()->index();
            $table->uuid('owner_user_uuid')->nullable();
            $table->string('first_name')->nullable();
            $table->string('last_name')->nullable();
            $table->string('title')->nullable();
            $table->string('department')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();
        });

        Schema::create('organizations', function (Blueprint $table) {
            $table->uuid('organization_uuid')->primary();
            $table->uuid('domain_uuid')->index();
            $table->string('name');
            $table->string('website')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();
        });

        Schema::create('contact_phones', function (Blueprint $table) {
            $table->uuid('phone_uuid')->primary();
            $table->string('phoneable_type');
            $table->uuid('phoneable_id');
            $table->string('phone_number');
            $table->string('label')->default('work');
            $table->timestamps();
        });

        Schema::create('contact_emails', function (Blueprint $table) {
            $table->uuid('email_uuid')->primary();
            $table->string('emailable_type');
            $table->uuid('emailable_id');
            $table->string('email_address');
            $table->string('label')->default('work');
            $table->timestamps();
        });

        Schema::create('contact_addresses', function (Blueprint $table) {
            $table->uuid('address_uuid')->primary();
            $table->uuid('domain_uuid')->index();
            $table->string('addressable_type');
            $table->uuid('addressable_id');
            $table->string('label')->default('main');
            $table->string('street')->nullable();
            $table->string('extended')->nullable();
            $table->string('city')->nullable();
            $table->string('region')->nullable();
            $table->string('postal_code')->nullable();
            $table->string('country_code')->default('US');
            $table->timestamps();
        });
    }

    private function createDomain(string $name, ?string $country = null, ?string $language = null): string
    {
        $uuid = (string) Str::uuid();
        DB::table('v_domains')->insert(['domain_uuid' => $uuid, 'domain_name' => $name]);

        if ($country !== null) {
            $this->setSetting($uuid, 'country', $country);
        }
        if ($language !== null) {
            $this->setSetting($uuid, 'language', $language);
        }

        return $uuid;
    }

    private function setSetting(string $domainUuid, string $subcategory, string $value, bool $enabled = true): void
    {
        DB::table('v_domain_settings')->insert([
            'domain_setting_uuid' => (string) Str::uuid(),
            'domain_uuid' => $domainUuid,
            'domain_setting_subcategory' => $subcategory,
            'domain_setting_value' => $value,
            'domain_setting_enabled' => $enabled,
        ]);
    }

    private function addLegacyContact(string $domainUuid, array $attributes = []): string
    {
        $uuid = $attributes['contact_uuid'] ?? (string) Str::uuid();
        DB::table('v_contacts')->insert(array_merge([
            'contact_uuid' => $uuid,
            'domain_uuid' => $domainUuid,
            'contact_parent_uuid' => null,
            'contact_type' => 'customer',
            'contact_organization' => null,
            'contact_name_prefix' => null,
            'contact_name_given' => null,
            'contact_name_middle' => null,
            'contact_name_family' => null,
            'contact_name_suffix' => null,
            'contact_nickname' => null,
            'contact_title' => null,
            'contact_role' => null,
            'contact_category' => null,
            'contact_url' => null,
            'contact_time_zone' => null,
            'contact_note' => null,
            'last_mod_date' => null,
            'last_mod_user' => null,
            'insert_date' => '2024-01-02 03:04:05',
            'insert_user' => null,
            'update_date' => null,
            'update_user' => null,
        ], $attributes, [
            'contact_uuid' => $uuid,
            'domain_uuid' => $domainUuid,
        ]));

        return $uuid;
    }

    private function addLegacyPhone(string $domainUuid, string $contactUuid, array $attributes = []): string
    {
        $uuid = $attributes['contact_phone_uuid'] ?? (string) Str::uuid();
        DB::table('v_contact_phones')->insert(array_merge([
            'contact_phone_uuid' => $uuid,
            'domain_uuid' => $domainUuid,
            'contact_uuid' => $contactUuid,
            'phone_label' => null,
            'phone_type_voice' => 1,
            'phone_type_fax' => 0,
            'phone_type_video' => 0,
            'phone_type_text' => 0,
            'phone_speed_dial' => null,
            'phone_country_code' => null,
            'phone_number' => null,
            'phone_extension' => null,
            'phone_primary' => 1,
            'phone_description' => null,
            'insert_date' => '2024-01-02 03:04:05',
            'insert_user' => null,
            'update_date' => null,
            'update_user' => null,
        ], $attributes, [
            'contact_phone_uuid' => $uuid,
            'domain_uuid' => $domainUuid,
            'contact_uuid' => $contactUuid,
        ]));

        return $uuid;
    }

    private function addLegacyEmail(string $domainUuid, string $contactUuid, array $attributes = []): string
    {
        $uuid = $attributes['contact_email_uuid'] ?? (string) Str::uuid();
        DB::table('v_contact_emails')->insert(array_merge([
            'contact_email_uuid' => $uuid,
            'domain_uuid' => $domainUuid,
            'contact_uuid' => $contactUuid,
            'email_label' => null,
            'email_primary' => 1,
            'email_address' => null,
            'email_description' => null,
            'insert_date' => '2024-01-02 03:04:05',
            'insert_user' => null,
            'update_date' => null,
            'update_user' => null,
        ], $attributes, [
            'contact_email_uuid' => $uuid,
            'domain_uuid' => $domainUuid,
            'contact_uuid' => $contactUuid,
        ]));

        return $uuid;
    }

    private function addLegacyAddress(string $domainUuid, string $contactUuid, array $attributes = []): string
    {
        $uuid = $attributes['contact_address_uuid'] ?? (string) Str::uuid();
        DB::table('v_contact_addresses')->insert(array_merge([
            'contact_address_uuid' => $uuid,
            'domain_uuid' => $domainUuid,
            'contact_uuid' => $contactUuid,
            'address_type' => 'work',
            'address_label' => null,
            'address_primary' => 1,
            'address_street' => null,
            'address_extended' => null,
            'address_community' => null,
            'address_locality' => null,
            'address_region' => null,
            'address_postal_code' => null,
            'address_country' => null,
            'address_latitude' => null,
            'address_longitude' => null,
            'address_description' => null,
            'insert_date' => '2024-01-02 03:04:05',
            'insert_user' => null,
            'update_date' => null,
            'update_user' => null,
        ], $attributes, [
            'contact_address_uuid' => $uuid,
            'domain_uuid' => $domainUuid,
            'contact_uuid' => $contactUuid,
        ]));

        return $uuid;
    }

    private function import(string $domain, ?string $country = null, bool $dryRun = false, bool $refresh = false): array
    {
        return app(LegacyContactImporter::class)->run($domain, $country, $dryRun, $refresh);
    }

    /**
     * @return array<string, array<int, string>>
     */
    private function tableRows(string $output): array
    {
        $rows = [];
        $seenHeader = false;

        foreach (preg_split('/\R/', $output) as $line) {
            $line = trim($line);
            if (! str_starts_with($line, '|')) {
                continue;
            }

            $cells = array_map('trim', explode('|', trim($line, '|')));
            if (! $seenHeader) {
                $seenHeader = true;
                continue;
            }

            $rows[$cells[0]] = $cells;
        }

        return $rows;
    }

    public function test_all_domains_requires_exactly_one_domain_selector(): void
    {
        $writes = [];
        DB::listen(function ($query) use (&$writes) {
            if (preg_match('/^\s*(insert|update|delete|replace)\b/i', $query->sql)) {
                $writes[] = $query->sql;
            }
        });

        $exit = Artisan::call('contacts:import-legacy', []);
        $this->assertSame(1, $exit);
        $this->assertStringContainsString('--all-domains', Artisan::output());

        $exit = Artisan::call('contacts:import-legacy', [
            '--domain' => 'example.test',
            '--all-domains' => true,
        ]);
        $this->assertSame(1, $exit);
        $this->assertStringContainsString('--all-domains', Artisan::output());

        $this->assertSame([], $writes);
        $this->assertSame(0, DB::table('v_domains')->count());
    }

    public function test_all_domains_uses_domain_country_otherwise_country_option_and_isolates_failures(): void
    {
        $beta = $this->createDomain('beta.test', 'US');
        $alpha = $this->createDomain('alpha.test');
        $this->setSetting($alpha, 'country', 'US', false);
        $gamma = $this->createDomain('gamma.test', 'AR');
        $this->createDomain('delta.test');

        $betaContact = $this->addLegacyContact($beta, ['contact_name_given' => 'Beta']);
        $this->addLegacyPhone($beta, $betaContact, ['phone_number' => '4155550134']);
        $alphaContact = $this->addLegacyContact($alpha, ['contact_name_given' => 'Alpha']);
        $alphaPhone = $this->addLegacyPhone($alpha, $alphaContact, ['phone_number' => '11987654321']);
        $gammaContact = $this->addLegacyContact($gamma, ['contact_name_given' => 'Gamma']);

        $exit = Artisan::call('contacts:import-legacy', ['--all-domains' => true]);
        $output = Artisan::output();
        $rows = $this->tableRows($output);

        $this->assertSame(1, $exit);
        $this->assertSame(['alpha.test', 'beta.test', 'gamma.test', 'Total'], array_keys($rows));
        $this->assertStringContainsString('Domains without legacy contacts: 1', $output);
        $this->assertStringStartsWith('FAILED: ', $rows['alpha.test'][2]);
        $this->assertStringContainsString('No country configured', $rows['alpha.test'][2]);
        $this->assertSame('US (domain setting)', $rows['beta.test'][1]);
        $this->assertSame('AR (domain setting)', $rows['gamma.test'][1]);
        $this->assertSame('ok', $rows['beta.test'][2]);
        $this->assertSame('ok', $rows['gamma.test'][2]);
        $this->assertSame('1', $rows['beta.test'][3]);
        $this->assertSame('1', $rows['gamma.test'][3]);
        $this->assertSame('-', $rows['alpha.test'][3]);
        $this->assertSame('2', $rows['Total'][3]);
        $this->assertSame(2, DB::table('contacts')->count());
        $this->assertSame(0, DB::table('contacts')->where('contact_uuid', $alphaContact)->count());
        $this->assertSame('+14155550134', DB::table('contact_phones')->value('phone_number'));

        $exit = Artisan::call('contacts:import-legacy', [
            '--all-domains' => true,
            '--country' => 'BR',
        ]);
        $output = Artisan::output();
        $rows = $this->tableRows($output);

        $this->assertSame(0, $exit);
        $this->assertSame('BR (--country)', $rows['alpha.test'][1]);
        $this->assertSame('US (domain setting)', $rows['beta.test'][1]);
        $this->assertSame('AR (domain setting)', $rows['gamma.test'][1]);
        $this->assertSame('ok', $rows['alpha.test'][2]);
        $this->assertSame('1', $rows['alpha.test'][3]);
        $this->assertSame('1', $rows['beta.test'][4]);
        $this->assertSame('1', $rows['gamma.test'][4]);
        $this->assertSame('1', $rows['Total'][3]);
        $this->assertSame('2', $rows['Total'][4]);
        $this->assertSame(3, DB::table('contacts')->count());
        $this->assertSame(1, DB::table('contacts')->where('contact_uuid', $gammaContact)->count());
        $this->assertSame(
            '+5511987654321',
            DB::table('contact_phones')->where('phone_uuid', $alphaPhone)->value('phone_number')
        );
        $this->assertSame(
            '+14155550134',
            DB::table('contact_phones')->where('phoneable_id', $betaContact)->value('phone_number')
        );
    }

    public function test_all_domains_is_idempotent_and_refresh_only_updates_changed_rows(): void
    {
        $one = $this->createDomain('one.test', 'BR');
        $two = $this->createDomain('two.test', 'BR');
        $oneContact = $this->addLegacyContact($one, ['contact_name_given' => 'One']);
        $onePhone = $this->addLegacyPhone($one, $oneContact, ['phone_number' => '11987654321']);
        $this->addLegacyEmail($one, $oneContact, ['email_address' => 'one@example.com']);
        $twoContact = $this->addLegacyContact($two, ['contact_name_given' => 'Two']);
        $this->addLegacyPhone($two, $twoContact, ['phone_number' => '11987654322']);

        $first = Artisan::call('contacts:import-legacy', ['--all-domains' => true]);
        $this->assertSame(0, $first);
        $rows = $this->tableRows(Artisan::output());
        $this->assertSame('1', $rows['one.test'][3]);
        $this->assertSame('1', $rows['two.test'][3]);
        $this->assertSame('2', $rows['Total'][3]);
        $this->assertSame('2', $rows['Total'][8]);
        $this->assertSame('1', $rows['Total'][10]);

        $writes = [];
        DB::listen(function ($query) use (&$writes) {
            if (preg_match('/^\s*(insert|update|delete|replace)\b/i', $query->sql)) {
                $writes[] = $query->sql;
            }
        });
        $second = Artisan::call('contacts:import-legacy', ['--all-domains' => true]);
        $rows = $this->tableRows(Artisan::output());
        $this->assertSame(0, $second);
        $this->assertSame([], $writes);
        $this->assertSame('0', $rows['one.test'][3]);
        $this->assertSame('1', $rows['one.test'][4]);
        $this->assertSame('0', $rows['Total'][3]);
        $this->assertSame('2', $rows['Total'][4]);
        $this->assertSame('0', $rows['Total'][8]);
        $this->assertSame('2', $rows['Total'][9]);
        $this->assertSame('0', $rows['Total'][10]);
        $this->assertSame('1', $rows['Total'][11]);

        DB::table('contacts')->where('contact_uuid', $oneContact)->update(['first_name' => 'Edited']);
        DB::table('contact_phones')->where('phone_uuid', $onePhone)->update(['label' => 'fax']);
        $twoUpdatedAt = DB::table('contacts')->where('contact_uuid', $twoContact)->value('updated_at');

        Artisan::call('contacts:import-legacy', ['--all-domains' => true]);
        $this->assertSame('Edited', DB::table('contacts')->where('contact_uuid', $oneContact)->value('first_name'));
        $this->assertSame('fax', DB::table('contact_phones')->where('phone_uuid', $onePhone)->value('label'));

        $refresh = Artisan::call('contacts:import-legacy', [
            '--all-domains' => true,
            '--refresh' => true,
        ]);
        $rows = $this->tableRows(Artisan::output());
        $this->assertSame(0, $refresh);
        $this->assertSame('1', $rows['one.test'][5]);
        $this->assertSame('0', $rows['two.test'][5]);
        $this->assertSame('1', $rows['Total'][5]);
        $this->assertSame('One', DB::table('contacts')->where('contact_uuid', $oneContact)->value('first_name'));
        $this->assertSame('work', DB::table('contact_phones')->where('phone_uuid', $onePhone)->value('label'));
        $this->assertSame($twoUpdatedAt, DB::table('contacts')->where('contact_uuid', $twoContact)->value('updated_at'));
    }

    public function test_all_domains_dry_run_writes_nothing_and_omits_private_values(): void
    {
        $one = $this->createDomain('dryone.test', 'BR');
        $two = $this->createDomain('drytwo.test', 'BR');
        $contact = $this->addLegacyContact($one, [
            'contact_name_given' => 'Maria',
            'contact_organization' => 'Acme',
        ]);
        $this->addLegacyPhone($one, $contact, ['phone_number' => '11987654321']);
        $this->addLegacyEmail($one, $contact, ['email_address' => 'private@example.com']);
        $this->addLegacyAddress($one, $contact, ['address_street' => 'Rua A']);
        $nameless = $this->addLegacyContact($two, []);
        $this->addLegacyContact($two, ['contact_name_given' => 'Second']);

        $tables = ['contacts', 'contact_phones', 'contact_emails', 'contact_addresses', 'organizations'];
        $before = [];
        foreach ($tables as $table) {
            $before[$table] = DB::table($table)->count();
        }

        $writes = [];
        DB::listen(function ($query) use (&$writes) {
            if (preg_match('/^\s*(insert|update|delete|replace)\b/i', $query->sql)) {
                $writes[] = $query->sql;
            }
        });

        $exit = Artisan::call('contacts:import-legacy', [
            '--all-domains' => true,
            '--dry-run' => true,
        ]);
        $output = Artisan::output();
        $rows = $this->tableRows($output);

        $this->assertSame(0, $exit);
        $this->assertSame([], $writes);
        $this->assertStringContainsString('Mode: dry-run', $output);
        $this->assertStringContainsString('Country (source)', $output);
        $this->assertStringContainsString('Addresses created', $output);
        $this->assertStringContainsString('Domains without legacy contacts: 0', $output);
        $this->assertSame('1', $rows['dryone.test'][3]);
        $this->assertSame('1', $rows['drytwo.test'][3]);
        $this->assertSame('1', $rows['Total'][6]);
        $this->assertSame('1', $rows['Total'][12]);
        $this->assertStringNotContainsString('11987654321', $output);
        $this->assertStringNotContainsString('5511987654321', $output);
        $this->assertStringNotContainsString('private@example.com', $output);
        $this->assertStringNotContainsString($contact, $output);
        $this->assertStringNotContainsString($nameless, $output);

        foreach ($tables as $table) {
            $this->assertSame($before[$table], DB::table($table)->count());
        }
    }

    public function test_reports_a_country_for_dry_run_and_never_writes(): void
    {
        $domain = $this->createDomain('dryrun.test', 'BR');
        $contact = $this->addLegacyContact($domain, [
            'contact_name_given' => 'Maria',
            'contact_name_family' => 'Silva',
        ]);
        $this->addLegacyPhone($domain, $contact, ['phone_number' => '11987654321', 'phone_label' => 'Celular']);
        $this->addLegacyEmail($domain, $contact, ['email_address' => 'maria@example.com']);
        $this->addLegacyAddress($domain, $contact, ['address_street' => 'Rua A', 'address_locality' => 'Sao Paulo']);

        $writes = [];
        DB::listen(function ($query) use (&$writes) {
            if (preg_match('/^\s*(insert|update|delete|replace)\b/i', $query->sql)) {
                $writes[] = $query->sql;
            }
        });

        $report = $this->import('dryrun.test', null, true);

        $this->assertSame([], $writes);
        $this->assertSame('BR', $report['country']);
        $this->assertSame('domain setting', $report['country_source']);
        $this->assertSame('dry-run', $report['mode']);
        $this->assertSame(1, $report['contacts']['created']);
        $this->assertSame(1, $report['phones']['created']);
        $this->assertSame(1, $report['emails']['created']);
        $this->assertSame(1, $report['addresses']['created']);
        $this->assertSame(0, DB::table('contacts')->count());
        $this->assertSame(0, DB::table('contact_phones')->count());
        $this->assertSame(0, DB::table('contact_emails')->count());
        $this->assertSame(0, DB::table('contact_addresses')->count());
        $this->assertSame(0, DB::table('organizations')->count());
    }

    public function test_imports_contacts_phones_emails_and_is_idempotent_without_touching_legacy_tables(): void
    {
        $domain = $this->createDomain('example.test', 'BR');
        $maria = $this->addLegacyContact($domain, [
            'contact_name_given' => ' Maria ',
            'contact_name_middle' => 'da',
            'contact_name_family' => 'Silva',
            'contact_organization' => 'Acme',
            'contact_nickname' => 'Mari',
            'contact_note' => 'Legacy note',
            'update_date' => '2024-02-03 04:05:06',
        ]);
        $this->addLegacyPhone($domain, $maria, ['phone_number' => '11987654321', 'phone_label' => 'Celular', 'phone_type_fax' => 0]);
        $this->addLegacyEmail($domain, $maria, ['email_address' => 'maria@example.com']);

        $john = $this->addLegacyContact($domain, [
            'contact_name_given' => 'John',
            'contact_name_family' => 'Doe',
        ]);
        $this->addLegacyPhone($domain, $john, ['phone_number' => '12345', 'phone_label' => 'Work']);
        $this->addLegacyEmail($domain, $john, ['email_address' => '   ']);

        $nameless = $this->addLegacyContact($domain, []);
        $this->addLegacyPhone($domain, $nameless, ['phone_number' => '11999999999']);
        $this->addLegacyEmail($domain, $nameless, ['email_address' => 'nameless@example.com']);

        $legacyContactsBefore = DB::table('v_contacts')->orderBy('contact_uuid')->get()->map(fn ($r) => (array) $r)->all();
        $legacyPhonesBefore = DB::table('v_contact_phones')->orderBy('contact_phone_uuid')->get()->map(fn ($r) => (array) $r)->all();
        $legacyEmailsBefore = DB::table('v_contact_emails')->orderBy('contact_email_uuid')->get()->map(fn ($r) => (array) $r)->all();

        $report = $this->import('example.test');

        $this->assertSame(3, $report['read']['contacts']);
        $this->assertSame(2, $report['contacts']['created']);
        $this->assertSame(1, $report['contacts']['skipped_no_identity']);
        $this->assertSame([$nameless], $report['contacts']['skipped_no_identity_uuids']);
        $this->assertSame(1, $report['contacts']['notes_with_extra_fields']);
        $this->assertSame(1, $report['organizations']['created']);
        $this->assertSame(1, $report['organizations']['linked_contacts']);
        $this->assertSame(2, $report['phones']['created']);
        $this->assertSame(1, $report['phones']['normalized']);
        $this->assertSame(1, $report['phones']['invalid_kept']);
        $this->assertSame(1, $report['phones']['skipped_contact']);
        $this->assertSame(1, $report['emails']['created']);
        $this->assertSame(1, $report['emails']['empty_skipped']);
        $this->assertSame(1, $report['emails']['skipped_contact']);

        $savedMaria = DB::table('contacts')->where('contact_uuid', $maria)->first();
        $this->assertSame('Maria da', $savedMaria->first_name);
        $this->assertSame('Silva', $savedMaria->last_name);
        $this->assertNull($savedMaria->owner_user_uuid);
        $this->assertSame("Legacy note\nNickname: Mari", $savedMaria->notes);
        $this->assertSame('2024-01-02 03:04:05', (string) $savedMaria->created_at);
        $this->assertSame('2024-02-03 04:05:06', (string) $savedMaria->updated_at);

        $organization = DB::table('organizations')->where('organization_uuid', $savedMaria->organization_uuid)->first();
        $this->assertSame('Acme', $organization->name);
        $this->assertSame($domain, $organization->domain_uuid);

        $mariaPhone = DB::table('contact_phones')->where('phoneable_id', $maria)->first();
        $this->assertSame('+5511987654321', $mariaPhone->phone_number);
        $this->assertSame('mobile', $mariaPhone->label);
        $this->assertSame(Contact::class, $mariaPhone->phoneable_type);

        $johnPhone = DB::table('contact_phones')->where('phoneable_id', $john)->first();
        $this->assertSame('12345', $johnPhone->phone_number);
        $this->assertSame('work', $johnPhone->label);

        $second = $this->import('example.test');
        $this->assertSame(0, $second['contacts']['created']);
        $this->assertSame(2, $second['contacts']['existing']);
        $this->assertSame(0, $second['phones']['created']);
        $this->assertSame(2, $second['phones']['existing']);
        $this->assertSame(0, $second['emails']['created']);
        $this->assertSame(1, $second['emails']['existing']);
        $this->assertSame(2, DB::table('contacts')->count());
        $this->assertSame(2, DB::table('contacts')->where('domain_uuid', $domain)->count());
        $this->assertSame(1, DB::table('organizations')->where('domain_uuid', $domain)->count());
        $this->assertSame($nameless, $second['contacts']['skipped_no_identity_uuids'][0]);

        $this->assertSame($legacyContactsBefore, DB::table('v_contacts')->orderBy('contact_uuid')->get()->map(fn ($r) => (array) $r)->all());
        $this->assertSame($legacyPhonesBefore, DB::table('v_contact_phones')->orderBy('contact_phone_uuid')->get()->map(fn ($r) => (array) $r)->all());
        $this->assertSame($legacyEmailsBefore, DB::table('v_contact_emails')->orderBy('contact_email_uuid')->get()->map(fn ($r) => (array) $r)->all());
    }

    public function test_without_refresh_keeps_edits_and_with_refresh_reapplies_legacy_values(): void
    {
        $domain = $this->createDomain('refresh.test', 'BR');
        $contact = $this->addLegacyContact($domain, ['contact_name_given' => 'Original']);
        $phone = $this->addLegacyPhone($domain, $contact, ['phone_number' => '11987654321']);

        $this->import('refresh.test');
        DB::table('contacts')->where('contact_uuid', $contact)->update(['first_name' => 'Edited']);
        DB::table('contact_phones')->where('phone_uuid', $phone)->update(['label' => 'fax']);

        $keep = $this->import('refresh.test');
        $this->assertSame(0, $keep['contacts']['updated']);
        $this->assertSame('Edited', DB::table('contacts')->where('contact_uuid', $contact)->value('first_name'));

        $refresh = $this->import('refresh.test', null, false, true);
        $this->assertSame('refresh', $refresh['mode']);
        $this->assertSame(1, $refresh['contacts']['updated']);
        $this->assertSame(1, $refresh['phones']['updated']);
        $this->assertSame('Original', DB::table('contacts')->where('contact_uuid', $contact)->value('first_name'));
        $this->assertSame('work', DB::table('contact_phones')->where('phone_uuid', $phone)->value('label'));

        $again = $this->import('refresh.test', null, false, true);
        $this->assertSame(0, $again['contacts']['updated']);
        $this->assertSame(1, $again['contacts']['unchanged']);
        $this->assertSame(0, $again['phones']['updated']);
        $this->assertSame(1, $again['phones']['unchanged']);
    }

    public function test_middle_name_keeps_letters_and_digits_but_drops_symbol_only_values(): void
    {
        $domain = $this->createDomain('middle.test', 'BR');
        $letters = $this->addLegacyContact($domain, ['contact_name_given' => 'Ana', 'contact_name_middle' => 'Maria']);
        $symbol = $this->addLegacyContact($domain, ['contact_name_given' => 'Bia', 'contact_name_middle' => '-']);
        $digit = $this->addLegacyContact($domain, ['contact_name_given' => 'Caio', 'contact_name_middle' => '2']);

        $this->import('middle.test');

        $this->assertSame('Ana Maria', DB::table('contacts')->where('contact_uuid', $letters)->value('first_name'));
        $this->assertSame('Bia', DB::table('contacts')->where('contact_uuid', $symbol)->value('first_name'));
        $this->assertSame('Caio 2', DB::table('contacts')->where('contact_uuid', $digit)->value('first_name'));
    }

    public function test_phone_country_code_extension_labels_and_repeats(): void
    {
        $domain = $this->createDomain('phones.test', 'BR');
        $first = $this->addLegacyContact($domain, ['contact_name_given' => 'First']);
        $this->addLegacyPhone($domain, $first, ['phone_number' => '11987654321', 'phone_label' => 'WhatsApp']);
        $this->addLegacyPhone($domain, $first, ['phone_number' => '1133334444', 'phone_label' => 'Fax machine', 'phone_type_fax' => 1]);
        $this->addLegacyPhone($domain, $first, ['phone_number' => '1133335555', 'phone_label' => 'Casa']);
        $this->addLegacyPhone($domain, $first, ['phone_number' => '1133336666', 'phone_label' => 'Vivo']);
        $this->addLegacyPhone($domain, $first, ['phone_number' => '12345', 'phone_label' => 'Other']);
        $this->addLegacyPhone($domain, $first, [
            'phone_number' => '4155550134',
            'phone_country_code' => 1,
            'phone_label' => 'Mobile',
        ]);
        $this->addLegacyPhone($domain, $first, [
            'phone_number' => '1133337777',
            'phone_extension' => '204',
            'phone_label' => 'Trabalho',
        ]);

        $second = $this->addLegacyContact($domain, ['contact_name_given' => 'Second']);
        $this->addLegacyPhone($domain, $second, ['phone_number' => '11987654321', 'phone_label' => 'Celular (TIM)']);
        $this->addLegacyPhone($domain, $second, ['phone_number' => '', 'phone_label' => 'Home']);

        $report = $this->import('phones.test');

        $this->assertSame(8, $report['phones']['created']);
        $this->assertSame(1, $report['phones']['empty_skipped']);
        $this->assertSame(1, $report['phones']['extensions_ignored']);
        $this->assertSame('fax', DB::table('contact_phones')->where('phone_number', 'like', '%33334444')->value('label'));
        $this->assertSame('work', DB::table('contact_phones')->where('phone_number', 'like', '%33335555')->value('label'));
        $this->assertSame('mobile', DB::table('contact_phones')->where('phone_number', 'like', '%33336666')->value('label'));
        $this->assertSame(
            '+14155550134',
            DB::table('contact_phones')
                ->where('phoneable_id', $first)
                ->where('phone_number', 'like', '+1415%')
                ->value('phone_number')
        );
        $this->assertSame(1, DB::table('contact_phones')->where('phone_number', '12345')->count());
        $this->assertSame(0, DB::table('contact_phones')->where('phone_number', 'like', '+12345%')->count());
        $this->assertSame('mobile', DB::table('contact_phones')->where('phone_number', '+5511987654321')->orderBy('phone_uuid')->value('label'));

        $this->assertSame(1, $report['phones']['repeated_numbers']);
        $this->assertSame(1, $report['phones']['phones_beyond_first']);
        $this->assertSame(2, $report['phones']['phones_in_repeated']);
        $this->assertSame(4, $report['phones']['labels']['mobile']);
        $this->assertSame(3, $report['phones']['labels']['work']);
        $this->assertSame(1, $report['phones']['labels']['fax']);
        $this->assertCount(8, $report['phones']['top_labels']);
    }

    public function test_emails_empty_invalid_repeated_and_generic_are_reported(): void
    {
        $domain = $this->createDomain('emails.test', 'BR');
        $first = $this->addLegacyContact($domain, ['contact_name_given' => 'A']);
        $this->addLegacyEmail($domain, $first, ['email_address' => 'Same@Example.com']);
        $this->addLegacyEmail($domain, $first, ['email_address' => 'same@example.com']);
        $this->addLegacyEmail($domain, $first, ['email_address' => 'not-an-email']);
        $this->addLegacyEmail($domain, $first, ['email_address' => '   ']);

        $second = $this->addLegacyContact($domain, ['contact_name_given' => 'B']);
        $this->addLegacyEmail($domain, $second, ['email_address' => 'SAME@example.com']);

        $report = $this->import('emails.test');

        $this->assertSame(3, $report['emails']['created']);
        $this->assertSame(1, $report['emails']['empty_skipped']);
        $this->assertSame(1, $report['emails']['invalid']);
        $this->assertSame(1, $report['emails']['repeated_addresses']);
        $this->assertSame(2, $report['emails']['rows_beyond_first']);
        $this->assertFalse($report['emails']['generic_values']);
        $this->assertSame(3, DB::table('contact_emails')->count());
        $this->assertSame('work', DB::table('contact_emails')->value('label'));
    }

    public function test_all_non_empty_emails_with_the_same_value_are_flagged_as_generic(): void
    {
        $domain = $this->createDomain('generic.test', 'BR');
        $first = $this->addLegacyContact($domain, ['contact_name_given' => 'A']);
        $this->addLegacyEmail($domain, $first, ['email_address' => 'same@example.com']);
        $second = $this->addLegacyContact($domain, ['contact_name_given' => 'B']);
        $this->addLegacyEmail($domain, $second, ['email_address' => 'SAME@example.com']);
        $this->addLegacyEmail($domain, $second, ['email_address' => '   ']);

        $exit = Artisan::call('contacts:import-legacy', ['--domain' => 'generic.test']);
        $output = Artisan::output();

        $this->assertSame(0, $exit);
        $this->assertStringContainsString('generic values', strtolower($output));
        $this->assertSame(2, DB::table('contact_emails')->count());
    }

    public function test_organizations_are_matched_case_insensitively_per_domain(): void
    {
        $domain = $this->createDomain('orgs.test', 'BR');
        $otherDomain = $this->createDomain('otherorgs.test', 'BR');
        $this->addLegacyContact($domain, ['contact_name_given' => 'A', 'contact_organization' => 'Northwind Clinic']);
        $this->addLegacyContact($domain, ['contact_name_given' => 'B', 'contact_organization' => 'northwind clinic']);
        $this->addLegacyContact($otherDomain, ['contact_name_given' => 'C', 'contact_organization' => 'Northwind Clinic']);

        $report = $this->import('orgs.test');

        $this->assertSame(1, $report['organizations']['created']);
        $this->assertSame(1, $report['organizations']['reused']);
        $this->assertSame(2, $report['organizations']['linked_contacts']);
        $this->assertSame(1, DB::table('organizations')->count());
        $this->assertSame(2, DB::table('contacts')->whereNotNull('organization_uuid')->count());
    }

    public function test_absent_or_invalid_country_aborts_before_any_write(): void
    {
        $domain = $this->createDomain('nocountry.test');
        $this->setSetting($domain, 'country', 'BR', false);
        DB::table('v_default_settings')->insert([
            'default_setting_uuid' => (string) Str::uuid(),
            'default_setting_category' => 'domain',
            'default_setting_subcategory' => 'country',
            'default_setting_value' => 'us',
            'default_setting_enabled' => true,
        ]);
        $contact = $this->addLegacyContact($domain, ['contact_name_given' => 'Maria']);
        $this->addLegacyPhone($domain, $contact, ['phone_number' => '11987654321']);

        $exit = Artisan::call('contacts:import-legacy', ['--domain' => 'nocountry.test']);
        $output = Artisan::output();
        $this->assertSame(1, $exit);
        $this->assertStringContainsString('--country=XX', $output);
        $this->assertSame(0, DB::table('contacts')->count());
        $this->assertSame(0, DB::table('contact_phones')->count());

        $exit = Artisan::call('contacts:import-legacy', ['--domain' => 'nocountry.test', '--country' => 'ZZ']);
        $this->assertSame(1, $exit);
        $this->assertSame(0, DB::table('contacts')->count());

        $exit = Artisan::call('contacts:import-legacy', ['--domain' => 'missing.test', '--country' => 'BR']);
        $this->assertSame(1, $exit);

        $exit = Artisan::call('contacts:import-legacy', ['--country' => 'BR']);
        $this->assertSame(1, $exit);

        try {
            $this->import('nocountry.test');
            $this->fail('Expected missing country to abort.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('--country=XX', $e->getMessage());
        }
    }

    public function test_country_option_overrides_domain_setting_and_warns(): void
    {
        $domain = $this->createDomain('override.test', 'US');
        $contact = $this->addLegacyContact($domain, ['contact_name_given' => 'Maria']);
        $this->addLegacyPhone($domain, $contact, ['phone_number' => '11987654321']);

        $report = $this->import('override.test', 'BR');

        $this->assertSame('BR', $report['country']);
        $this->assertSame('--country', $report['country_source']);
        $this->assertNotEmpty($report['warnings']);
        $this->assertStringContainsString('BR', $report['warnings'][0]);
        $this->assertStringContainsString('US', $report['warnings'][0]);
        $this->assertSame('+5511987654321', DB::table('contact_phones')->value('phone_number'));
    }

    public function test_pk_conflict_from_another_domain_is_not_touched_and_domains_are_isolated(): void
    {
        $domain = $this->createDomain('isolation.test', 'BR');
        $otherDomain = $this->createDomain('other.test', 'BR');

        $conflictingContact = $this->addLegacyContact($domain, ['contact_name_given' => 'Conflict']);
        $normalContact = $this->addLegacyContact($domain, ['contact_name_given' => 'Normal']);

        $otherContactUuid = (string) Str::uuid();
        DB::table('contacts')->insert([
            'contact_uuid' => $otherContactUuid,
            'domain_uuid' => $otherDomain,
            'first_name' => 'Other domain',
            'last_name' => null,
            'notes' => null,
        ]);
        DB::table('contacts')->insert([
            'contact_uuid' => $conflictingContact,
            'domain_uuid' => $otherDomain,
            'first_name' => 'Owned by other',
            'last_name' => null,
            'notes' => null,
        ]);

        $conflictingPhone = $this->addLegacyPhone($domain, $normalContact, ['phone_number' => '11987654321']);
        $this->addLegacyPhone($domain, $normalContact, ['phone_number' => '1133334444']);
        DB::table('contact_phones')->insert([
            'phone_uuid' => $conflictingPhone,
            'phoneable_type' => Contact::class,
            'phoneable_id' => $otherContactUuid,
            'phone_number' => '+15550000000',
            'label' => 'work',
        ]);

        $conflictingEmail = $this->addLegacyEmail($domain, $normalContact, ['email_address' => 'a@example.com']);
        $this->addLegacyEmail($domain, $normalContact, ['email_address' => 'normal@example.com']);
        DB::table('contact_emails')->insert([
            'email_uuid' => $conflictingEmail,
            'emailable_type' => Contact::class,
            'emailable_id' => $otherContactUuid,
            'email_address' => 'other@example.com',
            'label' => 'work',
        ]);

        $otherLegacy = $this->addLegacyContact($otherDomain, ['contact_name_given' => 'Legacy other']);
        $this->addLegacyPhone($otherDomain, $otherLegacy, ['phone_number' => '11911112222']);

        $report = $this->import('isolation.test');

        $this->assertSame(2, $report['read']['contacts']);
        $this->assertSame(1, $report['contacts']['conflicts']);
        $this->assertSame([$conflictingContact], $report['contacts']['conflict_uuids']);
        $this->assertSame(1, $report['contacts']['created']);
        $this->assertSame(1, $report['phones']['conflicts']);
        $this->assertSame([$conflictingPhone], $report['phones']['conflict_uuids']);
        $this->assertSame(1, $report['phones']['created']);
        $this->assertSame(1, $report['emails']['conflicts']);
        $this->assertSame(1, $report['emails']['created']);

        $this->assertSame('Owned by other', DB::table('contacts')->where('contact_uuid', $conflictingContact)->value('first_name'));
        $this->assertSame('+15550000000', DB::table('contact_phones')->where('phone_uuid', $conflictingPhone)->value('phone_number'));
        $this->assertSame('other@example.com', DB::table('contact_emails')->where('email_uuid', $conflictingEmail)->value('email_address'));
        $this->assertSame(0, DB::table('contacts')->where('contact_uuid', $otherLegacy)->count());
        $this->assertSame(0, DB::table('contact_phones')->where('phoneable_id', $otherLegacy)->count());
        $this->assertSame(3, DB::table('contacts')->count());
    }

    public function test_addresses_map_fields_and_skip_empty_rows(): void
    {
        $domain = $this->createDomain('addresses.test', 'BR');
        $contact = $this->addLegacyContact($domain, ['contact_name_given' => 'Maria']);
        $full = $this->addLegacyAddress($domain, $contact, [
            'address_street' => 'Rua One',
            'address_extended' => 'Suite 2',
            'address_community' => 'Centro',
            'address_locality' => 'Sao Paulo',
            'address_region' => 'SP',
            'address_postal_code' => '01000-000',
            'address_country' => 'us',
        ]);
        $blank = $this->addLegacyAddress($domain, $contact, []);
        $defaultCountry = $this->addLegacyAddress($domain, $contact, [
            'address_street' => 'Rua Two',
            'address_country' => '',
        ]);

        $report = $this->import('addresses.test');

        $this->assertSame(2, $report['addresses']['created']);
        $this->assertSame(1, $report['addresses']['skipped']);
        $saved = DB::table('contact_addresses')->where('address_uuid', $full)->first();
        $this->assertSame('Rua One', $saved->street);
        $this->assertSame('Suite 2, Centro', $saved->extended);
        $this->assertSame('Sao Paulo', $saved->city);
        $this->assertSame('SP', $saved->region);
        $this->assertSame('01000-000', $saved->postal_code);
        $this->assertSame('US', $saved->country_code);
        $this->assertSame('main', $saved->label);
        $this->assertSame(Contact::class, $saved->addressable_type);
        $this->assertSame($contact, $saved->addressable_id);
        $this->assertSame('BR', DB::table('contact_addresses')->where('address_uuid', $defaultCountry)->value('country_code'));
        $this->assertSame(0, DB::table('contact_addresses')->where('address_uuid', $blank)->count());
    }

    public function test_long_fields_are_truncated_and_counted(): void
    {
        $domain = $this->createDomain('long.test', 'BR');
        $contact = $this->addLegacyContact($domain, [
            'contact_name_given' => str_repeat('A', 300),
            'contact_title' => str_repeat('B', 260),
        ]);

        $report = $this->import('long.test');

        $this->assertSame(2, $report['contacts']['truncated_fields']);
        $saved = DB::table('contacts')->where('contact_uuid', $contact)->first();
        $this->assertSame(255, mb_strlen($saved->first_name));
        $this->assertSame(255, mb_strlen($saved->title));
    }

    public function test_note_labels_use_the_domain_language_and_not_imported_tables_are_counted(): void
    {
        $domain = $this->createDomain('labels.test', 'BR', 'pt-br');
        $contact = $this->addLegacyContact($domain, [
            'contact_name_given' => 'Maria',
            'contact_nickname' => 'Mari',
            'contact_role' => 'Manager',
            'contact_url' => 'https://example.com',
        ]);
        DB::table('v_contact_relations')->insert([
            'contact_relation_uuid' => (string) Str::uuid(),
            'domain_uuid' => $domain,
            'contact_uuid' => $contact,
        ]);
        DB::table('v_contact_urls')->insert([
            'contact_url_uuid' => (string) Str::uuid(),
            'domain_uuid' => $domain,
            'contact_uuid' => $contact,
        ]);

        $report = $this->import('labels.test');

        $notes = DB::table('contacts')->where('contact_uuid', $contact)->value('notes');
        $this->assertStringContainsString('Apelido: Mari', $notes);
        $this->assertStringContainsString('Função: Manager', $notes);
        $this->assertStringContainsString('Site: https://example.com', $notes);
        $this->assertSame(1, $report['contacts']['notes_with_extra_fields']);
        $this->assertSame(1, $report['not_imported']['v_contact_relations']);
        $this->assertSame(1, $report['not_imported']['v_contact_urls']);
        $this->assertSame(0, $report['not_imported']['v_contact_groups']);
    }

    public function test_console_report_omits_phone_numbers_and_emails(): void
    {
        $domain = $this->createDomain('privacy.test', 'BR');
        $contact = $this->addLegacyContact($domain, ['contact_name_given' => 'Maria']);
        $this->addLegacyPhone($domain, $contact, ['phone_number' => '11987654321']);
        $this->addLegacyEmail($domain, $contact, ['email_address' => 'private@example.com']);

        $exit = Artisan::call('contacts:import-legacy', ['--domain' => 'privacy.test', '--dry-run' => true]);
        $output = Artisan::output();

        $this->assertSame(0, $exit);
        $this->assertStringNotContainsString('11987654321', $output);
        $this->assertStringNotContainsString('5511987654321', $output);
        $this->assertStringNotContainsString('private@example.com', $output);
        $this->assertStringContainsString('BR', $output);
    }

    public function test_failed_batch_rolls_back_only_that_batch_and_stops(): void
    {
        $domain = $this->createDomain('batch.test', 'BR');
        $uuids = [];
        for ($i = 1; $i <= 501; $i++) {
            $uuid = sprintf('%08d-0000-4000-8000-%012d', $i, $i);
            $uuids[$i] = $uuid;
            $this->addLegacyContact($domain, [
                'contact_uuid' => $uuid,
                'contact_name_given' => 'Contact ' . $i,
            ]);
        }

        $failingUuid = $uuids[501];
        DB::statement("CREATE TRIGGER fail_second_batch BEFORE INSERT ON contacts WHEN NEW.contact_uuid = '{$failingUuid}' BEGIN SELECT RAISE(ABORT, 'simulated failure'); END");

        $exit = Artisan::call('contacts:import-legacy', ['--domain' => 'batch.test']);
        $output = Artisan::output();

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('Batch 2', $output);
        $this->assertSame(500, DB::table('contacts')->count());
        $this->assertSame(0, DB::table('contacts')->where('contact_uuid', $failingUuid)->count());

        DB::statement('DROP TRIGGER fail_second_batch');
        $report = $this->import('batch.test');
        $this->assertSame(1, $report['contacts']['created']);
        $this->assertSame(500, $report['contacts']['existing']);
        $this->assertSame(501, DB::table('contacts')->count());
    }
}
