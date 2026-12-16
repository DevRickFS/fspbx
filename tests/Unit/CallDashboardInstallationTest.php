<?php

namespace Tests\Unit;

use App\Support\DefaultMenu;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use ReflectionMethod;
use Tests\TestCase;

class CallDashboardInstallationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'database.default' => 'call_dashboard_install_test',
            'database.connections.call_dashboard_install_test' => [
                'driver' => 'sqlite',
                'database' => ':memory:',
                'prefix' => '',
            ],
            'cache.default' => 'array',
        ]);
        DB::purge('call_dashboard_install_test');

        Schema::create('v_permissions', function (Blueprint $table) {
            $table->string('permission_uuid')->nullable();
            $table->string('application_name')->nullable();
            $table->string('permission_name')->nullable();
            $table->string('insert_date')->nullable();
        });
        Schema::create('v_groups', function (Blueprint $table) {
            $table->string('group_uuid')->nullable();
            $table->string('group_name')->nullable();
        });
        Schema::create('v_group_permissions', function (Blueprint $table) {
            $table->string('group_permission_uuid')->nullable();
            $table->string('group_uuid')->nullable();
            $table->string('group_name')->nullable();
            $table->string('permission_name')->nullable();
            $table->string('permission_protected')->nullable();
            $table->string('permission_assigned')->nullable();
            $table->string('insert_date')->nullable();
        });

        foreach (['superadmin', 'admin', 'user'] as $group) {
            DB::table('v_groups')->insert(['group_uuid' => $group.'-uuid', 'group_name' => $group]);
        }
    }

    protected function tearDown(): void
    {
        DB::disconnect('call_dashboard_install_test');
        parent::tearDown();
    }

    public function test_call_dashboard_permission_is_seeded_for_admin_and_superadmin_only(): void
    {
        $seeder = new DatabaseSeeder();
        $newPermissions = (new ReflectionMethod($seeder, 'createPermissions'))->invoke($seeder);
        $this->assertContains('call_dashboard_view', $newPermissions);
        $this->assertDatabaseHas('v_permissions', [
            'application_name' => 'Call Dashboard',
            'permission_name' => 'call_dashboard_view',
        ]);

        (new ReflectionMethod($seeder, 'createGroupPermissions'))->invoke($seeder, $newPermissions);

        $grants = DB::table('v_group_permissions')
            ->where('permission_name', 'call_dashboard_view')
            ->orderBy('group_name')
            ->pluck('permission_assigned', 'group_name')
            ->all();
        $this->assertSame(['admin' => 'true', 'superadmin' => 'true'], $grants);

        (new ReflectionMethod($seeder, 'createPermissions'))->invoke($seeder);
        (new ReflectionMethod($seeder, 'createGroupPermissions'))->invoke($seeder, []);
        $this->assertSame(1, DB::table('v_permissions')->where('permission_name', 'call_dashboard_view')->count());
        $this->assertSame(2, DB::table('v_group_permissions')->where('permission_name', 'call_dashboard_view')->count());
    }

    public function test_default_menu_lists_call_dashboard_under_status_for_admin_and_superadmin(): void
    {
        $categories = DefaultMenu::categories('en-us');
        $match = null;
        foreach ($categories as $category) {
            foreach ($category['subcategories'] as $subcategory) {
                if ($subcategory['link'] === '/call-dashboard') {
                    $match = [$category, $subcategory];
                    break 2;
                }
            }
        }

        $this->assertNotNull($match);
        [$category, $item] = $match;
        $this->assertSame('Status', $category['title']);
        $this->assertSame('Call Dashboard', $item['title']);
        $this->assertSame(['superadmin', 'admin'], $item['groups']);
    }
}
