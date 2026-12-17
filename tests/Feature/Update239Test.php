<?php

namespace Tests\Feature;

use App\Console\Commands\Updates\Update239;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

class Update239Test extends TestCase
{
    private string $databasePath;

    private string $menuUuid;

    private string $applicationsUuid;

    protected function setUp(): void
    {
        parent::setUp();

        $this->databasePath = sys_get_temp_dir() . '/fspbx-update239-' . bin2hex(random_bytes(8)) . '.sqlite';
        touch($this->databasePath);

        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => $this->databasePath,
            'logging.default' => 'null',
        ]);

        DB::purge('sqlite');
        DB::reconnect('sqlite');

        $this->createSchema();
        $this->seedMenu();
    }

    protected function tearDown(): void
    {
        DB::purge('sqlite');

        if (isset($this->databasePath) && is_file($this->databasePath)) {
            unlink($this->databasePath);
        }

        parent::tearDown();
    }

    public function test_remaps_legacy_contact_link_idempotently(): void
    {
        $legacyItemUuid = (string) Str::uuid();
        DB::table('v_menu_items')->insert([
            'menu_item_uuid' => $legacyItemUuid,
            'menu_uuid' => $this->menuUuid,
            'menu_item_parent_uuid' => $this->applicationsUuid,
            'menu_item_title' => 'Clients',
            'menu_item_link' => '/core/contacts/contacts.php',
            'menu_item_icon' => '',
            'menu_item_category' => 'internal',
            'menu_item_protected' => 'false',
            'menu_item_order' => 2,
        ]);

        $update = new Update239();

        $this->assertTrue($update->apply());
        $this->assertTrue($update->apply());

        $this->assertDatabaseMissing('v_menu_items', ['menu_item_link' => '/core/contacts/contacts.php']);
        $this->assertDatabaseHas('v_menu_items', [
            'menu_item_uuid' => $legacyItemUuid,
            'menu_item_link' => '/contacts',
            'menu_item_title' => 'Clients',
        ]);
        $this->assertSame(2, DB::table('v_menu_items')->where('menu_uuid', $this->menuUuid)->count());
        $this->assertSame(1, DB::table('v_menu_items')->where('menu_item_link', '/contacts')->count());
        $this->assertSame(1, DB::table('v_menu_languages')->where('menu_item_uuid', $legacyItemUuid)->count());
        $this->assertSame(2, DB::table('v_menu_item_groups')->where('menu_item_uuid', $legacyItemUuid)->count());
    }

    public function test_creates_contacts_menu_item_once_with_single_group_assignments(): void
    {
        $update = new Update239();

        $this->assertTrue($update->apply());
        $this->assertTrue($update->apply());

        $items = DB::table('v_menu_items')
            ->where('menu_uuid', $this->menuUuid)
            ->where('menu_item_link', '/contacts')
            ->get();

        $this->assertCount(1, $items);
        $item = $items->first();
        $this->assertSame($this->applicationsUuid, $item->menu_item_parent_uuid);
        $this->assertSame('Contacts', $item->menu_item_title);
        $this->assertSame(1, (int) $item->menu_item_order);
        $this->assertSame(1, DB::table('v_menu_languages')->where('menu_item_uuid', $item->menu_item_uuid)->count());

        $assignments = DB::table('v_menu_item_groups')
            ->where('menu_item_uuid', $item->menu_item_uuid)
            ->orderBy('group_name')
            ->pluck('group_name')
            ->all();
        $this->assertSame(['admin', 'superadmin'], $assignments);
        $this->assertSame(2, DB::table('v_menu_item_groups')->count());
    }

    private function seedMenu(): void
    {
        $this->menuUuid = (string) Str::uuid();
        $this->applicationsUuid = (string) Str::uuid();

        DB::table('v_menus')->insert([
            'menu_uuid' => $this->menuUuid,
            'menu_name' => 'fspbx',
            'menu_language' => 'en-us',
        ]);

        DB::table('v_menu_items')->insert([
            'menu_item_uuid' => $this->applicationsUuid,
            'menu_uuid' => $this->menuUuid,
            'menu_item_parent_uuid' => null,
            'menu_item_title' => 'Applications',
            'menu_item_link' => '/applications',
            'menu_item_order' => 1,
        ]);

        foreach (['superadmin', 'admin'] as $groupName) {
            DB::table('v_groups')->insert([
                'group_uuid' => (string) Str::uuid(),
                'domain_uuid' => null,
                'group_name' => $groupName,
            ]);
        }
    }

    private function createSchema(): void
    {
        Schema::create('v_menus', function (Blueprint $table) {
            $table->uuid('menu_uuid')->primary();
            $table->text('menu_name')->nullable();
            $table->text('menu_language')->nullable();
            $table->text('menu_description')->nullable();
        });

        Schema::create('v_menu_items', function (Blueprint $table) {
            $table->uuid('menu_item_uuid')->primary();
            $table->uuid('menu_uuid')->nullable();
            $table->uuid('menu_item_parent_uuid')->nullable();
            $table->text('menu_item_title')->nullable();
            $table->text('menu_item_link')->nullable();
            $table->text('menu_item_icon')->nullable();
            $table->text('menu_item_category')->nullable();
            $table->text('menu_item_protected')->nullable();
            $table->decimal('menu_item_order', 20, 0)->nullable();
        });

        Schema::create('v_menu_item_groups', function (Blueprint $table) {
            $table->uuid('menu_item_group_uuid')->primary();
            $table->uuid('menu_uuid')->nullable();
            $table->uuid('menu_item_uuid')->nullable();
            $table->text('group_name')->nullable();
            $table->uuid('group_uuid')->nullable();
        });

        Schema::create('v_menu_languages', function (Blueprint $table) {
            $table->uuid('menu_language_uuid')->primary();
            $table->uuid('menu_uuid')->nullable();
            $table->uuid('menu_item_uuid')->nullable();
            $table->text('menu_language')->nullable();
            $table->text('menu_item_title')->nullable();
        });

        Schema::create('v_groups', function (Blueprint $table) {
            $table->uuid('group_uuid')->primary();
            $table->uuid('domain_uuid')->nullable();
            $table->text('group_name')->nullable();
        });
    }
}
