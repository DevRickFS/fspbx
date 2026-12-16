<?php

namespace App\Services;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class CallDashboardService
{
    public const DIRECTIONS = ['inbound', 'outbound', 'local', 'unclassified'];

    public const RESULTS = CallResultClassifier::RESULTS;

    public function __construct(private ?CdrDataService $cdrDataService = null)
    {
        $this->cdrDataService ??= new CdrDataService();
    }

    /**
     * @return array{0: Carbon, 1: Carbon, 2: string} UTC start, UTC end and account timezone.
     */
    public function defaultPeriod(string $domainUuid): array
    {
        $timezone = get_local_time_zone($domainUuid);
        $now = Carbon::now($timezone);

        return [
            $now->copy()->subDays(6)->startOfDay()->setTimezone('UTC'),
            $now->copy()->endOfDay()->setTimezone('UTC'),
            $timezone,
        ];
    }

    public function filterOptions(string $domainUuid): array
    {
        [$selfActive, $selfExtensionUuid] = $this->selfScope();

        if ($selfActive && ! $selfExtensionUuid) {
            $extensions = collect();
        } else {
            $extensionQuery = DB::table('v_extensions')
                ->where('domain_uuid', $domainUuid)
                ->select('extension_uuid', 'extension', 'effective_caller_id_name');
            if ($selfActive) {
                $extensionQuery->where('extension_uuid', $selfExtensionUuid);
            }
            $extensions = $extensionQuery->get()->map(fn ($extension) => [
                'value' => (string) $extension->extension_uuid,
                'label' => $this->formatNumberedLabel($extension->extension, $extension->effective_caller_id_name),
            ]);
        }

        $queues = DB::table('v_call_center_queues')
            ->where('domain_uuid', $domainUuid)
            ->select('call_center_queue_uuid', 'queue_extension', 'queue_name')
            ->get()
            ->map(fn ($queue) => [
                'value' => (string) $queue->call_center_queue_uuid,
                'label' => $this->formatNumberedLabel($queue->queue_extension, $queue->queue_name),
            ]);

        $ringGroups = DB::table('v_ring_groups')
            ->where('domain_uuid', $domainUuid)
            ->select('ring_group_uuid', 'ring_group_extension', 'ring_group_name')
            ->get()
            ->map(fn ($group) => [
                'value' => (string) $group->ring_group_uuid,
                'label' => $this->formatNumberedLabel($group->ring_group_extension, $group->ring_group_name),
            ]);

        return [
            'queues' => $this->sortOptions($queues),
            'ring_groups' => $this->sortOptions($ringGroups),
            'extensions' => $this->sortOptions($extensions),
        ];
    }

    public function dashboard(string $domainUuid, array $validated = []): array
    {
        $filter = data_get($validated, 'filter', []);
        $filter = is_array($filter) ? $filter : [];

        $timezone = get_local_time_zone($domainUuid);
        [$start, $end] = $this->resolvePeriod($filter['dateRange'] ?? null, $domainUuid);
        $startEpoch = $start->getTimestamp();
        $endEpoch = $end->getTimestamp();

        [$selfActive, $selfExtensionUuid] = $this->selfScope();
        $context = [
            'domain_uuid' => $domainUuid,
            'start_epoch' => $startEpoch,
            'end_epoch' => $endEpoch,
            'self_active' => $selfActive,
            'self_extension_uuid' => $selfExtensionUuid,
            'has_callbacks' => Schema::hasColumn('v_xml_cdr', 'cc_callback_attempt_uuid'),
        ];

        $summary = $this->resultSummary($this->filteredQuery($filter, $context));
        $uniqueCalls = $this->uniqueCalls($this->filteredQuery($filter, $context));

        $directions = $this->directionBreakdown($this->filteredQuery($filter, $context));
        $statuses = $this->statusBreakdown($this->filteredQuery($filter, $context));
        $series = $this->timeSeries(
            $this->filteredQuery($filter, $context),
            $start,
            $end,
            $timezone,
            ($endEpoch - $startEpoch) <= 48 * 3600
        );
        $otherReasons = $this->otherReasons($this->filteredQuery($filter, $context), $domainUuid);

        return [
            'period' => [
                'start' => $start->toIso8601String(),
                'end' => $end->toIso8601String(),
                'start_epoch' => $startEpoch,
                'end_epoch' => $endEpoch,
                'timezone' => $timezone,
                'granularity' => ($endEpoch - $startEpoch) <= 48 * 3600 ? 'hour' : 'day',
            ],
            'kpis' => [
                'total' => $summary['total'],
                'answered' => $summary['answered'],
                'answer_rate' => $summary['total'] > 0 ? round($summary['answered'] / $summary['total'], 4) : null,
                'minutes' => $summary['minutes'],
                'avg_talk_seconds' => $summary['avg_talk_seconds'],
                'avg_wait_seconds' => $summary['avg_wait_seconds'],
                'min_talk_seconds' => $summary['min_talk_seconds'],
                'max_talk_seconds' => $summary['max_talk_seconds'],
                'min_wait_seconds' => $summary['min_wait_seconds'],
                'max_wait_seconds' => $summary['max_wait_seconds'],
                'unique_calls' => $uniqueCalls,
            ],
            'results' => $summary['results'],
            'other_reasons' => $otherReasons,
            'directions' => $directions,
            'statuses' => $statuses,
            'series' => $series,
            'rankings' => [
                'queues' => $this->topRanking(
                    $this->filteredQuery($filter, $context),
                    'call_center_queue_uuid',
                    'v_call_center_queues',
                    'call_center_queue_uuid',
                    'queue_extension',
                    'queue_name',
                    $domainUuid
                ),
                'ring_groups' => $this->topRanking(
                    $this->filteredQuery($filter, $context),
                    'ring_group_uuid',
                    'v_ring_groups',
                    'ring_group_uuid',
                    'ring_group_extension',
                    'ring_group_name',
                    $domainUuid
                ),
                'extensions' => $this->topRanking(
                    $this->filteredQuery($filter, $context),
                    'extension_uuid',
                    'v_extensions',
                    'extension_uuid',
                    'extension',
                    'effective_caller_id_name',
                    $domainUuid
                ),
            ],
        ];
    }

    private function resolvePeriod(?array $dateRange, string $domainUuid): array
    {
        if (is_array($dateRange) && count($dateRange) === 2) {
            return [
                Carbon::parse($dateRange[0])->setTimezone('UTC'),
                Carbon::parse($dateRange[1])->setTimezone('UTC'),
            ];
        }

        [$start, $end] = $this->defaultPeriod($domainUuid);

        return [$start, $end];
    }

    /**
     * @return array{0: bool, 1: ?string}
     */
    private function selfScope(): array
    {
        $user = auth()->user();
        $active = $user
            && userCheckPermission('xml_cdr_view_self_records')
            && ! userCheckPermission('xml_cdr_view_all_records');

        if (! $active) {
            return [false, null];
        }

        $extensionUuid = trim((string) ($user->extension_uuid ?? ''));

        return [true, $extensionUuid !== '' ? $extensionUuid : null];
    }

    private function filteredQuery(array $filters, array $context): Builder
    {
        $query = DB::table('v_xml_cdr')
            ->where('v_xml_cdr.domain_uuid', $context['domain_uuid'])
            ->whereBetween('v_xml_cdr.start_epoch', [$context['start_epoch'], $context['end_epoch']])
            ->where(function ($hangup) {
                $hangup->whereNull('v_xml_cdr.hangup_cause')
                    ->orWhere('v_xml_cdr.hangup_cause', '!=', 'LOSE_RACE');
            });

        $cdrDataService = $this->cdrDataService;
        $hasCallbacks = $context['has_callbacks'];
        $query->where(function ($calls) use ($cdrDataService, $hasCallbacks) {
            $cdrDataService->filterCallLegs($calls, $hasCallbacks);
        });

        if ($context['self_active']) {
            if (! $context['self_extension_uuid']) {
                $query->whereRaw('1 = 0');
            } else {
                $query->where('v_xml_cdr.extension_uuid', $context['self_extension_uuid']);
            }
        }

        $direction = $filters['direction'] ?? null;
        if ($direction === 'unclassified') {
            $query->where(function ($unclassified) {
                $unclassified->whereNull('v_xml_cdr.direction')
                    ->orWhereNotIn('v_xml_cdr.direction', ['inbound', 'outbound', 'local']);
            });
        } elseif (in_array($direction, ['inbound', 'outbound', 'local'], true)) {
            $query->where('v_xml_cdr.direction', $direction);
        }

        if (! $context['self_active'] && ! empty($filters['extension_uuid'])) {
            if ($this->uuidExistsForDomain('v_extensions', 'extension_uuid', $filters['extension_uuid'], $context['domain_uuid'])) {
                $query->where('v_xml_cdr.extension_uuid', $filters['extension_uuid']);
            } else {
                $query->whereRaw('1 = 0');
            }
        }

        if (! empty($filters['call_center_queue_uuid'])) {
            if ($this->uuidExistsForDomain('v_call_center_queues', 'call_center_queue_uuid', $filters['call_center_queue_uuid'], $context['domain_uuid'])) {
                $query->where('v_xml_cdr.call_center_queue_uuid', $filters['call_center_queue_uuid']);
            } else {
                $query->whereRaw('1 = 0');
            }
        }

        if (! empty($filters['ring_group_uuid'])) {
            if ($this->uuidExistsForDomain('v_ring_groups', 'ring_group_uuid', $filters['ring_group_uuid'], $context['domain_uuid'])) {
                $query->where('v_xml_cdr.ring_group_uuid', $filters['ring_group_uuid']);
            } else {
                $query->whereRaw('1 = 0');
            }
        }

        $result = $filters['result'] ?? null;
        if (is_string($result) && in_array($result, self::RESULTS, true)) {
            $resultSql = CallResultClassifier::sql();
            $query->whereRaw("({$resultSql}) = ?", [$result]);
        }

        return $query;
    }

    private function otherReasons(Builder $query, string $domainUuid): array
    {
        $resultSql = CallResultClassifier::sql();
        $reasonSql = CallResultClassifier::reasonSql();
        $announcementArgSql = "CASE WHEN ({$reasonSql}) = '".CallResultClassifier::REASON_ANNOUNCEMENT."'"
            ." AND v_xml_cdr.last_app = 'lua' AND v_xml_cdr.last_arg LIKE 'streamfile.lua %'"
            .' THEN v_xml_cdr.last_arg ELSE NULL END';

        $rows = $query
            ->whereRaw("({$resultSql}) = ?", [CallResultClassifier::OTHER])
            ->selectRaw("({$reasonSql}) AS reason_key")
            ->selectRaw("{$announcementArgSql} AS announcement_arg")
            ->selectRaw('v_xml_cdr.destination_number AS destination_number')
            ->selectRaw('COUNT(*) AS total')
            ->selectRaw('COALESCE(SUM(v_xml_cdr.billsec), 0) AS billsec_sum')
            ->groupByRaw('1, 2, 3')
            ->get();

        $reasonTotals = [];
        $reasonBillsec = [];
        $destinations = [];
        $numbers = [];

        foreach ($rows as $row) {
            $reasonKey = (string) $row->reason_key;
            if (! in_array($reasonKey, CallResultClassifier::REASONS, true)) {
                continue;
            }

            $count = (int) $row->total;
            $reasonTotals[$reasonKey] = ($reasonTotals[$reasonKey] ?? 0) + $count;
            $reasonBillsec[$reasonKey] = ($reasonBillsec[$reasonKey] ?? 0.0) + (float) $row->billsec_sum;

            [$destKey, $meta] = $this->destinationIdentity(
                $reasonKey,
                $row->announcement_arg !== null ? (string) $row->announcement_arg : null,
                $row->destination_number !== null ? (string) $row->destination_number : null
            );
            if (! isset($destinations[$reasonKey][$destKey])) {
                $destinations[$reasonKey][$destKey] = ['meta' => $meta, 'total' => 0];
            }
            $destinations[$reasonKey][$destKey]['total'] += $count;
            if ($meta['kind'] === 'number') {
                $numbers[$meta['value']] = true;
            }
        }

        $numberLabels = $this->destinationNames(array_keys($numbers), $domainUuid);
        $totalOther = array_sum($reasonTotals);

        $reasons = [];
        foreach (CallResultClassifier::REASONS as $index => $reasonKey) {
            $total = $reasonTotals[$reasonKey] ?? 0;
            if ($total <= 0) {
                continue;
            }

            $labels = [];
            foreach ($destinations[$reasonKey] ?? [] as $entry) {
                $meta = $entry['meta'];
                $label = $meta['kind'] === 'number'
                    ? ($numberLabels[$meta['value']] ?? $meta['value'])
                    : $meta['value'];
                $labels[$label] = ($labels[$label] ?? 0) + $entry['total'];
            }

            $destinationRows = [];
            foreach ($labels as $label => $destinationTotal) {
                $destinationRows[] = ['label' => (string) $label, 'total' => (int) $destinationTotal];
            }
            usort($destinationRows, fn ($a, $b) => $b['total'] <=> $a['total'] ?: strcmp($a['label'], $b['label']));

            $reasons[] = [
                'key' => $reasonKey,
                'total' => $total,
                'percent' => $totalOther > 0 ? round($total / $totalOther, 4) : null,
                'minutes' => round(($reasonBillsec[$reasonKey] ?? 0.0) / 60, 1),
                'destinations' => array_slice($destinationRows, 0, 3),
                '_order' => $index,
            ];
        }

        usort($reasons, fn ($a, $b) => $b['total'] <=> $a['total'] ?: $a['_order'] <=> $b['_order']);
        foreach ($reasons as &$reason) {
            unset($reason['_order']);
        }
        unset($reason);

        return $reasons;
    }

    /**
     * @return array{0: string, 1: array{kind: string, value: string}}
     */
    private function destinationIdentity(string $reasonKey, ?string $announcementArg, ?string $destinationNumber): array
    {
        if ($reasonKey === CallResultClassifier::REASON_ANNOUNCEMENT && $announcementArg !== null) {
            $argument = trim(substr($announcementArg, strlen('streamfile.lua')));
            $file = preg_split('/\s+/', $argument)[0] ?? '';
            $filename = basename($file);
            if ($filename !== '') {
                return ['label:'.$filename, ['kind' => 'label', 'value' => $filename]];
            }
        }

        $number = trim((string) ($destinationNumber ?? ''));
        if ($number === '') {
            $label = __('Unknown');

            return ['label:'.$label, ['kind' => 'label', 'value' => $label]];
        }

        if (mb_strlen($number) > 6) {
            $label = __('External number');

            return ['label:'.$label, ['kind' => 'label', 'value' => $label]];
        }

        return ['number:'.$number, ['kind' => 'number', 'value' => $number]];
    }

    /**
     * @param  array<int, string>  $numbers
     * @return array<string, string>
     */
    private function destinationNames(array $numbers, string $domainUuid): array
    {
        if ($numbers === []) {
            return [];
        }

        $names = [];
        $sources = [
            ['v_extensions', 'extension', 'effective_caller_id_name'],
            ['v_ring_groups', 'ring_group_extension', 'ring_group_name'],
            ['v_ivr_menus', 'ivr_menu_extension', 'ivr_menu_name'],
            ['v_dialplans', 'dialplan_number', 'dialplan_name'],
        ];

        foreach ($sources as [$table, $numberColumn, $nameColumn]) {
            $rows = DB::table($table)
                ->where('domain_uuid', $domainUuid)
                ->whereIn($numberColumn, $numbers)
                ->get([$numberColumn, $nameColumn]);

            foreach ($rows as $row) {
                $number = trim((string) ($row->{$numberColumn} ?? ''));
                $name = trim((string) ($row->{$nameColumn} ?? ''));
                if ($number === '' || $name === '') {
                    continue;
                }
                $names[$number][$name] = true;
            }
        }

        $labels = [];
        foreach ($numbers as $number) {
            $number = (string) $number;
            $uniqueNames = array_keys($names[$number] ?? []);
            $labels[$number] = count($uniqueNames) === 1
                ? $this->formatNumberedLabel($number, $uniqueNames[0])
                : $number;
        }

        return $labels;
    }

    private function uuidExistsForDomain(string $table, string $column, string $uuid, string $domainUuid): bool
    {
        return DB::table($table)
            ->where($column, $uuid)
            ->where('domain_uuid', $domainUuid)
            ->exists();
    }

    private function resultSummary(Builder $query): array
    {
        $resultSql = CallResultClassifier::sql();
        $rows = $query
            ->selectRaw("({$resultSql}) AS result_key")
            ->selectRaw('COUNT(*) AS total')
            ->selectRaw('COALESCE(SUM(v_xml_cdr.billsec), 0) AS billsec_sum')
            ->selectRaw('AVG(v_xml_cdr.billsec) AS avg_billsec')
            ->selectRaw('AVG(v_xml_cdr.waitsec) AS avg_waitsec')
            ->selectRaw('MIN(v_xml_cdr.billsec) AS min_billsec')
            ->selectRaw('MAX(v_xml_cdr.billsec) AS max_billsec')
            ->selectRaw('MIN(v_xml_cdr.waitsec) AS min_waitsec')
            ->selectRaw('MAX(v_xml_cdr.waitsec) AS max_waitsec')
            ->groupByRaw("({$resultSql})")
            ->get()
            ->keyBy('result_key');

        $total = (int) $rows->sum(fn ($row) => (int) $row->total);
        $answeredRow = $rows->get(CallResultClassifier::ANSWERED);
        $answered = (int) ($answeredRow->total ?? 0);

        $results = [];
        foreach (self::RESULTS as $key) {
            $row = $rows->get($key);
            $count = (int) ($row->total ?? 0);
            $results[] = [
                'key' => $key,
                'total' => $count,
                'percent' => $total > 0 ? round($count / $total, 4) : null,
                'minutes' => round((float) ($row->billsec_sum ?? 0) / 60, 1),
            ];
        }

        return [
            'total' => $total,
            'answered' => $answered,
            'minutes' => round($rows->sum(fn ($row) => (float) $row->billsec_sum) / 60, 1),
            'avg_talk_seconds' => $answeredRow && $answeredRow->avg_billsec !== null
                ? (float) $answeredRow->avg_billsec
                : null,
            'avg_wait_seconds' => $answeredRow && $answeredRow->avg_waitsec !== null
                ? (float) $answeredRow->avg_waitsec
                : null,
            'min_talk_seconds' => $answeredRow && $answeredRow->min_billsec !== null
                ? (int) $answeredRow->min_billsec
                : null,
            'max_talk_seconds' => $answeredRow && $answeredRow->max_billsec !== null
                ? (int) $answeredRow->max_billsec
                : null,
            'min_wait_seconds' => $answeredRow && $answeredRow->min_waitsec !== null
                ? (int) $answeredRow->min_waitsec
                : null,
            'max_wait_seconds' => $answeredRow && $answeredRow->max_waitsec !== null
                ? (int) $answeredRow->max_waitsec
                : null,
            'results' => $results,
        ];
    }

    private function uniqueCalls(Builder $query): int
    {
        $row = $query
            ->selectRaw('COUNT(DISTINCT COALESCE(v_xml_cdr.sip_call_id, CAST(v_xml_cdr.xml_cdr_uuid AS TEXT))) AS unique_calls')
            ->first();

        return (int) ($row->unique_calls ?? 0);
    }

    private function directionBreakdown(Builder $query): array
    {
        $directionSql = "CASE WHEN v_xml_cdr.direction IN ('inbound', 'outbound', 'local') THEN v_xml_cdr.direction ELSE 'unclassified' END";

        $rows = $query
            ->selectRaw("{$directionSql} AS direction_key")
            ->selectRaw('COUNT(*) AS total')
            ->groupByRaw($directionSql)
            ->get()
            ->keyBy('direction_key');

        return collect(self::DIRECTIONS)
            ->map(function ($direction) use ($rows) {
                $row = $rows->get($direction);

                return [
                    'key' => $direction,
                    'total' => (int) ($row->total ?? 0),
                ];
            })
            ->values()
            ->all();
    }

    private function statusBreakdown(Builder $query): array
    {
        $statusSql = CdrStatus::sql();
        $keySql = "COALESCE(({$statusSql}), 'unknown')";

        return $query
            ->selectRaw("{$keySql} AS status_key")
            ->selectRaw('COUNT(*) AS total')
            ->groupByRaw($keySql)
            ->orderByDesc('total')
            ->get()
            ->map(fn ($row) => [
                'key' => (string) $row->status_key,
                'total' => (int) $row->total,
            ])
            ->values()
            ->all();
    }

    private function timeSeries(Builder $query, Carbon $start, Carbon $end, string $timezone, bool $hourly): array
    {
        $resultSql = CallResultClassifier::sql();

        // Portable across PostgreSQL and SQLite: group by 15-minute epoch
        // blocks, then map each block to the account timezone in PHP.
        $rows = $query
            ->selectRaw('v_xml_cdr.start_epoch - (v_xml_cdr.start_epoch % 900) AS bucket_epoch')
            ->selectRaw("({$resultSql}) AS result_key")
            ->selectRaw('COUNT(*) AS total')
            ->selectRaw('SUM(CASE WHEN v_xml_cdr.billsec IS NULL THEN 0 ELSE v_xml_cdr.billsec END) AS billsec_sum')
            ->selectRaw('SUM(CASE WHEN v_xml_cdr.billsec IS NULL THEN 0 ELSE 1 END) AS billsec_count')
            ->groupByRaw('1, 2')
            ->get();

        $localStart = $start->copy()->setTimezone($timezone);
        $localEnd = $end->copy()->setTimezone($timezone);
        $buckets = $this->generateBuckets($localStart, $localEnd, $hourly);

        $seriesMap = [];
        $answeredSums = array_fill_keys($buckets, 0.0);
        $answeredCounts = array_fill_keys($buckets, 0);
        foreach (self::RESULTS as $result) {
            $seriesMap[$result] = array_fill_keys($buckets, 0);
        }

        $hourSeriesMap = [];
        $hourSums = [];
        $hourCounts = [];
        foreach (self::RESULTS as $result) {
            $hourSeriesMap[$result] = [];
        }
        $firstHour = null;
        $lastHour = null;

        foreach ($rows as $row) {
            $local = Carbon::createFromTimestamp((int) $row->bucket_epoch, 'UTC')
                ->setTimezone($timezone ?: 'UTC');
            $bucket = $hourly ? $local->format('Y-m-d H') : $local->format('Y-m-d');
            $result = (string) $row->result_key;
            if (! isset($seriesMap[$result]) || ! array_key_exists($bucket, $seriesMap[$result])) {
                continue;
            }

            $total = (int) $row->total;
            $seriesMap[$result][$bucket] += $total;

            $hour = (int) $local->format('G');
            $firstHour = $firstHour === null ? $hour : min($firstHour, $hour);
            $lastHour = $lastHour === null ? $hour : max($lastHour, $hour);
            $hourSeriesMap[$result][$hour] = ($hourSeriesMap[$result][$hour] ?? 0) + $total;

            if ($result === CallResultClassifier::ANSWERED) {
                $sum = (float) $row->billsec_sum;
                $count = (int) $row->billsec_count;
                $answeredSums[$bucket] += $sum;
                $answeredCounts[$bucket] += $count;
                $hourSums[$hour] = ($hourSums[$hour] ?? 0.0) + $sum;
                $hourCounts[$hour] = ($hourCounts[$hour] ?? 0) + $count;
            }
        }

        $series = [];
        foreach (self::RESULTS as $result) {
            $series[] = [
                'key' => $result,
                'data' => array_values($seriesMap[$result]),
            ];
        }

        $averageByBucket = [];
        foreach ($buckets as $bucket) {
            $count = $answeredCounts[$bucket];
            $averageByBucket[] = $count > 0 ? $answeredSums[$bucket] / $count : null;
        }

        $hourBuckets = $firstHour === null ? [] : range($firstHour, $lastHour);
        $hourSeries = [];
        foreach (self::RESULTS as $result) {
            $hourSeries[] = [
                'key' => $result,
                'data' => array_map(fn (int $hour) => $hourSeriesMap[$result][$hour] ?? 0, $hourBuckets),
            ];
        }
        $hourAverages = [];
        foreach ($hourBuckets as $hour) {
            $count = $hourCounts[$hour] ?? 0;
            $hourAverages[] = $count > 0 ? $hourSums[$hour] / $count : null;
        }

        return [
            'granularity' => $hourly ? 'hour' : 'day',
            'buckets' => $buckets,
            'series' => $series,
            'avg_talk_seconds' => $averageByBucket,
            'hour_of_day' => [
                'buckets' => $hourBuckets,
                'series' => $hourSeries,
                'avg_talk_seconds' => $hourAverages,
            ],
        ];
    }

    private function generateBuckets(Carbon $localStart, Carbon $localEnd, bool $hourly): array
    {
        if ($hourly) {
            $cursor = $localStart->copy()->startOfHour();
            $last = $localEnd->copy()->startOfHour();
        } else {
            $cursor = $localStart->copy()->startOfDay();
            $last = $localEnd->copy()->startOfDay();
        }

        $buckets = [];
        while ($cursor->lte($last)) {
            $buckets[] = $hourly ? $cursor->format('Y-m-d H') : $cursor->format('Y-m-d');
            if (count($buckets) > 1000) {
                break;
            }
            if ($hourly) {
                $cursor->addHour();
            } else {
                $cursor->addDay();
            }
        }

        return $buckets;
    }

    private function topRanking(
        Builder $query,
        string $column,
        string $table,
        string $keyColumn,
        string $numberColumn,
        string $nameColumn,
        string $domainUuid
    ): array {
        $resultSql = CallResultClassifier::sql();
        $rows = $query
            ->select("v_xml_cdr.{$column} AS uuid")
            ->selectRaw('COUNT(*) AS total')
            ->selectRaw("SUM(CASE WHEN ({$resultSql}) = ? THEN 1 ELSE 0 END) AS answered", [CallResultClassifier::ANSWERED])
            ->whereNotNull("v_xml_cdr.{$column}")
            ->groupBy("v_xml_cdr.{$column}")
            ->orderByDesc('total')
            ->orderByDesc('answered')
            ->orderBy("v_xml_cdr.{$column}")
            ->limit(10)
            ->get();

        if ($rows->isEmpty()) {
            return [];
        }

        $labels = DB::table($table)
            ->where('domain_uuid', $domainUuid)
            ->whereIn($keyColumn, $rows->pluck('uuid')->all())
            ->get([$keyColumn, $numberColumn, $nameColumn])
            ->mapWithKeys(fn ($row) => [
                (string) $row->{$keyColumn} => $this->formatNumberedLabel($row->{$numberColumn} ?? null, $row->{$nameColumn} ?? null),
            ]);

        return $rows->map(fn ($row) => [
            'uuid' => (string) $row->uuid,
            'label' => $labels->get((string) $row->uuid) ?: __('Unknown'),
            'total' => (int) $row->total,
            'answered' => (int) $row->answered,
        ])->all();
    }

    private function formatNumberedLabel($number, $name): string
    {
        $number = trim((string) ($number ?? ''));
        $name = trim((string) ($name ?? ''));

        if ($number !== '' && $name !== '') {
            return $number.' - '.$name;
        }

        return $number !== '' ? $number : $name;
    }

    private function sortOptions(Collection $options): array
    {
        return $options
            ->sort(fn ($a, $b) => strnatcasecmp($a['label'], $b['label']))
            ->values()
            ->all();
    }
}
