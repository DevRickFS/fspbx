<?php

namespace Tests\Unit;

use App\Services\CdrDataService;
use App\Services\CdrStatus;
use Illuminate\Database\PostgresConnection;
use Illuminate\Database\Query\Builder;
use ReflectionMethod;
use Tests\TestCase;

class CdrNoAttendantFilterTest extends TestCase
{
    public function test_no_attendant_filter_uses_the_shared_no_attendant_rule(): void
    {
        $query = $this->filteredQuery('no_attendant');

        $this->assertStringContainsString(CdrStatus::noAttendantSql(), $query->toSql());
        $this->assertStringContainsString("direction = 'inbound'", $query->toSql());
        $this->assertStringContainsString('bridge_uuid', $query->toSql());
        $this->assertStringNotContainsString("= ?", $query->toSql());
        $this->assertSame([], $query->getBindings());
    }

    public function test_answered_filter_keeps_the_effective_status_rule(): void
    {
        $query = $this->filteredQuery('answered');

        $this->assertStringContainsString('('.CdrStatus::sql().') = ?', $query->toSql());
        $this->assertSame(['answered'], $query->getBindings());
    }

    public function test_other_status_values_keep_the_effective_status_rule(): void
    {
        foreach (['no_answer', 'missed call', 'callback_requested', 'queue_exited'] as $status) {
            $query = $this->filteredQuery($status);

            $this->assertStringContainsString('('.CdrStatus::sql().') = ?', $query->toSql());
            $this->assertSame([$status], $query->getBindings());
        }
    }

    public function test_voicemail_filter_is_unchanged(): void
    {
        $query = $this->filteredQuery('voicemail');

        $this->assertStringNotContainsString('bridge_uuid', $query->toSql());
        $this->assertSame([true, 'callback_requested'], $query->getBindings());
    }

    public function test_blank_status_does_not_filter(): void
    {
        foreach ([null, ''] as $status) {
            $query = $this->filteredQuery($status);

            $this->assertSame('select * from "v_xml_cdr"', $query->toSql());
            $this->assertSame([], $query->getBindings());
        }
    }

    private function filteredQuery(?string $status): Builder
    {
        $connection = new PostgresConnection(fn () => null, '', '', []);
        $query = $connection->table('v_xml_cdr');

        $method = new ReflectionMethod(CdrDataService::class, 'applyStatusFilter');
        $method->invoke(new CdrDataService(), $query, $status);

        return $query;
    }
}
