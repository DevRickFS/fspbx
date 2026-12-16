<?php

namespace Tests\Unit;

use App\Http\Requests\CallDashboardRequest;
use Illuminate\Support\Facades\Validator;
use Tests\TestCase;

class CallDashboardRequestTest extends TestCase
{
    private const DOMAIN = '11111111-1111-4111-8111-111111111111';

    protected function setUp(): void
    {
        parent::setUp();
        session(['domain_uuid' => self::DOMAIN, 'permissions' => []]);
    }

    public function test_requires_call_dashboard_view_permission(): void
    {
        $this->assertFalse((new CallDashboardRequest())->authorize());

        session(['permissions' => [(object) ['permission_name' => 'call_dashboard_view']]]);
        $this->assertTrue((new CallDashboardRequest())->authorize());
    }

    public function test_valid_filters_pass_validation(): void
    {
        $validator = Validator::make([
            'filter' => [
                'dateRange' => ['2026-12-05T03:00:00.000Z', '2026-12-11T02:59:59.000Z'],
                'direction' => 'unclassified',
                'call_center_queue_uuid' => '11111111-1111-4111-8111-111111111111',
                'ring_group_uuid' => '22222222-2222-4222-8222-222222222222',
                'extension_uuid' => '33333333-3333-4333-8333-333333333333',
                'status' => 'missed call',
            ],
        ], (new CallDashboardRequest())->rules());

        $this->assertTrue($validator->passes(), $validator->errors()->toJson());

        $emptyValidator = Validator::make([
            'filter' => ['dateRange' => null, 'direction' => null, 'status' => null],
        ], (new CallDashboardRequest())->rules());
        $this->assertTrue($emptyValidator->passes());
    }

    public function test_invalid_ranges_values_and_uuids_are_rejected(): void
    {
        $validator = Validator::make([
            'filter' => [
                'dateRange' => ['2026-12-08T03:00:00.000Z', '2026-12-07T03:00:00.000Z'],
                'direction' => 'sideways',
                'call_center_queue_uuid' => 'not-a-uuid',
                'ring_group_uuid' => 'not-a-uuid',
                'extension_uuid' => 'not-a-uuid',
                'status' => 'unknown-status',
            ],
        ], (new CallDashboardRequest())->rules());

        $this->assertTrue($validator->fails());
        foreach ([
            'filter.dateRange.1',
            'filter.direction',
            'filter.call_center_queue_uuid',
            'filter.ring_group_uuid',
            'filter.extension_uuid',
            'filter.status',
        ] as $field) {
            $this->assertTrue($validator->errors()->has($field), $field);
        }

        $tooLong = Validator::make([
            'filter' => [
                'dateRange' => ['2026-01-01T00:00:00.000Z', '2027-01-03T00:00:00.000Z'],
            ],
        ], (new CallDashboardRequest())->rules());
        $this->assertTrue($tooLong->fails());
        $this->assertTrue($tooLong->errors()->has('filter.dateRange'));

        $maxAllowed = Validator::make([
            'filter' => [
                'dateRange' => ['2026-01-01T00:00:00.000Z', '2027-01-02T00:00:00.000Z'],
            ],
        ], (new CallDashboardRequest())->rules());
        $this->assertTrue($maxAllowed->passes());
    }
}
