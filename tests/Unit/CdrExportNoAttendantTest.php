<?php

namespace Tests\Unit;

use App\Jobs\ExportCdrs;
use PHPUnit\Framework\TestCase;

class CdrExportNoAttendantTest extends TestCase
{
    /** @dataProvider noAttendantValues */
    public function test_no_attendant_is_normalized_to_true_or_false($value, bool $include, string $expected): void
    {
        $cdr = $this->baseCdr();
        if ($include) {
            $cdr['no_attendant'] = $value;
        }

        $row = ExportCdrs::buildRow($cdr);

        $this->assertSame($expected, $row['No Attendant']);
    }

    public function test_existing_columns_keep_their_order_and_new_column_is_last(): void
    {
        $row = ExportCdrs::buildRow($this->baseCdr());

        $this->assertSame([
            'ID',
            'Direction',
            'Caller ID Name',
            'Caller ID Number',
            'Dialed Number',
            'Recipient',
            'Date',
            'Time',
            'Duration',
            'Status',
            'Voicemail Message Left',
            'No Attendant',
        ], array_keys($row));
        $this->assertSame('answered', $row['Status']);
        $this->assertSame('false', $row['Voicemail Message Left']);
    }

    public static function noAttendantValues(): array
    {
        return [
            'bool true' => [true, true, 'true'],
            'postgres t' => ['t', true, 'true'],
            'string true' => ['true', true, 'true'],
            'int 1' => [1, true, 'true'],
            'string 1' => ['1', true, 'true'],
            'bool false' => [false, true, 'false'],
            'postgres f' => ['f', true, 'false'],
            'null' => [null, true, 'false'],
            'missing' => [null, false, 'false'],
        ];
    }

    private function baseCdr(): array
    {
        return [
            'xml_cdr_uuid' => '00000000-0000-0000-0000-000000000001',
            'direction' => 'inbound',
            'caller_id_name' => 'Caller',
            'caller_id_number_formatted' => '1001',
            'caller_destination_formatted' => '1002',
            'destination_number_formatted' => '1002',
            'start_date' => '2026-12-18',
            'start_time' => '10:00:00',
            'duration_formatted' => '00:01:00',
            'status' => 'answered',
            'voicemail_message' => false,
        ];
    }
}
