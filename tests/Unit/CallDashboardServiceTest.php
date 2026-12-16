<?php

namespace Tests\Unit;

use App\Models\User;
use App\Services\CallDashboardService;
use App\Services\CallResultClassifier;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

class CallDashboardServiceTest extends TestCase
{
    private const DOMAIN = '11111111-1111-4111-8111-111111111111';
    private const OTHER_DOMAIN = '22222222-2222-4222-8222-222222222222';
    private const TIMEZONE = 'America/Araguaina';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'database.default' => 'call_dashboard_test',
            'database.connections.call_dashboard_test' => [
                'driver' => 'sqlite',
                'database' => ':memory:',
                'prefix' => '',
            ],
            'cache.default' => 'array',
            'session.driver' => 'array',
        ]);
        DB::purge('call_dashboard_test');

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
        Schema::create('v_ivr_menus', function (Blueprint $table) {
            $table->string('domain_uuid');
            $table->string('ivr_menu_extension')->nullable();
            $table->string('ivr_menu_name')->nullable();
        });
        Schema::create('v_dialplans', function (Blueprint $table) {
            $table->string('domain_uuid');
            $table->string('dialplan_number')->nullable();
            $table->string('dialplan_name')->nullable();
        });

        session(['domain_uuid' => self::DOMAIN, 'permissions' => []]);
        app()->setLocale('en-us');
        Cache::put(self::DOMAIN.'_timeZone', self::TIMEZONE, 86400);
        Cache::put(self::OTHER_DOMAIN.'_timeZone', self::TIMEZONE, 86400);
    }

    protected function tearDown(): void
    {
        DB::disconnect('call_dashboard_test');
        parent::tearDown();
    }

    public function test_counting_rule_excludes_lose_race_and_secondary_legs_but_keeps_callbacks_and_null_hangup(): void
    {
        $at = $this->epoch('2026-12-06 10:00:00');
        $this->insertCdr(['xml_cdr_uuid' => 'main-null-hangup', 'start_epoch' => $at, 'hangup_cause' => null]);
        $this->insertCdr(['xml_cdr_uuid' => 'lose-race', 'start_epoch' => $at, 'hangup_cause' => 'LOSE_RACE']);
        $this->insertCdr(['xml_cdr_uuid' => 'secondary-origin', 'start_epoch' => $at, 'originating_leg_uuid' => 'parent']);
        $this->insertCdr(['xml_cdr_uuid' => 'secondary-queue', 'start_epoch' => $at, 'cc_member_session_uuid' => 'session']);
        $this->insertCdr(['xml_cdr_uuid' => 'callback-direct', 'start_epoch' => $at, 'cc_callback_attempt_uuid' => 'attempt-a']);
        $this->insertCdr([
            'xml_cdr_uuid' => 'callback-with-parent',
            'start_epoch' => $at,
            'originating_leg_uuid' => 'parent',
            'cc_member_session_uuid' => 'session',
            'cc_callback_attempt_uuid' => 'attempt-b',
        ]);
        $this->insertCdr(['xml_cdr_uuid' => 'other-domain', 'domain_uuid' => self::OTHER_DOMAIN, 'start_epoch' => $at]);

        $result = $this->service()->dashboard(self::DOMAIN, $this->range());

        $this->assertSame(3, $result['kpis']['total']);
        $this->assertSame(3, $result['kpis']['answered']);
        $this->assertSame(3, $this->resultTotal($result, CallResultClassifier::ANSWERED));
    }

    public function test_classifies_all_legacy_results_with_precedence_and_boundaries(): void
    {
        $at = $this->epoch('2026-12-06 10:00:00');
        $groupId = '33333333-3333-4333-8333-333333333333';
        DB::table('v_ring_groups')->insert([
            'ring_group_uuid' => $groupId, 'domain_uuid' => self::DOMAIN,
            'ring_group_extension' => '8000', 'ring_group_name' => 'Sales',
        ]);

        $this->insertCdr([
            'xml_cdr_uuid' => 'answered-bridge', 'bridge_uuid' => 'bridge-answered',
            'billsec' => 60, 'status' => 'missed', 'missed_call' => true, 'start_epoch' => $at,
        ]);
        $this->insertCdr([
            'xml_cdr_uuid' => 'answered-child', 'bridge_uuid' => 'bridge-child',
            'billsec' => 0, 'status' => 'missed', 'missed_call' => true, 'start_epoch' => $at,
        ]);
        $this->insertCdr([
            'xml_cdr_uuid' => 'answered-child-leg', 'bridge_uuid' => 'bridge-child',
            'billsec' => 40, 'originating_leg_uuid' => 'parent', 'start_epoch' => $at,
        ]);
        $this->insertCdr([
            'xml_cdr_uuid' => 'answered-before-failure', 'bridge_uuid' => 'bridge-failure',
            'billsec' => 30, 'hangup_cause' => 'GATEWAY_DOWN', 'start_epoch' => $at,
        ]);

        $this->insertCdr([
            'xml_cdr_uuid' => 'cancelled-boundary', 'bridge_uuid' => null,
            'hangup_cause' => 'ORIGINATOR_CANCEL', 'sip_hangup_disposition' => 'recv_cancel',
            'start_epoch' => $at, 'end_epoch' => $at + 1, 'billsec' => 0,
        ]);
        $this->insertCdr([
            'xml_cdr_uuid' => 'abandoned-boundary', 'bridge_uuid' => null,
            'hangup_cause' => 'ORIGINATOR_CANCEL', 'sip_hangup_disposition' => 'recv_cancel',
            'start_epoch' => $at, 'end_epoch' => $at + 2, 'billsec' => 0,
        ]);
        $this->insertCdr([
            'xml_cdr_uuid' => 'abandoned-recv-bye-null', 'bridge_uuid' => null,
            'missed_call' => true, 'sip_hangup_disposition' => 'recv_bye',
            'hangup_cause' => 'NORMAL_CLEARING', 'billsec' => 0, 'start_epoch' => $at,
        ]);
        $this->insertCdr([
            'xml_cdr_uuid' => 'abandoned-recv-bye-empty', 'bridge_uuid' => '',
            'missed_call' => true, 'sip_hangup_disposition' => 'recv_bye',
            'hangup_cause' => 'NORMAL_CLEARING', 'billsec' => 0, 'start_epoch' => $at,
        ]);

        foreach (CallResultClassifier::TECHNICAL_FAILURE_CAUSES as $index => $cause) {
            $overrides = [
                'xml_cdr_uuid' => 'technical-'.$index,
                'bridge_uuid' => null,
                'hangup_cause' => $cause,
                'billsec' => 0,
                'start_epoch' => $at,
            ];
            if ($cause === 'NO_ROUTE_DESTINATION') {
                $overrides['ring_group_uuid'] = $groupId;
                $overrides['missed_call'] = true;
                $overrides['sip_hangup_disposition'] = 'send_bye';
            }
            $this->insertCdr($overrides);
        }

        $this->insertCdr([
            'xml_cdr_uuid' => 'not-answered-null', 'bridge_uuid' => null,
            'ring_group_uuid' => $groupId, 'missed_call' => true,
            'sip_hangup_disposition' => 'send_bye', 'hangup_cause' => 'NORMAL_CLEARING',
            'billsec' => 0, 'start_epoch' => $at,
        ]);
        $this->insertCdr([
            'xml_cdr_uuid' => 'not-answered-empty', 'bridge_uuid' => '',
            'ring_group_uuid' => $groupId, 'missed_call' => true,
            'sip_hangup_disposition' => 'send_bye', 'hangup_cause' => 'NORMAL_CLEARING',
            'billsec' => 0, 'start_epoch' => $at,
        ]);
        $this->insertCdr([
            'xml_cdr_uuid' => 'flow-closed', 'bridge_uuid' => null,
            'ring_group_uuid' => $groupId, 'missed_call' => false,
            'sip_hangup_disposition' => 'send_refuse', 'hangup_cause' => 'NORMAL_CLEARING',
            'billsec' => 0, 'start_epoch' => $at,
        ]);
        $this->insertCdr([
            'xml_cdr_uuid' => 'other-answered-without-bridge', 'bridge_uuid' => null,
            'status' => 'answered', 'billsec' => 60, 'hangup_cause' => 'NORMAL_CLEARING',
            'start_epoch' => $at,
        ]);

        $expected = [
            CallResultClassifier::ANSWERED => 3,
            CallResultClassifier::CANCELLED => 1,
            CallResultClassifier::ABANDONED => 3,
            CallResultClassifier::NOT_ANSWERED => 2,
            CallResultClassifier::FLOW_CLOSED => 1,
            CallResultClassifier::TECHNICAL_FAILURE => count(CallResultClassifier::TECHNICAL_FAILURE_CAUSES),
            CallResultClassifier::OTHER => 1,
        ];

        $service = $this->service();
        $result = $service->dashboard(self::DOMAIN, $this->range());

        $this->assertSame(array_keys($expected), array_column($result['results'], 'key'));
        $this->assertSame($expected, $this->resultTotals($result));
        $this->assertSame(array_sum($expected), $result['kpis']['total']);
        $this->assertSame(3, $result['kpis']['answered']);
        $this->assertSame(
            array_sum($expected),
            array_sum(array_merge(...array_column($result['series']['series'], 'data')))
        );

        foreach ($expected as $key => $total) {
            $filtered = $service->dashboard(self::DOMAIN, $this->range(['result' => $key]));
            $this->assertSame($total, $filtered['kpis']['total'], $key);
            $this->assertSame(
                $key === CallResultClassifier::ANSWERED ? $total : 0,
                $filtered['kpis']['answered'],
                $key
            );
        }
    }

    public function test_child_leg_outside_period_filters_and_domain_still_answers_main(): void
    {
        $groupId = '44444444-4444-4444-8444-444444444444';
        DB::table('v_ring_groups')->insert([
            'ring_group_uuid' => $groupId, 'domain_uuid' => self::DOMAIN,
            'ring_group_extension' => '8100', 'ring_group_name' => 'Support',
        ]);
        $at = $this->epoch('2026-12-06 10:00:00');
        $mainUuid = '55555555-5555-4555-8555-555555555555';

        $this->insertCdr([
            'xml_cdr_uuid' => $mainUuid, 'bridge_uuid' => 'shared-bridge',
            'direction' => 'inbound', 'ring_group_uuid' => $groupId,
            'billsec' => 0, 'status' => 'missed', 'missed_call' => true,
            'start_epoch' => $at,
        ]);
        $this->insertCdr([
            'xml_cdr_uuid' => 'child-outside-period', 'bridge_uuid' => 'shared-bridge',
            'direction' => 'outbound', 'billsec' => 60,
            'start_epoch' => $this->epoch('2026-12-20 10:00:00'),
        ]);
        $this->insertCdr([
            'xml_cdr_uuid' => 'child-other-domain', 'domain_uuid' => self::OTHER_DOMAIN,
            'bridge_uuid' => 'shared-bridge', 'direction' => 'inbound',
            'billsec' => 90, 'start_epoch' => $at,
        ]);
        $this->insertCdr([
            'xml_cdr_uuid' => 'child-secondary-leg', 'bridge_uuid' => 'shared-bridge',
            'direction' => 'outbound', 'originating_leg_uuid' => $mainUuid,
            'billsec' => 30, 'start_epoch' => $at,
        ]);

        $result = $this->service()->dashboard(self::DOMAIN, $this->range([
            'direction' => 'inbound',
            'ring_group_uuid' => $groupId,
        ]));

        $this->assertSame(1, $result['kpis']['total']);
        $this->assertSame(1, $result['kpis']['answered']);
        $this->assertSame(1, $this->resultTotal($result, CallResultClassifier::ANSWERED));
        $this->assertSame(['key' => 'inbound', 'total' => 1], $result['directions'][0]);
    }

    public function test_child_leg_subquery_repeats_partial_index_predicate(): void
    {
        $sql = CallResultClassifier::sql('v_xml_cdr');

        $this->assertMatchesRegularExpression(
            "/EXISTS \(SELECT 1 FROM v_xml_cdr AS result_child"
            ." WHERE result_child\.bridge_uuid = v_xml_cdr\.bridge_uuid"
            ." AND result_child\.xml_cdr_uuid <> v_xml_cdr\.xml_cdr_uuid"
            ." AND result_child\.bridge_uuid IS NOT NULL AND result_child\.bridge_uuid <> ''"
            ." AND result_child\.billsec > 0\)/",
            $sql
        );
    }

    public function test_filters_and_breakdowns_cover_directions_results_and_technical_statuses(): void
    {
        $at = $this->epoch('2026-12-06 10:00:00');
        $this->insertCdr([
            'xml_cdr_uuid' => 'inbound-answered', 'direction' => 'inbound', 'status' => 'answered',
            'start_epoch' => $at, 'billsec' => 120, 'waitsec' => 20, 'sip_call_id' => 'call-a',
        ]);
        $this->insertCdr([
            'xml_cdr_uuid' => 'outbound-answered', 'direction' => 'outbound', 'status' => 'answered',
            'start_epoch' => $at, 'billsec' => 60, 'waitsec' => 10, 'sip_call_id' => 'call-b',
        ]);
        $this->insertCdr([
            'xml_cdr_uuid' => 'local-cancelled', 'direction' => 'local', 'status' => 'no_answer',
            'bridge_uuid' => null, 'hangup_cause' => 'ORIGINATOR_CANCEL',
            'sip_hangup_disposition' => 'recv_cancel', 'start_epoch' => $at, 'end_epoch' => $at + 1,
            'billsec' => 0, 'waitsec' => 5, 'sip_call_id' => 'call-c',
        ]);
        $this->insertCdr([
            'xml_cdr_uuid' => 'unclassified-null-status', 'direction' => null, 'status' => null,
            'bridge_uuid' => null, 'hangup_cause' => 'NORMAL_CLEARING', 'start_epoch' => $at,
            'billsec' => null, 'waitsec' => null, 'sip_call_id' => null,
        ]);
        $this->insertCdr([
            'xml_cdr_uuid' => 'unclassified-other-direction', 'direction' => 'failed', 'status' => 'failed',
            'bridge_uuid' => null, 'hangup_cause' => 'NORMAL_CLEARING', 'start_epoch' => $at,
            'billsec' => null, 'waitsec' => 3, 'sip_call_id' => 'call-d',
        ]);
        $this->insertCdr([
            'xml_cdr_uuid' => 'voicemail-row', 'direction' => 'inbound', 'status' => 'voicemail',
            'voicemail_message' => true, 'start_epoch' => $at, 'billsec' => 30, 'waitsec' => 8,
            'sip_call_id' => 'call-e',
        ]);
        $this->insertCdr([
            'xml_cdr_uuid' => 'voicemail-callback-requested', 'direction' => 'inbound', 'status' => 'callback_requested',
            'voicemail_message' => true, 'start_epoch' => $at, 'billsec' => 30, 'waitsec' => 8,
            'sip_call_id' => 'call-f',
        ]);

        $service = $this->service();
        $all = $service->dashboard(self::DOMAIN, $this->range());
        $this->assertSame(7, $all['kpis']['total']);
        $this->assertSame(4, $all['kpis']['answered']);
        $this->assertSame(4, $this->resultTotal($all, CallResultClassifier::ANSWERED));
        $this->assertSame(1, $this->resultTotal($all, CallResultClassifier::CANCELLED));
        $this->assertSame(2, $this->resultTotal($all, CallResultClassifier::OTHER));
        $this->assertSame(7, array_sum($this->resultTotals($all)));

        $inbound = $service->dashboard(self::DOMAIN, $this->range(['direction' => 'inbound']));
        $this->assertSame(3, $inbound['kpis']['total']);
        $outbound = $service->dashboard(self::DOMAIN, $this->range(['direction' => 'outbound']));
        $this->assertSame(1, $outbound['kpis']['total']);
        $local = $service->dashboard(self::DOMAIN, $this->range(['direction' => 'local']));
        $this->assertSame(1, $local['kpis']['total']);
        $unclassified = $service->dashboard(self::DOMAIN, $this->range(['direction' => 'unclassified']));
        $this->assertSame(2, $unclassified['kpis']['total']);

        $answered = $service->dashboard(self::DOMAIN, $this->range(['result' => CallResultClassifier::ANSWERED]));
        $this->assertSame(4, $answered['kpis']['total']);
        $other = $service->dashboard(self::DOMAIN, $this->range(['result' => CallResultClassifier::OTHER]));
        $this->assertSame(2, $other['kpis']['total']);
        $cancelled = $service->dashboard(self::DOMAIN, $this->range(['result' => CallResultClassifier::CANCELLED]));
        $this->assertSame(1, $cancelled['kpis']['total']);

        $directionTotals = array_column($all['directions'], 'total', 'key');
        $this->assertSame(['inbound' => 3, 'outbound' => 1, 'local' => 1, 'unclassified' => 2], $directionTotals);
        $this->assertSame(7, array_sum($directionTotals));
        $this->assertSame(7, array_sum(array_column($all['statuses'], 'total')));
    }

    public function test_result_filter_combines_with_direction_and_ring_group(): void
    {
        $groupId = '33333333-3333-4333-8333-333333333333';
        $otherGroupId = '99999999-9999-4999-8999-999999999999';
        DB::table('v_ring_groups')->insert([
            'ring_group_uuid' => $groupId, 'domain_uuid' => self::DOMAIN,
            'ring_group_extension' => '8000', 'ring_group_name' => 'Sales',
        ]);
        $at = $this->epoch('2026-12-06 10:00:00');
        foreach ([
            ['match', 'inbound', $groupId, 'answered'],
            ['wrong-direction', 'outbound', $groupId, 'answered'],
            ['wrong-group', 'inbound', $otherGroupId, 'answered'],
            ['wrong-result', 'inbound', $groupId, 'other'],
        ] as [$uuid, $direction, $group, $result]) {
            $this->insertCdr([
                'xml_cdr_uuid' => $uuid,
                'direction' => $direction,
                'ring_group_uuid' => $group,
                'status' => 'answered',
                'bridge_uuid' => $result === 'answered' ? 'bridge-'.$uuid : null,
                'billsec' => $result === 'answered' ? 30 : 0,
                'hangup_cause' => 'NORMAL_CLEARING',
                'start_epoch' => $at,
            ]);
        }

        $service = $this->service();
        $result = $service->dashboard(self::DOMAIN, $this->range([
            'direction' => 'inbound',
            'ring_group_uuid' => $groupId,
            'result' => CallResultClassifier::ANSWERED,
        ]));

        $this->assertSame(1, $result['kpis']['total']);
        $this->assertSame(1, $result['kpis']['answered']);
        $this->assertSame(['key' => 'inbound', 'total' => 1], $result['directions'][0]);
        $this->assertSame(1, $this->resultTotal($result, CallResultClassifier::ANSWERED));
        $this->assertSame(1, array_sum(array_merge(...array_column($result['series']['series'], 'data'))));

        $byGroup = $service->dashboard(self::DOMAIN, $this->range([
            'direction' => 'inbound',
            'ring_group_uuid' => $groupId,
        ]));
        $this->assertSame(2, $byGroup['kpis']['total']);
        $this->assertSame(2, array_sum($this->resultTotals($byGroup)));

        $answeredOnly = $service->dashboard(self::DOMAIN, $this->range([
            'result' => CallResultClassifier::ANSWERED,
        ]));
        $this->assertSame(3, $answeredOnly['kpis']['total']);
        $this->assertSame(4, $service->dashboard(self::DOMAIN, $this->range())['kpis']['total']);
    }

    public function test_cross_domain_rows_and_foreign_uuids_are_excluded_and_options_are_domain_scoped(): void
    {
        $ownQueue = '44444444-4444-4444-8444-444444444444';
        $ownGroup = '55555555-5555-4555-8555-555555555555';
        $ownExtension = '66666666-6666-4666-8666-666666666666';
        $foreignQueue = '77777777-7777-4777-8777-777777777777';
        $foreignGroup = '88888888-8888-4888-8888-888888888888';
        $foreignExtension = '99999999-9999-4999-8999-999999999999';

        DB::table('v_call_center_queues')->insert([
            ['call_center_queue_uuid' => $ownQueue, 'domain_uuid' => self::DOMAIN, 'queue_extension' => '9000', 'queue_name' => 'Support'],
            ['call_center_queue_uuid' => $foreignQueue, 'domain_uuid' => self::OTHER_DOMAIN, 'queue_extension' => '9100', 'queue_name' => 'Foreign Queue'],
        ]);
        DB::table('v_ring_groups')->insert([
            ['ring_group_uuid' => $ownGroup, 'domain_uuid' => self::DOMAIN, 'ring_group_extension' => '8000', 'ring_group_name' => 'Sales'],
            ['ring_group_uuid' => $foreignGroup, 'domain_uuid' => self::OTHER_DOMAIN, 'ring_group_extension' => '8100', 'ring_group_name' => 'Foreign Group'],
        ]);
        DB::table('v_extensions')->insert([
            ['extension_uuid' => $ownExtension, 'domain_uuid' => self::DOMAIN, 'extension' => '100', 'effective_caller_id_name' => 'Alice'],
            ['extension_uuid' => $foreignExtension, 'domain_uuid' => self::OTHER_DOMAIN, 'extension' => '200', 'effective_caller_id_name' => 'Bob'],
        ]);

        $at = $this->epoch('2026-12-06 10:00:00');
        $this->insertCdr([
            'xml_cdr_uuid' => 'own-row', 'start_epoch' => $at,
            'call_center_queue_uuid' => $ownQueue, 'ring_group_uuid' => $ownGroup, 'extension_uuid' => $ownExtension,
        ]);
        $this->insertCdr([
            'xml_cdr_uuid' => 'current-domain-foreign-reference', 'start_epoch' => $at,
            'call_center_queue_uuid' => $foreignQueue, 'ring_group_uuid' => $foreignGroup, 'extension_uuid' => $foreignExtension,
        ]);
        $this->insertCdr([
            'xml_cdr_uuid' => 'other-domain-row', 'domain_uuid' => self::OTHER_DOMAIN, 'start_epoch' => $at,
            'call_center_queue_uuid' => $ownQueue, 'ring_group_uuid' => $ownGroup, 'extension_uuid' => $ownExtension,
        ]);

        $service = $this->service();
        $all = $service->dashboard(self::DOMAIN, $this->range());
        $this->assertSame(2, $all['kpis']['total']);

        foreach ([
            ['call_center_queue_uuid', $foreignQueue],
            ['ring_group_uuid', $foreignGroup],
            ['extension_uuid', $foreignExtension],
        ] as [$filter, $uuid]) {
            $result = $service->dashboard(self::DOMAIN, $this->range([$filter => $uuid]));
            $this->assertSame(0, $result['kpis']['total'], $filter);
        }

        $this->assertSame(1, $service->dashboard(self::DOMAIN, $this->range(['call_center_queue_uuid' => $ownQueue]))['kpis']['total']);
        $this->assertSame(1, $service->dashboard(self::DOMAIN, $this->range(['ring_group_uuid' => $ownGroup]))['kpis']['total']);
        $this->assertSame(1, $service->dashboard(self::DOMAIN, $this->range(['extension_uuid' => $ownExtension]))['kpis']['total']);

        $options = $service->filterOptions(self::DOMAIN);
        $this->assertSame([['value' => $ownQueue, 'label' => '9000 - Support']], $options['queues']);
        $this->assertSame([['value' => $ownGroup, 'label' => '8000 - Sales']], $options['ring_groups']);
        $this->assertSame([['value' => $ownExtension, 'label' => '100 - Alice']], $options['extensions']);
    }

    public function test_self_records_force_own_extension_and_no_extension_sees_zero(): void
    {
        $ownExtension = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa';
        $otherExtension = 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb';
        DB::table('v_extensions')->insert([
            ['extension_uuid' => $ownExtension, 'domain_uuid' => self::DOMAIN, 'extension' => '100', 'effective_caller_id_name' => 'Alice'],
            ['extension_uuid' => $otherExtension, 'domain_uuid' => self::DOMAIN, 'extension' => '200', 'effective_caller_id_name' => 'Bob'],
        ]);

        $at = $this->epoch('2026-12-06 10:00:00');
        $this->insertCdr(['xml_cdr_uuid' => 'own', 'extension_uuid' => $ownExtension, 'start_epoch' => $at]);
        $this->insertCdr(['xml_cdr_uuid' => 'other', 'extension_uuid' => $otherExtension, 'start_epoch' => $at]);

        $this->grant(['call_dashboard_view', 'xml_cdr_view_self_records']);
        $user = new User();
        $user->extension_uuid = $ownExtension;
        auth()->setUser($user);

        $service = $this->service();
        $result = $service->dashboard(self::DOMAIN, $this->range(['extension_uuid' => $otherExtension]));
        $this->assertSame(1, $result['kpis']['total']);
        $this->assertSame(['key' => 'inbound', 'total' => 1], $result['directions'][0]);
        $this->assertSame(
            [['value' => $ownExtension, 'label' => '100 - Alice']],
            $service->filterOptions(self::DOMAIN)['extensions']
        );

        $userWithoutExtension = new User();
        $userWithoutExtension->extension_uuid = null;
        auth()->setUser($userWithoutExtension);

        $empty = $service->dashboard(self::DOMAIN, $this->range(['extension_uuid' => $ownExtension]));
        $this->assertSame(0, $empty['kpis']['total']);
        $this->assertSame([], $service->filterOptions(self::DOMAIN)['extensions']);
    }

    public function test_view_all_records_permission_keeps_self_restriction_disabled(): void
    {
        $ownExtension = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa';
        $otherExtension = 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb';
        $at = $this->epoch('2026-12-06 10:00:00');
        $this->insertCdr(['xml_cdr_uuid' => 'own', 'extension_uuid' => $ownExtension, 'start_epoch' => $at]);
        $this->insertCdr(['xml_cdr_uuid' => 'other', 'extension_uuid' => $otherExtension, 'start_epoch' => $at]);

        $this->grant(['call_dashboard_view', 'xml_cdr_view_self_records', 'xml_cdr_view_all_records']);
        $user = new User();
        $user->extension_uuid = $ownExtension;
        auth()->setUser($user);

        $result = $this->service()->dashboard(self::DOMAIN, $this->range());
        $this->assertSame(2, $result['kpis']['total']);
    }

    public function test_kpis_averages_unique_calls_minutes_and_zero_state(): void
    {
        $at = $this->epoch('2026-12-06 10:00:00');
        $this->insertCdr([
            'xml_cdr_uuid' => 'answered-1', 'status' => 'answered', 'billsec' => 100, 'waitsec' => 20,
            'sip_call_id' => 'shared-call', 'start_epoch' => $at,
        ]);
        $this->insertCdr([
            'xml_cdr_uuid' => 'answered-2', 'status' => 'answered', 'billsec' => 140, 'waitsec' => null,
            'sip_call_id' => 'shared-call', 'start_epoch' => $at,
        ]);
        $this->insertCdr([
            'xml_cdr_uuid' => 'other-1', 'status' => 'no_answer', 'bridge_uuid' => null,
            'hangup_cause' => 'NORMAL_CLEARING', 'billsec' => 0, 'waitsec' => 10,
            'sip_call_id' => null, 'start_epoch' => $at,
        ]);
        $this->insertCdr([
            'xml_cdr_uuid' => 'other-2', 'status' => 'busy', 'bridge_uuid' => null,
            'hangup_cause' => 'NORMAL_CLEARING', 'billsec' => 900, 'waitsec' => null,
            'sip_call_id' => null, 'start_epoch' => $at,
        ]);

        $result = $this->service()->dashboard(self::DOMAIN, $this->range());
        $this->assertSame(4, $result['kpis']['total']);
        $this->assertSame(2, $result['kpis']['answered']);
        $this->assertEqualsWithDelta(0.5, $result['kpis']['answer_rate'], 0.0001);
        $this->assertEqualsWithDelta(19.0, $result['kpis']['minutes'], 0.0001);
        $this->assertEqualsWithDelta(120.0, $result['kpis']['avg_talk_seconds'], 0.0001);
        $this->assertEqualsWithDelta(20.0, $result['kpis']['avg_wait_seconds'], 0.0001);
        $this->assertSame(3, $result['kpis']['unique_calls']);
        $this->assertSame(2, $this->resultTotal($result, CallResultClassifier::ANSWERED));
        $this->assertSame(2, $this->resultTotal($result, CallResultClassifier::OTHER));
        $this->assertEqualsWithDelta(0.5, $this->resultRow($result, CallResultClassifier::ANSWERED)['percent'], 0.0001);
        $this->assertEqualsWithDelta(4.0, $this->resultRow($result, CallResultClassifier::ANSWERED)['minutes'], 0.0001);
        $this->assertEqualsWithDelta(15.0, $this->resultRow($result, CallResultClassifier::OTHER)['minutes'], 0.0001);

        $empty = $this->service()->dashboard(self::DOMAIN, $this->range(['direction' => 'local']));
        $this->assertSame(0, $empty['kpis']['total']);
        $this->assertSame(0, $empty['kpis']['answered']);
        $this->assertNull($empty['kpis']['answer_rate']);
        $this->assertEqualsWithDelta(0.0, $empty['kpis']['minutes'], 0.0001);
        $this->assertNull($empty['kpis']['avg_talk_seconds']);
        $this->assertNull($empty['kpis']['avg_wait_seconds']);
        $this->assertNull($empty['kpis']['min_talk_seconds']);
        $this->assertNull($empty['kpis']['max_talk_seconds']);
        $this->assertNull($empty['kpis']['min_wait_seconds']);
        $this->assertNull($empty['kpis']['max_wait_seconds']);
        $this->assertSame(0, $empty['kpis']['unique_calls']);
        $this->assertSame(CallResultClassifier::RESULTS, array_column($empty['results'], 'key'));
        $this->assertSame(array_fill_keys(CallResultClassifier::RESULTS, 0), $this->resultTotals($empty));
        $this->assertSame(0, array_sum(array_column($empty['directions'], 'total')));
        $this->assertSame([], $empty['statuses']);
        $this->assertSame(CallResultClassifier::RESULTS, array_column($empty['series']['series'], 'key'));
        $this->assertSame(0, array_sum(array_merge(...array_column($empty['series']['series'], 'data'))));
    }

    public function test_talk_and_wait_min_max_use_only_answered_calls_with_filters_and_domain(): void
    {
        $at = $this->epoch('2026-12-06 10:00:00');
        $this->insertCdr([
            'xml_cdr_uuid' => 'answered-short', 'direction' => 'inbound', 'status' => 'answered',
            'billsec' => 10, 'waitsec' => 0, 'start_epoch' => $at,
        ]);
        $this->insertCdr([
            'xml_cdr_uuid' => 'answered-long', 'direction' => 'inbound', 'status' => 'answered',
            'billsec' => 200, 'waitsec' => 30, 'start_epoch' => $at,
        ]);
        $this->insertCdr([
            'xml_cdr_uuid' => 'answered-null-wait', 'direction' => 'inbound', 'status' => 'answered',
            'billsec' => 50, 'waitsec' => null, 'start_epoch' => $at,
        ]);
        $this->insertCdr([
            'xml_cdr_uuid' => 'not-answered', 'direction' => 'inbound', 'status' => 'no_answer',
            'bridge_uuid' => null, 'hangup_cause' => 'NORMAL_CLEARING',
            'billsec' => 999, 'waitsec' => 999, 'start_epoch' => $at,
        ]);
        $this->insertCdr([
            'xml_cdr_uuid' => 'other-domain', 'domain_uuid' => self::OTHER_DOMAIN,
            'direction' => 'inbound', 'status' => 'answered',
            'billsec' => 5000, 'waitsec' => 5000, 'start_epoch' => $at,
        ]);
        $this->insertCdr([
            'xml_cdr_uuid' => 'answered-outbound', 'direction' => 'outbound', 'status' => 'answered',
            'billsec' => 300, 'waitsec' => 40, 'start_epoch' => $at,
        ]);

        $service = $this->service();
        $inbound = $service->dashboard(self::DOMAIN, $this->range(['direction' => 'inbound']));
        $this->assertSame(10, $inbound['kpis']['min_talk_seconds']);
        $this->assertSame(200, $inbound['kpis']['max_talk_seconds']);
        $this->assertSame(0, $inbound['kpis']['min_wait_seconds']);
        $this->assertSame(30, $inbound['kpis']['max_wait_seconds']);

        $all = $service->dashboard(self::DOMAIN, $this->range());
        $this->assertSame(10, $all['kpis']['min_talk_seconds']);
        $this->assertSame(300, $all['kpis']['max_talk_seconds']);
        $this->assertSame(0, $all['kpis']['min_wait_seconds']);
        $this->assertSame(40, $all['kpis']['max_wait_seconds']);

        $outbound = $service->dashboard(self::DOMAIN, $this->range(['direction' => 'outbound']));
        $this->assertSame(300, $outbound['kpis']['min_talk_seconds']);
        $this->assertSame(300, $outbound['kpis']['max_talk_seconds']);
        $this->assertSame(40, $outbound['kpis']['min_wait_seconds']);
        $this->assertSame(40, $outbound['kpis']['max_wait_seconds']);

        $empty = $service->dashboard(self::DOMAIN, $this->range(['direction' => 'local']));
        $this->assertNull($empty['kpis']['min_talk_seconds']);
        $this->assertNull($empty['kpis']['max_talk_seconds']);
        $this->assertNull($empty['kpis']['min_wait_seconds']);
        $this->assertNull($empty['kpis']['max_wait_seconds']);
    }

    public function test_time_series_uses_hourly_buckets_up_to_48_hours_and_daily_buckets_above(): void
    {
        $this->insertCdr([
            'xml_cdr_uuid' => 'late-night', 'direction' => 'inbound',
            'start_epoch' => $this->epoch('2026-12-05 23:30:00'),
        ]);
        $this->insertCdr([
            'xml_cdr_uuid' => 'after-midnight', 'direction' => 'outbound', 'bridge_uuid' => null,
            'hangup_cause' => 'NORMAL_CLEARING', 'billsec' => 0,
            'start_epoch' => $this->epoch('2026-12-06 00:30:00'),
        ]);
        $this->insertCdr([
            'xml_cdr_uuid' => 'unclassified', 'direction' => null, 'bridge_uuid' => null,
            'hangup_cause' => 'ORIGINATOR_CANCEL', 'sip_hangup_disposition' => 'recv_cancel',
            'billsec' => 0, 'start_epoch' => $this->epoch('2026-12-07 12:00:00'),
            'end_epoch' => $this->epoch('2026-12-07 12:00:00') + 1,
        ]);

        $service = $this->service();
        $hourly = $service->dashboard(self::DOMAIN, $this->range(
            ['dateRange' => $this->dateRange('2026-12-05 00:00:00', '2026-12-06 23:59:59')]
        ));
        $this->assertSame('hour', $hourly['period']['granularity']);
        $this->assertContains('2026-12-05 23', $hourly['series']['buckets']);
        $this->assertContains('2026-12-06 00', $hourly['series']['buckets']);
        $this->assertCount(48, $hourly['series']['buckets']);
        $this->assertSame(2, array_sum(array_merge(...array_column($hourly['series']['series'], 'data'))));
        $this->assertSame(CallResultClassifier::RESULTS, array_column($hourly['series']['series'], 'key'));

        $seriesByKey = collect($hourly['series']['series'])->keyBy('key');
        $buckets = $hourly['series']['buckets'];
        $this->assertSame(1, $seriesByKey[CallResultClassifier::ANSWERED]['data'][array_search('2026-12-05 23', $buckets, true)]);
        $this->assertSame(1, $seriesByKey[CallResultClassifier::OTHER]['data'][array_search('2026-12-06 00', $buckets, true)]);
        $this->assertSame(0, $seriesByKey[CallResultClassifier::ANSWERED]['data'][array_search('2026-12-06 00', $buckets, true)]);

        $daily = $service->dashboard(self::DOMAIN, $this->range());
        $this->assertSame('day', $daily['period']['granularity']);
        $this->assertSame('2026-12-05', $daily['series']['buckets'][0]);
        $dailySeries = collect($daily['series']['series'])->keyBy('key');
        $dailyBuckets = $daily['series']['buckets'];
        $this->assertSame(1, $dailySeries[CallResultClassifier::ANSWERED]['data'][array_search('2026-12-05', $dailyBuckets, true)]);
        $this->assertSame(1, $dailySeries[CallResultClassifier::OTHER]['data'][array_search('2026-12-06', $dailyBuckets, true)]);
        $this->assertSame(1, $dailySeries[CallResultClassifier::CANCELLED]['data'][array_search('2026-12-07', $dailyBuckets, true)]);
        $this->assertSame(3, array_sum(array_merge(...array_column($daily['series']['series'], 'data'))));
        $this->assertSame($daily['kpis']['total'], array_sum(array_merge(...array_column($daily['series']['series'], 'data'))));
    }

    public function test_time_series_uses_account_timezone_day_rollover_with_fractional_offset(): void
    {
        $timezone = 'Asia/Kathmandu';
        Cache::put(self::DOMAIN.'_timeZone', $timezone, 86400);

        $this->insertCdr([
            'xml_cdr_uuid' => 'before-midnight',
            'direction' => 'inbound',
            'start_epoch' => Carbon::parse('2026-12-05 23:50:00', $timezone)->getTimestamp(),
        ]);
        $this->insertCdr([
            'xml_cdr_uuid' => 'after-midnight', 'direction' => 'outbound', 'bridge_uuid' => null,
            'hangup_cause' => 'NORMAL_CLEARING', 'billsec' => 0,
            'start_epoch' => Carbon::parse('2026-12-06 00:05:00', $timezone)->getTimestamp(),
        ]);
        $this->insertCdr([
            'xml_cdr_uuid' => 'late-next-day', 'direction' => 'local', 'bridge_uuid' => null,
            'hangup_cause' => 'ORIGINATOR_CANCEL', 'sip_hangup_disposition' => 'recv_cancel',
            'billsec' => 0,
            'start_epoch' => Carbon::parse('2026-12-06 23:55:00', $timezone)->getTimestamp(),
            'end_epoch' => Carbon::parse('2026-12-06 23:55:00', $timezone)->getTimestamp() + 1,
        ]);

        $service = $this->service();
        $hourly = $service->dashboard(self::DOMAIN, $this->range([
            'dateRange' => [
                Carbon::parse('2026-12-05 00:00:00', $timezone)->toIso8601String(),
                Carbon::parse('2026-12-06 23:59:59', $timezone)->toIso8601String(),
            ],
        ]));
        $this->assertSame($timezone, $hourly['period']['timezone']);
        $this->assertSame('hour', $hourly['period']['granularity']);

        $hourlySeries = collect($hourly['series']['series'])->keyBy('key');
        $hourlyBuckets = $hourly['series']['buckets'];
        $this->assertSame(1, $hourlySeries[CallResultClassifier::ANSWERED]['data'][array_search('2026-12-05 23', $hourlyBuckets, true)]);
        $this->assertSame(0, $hourlySeries[CallResultClassifier::ANSWERED]['data'][array_search('2026-12-06 00', $hourlyBuckets, true)]);
        $this->assertSame(1, $hourlySeries[CallResultClassifier::OTHER]['data'][array_search('2026-12-06 00', $hourlyBuckets, true)]);
        $this->assertSame(1, $hourlySeries[CallResultClassifier::CANCELLED]['data'][array_search('2026-12-06 23', $hourlyBuckets, true)]);
        $this->assertSame(3, array_sum(array_merge(...array_column($hourly['series']['series'], 'data'))));

        $daily = $service->dashboard(self::DOMAIN, $this->range([
            'dateRange' => [
                Carbon::parse('2026-12-05 00:00:00', $timezone)->toIso8601String(),
                Carbon::parse('2026-12-08 23:59:59', $timezone)->toIso8601String(),
            ],
        ]));
        $this->assertSame('day', $daily['period']['granularity']);

        $dailySeries = collect($daily['series']['series'])->keyBy('key');
        $dailyBuckets = $daily['series']['buckets'];
        $this->assertSame(1, $dailySeries[CallResultClassifier::ANSWERED]['data'][array_search('2026-12-05', $dailyBuckets, true)]);
        $this->assertSame(0, $dailySeries[CallResultClassifier::ANSWERED]['data'][array_search('2026-12-06', $dailyBuckets, true)]);
        $this->assertSame(1, $dailySeries[CallResultClassifier::OTHER]['data'][array_search('2026-12-06', $dailyBuckets, true)]);
        $this->assertSame(1, $dailySeries[CallResultClassifier::CANCELLED]['data'][array_search('2026-12-06', $dailyBuckets, true)]);
        $this->assertSame(3, array_sum(array_merge(...array_column($daily['series']['series'], 'data'))));
    }

    public function test_rankings_show_names_unknown_uuids_and_limit_to_ten(): void
    {
        $at = $this->epoch('2026-12-06 10:00:00');
        $groupId = 'cccccccc-cccc-4ccc-8ccc-cccccccccccc';
        $missingGroup = 'dddddddd-dddd-4ddd-8ddd-dddddddddddd';
        $queueId = 'eeeeeeee-eeee-4eee-8eee-eeeeeeeeeeee';
        $extensionId = 'ffffffff-ffff-4fff-8fff-ffffffffffff';
        DB::table('v_ring_groups')->insert([
            'ring_group_uuid' => $groupId, 'domain_uuid' => self::DOMAIN,
            'ring_group_extension' => '8000', 'ring_group_name' => 'Sales',
        ]);
        DB::table('v_call_center_queues')->insert([
            'call_center_queue_uuid' => $queueId, 'domain_uuid' => self::DOMAIN,
            'queue_extension' => '9000', 'queue_name' => 'Support',
        ]);
        DB::table('v_extensions')->insert([
            'extension_uuid' => $extensionId, 'domain_uuid' => self::DOMAIN,
            'extension' => '100', 'effective_caller_id_name' => 'Alice',
        ]);

        $this->insertCdr([
            'xml_cdr_uuid' => 'known-group-answered', 'ring_group_uuid' => $groupId,
            'call_center_queue_uuid' => $queueId, 'extension_uuid' => $extensionId,
            'status' => 'missed', 'start_epoch' => $at,
        ]);
        $this->insertCdr([
            'xml_cdr_uuid' => 'known-extension-answered', 'extension_uuid' => $extensionId,
            'status' => 'answered', 'start_epoch' => $at,
        ]);
        $this->insertCdr([
            'xml_cdr_uuid' => 'known-group-missed', 'ring_group_uuid' => $groupId,
            'status' => 'no_answer', 'bridge_uuid' => null, 'missed_call' => true,
            'sip_hangup_disposition' => 'send_bye', 'hangup_cause' => 'NORMAL_CLEARING',
            'billsec' => 0, 'start_epoch' => $at,
        ]);
        $this->insertCdr([
            'xml_cdr_uuid' => 'unknown-group', 'ring_group_uuid' => $missingGroup,
            'status' => 'answered', 'start_epoch' => $at,
        ]);
        for ($i = 1; $i <= 12; $i++) {
            $uuid = sprintf('10101010-1010-4010-8010-%012d', $i);
            DB::table('v_extensions')->insert([
                'extension_uuid' => $uuid, 'domain_uuid' => self::DOMAIN,
                'extension' => (string) (200 + $i), 'effective_caller_id_name' => 'Agent '.$i,
            ]);
            $this->insertCdr([
                'xml_cdr_uuid' => 'extra-'.$i, 'extension_uuid' => $uuid,
                'status' => 'answered', 'start_epoch' => $at,
            ]);
        }

        $rankings = $this->service()->dashboard(self::DOMAIN, $this->range())['rankings'];
        $this->assertSame([
            'uuid' => $groupId, 'label' => '8000 - Sales', 'total' => 2, 'answered' => 1,
        ], $rankings['ring_groups'][0]);
        $unknown = collect($rankings['ring_groups'])->firstWhere('uuid', $missingGroup);
        $this->assertSame('Unknown', $unknown['label']);
        $this->assertSame([
            'uuid' => $queueId, 'label' => '9000 - Support', 'total' => 1, 'answered' => 1,
        ], $rankings['queues'][0]);
        $this->assertSame('100 - Alice', collect($rankings['extensions'])->firstWhere('uuid', $extensionId)['label']);
        $this->assertSame(2, collect($rankings['extensions'])->firstWhere('uuid', $extensionId)['total']);
        $this->assertCount(10, $rankings['extensions']);
    }

    public function test_default_period_is_seven_days_in_account_timezone(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-16 15:00:00', self::TIMEZONE));
        try {
            [$start, $end, $timezone] = $this->service()->defaultPeriod(self::DOMAIN);
        } finally {
            Carbon::setTestNow();
        }

        $this->assertSame(self::TIMEZONE, $timezone);
        $this->assertSame('2026-12-10 03:00:00', $start->format('Y-m-d H:i:s'));
        $this->assertSame('2026-12-17 02:59:59', $end->format('Y-m-d H:i:s'));
        $this->assertSame('UTC', $start->getTimezone()->getName());
    }

    public function test_other_reasons_classify_rules_precedence_and_sum_to_other(): void
    {
        $at = $this->epoch('2026-12-06 10:00:00');
        $base = [
            'bridge_uuid' => null,
            'billsec' => 0,
            'status' => 'no_answer',
            'hangup_cause' => 'NORMAL_CLEARING',
            'sip_hangup_disposition' => null,
            'missed_call' => false,
            'start_epoch' => $at,
        ];
        $insert = function (string $uuid, array $overrides) use ($base) {
            $this->insertCdr(array_merge($base, ['xml_cdr_uuid' => $uuid], $overrides));
        };

        $insert('ivr-one', ['last_app' => 'ivr', 'sip_hangup_disposition' => 'recv_bye']);
        $insert('ivr-beats-busy', ['last_app' => 'ivr', 'sip_hangup_disposition' => 'recv_bye', 'hangup_cause' => 'USER_BUSY']);
        $insert('ivr-sleep', ['last_app' => 'sleep', 'sip_hangup_disposition' => 'recv_bye']);

        $insert('announcement-stream', ['last_app' => 'lua', 'last_arg' => 'streamfile.lua promo.wav']);
        $insert('announcement-playback', ['last_app' => 'playback']);
        $insert('announcement-beats-busy', ['last_app' => 'lua', 'last_arg' => 'streamfile.lua promo.wav', 'hangup_cause' => 'USER_BUSY']);

        $insert('voicemail-one', ['last_app' => 'lua', 'last_arg' => 'app.lua voicemail 101']);
        $insert('voicemail-beats-busy', ['last_app' => 'lua', 'last_arg' => 'app.lua voicemail 101', 'hangup_cause' => 'USER_BUSY']);

        $insert('pickup-one', ['last_app' => 'lua', 'last_arg' => 'intercept.lua 101']);
        $insert('pickup-group', ['last_app' => 'lua', 'last_arg' => 'intercept_group.lua 101']);
        $insert('pickup-beats-busy', ['last_app' => 'lua', 'last_arg' => 'intercept.lua 101', 'hangup_cause' => 'USER_BUSY']);

        $insert('busy-one', ['last_app' => 'answer', 'hangup_cause' => 'USER_BUSY']);
        $insert('busy-beats-no-destination', [
            'last_app' => 'eval', 'last_arg' => 'not_secure', 'sip_hangup_disposition' => 'send_refuse',
            'hangup_cause' => 'USER_BUSY',
        ]);

        $insert('external-one', ['direction' => 'outbound', 'last_app' => 'bridge']);
        $insert('no-destination-one', [
            'last_app' => 'eval', 'last_arg' => 'not_secure', 'sip_hangup_disposition' => 'send_refuse',
        ]);
        $insert('unidentified-one', ['last_app' => 'answer']);

        // Rows outside OTHER (answered, other domain) never enter the reasons.
        $this->insertCdr([
            'xml_cdr_uuid' => 'answered-row',
            'bridge_uuid' => 'bridge-answered',
            'billsec' => 30,
            'last_app' => 'ivr',
            'sip_hangup_disposition' => 'recv_bye',
            'start_epoch' => $at,
        ]);
        $insert('other-domain-row', [
            'domain_uuid' => self::OTHER_DOMAIN, 'last_app' => 'ivr', 'sip_hangup_disposition' => 'recv_bye',
        ]);

        $result = $this->service()->dashboard(self::DOMAIN, $this->range());
        $reasons = collect($result['other_reasons'])->keyBy('key');

        $expected = [
            CallResultClassifier::REASON_IVR_ABANDONED => 3,
            CallResultClassifier::REASON_ANNOUNCEMENT => 3,
            CallResultClassifier::REASON_PICKUP => 3,
            CallResultClassifier::REASON_VOICEMAIL => 2,
            CallResultClassifier::REASON_BUSY => 2,
            CallResultClassifier::REASON_EXTERNAL_NOT_COMPLETED => 1,
            CallResultClassifier::REASON_NO_DESTINATION => 1,
            CallResultClassifier::REASON_UNIDENTIFIED => 1,
        ];
        $this->assertSame($expected, $reasons->map(fn ($row) => $row['total'])->all());
        $this->assertSame(16, $this->resultTotal($result, CallResultClassifier::OTHER));
        $this->assertSame(16, array_sum($reasons->pluck('total')->all()));
        $this->assertEqualsWithDelta(1.0, array_sum($reasons->pluck('percent')->all()), 0.0001);

        $totals = $reasons->pluck('total')->all();
        $sorted = $totals;
        rsort($sorted);
        $this->assertSame($sorted, $totals);
    }

    public function test_other_reasons_respect_filters_domain_and_self_scope(): void
    {
        $ownExtension = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa';
        $otherExtension = 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb';
        $groupId = 'cccccccc-cccc-4ccc-8ccc-cccccccccccc';
        DB::table('v_extensions')->insert([
            ['extension_uuid' => $ownExtension, 'domain_uuid' => self::DOMAIN, 'extension' => '100', 'effective_caller_id_name' => 'Alice'],
            ['extension_uuid' => $otherExtension, 'domain_uuid' => self::DOMAIN, 'extension' => '200', 'effective_caller_id_name' => 'Bob'],
        ]);
        DB::table('v_ring_groups')->insert([
            'ring_group_uuid' => $groupId, 'domain_uuid' => self::DOMAIN,
            'ring_group_extension' => '8000', 'ring_group_name' => 'Sales',
        ]);

        $at = $this->epoch('2026-12-06 10:00:00');
        $base = [
            'bridge_uuid' => null, 'billsec' => 0, 'status' => 'no_answer',
            'hangup_cause' => 'NORMAL_CLEARING', 'missed_call' => false, 'start_epoch' => $at,
        ];
        $this->insertCdr(array_merge($base, [
            'xml_cdr_uuid' => 'own-ivr', 'direction' => 'inbound', 'extension_uuid' => $ownExtension,
            'ring_group_uuid' => $groupId, 'last_app' => 'ivr', 'sip_hangup_disposition' => 'recv_bye',
            'destination_number' => '101',
        ]));
        $this->insertCdr(array_merge($base, [
            'xml_cdr_uuid' => 'other-external', 'direction' => 'outbound', 'extension_uuid' => $otherExtension,
            'last_app' => 'bridge', 'destination_number' => '5511999999999',
        ]));
        $this->insertCdr(array_merge($base, [
            'xml_cdr_uuid' => 'other-announcement', 'direction' => 'inbound', 'extension_uuid' => $otherExtension,
            'last_app' => 'playback', 'destination_number' => '102',
        ]));
        $this->insertCdr(array_merge($base, [
            'xml_cdr_uuid' => 'foreign-domain', 'domain_uuid' => self::OTHER_DOMAIN, 'direction' => 'inbound',
            'last_app' => 'ivr', 'sip_hangup_disposition' => 'recv_bye', 'destination_number' => '103',
        ]));

        $service = $this->service();
        $all = $service->dashboard(self::DOMAIN, $this->range());
        $this->assertSame(3, array_sum(array_column($all['other_reasons'], 'total')));
        $this->assertSame(
            [CallResultClassifier::REASON_IVR_ABANDONED, CallResultClassifier::REASON_ANNOUNCEMENT, CallResultClassifier::REASON_EXTERNAL_NOT_COMPLETED],
            array_column($all['other_reasons'], 'key')
        );

        $inbound = $service->dashboard(self::DOMAIN, $this->range(['direction' => 'inbound']));
        $this->assertSame(2, array_sum(array_column($inbound['other_reasons'], 'total')));
        $byGroup = $service->dashboard(self::DOMAIN, $this->range(['ring_group_uuid' => $groupId]));
        $this->assertSame(1, array_sum(array_column($byGroup['other_reasons'], 'total')));
        $answered = $service->dashboard(self::DOMAIN, $this->range(['result' => CallResultClassifier::ANSWERED]));
        $this->assertSame([], $answered['other_reasons']);

        $this->grant(['call_dashboard_view', 'xml_cdr_view_self_records']);
        $user = new User();
        $user->extension_uuid = $ownExtension;
        auth()->setUser($user);
        $self = $service->dashboard(self::DOMAIN, $this->range(['extension_uuid' => $otherExtension]));
        $this->assertSame(1, array_sum(array_column($self['other_reasons'], 'total')));
        $this->assertSame(CallResultClassifier::REASON_IVR_ABANDONED, $self['other_reasons'][0]['key']);
    }

    public function test_other_reasons_destinations_use_names_external_group_and_recording_file(): void
    {
        DB::table('v_extensions')->insert([
            ['extension_uuid' => '11111111-1111-4111-8111-111111111111', 'domain_uuid' => self::DOMAIN, 'extension' => '101', 'effective_caller_id_name' => 'Alice'],
            ['extension_uuid' => '22222222-2222-4222-8222-222222222222', 'domain_uuid' => self::DOMAIN, 'extension' => '200', 'effective_caller_id_name' => 'Bob'],
        ]);
        DB::table('v_ring_groups')->insert([
            ['ring_group_uuid' => '33333333-3333-4333-8333-333333333333', 'domain_uuid' => self::DOMAIN, 'ring_group_extension' => '200', 'ring_group_name' => 'Roberta'],
            ['ring_group_uuid' => '44444444-4444-4444-8444-444444444444', 'domain_uuid' => self::DOMAIN, 'ring_group_extension' => '8000', 'ring_group_name' => 'Sales'],
            ['ring_group_uuid' => '55555555-5555-4555-8555-555555555555', 'domain_uuid' => self::OTHER_DOMAIN, 'ring_group_extension' => '8000', 'ring_group_name' => 'Foreign'],
        ]);
        DB::table('v_ivr_menus')->insert([
            'domain_uuid' => self::DOMAIN, 'ivr_menu_extension' => '7000', 'ivr_menu_name' => 'Support',
        ]);
        DB::table('v_dialplans')->insert([
            ['domain_uuid' => self::DOMAIN, 'dialplan_number' => '101', 'dialplan_name' => 'Alice'],
            ['domain_uuid' => self::DOMAIN, 'dialplan_number' => '7000', 'dialplan_name' => 'Support'],
            ['domain_uuid' => self::OTHER_DOMAIN, 'dialplan_number' => '8000', 'dialplan_name' => 'Foreign Plan'],
        ]);

        $at = $this->epoch('2026-12-06 10:00:00');
        $insert = function (array $overrides) use ($at) {
            $this->insertCdr(array_merge([
                'bridge_uuid' => null,
                'billsec' => 0,
                'status' => 'no_answer',
                'hangup_cause' => 'NORMAL_CLEARING',
                'sip_hangup_disposition' => null,
                'missed_call' => false,
                'last_app' => 'answer',
                'start_epoch' => $at,
            ], $overrides));
        };

        foreach ([
            ['number' => '1234567', 'count' => 4],
            ['number' => '101', 'count' => 3],
            ['number' => '200', 'count' => 2],
            ['number' => '999', 'count' => 1],
        ] as $entry) {
            for ($i = 0; $i < $entry['count']; $i++) {
                $insert(['destination_number' => $entry['number']]);
            }
        }
        $insert(['last_app' => 'answer', 'hangup_cause' => 'USER_BUSY', 'destination_number' => '8000']);
        $insert(['last_app' => 'answer', 'hangup_cause' => 'USER_BUSY', 'destination_number' => '7000']);
        for ($i = 0; $i < 2; $i++) {
            $insert([
                'last_app' => 'lua',
                'last_arg' => 'streamfile.lua /usr/share/freeswitch/sounds/domain/promo.wav',
                'destination_number' => '555',
            ]);
        }
        $insert(['last_app' => 'playback', 'destination_number' => '555']);

        $reasons = collect(
            $this->service()->dashboard(self::DOMAIN, $this->range())['other_reasons']
        )->keyBy('key');

        $this->assertSame([
            ['label' => 'External number', 'total' => 4],
            ['label' => '101 - Alice', 'total' => 3],
            ['label' => '200', 'total' => 2],
        ], $reasons[CallResultClassifier::REASON_UNIDENTIFIED]['destinations']);

        $this->assertSame([
            ['label' => '7000 - Support', 'total' => 1],
            ['label' => '8000 - Sales', 'total' => 1],
        ], $reasons[CallResultClassifier::REASON_BUSY]['destinations']);

        $this->assertSame([
            ['label' => 'promo.wav', 'total' => 2],
            ['label' => '555', 'total' => 1],
        ], $reasons[CallResultClassifier::REASON_ANNOUNCEMENT]['destinations']);
    }

    public function test_trends_hour_of_day_and_interval_averages_use_account_timezone_and_answered_only(): void
    {
        $this->insertCdr([
            'xml_cdr_uuid' => 'answered-morning',
            'direction' => 'inbound',
            'billsec' => 100,
            'start_epoch' => $this->epoch('2026-12-06 08:10:00'),
        ]);
        $this->insertCdr([
            'xml_cdr_uuid' => 'abandoned-morning',
            'direction' => 'inbound',
            'bridge_uuid' => null,
            'billsec' => 0,
            'status' => 'no_answer',
            'hangup_cause' => 'ORIGINATOR_CANCEL',
            'sip_hangup_disposition' => 'recv_cancel',
            'missed_call' => true,
            'start_epoch' => $this->epoch('2026-12-06 08:40:00'),
            'end_epoch' => $this->epoch('2026-12-06 08:40:00') + 2,
        ]);
        $this->insertCdr([
            'xml_cdr_uuid' => 'answered-late',
            'direction' => 'outbound',
            'billsec' => 200,
            'start_epoch' => $this->epoch('2026-12-06 09:15:00'),
        ]);
        $this->insertCdr([
            'xml_cdr_uuid' => 'not-answered-late',
            'direction' => 'inbound',
            'bridge_uuid' => null,
            'billsec' => 0,
            'status' => 'no_answer',
            'ring_group_uuid' => '33333333-3333-4333-8333-333333333333',
            'missed_call' => true,
            'sip_hangup_disposition' => 'send_bye',
            'hangup_cause' => 'NORMAL_CLEARING',
            'start_epoch' => $this->epoch('2026-12-06 09:20:00'),
        ]);
        $this->insertCdr([
            'xml_cdr_uuid' => 'other-next-day',
            'direction' => 'inbound',
            'bridge_uuid' => null,
            'billsec' => 0,
            'status' => 'no_answer',
            'hangup_cause' => 'NORMAL_CLEARING',
            'missed_call' => false,
            'start_epoch' => $this->epoch('2026-12-07 11:00:00'),
        ]);
        // Local 23:50 is already the next UTC day; the hour bucket must stay 23.
        $this->insertCdr([
            'xml_cdr_uuid' => 'answered-late-night',
            'direction' => 'local',
            'billsec' => 60,
            'start_epoch' => $this->epoch('2026-12-08 23:50:00'),
        ]);
        $this->insertCdr([
            'xml_cdr_uuid' => 'other-domain',
            'domain_uuid' => self::OTHER_DOMAIN,
            'direction' => 'inbound',
            'billsec' => 999,
            'start_epoch' => $this->epoch('2026-12-06 08:05:00'),
        ]);
        $this->insertCdr([
            'xml_cdr_uuid' => 'outside-period',
            'direction' => 'inbound',
            'billsec' => 500,
            'start_epoch' => $this->epoch('2026-12-20 08:05:00'),
        ]);

        $series = $this->service()->dashboard(self::DOMAIN, $this->range())['series'];

        $this->assertSame('day', $series['granularity']);
        $dailyBuckets = $series['buckets'];
        $dailySeries = collect($series['series'])->keyBy('key');
        $dayIndex = array_search('2026-12-06', $dailyBuckets, true);
        $emptyDayIndex = array_search('2026-12-07', $dailyBuckets, true);
        $lateNightDayIndex = array_search('2026-12-08', $dailyBuckets, true);
        $this->assertSame(2, $dailySeries[CallResultClassifier::ANSWERED]['data'][$dayIndex]);
        $this->assertSame(1, $dailySeries[CallResultClassifier::ABANDONED]['data'][$dayIndex]);
        $this->assertSame(1, $dailySeries[CallResultClassifier::NOT_ANSWERED]['data'][$dayIndex]);
        $this->assertSame(1, $dailySeries[CallResultClassifier::OTHER]['data'][$emptyDayIndex]);
        $this->assertEqualsWithDelta(150.0, $series['avg_talk_seconds'][$dayIndex], 0.0001);
        $this->assertNull($series['avg_talk_seconds'][$emptyDayIndex]);
        $this->assertEqualsWithDelta(60.0, $series['avg_talk_seconds'][$lateNightDayIndex], 0.0001);

        $hourly = $series['hour_of_day'];
        $this->assertSame(range(8, 23), $hourly['buckets']);
        $hourSeries = collect($hourly['series'])->keyBy('key');
        $this->assertSame(1, $hourSeries[CallResultClassifier::ANSWERED]['data'][0]);
        $this->assertSame(1, $hourSeries[CallResultClassifier::ABANDONED]['data'][0]);
        $this->assertSame(1, $hourSeries[CallResultClassifier::ANSWERED]['data'][1]);
        $this->assertSame(1, $hourSeries[CallResultClassifier::NOT_ANSWERED]['data'][1]);
        $this->assertSame(1, $hourSeries[CallResultClassifier::OTHER]['data'][3]);
        $lastIndex = array_search(23, $hourly['buckets'], true);
        $this->assertSame(1, $hourSeries[CallResultClassifier::ANSWERED]['data'][$lastIndex]);
        $this->assertEqualsWithDelta(100.0, $hourly['avg_talk_seconds'][0], 0.0001);
        $this->assertEqualsWithDelta(200.0, $hourly['avg_talk_seconds'][1], 0.0001);
        $this->assertNull($hourly['avg_talk_seconds'][2]);
        $this->assertNull($hourly['avg_talk_seconds'][3]);
        $this->assertEqualsWithDelta(60.0, $hourly['avg_talk_seconds'][$lastIndex], 0.0001);
        $this->assertSame(6, array_sum(array_merge(...array_column($hourly['series'], 'data'))));
    }

    public function test_trends_respect_filters_and_self_scope(): void
    {
        $ownExtension = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa';
        $otherExtension = 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb';
        DB::table('v_extensions')->insert([
            ['extension_uuid' => $ownExtension, 'domain_uuid' => self::DOMAIN, 'extension' => '100', 'effective_caller_id_name' => 'Alice'],
            ['extension_uuid' => $otherExtension, 'domain_uuid' => self::DOMAIN, 'extension' => '200', 'effective_caller_id_name' => 'Bob'],
        ]);

        $this->insertCdr([
            'xml_cdr_uuid' => 'own-inbound',
            'direction' => 'inbound',
            'extension_uuid' => $ownExtension,
            'billsec' => 60,
            'start_epoch' => $this->epoch('2026-12-06 08:05:00'),
        ]);
        $this->insertCdr([
            'xml_cdr_uuid' => 'other-outbound',
            'direction' => 'outbound',
            'extension_uuid' => $otherExtension,
            'billsec' => 180,
            'start_epoch' => $this->epoch('2026-12-06 08:10:00'),
        ]);
        $this->insertCdr([
            'xml_cdr_uuid' => 'own-other',
            'direction' => 'inbound',
            'extension_uuid' => $ownExtension,
            'bridge_uuid' => null,
            'billsec' => 0,
            'status' => 'no_answer',
            'hangup_cause' => 'NORMAL_CLEARING',
            'missed_call' => false,
            'start_epoch' => $this->epoch('2026-12-06 09:00:00'),
        ]);
        $this->insertCdr([
            'xml_cdr_uuid' => 'foreign-domain',
            'domain_uuid' => self::OTHER_DOMAIN,
            'direction' => 'inbound',
            'extension_uuid' => $ownExtension,
            'billsec' => 900,
            'start_epoch' => $this->epoch('2026-12-06 08:15:00'),
        ]);

        $service = $this->service();
        $all = $service->dashboard(self::DOMAIN, $this->range())['series'];
        $this->assertSame([8, 9], $all['hour_of_day']['buckets']);
        $this->assertEqualsWithDelta(120.0, $all['hour_of_day']['avg_talk_seconds'][0], 0.0001);
        $this->assertNull($all['hour_of_day']['avg_talk_seconds'][1]);
        $allAnswered = collect($all['hour_of_day']['series'])->firstWhere('key', CallResultClassifier::ANSWERED);
        $this->assertSame([2, 0], $allAnswered['data']);

        $inbound = $service->dashboard(self::DOMAIN, $this->range(['direction' => 'inbound']))['series'];
        $inboundAnswered = collect($inbound['hour_of_day']['series'])->firstWhere('key', CallResultClassifier::ANSWERED);
        $this->assertSame([1, 0], $inboundAnswered['data']);
        $this->assertEqualsWithDelta(60.0, $inbound['hour_of_day']['avg_talk_seconds'][0], 0.0001);

        $answeredOnly = $service->dashboard(self::DOMAIN, $this->range([
            'result' => CallResultClassifier::ANSWERED,
        ]))['series'];
        $this->assertSame([8], $answeredOnly['hour_of_day']['buckets']);
        $this->assertEqualsWithDelta(120.0, $answeredOnly['hour_of_day']['avg_talk_seconds'][0], 0.0001);
        $this->assertEqualsWithDelta(120.0, $answeredOnly['avg_talk_seconds'][1], 0.0001);

        $this->grant(['call_dashboard_view', 'xml_cdr_view_self_records']);
        $user = new User();
        $user->extension_uuid = $ownExtension;
        auth()->setUser($user);

        $self = $service->dashboard(self::DOMAIN, $this->range(['extension_uuid' => $otherExtension]))['series'];
        $selfAnswered = collect($self['hour_of_day']['series'])->firstWhere('key', CallResultClassifier::ANSWERED);
        $selfOther = collect($self['hour_of_day']['series'])->firstWhere('key', CallResultClassifier::OTHER);
        $this->assertSame([1, 0], $selfAnswered['data']);
        $this->assertSame([0, 1], $selfOther['data']);
        $this->assertEqualsWithDelta(60.0, $self['hour_of_day']['avg_talk_seconds'][0], 0.0001);
    }

    private function service(): CallDashboardService
    {
        return app(CallDashboardService::class);
    }

    private function resultTotals(array $dashboard): array
    {
        return collect($dashboard['results'])->pluck('total', 'key')->all();
    }

    private function resultTotal(array $dashboard, string $key): int
    {
        return (int) ($this->resultTotals($dashboard)[$key] ?? 0);
    }

    private function resultRow(array $dashboard, string $key): array
    {
        return collect($dashboard['results'])->firstWhere('key', $key);
    }

    private function grant(array $permissions): void
    {
        session(['permissions' => array_map(fn ($name) => (object) ['permission_name' => $name], $permissions)]);
    }

    private function epoch(string $local): int
    {
        return Carbon::parse($local, self::TIMEZONE)->getTimestamp();
    }

    private function dateRange(string $start, string $end): array
    {
        return [
            Carbon::parse($start, self::TIMEZONE)->toIso8601String(),
            Carbon::parse($end, self::TIMEZONE)->toIso8601String(),
        ];
    }

    private function range(array $filters = []): array
    {
        return [
            'filter' => array_merge([
                'dateRange' => $this->dateRange('2026-12-05 00:00:00', '2026-12-11 23:59:59'),
            ], $filters),
        ];
    }

    private function insertCdr(array $overrides = []): void
    {
        $row = array_merge([
            'xml_cdr_uuid' => (string) Str::uuid(),
            'domain_uuid' => self::DOMAIN,
            'direction' => 'inbound',
            'extension_uuid' => null,
            'call_center_queue_uuid' => null,
            'ring_group_uuid' => null,
            'sip_call_id' => (string) Str::uuid(),
            'bridge_uuid' => (string) Str::uuid(),
            'start_epoch' => $this->epoch('2026-12-06 10:00:00'),
            'end_epoch' => null,
            'billsec' => 30,
            'waitsec' => 5,
            'status' => 'answered',
            'hangup_cause' => 'NORMAL_CLEARING',
            'sip_hangup_disposition' => null,
            'voicemail_message' => false,
            'missed_call' => false,
            'cc_side' => null,
            'cc_agent_bridged' => null,
            'cc_cause' => null,
            'cc_cancel_reason' => null,
            'originating_leg_uuid' => null,
            'cc_member_session_uuid' => null,
            'cc_callback_attempt_uuid' => null,
        ], $overrides);

        DB::table('v_xml_cdr')->insert($row);
    }
}
