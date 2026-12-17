<?php

namespace Tests\Feature;

use App\Models\Contact;
use App\Models\Organization;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

class ContactBookTest extends TestCase
{
    private string $databasePath;

    protected function setUp(): void
    {
        parent::setUp();

        $this->databasePath = sys_get_temp_dir() . '/fspbx-contact-book-' . bin2hex(random_bytes(8)) . '.sqlite';
        touch($this->databasePath);

        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => $this->databasePath,
            'logging.default' => 'null',
        ]);

        DB::purge('sqlite');
        DB::reconnect('sqlite');

        $this->createSchema();
    }

    protected function tearDown(): void
    {
        DB::purge('sqlite');

        if (isset($this->databasePath) && is_file($this->databasePath)) {
            unlink($this->databasePath);
        }

        parent::tearDown();
    }

    public function test_list_is_domain_scoped_and_hides_other_users_private_contacts(): void
    {
        $domain = (string) Str::uuid();
        $otherDomain = (string) Str::uuid();
        $alice = (string) Str::uuid();
        $bob = (string) Str::uuid();

        $shared = $this->createContact($domain, 'Shared', 'Contact');
        $privateAlice = $this->createContact($domain, 'Alice', 'Private', null, $alice);
        $foreign = $this->createContact($otherDomain, 'Foreign', 'Contact');

        $this->setSession($domain, ['contact_view'], $bob);
        $this->getJson('/api/contact-book/data')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.contact_uuid', $shared->contact_uuid);

        $this->getJson('/api/contact-book/' . $privateAlice->contact_uuid)->assertNotFound();
        $this->getJson('/api/contact-book/' . $foreign->contact_uuid)->assertNotFound();

        $this->setSession($domain, ['contact_view'], $alice);
        $this->getJson('/api/contact-book/data?filter[visibility]=private')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.contact_uuid', $privateAlice->contact_uuid);
        $this->getJson('/api/contact-book/data?filter[visibility]=shared')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.contact_uuid', $shared->contact_uuid);
    }

    public function test_search_matches_names_company_email_and_phone_digits(): void
    {
        $domain = (string) Str::uuid();
        $orgUuid = (string) Str::uuid();

        DB::table('organizations')->insert([
            'organization_uuid' => $orgUuid,
            'domain_uuid' => $domain,
            'name' => 'SEGREDO MINEIRO',
        ]);

        $companyContact = $this->createContact($domain, '', '', $orgUuid);
        $this->createPhone($companyContact, '+5563992663223', 'mobile');
        $this->createEmail($companyContact, 'office@example.test', 'work');

        $nameContact = $this->createContact($domain, 'Grace', 'Hopper');
        $this->createPhone($nameContact, '+14155550100', 'work');

        $this->setSession($domain, ['contact_view']);

        foreach (['segredo', 'Segredo', 'office@example', '63992663223', '(63) 99266-3223'] as $search) {
            $response = $this->getJson('/api/contact-book/data?' . http_build_query([
                'filter' => ['search' => $search],
            ]))->assertOk();

            $this->assertSame(
                [$companyContact->contact_uuid],
                array_column($response->json('data'), 'contact_uuid'),
                "Search failed for {$search}"
            );
        }

        $this->getJson('/api/contact-book/data?' . http_build_query([
            'filter' => ['search' => 'hopper'],
        ]))->assertOk()->assertJsonPath('data.0.contact_uuid', $nameContact->contact_uuid);

        // The list formats the first phone and counts extra numbers.
        $row = $this->getJson('/api/contact-book/data?' . http_build_query([
            'filter' => ['search' => 'segredo'],
        ]))->json('data.0');
        $this->assertSame('SEGREDO MINEIRO', $row['name']);
        $this->assertSame('(63) 99266-3223', $row['phone']);
        $this->assertSame(0, $row['phone_extra']);
        $this->assertSame('office@example.test', $row['email']);
        $this->assertSame('shared', $row['visibility']);
    }

    public function test_list_sorts_by_name_and_company(): void
    {
        $domain = (string) Str::uuid();
        $orgA = (string) Str::uuid();
        $orgB = (string) Str::uuid();
        DB::table('organizations')->insert([
            ['organization_uuid' => $orgA, 'domain_uuid' => $domain, 'name' => 'Alpha Corp'],
            ['organization_uuid' => $orgB, 'domain_uuid' => $domain, 'name' => 'Zulu Corp'],
        ]);

        $zulu = $this->createContact($domain, 'Zoe', 'Zulu', $orgB);
        $alpha = $this->createContact($domain, 'Amy', 'Alpha', $orgA);

        $this->setSession($domain, ['contact_view']);

        $byName = $this->getJson('/api/contact-book/data?sort=name')->assertOk();
        $this->assertSame([$alpha->contact_uuid, $zulu->contact_uuid], array_column($byName->json('data'), 'contact_uuid'));

        $byCompany = $this->getJson('/api/contact-book/data?sort=organization')->assertOk();
        $this->assertSame([$alpha->contact_uuid, $zulu->contact_uuid], array_column($byCompany->json('data'), 'contact_uuid'));

        $byCompanyDesc = $this->getJson('/api/contact-book/data?sort=-organization')->assertOk();
        $this->assertSame([$zulu->contact_uuid, $alpha->contact_uuid], array_column($byCompanyDesc->json('data'), 'contact_uuid'));
    }

    public function test_create_update_delete_flow_syncs_children_and_keeps_organization_and_addresses(): void
    {
        $domain = (string) Str::uuid();
        $this->setCountry($domain, 'BR');
        $this->setSession($domain, ['contact_view', 'contact_add', 'contact_edit', 'contact_delete']);

        $create = $this->postJson('/api/contact-book', [
            'first_name' => 'Ada',
            'last_name' => 'Lovelace',
            'organization_name' => 'Northwind Clinic',
            'title' => 'Engineer',
            'department' => 'Operations',
            'notes' => 'Call first',
            'visibility' => 'shared',
            'phones' => [
                ['phone_number' => '(63) 99266-3223', 'label' => 'mobile'],
                ['phone_number' => '(63) 99266-3224', 'label' => 'work'],
            ],
            'emails' => [
                ['email_address' => 'ada@example.test', 'label' => 'work'],
            ],
        ])->assertCreated();

        $uuid = $create->json('contact_uuid');
        $this->assertDatabaseHas('contacts', [
            'contact_uuid' => $uuid,
            'domain_uuid' => $domain,
            'first_name' => 'Ada',
            'owner_user_uuid' => null,
            'title' => 'Engineer',
            'department' => 'Operations',
        ]);
        $this->assertDatabaseHas('contact_phones', ['phoneable_id' => $uuid, 'phone_number' => '+5563992663223', 'label' => 'mobile']);
        $this->assertDatabaseHas('contact_phones', ['phoneable_id' => $uuid, 'phone_number' => '+5563992663224', 'label' => 'work']);
        $this->assertDatabaseHas('contact_emails', ['emailable_id' => $uuid, 'email_address' => 'ada@example.test', 'label' => 'work']);

        $organization = Organization::query()->where('domain_uuid', $domain)->where('name', 'Northwind Clinic')->firstOrFail();
        $contact = Contact::findOrFail($uuid);

        // Case-insensitive company reuse for a second contact.
        $second = $this->postJson('/api/contact-book', [
            'last_name' => 'Byron',
            'organization_name' => 'northwind clinic',
        ])->assertCreated();
        $this->assertDatabaseHas('contacts', [
            'contact_uuid' => $second->json('contact_uuid'),
            'organization_uuid' => $organization->organization_uuid,
        ]);
        $this->assertSame(1, Organization::query()->where('domain_uuid', $domain)->count());

        // Addresses are not exposed or changed by this screen.
        $contact->addresses()->create([
            'domain_uuid' => $domain,
            'label' => 'main',
            'street' => '1 Main Street',
        ]);

        $phones = $contact->phones()->orderBy('phone_number')->get();
        $keptPhone = $phones->firstWhere('label', 'mobile');
        $removedPhone = $phones->firstWhere('label', 'work');

        $show = $this->getJson('/api/contact-book/' . $uuid)->assertOk();
        $this->assertSame('Ada Lovelace', $show->json('item.name'));
        $this->assertSame('Northwind Clinic', $show->json('item.organization_name'));
        $this->assertCount(2, $show->json('item.phones'));
        $this->assertCount(1, $show->json('item.emails'));

        $this->putJson('/api/contact-book/' . $uuid, [
            'first_name' => 'Augusta',
            'last_name' => 'Lovelace',
            'organization_uuid' => $organization->organization_uuid,
            'visibility' => 'shared',
            'phones' => [
                ['phone_uuid' => $keptPhone->phone_uuid, 'phone_number' => '(63) 99266-3299', 'label' => 'mobile'],
            ],
            'emails' => [],
        ])->assertOk();

        $this->assertDatabaseHas('contacts', ['contact_uuid' => $uuid, 'first_name' => 'Augusta']);
        $this->assertDatabaseHas('contact_phones', ['phone_uuid' => $keptPhone->phone_uuid, 'phone_number' => '+5563992663299']);
        $this->assertDatabaseMissing('contact_phones', ['phone_uuid' => $removedPhone->phone_uuid]);
        $this->assertDatabaseMissing('contact_emails', ['emailable_id' => $uuid]);
        $this->assertDatabaseHas('contact_addresses', ['addressable_id' => $uuid, 'street' => '1 Main Street']);

        $this->deleteJson('/api/contact-book/' . $uuid)->assertOk();
        $this->assertDatabaseMissing('contacts', ['contact_uuid' => $uuid]);
        $this->assertDatabaseMissing('contact_phones', ['phoneable_id' => $uuid]);
        $this->assertDatabaseMissing('contact_emails', ['emailable_id' => $uuid]);
        $this->assertDatabaseMissing('contact_addresses', ['addressable_id' => $uuid]);
        $this->assertDatabaseHas('organizations', ['organization_uuid' => $organization->organization_uuid]);
    }

    public function test_created_contact_appears_in_existing_contact_options(): void
    {
        $domain = (string) Str::uuid();
        $this->setCountry($domain, 'BR');
        $this->setSession($domain, ['contact_view', 'contact_add']);
        $uuid = $this->postJson('/api/contact-book', [
            'first_name' => 'Fax',
            'last_name' => 'Recipient',
            'phones' => [['phone_number' => '(63) 99266-3223', 'label' => 'fax']],
        ])->assertCreated()->json('contact_uuid');

        $this->setSession($domain, ['fax_send']);
        $options = $this->getJson('/api/contacts/options?channel=fax')->assertOk()->json('options');
        $this->assertCount(1, $options);
        $this->assertSame($uuid, $options[0]['contact_uuid']);
        $this->assertSame('+5563992663223', $options[0]['value']);
    }

    public function test_phone_normalization_uses_only_the_domain_country_setting(): void
    {
        $domainWithoutCountry = (string) Str::uuid();
        $domainWithCountry = (string) Str::uuid();
        $this->setCountry($domainWithCountry, 'BR');

        // The schema seeds the system default country as US; it must not be assumed.
        $this->setSession($domainWithoutCountry, ['contact_view', 'contact_add']);
        $uuid = $this->postJson('/api/contact-book', [
            'first_name' => 'Local',
            'phones' => [['phone_number' => '(415) 555-0134', 'label' => 'work']],
        ])->assertCreated()->json('contact_uuid');
        $this->assertDatabaseHas('contact_phones', ['phoneable_id' => $uuid, 'phone_number' => '4155550134']);

        $internationalUuid = $this->postJson('/api/contact-book', [
            'first_name' => 'International',
            'phones' => [['phone_number' => '+1 415 555 0134', 'label' => 'work']],
        ])->assertCreated()->json('contact_uuid');

        // The list display also ignores the system default country: plain digits
        // stay as stored, while explicit international numbers still format.
        $withoutCountryList = $this->getJson('/api/contact-book/data')->assertOk();
        $listedPhones = collect($withoutCountryList->json('data'))->pluck('phone', 'contact_uuid');
        $this->assertSame('4155550134', $listedPhones[$uuid]);
        $this->assertSame('(415) 555-0134', $listedPhones[$internationalUuid]);

        $this->setSession($domainWithCountry, ['contact_view', 'contact_add']);
        $brUuid = $this->postJson('/api/contact-book', [
            'first_name' => 'Brazil',
            'phones' => [
                ['phone_number' => '(63) 99266-3223', 'label' => 'mobile'],
                ['phone_number' => '+1 415 555 0134', 'label' => 'work'],
                ['phone_number' => 'abc 123', 'label' => 'fax'],
            ],
        ])->assertCreated()->json('contact_uuid');
        $this->assertDatabaseHas('contact_phones', ['phoneable_id' => $brUuid, 'phone_number' => '+5563992663223']);
        $this->assertDatabaseHas('contact_phones', ['phoneable_id' => $brUuid, 'phone_number' => '+14155550134']);
        $this->assertDatabaseHas('contact_phones', ['phoneable_id' => $brUuid, 'phone_number' => '123']);

        $invalidPlusUuid = $this->postJson('/api/contact-book', [
            'first_name' => 'Invalid plus',
            'phones' => [['phone_number' => '+12 34 abc', 'label' => 'work']],
        ])->assertCreated()->json('contact_uuid');
        $this->assertDatabaseHas('contact_phones', ['phoneable_id' => $invalidPlusUuid, 'phone_number' => '+1234']);
    }

    public function test_private_visibility_is_enforced_for_list_show_update_and_delete(): void
    {
        $domain = (string) Str::uuid();
        $alice = (string) Str::uuid();
        $bob = (string) Str::uuid();

        $this->setSession($domain, ['contact_view', 'contact_add', 'contact_edit', 'contact_delete'], $alice);
        $privateUuid = $this->postJson('/api/contact-book', [
            'first_name' => 'Alice',
            'visibility' => 'private',
        ])->assertCreated()->json('contact_uuid');
        $sharedUuid = $this->postJson('/api/contact-book', [
            'first_name' => 'Shared',
            'visibility' => 'shared',
        ])->assertCreated()->json('contact_uuid');

        $this->assertDatabaseHas('contacts', ['contact_uuid' => $privateUuid, 'owner_user_uuid' => $alice]);
        $this->assertDatabaseHas('contacts', ['contact_uuid' => $sharedUuid, 'owner_user_uuid' => null]);

        $this->setSession($domain, ['contact_view', 'contact_add', 'contact_edit', 'contact_delete'], $bob);
        $list = $this->getJson('/api/contact-book/data')->assertOk();
        $this->assertSame([$sharedUuid], array_column($list->json('data'), 'contact_uuid'));

        $this->getJson('/api/contact-book/' . $privateUuid)->assertNotFound();
        $this->putJson('/api/contact-book/' . $privateUuid, ['first_name' => 'Stolen'])->assertNotFound();
        $this->deleteJson('/api/contact-book/' . $privateUuid)->assertNotFound();
        $this->assertDatabaseHas('contacts', ['contact_uuid' => $privateUuid, 'first_name' => 'Alice']);
    }

    public function test_bulk_delete_and_select_all_only_affect_visible_domain_contacts(): void
    {
        $domain = (string) Str::uuid();
        $otherDomain = (string) Str::uuid();
        $alice = (string) Str::uuid();
        $bob = (string) Str::uuid();

        $one = $this->createContact($domain, 'One', 'Contact');
        $two = $this->createContact($domain, 'Two', 'Contact');
        $privateAlice = $this->createContact($domain, 'Alice', 'Private', null, $alice);
        $foreign = $this->createContact($otherDomain, 'Foreign', 'Contact');
        foreach ([$one, $two, $foreign] as $contact) {
            $this->createPhone($contact, '+14155550100', 'work');
            $this->createEmail($contact, 'person@example.test', 'work');
        }
        $org = Organization::create(['domain_uuid' => $domain, 'name' => 'Keep Me']);
        $one->update(['organization_uuid' => $org->organization_uuid]);

        $this->setSession($domain, ['contact_view', 'contact_delete'], $bob);
        $this->postJson('/api/contact-book/select-all', ['filter' => []])
            ->assertOk()
            ->assertJsonCount(2, 'items');

        $this->postJson('/api/contact-book/bulk-delete', [
            'items' => [$one->contact_uuid, $two->contact_uuid, $privateAlice->contact_uuid, $foreign->contact_uuid],
        ])->assertOk()->assertJsonPath('messages.success.0', 'Deleted 2 contact(s).');

        $this->assertDatabaseMissing('contacts', ['contact_uuid' => $one->contact_uuid]);
        $this->assertDatabaseMissing('contacts', ['contact_uuid' => $two->contact_uuid]);
        $this->assertDatabaseHas('contacts', ['contact_uuid' => $privateAlice->contact_uuid]);
        $this->assertDatabaseHas('contacts', ['contact_uuid' => $foreign->contact_uuid]);
        $this->assertDatabaseMissing('contact_phones', ['phoneable_id' => $one->contact_uuid]);
        $this->assertDatabaseMissing('contact_emails', ['emailable_id' => $one->contact_uuid]);
        $this->assertDatabaseHas('organizations', ['organization_uuid' => $org->organization_uuid]);
    }

    public function test_permissions_protect_page_and_api_actions(): void
    {
        $domain = (string) Str::uuid();
        $contact = $this->createContact($domain, 'Ada', 'Lovelace');

        $this->setSession($domain, []);
        $this->get('/contacts')->assertRedirect('/');

        $this->setSession($domain, []);
        $this->getJson('/api/contact-book/data')->assertForbidden();
        $this->getJson('/api/contact-book/' . $contact->contact_uuid)->assertForbidden();
        $this->postJson('/api/contact-book/select-all')->assertForbidden();

        $this->setSession($domain, ['contact_add']);
        $this->postJson('/api/contact-book', ['first_name' => 'New'])->assertForbidden();

        $this->setSession($domain, ['contact_view']);
        $this->postJson('/api/contact-book', ['first_name' => 'New'])->assertForbidden();
        $this->putJson('/api/contact-book/' . $contact->contact_uuid, ['first_name' => 'New'])->assertForbidden();
        $this->deleteJson('/api/contact-book/' . $contact->contact_uuid)->assertForbidden();
        $this->postJson('/api/contact-book/bulk-delete', ['items' => [$contact->contact_uuid]])->assertForbidden();
        $this->assertDatabaseHas('contacts', ['contact_uuid' => $contact->contact_uuid, 'first_name' => 'Ada']);
    }

    public function test_server_side_validation_returns_field_errors(): void
    {
        $domain = (string) Str::uuid();
        $this->setCountry($domain, 'BR');
        $this->setSession($domain, ['contact_view', 'contact_add']);

        $this->postJson('/api/contact-book', [
            'first_name' => '',
            'last_name' => '',
        ])->assertUnprocessable()->assertJsonValidationErrors('first_name');

        $this->postJson('/api/contact-book', [
            'first_name' => 'Ada',
            'emails' => [['email_address' => 'not-an-email', 'label' => 'work']],
        ])->assertUnprocessable()->assertJsonValidationErrors('emails.0.email_address');

        $this->postJson('/api/contact-book', [
            'first_name' => 'Ada',
            'phones' => [
                ['phone_number' => '(63) 99266-3223', 'label' => 'mobile'],
                ['phone_number' => '+55 63 99266-3223', 'label' => 'work'],
            ],
        ])->assertUnprocessable()->assertJsonValidationErrors('phones.1.phone_number');

        $this->postJson('/api/contact-book', [
            'first_name' => 'Ada',
            'phones' => [['phone_number' => '   ', 'label' => 'work']],
        ])->assertUnprocessable()->assertJsonValidationErrors('phones.0.phone_number');

        $tooMany = [];
        for ($i = 0; $i < 11; $i++) {
            $tooMany[] = ['phone_number' => '+55639926632' . str_pad((string) $i, 2, '0', STR_PAD_LEFT), 'label' => 'work'];
        }
        $this->postJson('/api/contact-book', [
            'first_name' => 'Ada',
            'phones' => $tooMany,
        ])->assertUnprocessable()->assertJsonValidationErrors('phones');
    }

    public function test_long_notes_and_legacy_labels_are_accepted_and_preserved(): void
    {
        $domain = (string) Str::uuid();
        $this->setCountry($domain, 'BR');
        $this->setSession($domain, ['contact_view', 'contact_add', 'contact_edit']);

        $notes = rtrim(str_repeat('Imported note. ', 80));

        $created = $this->postJson('/api/contact-book', [
            'first_name' => 'Legacy',
            'notes' => $notes,
            'phones' => [['phone_number' => '(63) 99266-3223', 'label' => 'assistant']],
            'emails' => [['email_address' => 'legacy@example.test', 'label' => 'billing']],
        ])->assertCreated();

        $uuid = $created->json('contact_uuid');
        $this->assertDatabaseHas('contacts', ['contact_uuid' => $uuid, 'notes' => $notes]);
        $this->assertDatabaseHas('contact_phones', ['phoneable_id' => $uuid, 'label' => 'assistant']);
        $this->assertDatabaseHas('contact_emails', ['emailable_id' => $uuid, 'label' => 'billing']);

        $phone = DB::table('contact_phones')->where('phoneable_id', $uuid)->first();
        $email = DB::table('contact_emails')->where('emailable_id', $uuid)->first();

        $this->putJson('/api/contact-book/' . $uuid, [
            'first_name' => 'Legacy Edited',
            'notes' => $notes,
            'phones' => [[
                'phone_uuid' => $phone->phone_uuid,
                'phone_number' => $phone->phone_number,
                'label' => $phone->label,
            ]],
            'emails' => [[
                'email_uuid' => $email->email_uuid,
                'email_address' => $email->email_address,
                'label' => $email->label,
            ]],
        ])->assertOk();

        $this->assertDatabaseHas('contacts', ['contact_uuid' => $uuid, 'notes' => $notes]);
        $this->assertDatabaseHas('contact_phones', ['phone_uuid' => $phone->phone_uuid, 'label' => 'assistant']);
        $this->assertDatabaseHas('contact_emails', ['email_uuid' => $email->email_uuid, 'label' => 'billing']);

        $this->postJson('/api/contact-book', [
            'first_name' => 'Too long label',
            'phones' => [['phone_number' => '123', 'label' => str_repeat('x', 51)]],
        ])->assertUnprocessable()->assertJsonValidationErrors('phones.0.label');

        $this->postJson('/api/contact-book', [
            'first_name' => 'Too long email label',
            'emails' => [['email_address' => 'x@example.test', 'label' => str_repeat('x', 51)]],
        ])->assertUnprocessable()->assertJsonValidationErrors('emails.0.label');
    }

    public function test_company_from_another_domain_is_rejected(): void
    {
        $domain = (string) Str::uuid();
        $foreignOrg = Organization::create(['domain_uuid' => (string) Str::uuid(), 'name' => 'Foreign']);
        $this->setSession($domain, ['contact_view', 'contact_add']);

        $this->postJson('/api/contact-book', [
            'first_name' => 'Ada',
            'organization_uuid' => $foreignOrg->organization_uuid,
        ])->assertUnprocessable()->assertJsonValidationErrors('organization_uuid');
    }

    private function setSession(string $domainUuid, array|string $permissions, ?string $userUuid = null): void
    {
        $permissions = is_array($permissions) ? $permissions : [$permissions];

        session()->put('domain_uuid', $domainUuid);
        session()->put('permissions', array_map(
            fn ($permission) => (object) ['permission_name' => $permission],
            $permissions
        ));
        $this->actingAs((new User())->forceFill([
            'user_uuid' => $userUuid ?? auth()->id() ?? (string) Str::uuid(),
            'domain_uuid' => $domainUuid,
        ]));
    }

    private function setCountry(string $domainUuid, string $country): void
    {
        DB::table('v_domain_settings')->insert([
            'domain_setting_uuid' => (string) Str::uuid(),
            'domain_uuid' => $domainUuid,
            'domain_setting_category' => 'domain',
            'domain_setting_subcategory' => 'country',
            'domain_setting_name' => 'iso_code',
            'domain_setting_value' => $country,
            'domain_setting_enabled' => 'true',
        ]);
    }

    private function createContact(
        string $domainUuid,
        string $firstName,
        string $lastName,
        ?string $organizationUuid = null,
        ?string $ownerUserUuid = null
    ): Contact {
        return Contact::create([
            'domain_uuid' => $domainUuid,
            'organization_uuid' => $organizationUuid,
            'owner_user_uuid' => $ownerUserUuid,
            'first_name' => $firstName,
            'last_name' => $lastName,
        ]);
    }

    private function createPhone(Contact $contact, string $number, string $label): void
    {
        $contact->phones()->create([
            'phone_number' => $number,
            'label' => $label,
        ]);
    }

    private function createEmail(Contact $contact, string $address, string $label): void
    {
        $contact->emails()->create([
            'email_address' => $address,
            'label' => $label,
        ]);
    }

    private function createSchema(): void
    {
        Schema::create('organizations', function (Blueprint $table) {
            $table->string('organization_uuid')->primary();
            $table->string('domain_uuid')->nullable();
            $table->string('name');
            $table->string('website')->nullable();
            $table->text('notes')->nullable();
            $table->boolean('billing_enabled')->default(false);
            $table->timestamps();
        });

        Schema::create('contacts', function (Blueprint $table) {
            $table->string('contact_uuid')->primary();
            $table->string('domain_uuid');
            $table->string('organization_uuid')->nullable();
            $table->string('owner_user_uuid')->nullable();
            $table->string('first_name')->nullable();
            $table->string('last_name')->nullable();
            $table->string('title')->nullable();
            $table->string('department')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();
        });

        Schema::create('contact_phones', function (Blueprint $table) {
            $table->string('phone_uuid')->primary();
            $table->string('phoneable_type');
            $table->string('phoneable_id');
            $table->string('phone_number');
            $table->string('label')->default('work');
            $table->timestamps();
        });

        Schema::create('contact_emails', function (Blueprint $table) {
            $table->string('email_uuid')->primary();
            $table->string('emailable_type');
            $table->string('emailable_id');
            $table->string('email_address');
            $table->string('label')->default('work');
            $table->timestamps();
        });

        Schema::create('contact_addresses', function (Blueprint $table) {
            $table->string('address_uuid')->primary();
            $table->string('domain_uuid');
            $table->string('addressable_type');
            $table->string('addressable_id');
            $table->string('label')->default('main');
            $table->string('street')->nullable();
            $table->string('extended')->nullable();
            $table->string('city')->nullable();
            $table->string('region')->nullable();
            $table->string('postal_code')->nullable();
            $table->string('country_code')->default('US');
            $table->timestamps();
        });

        Schema::create('v_domain_settings', function (Blueprint $table) {
            $table->string('domain_setting_uuid')->primary();
            $table->string('domain_uuid');
            $table->string('domain_setting_category')->nullable();
            $table->string('domain_setting_subcategory')->nullable();
            $table->string('domain_setting_name')->nullable();
            $table->string('domain_setting_value')->nullable();
            $table->string('domain_setting_enabled')->nullable();
        });

        Schema::create('v_default_settings', function (Blueprint $table) {
            $table->string('default_setting_uuid')->primary();
            $table->string('default_setting_category')->nullable();
            $table->string('default_setting_subcategory')->nullable();
            $table->string('default_setting_name')->nullable();
            $table->string('default_setting_value')->nullable();
            $table->string('default_setting_enabled')->nullable();
        });

        DB::table('v_default_settings')->insert([
            'default_setting_uuid' => (string) Str::uuid(),
            'default_setting_category' => 'domain',
            'default_setting_subcategory' => 'country',
            'default_setting_name' => 'iso_code',
            'default_setting_value' => 'US',
            'default_setting_enabled' => 'true',
        ]);
    }
}
