<?php

namespace Tests\Unit;

use App\Http\Controllers\CallDashboardController;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class CallDashboardHttpTest extends TestCase
{
    private const DOMAIN = '11111111-1111-4111-8111-111111111111';
    private const TIMEZONE = 'America/Araguaina';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'database.default' => 'call_dashboard_http_test',
            'database.connections.call_dashboard_http_test' => [
                'driver' => 'sqlite',
                'database' => ':memory:',
                'prefix' => '',
            ],
            'cache.default' => 'array',
            'session.driver' => 'array',
        ]);
        DB::purge('call_dashboard_http_test');

        Schema::create('v_xml_cdr', function (Blueprint $table) {
            $table->string('xml_cdr_uuid')->primary();
            $table->string('domain_uuid')->nullable();
            $table->string('direction')->nullable();
            $table->string('extension_uuid')->nullable();
            $table->string('call_center_queue_uuid')->nullable();
            $table->string('ring_group_uuid')->nullable();
            $table->string('sip_call_id')->nullable();
            $table->string('bridge_uuid')->nullable();
            $table->integer('start_epoch')->nullable();
            $table->integer('end_epoch')->nullable();
            $table->integer('billsec')->nullable();
            $table->integer('waitsec')->nullable();
            $table->string('status')->nullable();
            $table->string('hangup_cause')->nullable();
            $table->string('sip_hangup_disposition')->nullable();
            $table->boolean('voicemail_message')->nullable();
            $table->boolean('missed_call')->nullable();
            $table->string('cc_side')->nullable();
            $table->string('cc_agent_bridged')->nullable();
            $table->string('cc_cause')->nullable();
            $table->string('cc_cancel_reason')->nullable();
            $table->string('originating_leg_uuid')->nullable();
            $table->string('cc_member_session_uuid')->nullable();
            $table->string('cc_callback_attempt_uuid')->nullable();
            $table->string('last_app')->nullable();
            $table->string('last_arg')->nullable();
            $table->string('destination_number')->nullable();
        });
        Schema::create('v_call_center_queues', function (Blueprint $table) {
            $table->string('call_center_queue_uuid');
            $table->string('domain_uuid');
            $table->string('queue_extension')->nullable();
            $table->string('queue_name')->nullable();
        });
        Schema::create('v_ring_groups', function (Blueprint $table) {
            $table->string('ring_group_uuid');
            $table->string('domain_uuid');
            $table->string('ring_group_extension')->nullable();
            $table->string('ring_group_name')->nullable();
        });
        Schema::create('v_extensions', function (Blueprint $table) {
            $table->string('extension_uuid');
            $table->string('domain_uuid');
            $table->string('extension')->nullable();
            $table->string('effective_caller_id_name')->nullable();
        });

        Cache::put(self::DOMAIN.'_timeZone', self::TIMEZONE, 86400);
        app()->setLocale('en-us');

        // Register through the action array so names are visible while the lab's
        // compiled route cache is active and refreshNameLookups() is a no-op.
        $this->app['router']->get('/__call-dashboard', [
            'as' => 'call-dashboard.index',
            'uses' => CallDashboardController::class.'@index',
        ]);
        $this->app['router']->get('/__call-dashboard/data', [
            'as' => 'call-dashboard.data',
            'uses' => CallDashboardController::class.'@data',
        ]);
    }

    protected function tearDown(): void
    {
        DB::disconnect('call_dashboard_http_test');
        parent::tearDown();
    }

    public function test_page_redirects_and_data_endpoint_returns_403_without_permission(): void
    {
        $this->withSession(['domain_uuid' => self::DOMAIN, 'permissions' => []])
            ->get('/__call-dashboard')
            ->assertRedirect('/');

        $this->withSession(['domain_uuid' => self::DOMAIN, 'permissions' => []])
            ->get('/__call-dashboard/data')
            ->assertForbidden();
    }

    public function test_page_exposes_routes_options_and_default_period(): void
    {
        DB::table('v_extensions')->insert([
            'extension_uuid' => '11111111-1111-4111-8111-111111111111',
            'domain_uuid' => self::DOMAIN,
            'extension' => '102',
            'effective_caller_id_name' => 'Zoe',
        ]);
        DB::table('v_extensions')->insert([
            'extension_uuid' => '22222222-2222-4222-8222-222222222222',
            'domain_uuid' => self::DOMAIN,
            'extension' => '101',
            'effective_caller_id_name' => 'Alice',
        ]);
        $response = $this->withSession([
            'domain_uuid' => self::DOMAIN,
            'permissions' => [(object) ['permission_name' => 'call_dashboard_view']],
        ])->get('/__call-dashboard', ['X-Inertia' => 'true']);

        $response->assertOk();
        $this->assertSame('CallDashboard', $response->json('component'));
        $props = $response->json('props');
        $this->assertSame(self::TIMEZONE, $props['timezone']);
        $this->assertStringEndsWith('call-dashboard', $props['routes']['current_page']);
        $this->assertStringEndsWith('call-dashboard/data', $props['routes']['data_route']);
        $this->assertArrayNotHasKey('permissions', $props);
        $this->assertSame(
            ['101 - Alice', '102 - Zoe'],
            array_column($props['options']['extensions'], 'label')
        );
    }

    public function test_data_endpoint_returns_totals_and_validation_errors(): void
    {
        $at = Carbon::parse('2026-12-06 10:00:00', self::TIMEZONE)->getTimestamp();
        foreach ([
            ['a', 'inbound', 'answered', 60, 'bridge-a'],
            ['b', 'inbound', 'no_answer', 0, null],
            ['c', 'outbound', 'answered', 120, 'bridge-c'],
        ] as [$uuid, $direction, $status, $billsec, $bridge]) {
            DB::table('v_xml_cdr')->insert([
                'xml_cdr_uuid' => $uuid,
                'domain_uuid' => self::DOMAIN,
                'direction' => $direction,
                'sip_call_id' => $uuid,
                'bridge_uuid' => $bridge,
                'start_epoch' => $at,
                'billsec' => $billsec,
                'waitsec' => 10,
                'status' => $status,
                'hangup_cause' => 'NORMAL_CLEARING',
                'voicemail_message' => false,
                'missed_call' => false,
            ]);
        }

        $query = http_build_query([
            'filter' => [
                'dateRange' => [
                    Carbon::parse('2026-12-05 00:00:00', self::TIMEZONE)->toIso8601String(),
                    Carbon::parse('2026-12-11 23:59:59', self::TIMEZONE)->toIso8601String(),
                ],
                'result' => 'answered',
            ],
        ]);
        $response = $this->withSession([
            'domain_uuid' => self::DOMAIN,
            'permissions' => [(object) ['permission_name' => 'call_dashboard_view']],
        ])->get('/__call-dashboard/data?'.$query);

        $response->assertOk()
            ->assertJsonPath('kpis.total', 2)
            ->assertJsonPath('kpis.answered', 2)
            ->assertJsonPath('period.granularity', 'day');
        $this->assertSame([10], $response->json('series.hour_of_day.buckets'));
        $this->assertEqualsWithDelta(90.0, $response->json('series.hour_of_day.avg_talk_seconds.0'), 0.0001);
        $this->assertEqualsWithDelta(90.0, $response->json('series.avg_talk_seconds.1'), 0.0001);

        $this->withSession([
            'domain_uuid' => self::DOMAIN,
            'permissions' => [(object) ['permission_name' => 'call_dashboard_view']],
        ])->getJson('/__call-dashboard/data?filter[direction]=sideways')
            ->assertStatus(422)
            ->assertJsonValidationErrors(['filter.direction']);

        $this->withSession([
            'domain_uuid' => self::DOMAIN,
            'permissions' => [(object) ['permission_name' => 'call_dashboard_view']],
        ])->getJson('/__call-dashboard/data?filter[result]=sideways')
            ->assertStatus(422)
            ->assertJsonValidationErrors(['filter.result']);
    }
}
