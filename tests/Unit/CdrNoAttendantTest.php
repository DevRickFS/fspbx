<?php

namespace Tests\Unit;

use App\Services\CdrStatus;
use PHPUnit\Framework\TestCase;

class CdrNoAttendantTest extends TestCase
{
    /** @dataProvider calls */
    public function test_no_attendant_uses_inbound_answered_and_no_bridge(array $attributes, bool $expected): void
    {
        $this->assertSame($expected, CdrStatus::noAttendantFromAttributes($attributes));
        $this->assertStringContainsString('bridge_uuid', CdrStatus::noAttendantSql());
    }

    public static function calls(): array
    {
        $answered = [
            'direction' => 'inbound',
            'status' => 'answered',
            'missed_call' => false,
            'voicemail_message' => false,
            'hangup_cause' => 'NORMAL_CLEARING',
        ];

        return [
            'inbound answered without bridge attribute' => [$answered, true],
            'inbound answered with null bridge' => [$answered + ['bridge_uuid' => null], true],
            'inbound answered with empty bridge' => [$answered + ['bridge_uuid' => ''], true],
            'inbound answered with bridge' => [$answered + ['bridge_uuid' => 'b5f0c1d2-1111-4222-8333-444455556666'], false],
            'outbound answered without bridge' => [array_merge($answered, ['direction' => 'outbound']), false],
            'local answered without bridge' => [array_merge($answered, ['direction' => 'local']), false],
            'inbound voicemail without bridge' => [array_merge($answered, ['status' => 'voicemail']), false],
            'inbound missed call without bridge' => [array_merge($answered, [
                'status' => 'missed',
                'missed_call' => true,
            ]), false],
            'inbound queue timeout without bridge' => [array_merge($answered, [
                'status' => 'missed',
                'missed_call' => true,
                'cc_side' => 'member',
                'cc_cause' => 'cancel',
                'cc_cancel_reason' => 'TIMEOUT',
            ]), false],
            'inbound queue exit after answer without bridge' => [array_merge($answered, [
                'status' => 'answered',
                'missed_call' => false,
                'cc_side' => 'member',
                'cc_cause' => 'cancel',
                'cc_cancel_reason' => 'EXIT_WITH_KEY',
            ]), false],
            'inbound callback requested without bridge' => [array_merge($answered, [
                'status' => 'callback_requested',
            ]), false],
        ];
    }
}
