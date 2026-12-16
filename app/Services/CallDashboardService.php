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

    public const STATUS_FILTERS = [
        'answered',
        'unanswered',
        'voicemail',
        'no_answer',
        'cancelled',
        'missed call',
        'abandoned',
        'queue_exited',
        'queue_timeout',
        'queue_other',
        'callback_requested',
    ];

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

        $kpis = $this->kpiRow($this->filteredQuery($filter, $context));
        $total = $kpis['total'];

        $directions = $this->directionBreakdown($this->filteredQuery($filter, $context));
        $statuses = $this->statusBreakdown($this->filteredQuery($filter, $context));
        $series = $this->timeSeries(
            $this->filteredQuery($filter, $context),
            $start,
            $end,
            $timezone,
            ($endEpoch - $startEpoch) <= 48 * 3600
        );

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
                'total' => $total,
                'answered' => $kpis['answered'],
                'unanswered' => $total - $kpis['answered'],
                'answer_rate' => $total > 0 ? round($kpis['answered'] / $total, 4) : null,
                'avg_talk_seconds' => $kpis['avg_talk_seconds'],
                'avg_wait_seconds' => $kpis['avg_wait_seconds'],
                'unique_calls' => $kpis['unique_calls'],
            ],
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
        $statusSql = CdrStatus::sql();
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

        $status = $filters['status'] ?? null;
        if ($status === 'answered') {
            $query->whereRaw("({$statusSql}) = ?", ['answered']);
        } elseif ($status === 'unanswered') {
            $query->where(function ($unanswered) use ($statusSql) {
                $unanswered->whereRaw("({$statusSql}) IS NULL")
                    ->orWhereRaw("({$statusSql}) <> ?", ['answered']);
            });
        } elseif ($status === 'voicemail') {
            $query->where('v_xml_cdr.voicemail_message', true)
                ->where(function ($voicemail) {
                    $voicemail->whereNull('v_xml_cdr.status')
                        ->orWhere('v_xml_cdr.status', '!=', 'callback_requested');
                });
        } elseif ($status !== null && $status !== '') {
            $query->whereRaw("({$statusSql}) = ?", [$status]);
        }

        return $query;
    }

    private function uuidExistsForDomain(string $table, string $column, string $uuid, string $domainUuid): bool
    {
        return DB::table($table)
            ->where($column, $uuid)
            ->where('domain_uuid', $domainUuid)
            ->exists();
    }

    private function kpiRow(Builder $query): array
    {
        $statusSql = CdrStatus::sql();
        $row = $query
            ->selectRaw('COUNT(*) AS total')
            ->selectRaw("SUM(CASE WHEN ({$statusSql}) = 'answered' THEN 1 ELSE 0 END) AS answered")
            ->selectRaw("AVG(CASE WHEN ({$statusSql}) = 'answered' THEN v_xml_cdr.billsec END) AS avg_billsec")
            ->selectRaw('AVG(v_xml_cdr.waitsec) AS avg_waitsec')
            ->selectRaw('COUNT(DISTINCT COALESCE(v_xml_cdr.sip_call_id, CAST(v_xml_cdr.xml_cdr_uuid AS TEXT))) AS unique_calls')
            ->first();

        return [
            'total' => (int) ($row->total ?? 0),
            'answered' => (int) ($row->answered ?? 0),
            'avg_talk_seconds' => $row?->avg_billsec !== null ? (float) $row->avg_billsec : null,
            'avg_wait_seconds' => $row?->avg_waitsec !== null ? (float) $row->avg_waitsec : null,
            'unique_calls' => (int) ($row->unique_calls ?? 0),
        ];
    }

    private function directionBreakdown(Builder $query): array
    {
        $statusSql = CdrStatus::sql();
        $directionSql = "CASE WHEN v_xml_cdr.direction IN ('inbound', 'outbound', 'local') THEN v_xml_cdr.direction ELSE 'unclassified' END";

        $rows = $query
            ->selectRaw("{$directionSql} AS direction_key")
            ->selectRaw('COUNT(*) AS total')
            ->selectRaw("SUM(CASE WHEN ({$statusSql}) = 'answered' THEN 1 ELSE 0 END) AS answered")
            ->groupByRaw($directionSql)
            ->get()
            ->keyBy('direction_key');

        return collect(self::DIRECTIONS)
            ->map(function ($direction) use ($rows) {
                $row = $rows->get($direction);

                return [
                    'key' => $direction,
                    'total' => (int) ($row->total ?? 0),
                    'answered' => (int) ($row->answered ?? 0),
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
        $directionSql = "CASE WHEN v_xml_cdr.direction IN ('inbound', 'outbound', 'local') THEN v_xml_cdr.direction ELSE 'unclassified' END";

        // Portable across PostgreSQL and SQLite: group by 15-minute epoch
        // blocks, then map each block to the account timezone in PHP.
        $rows = $query
            ->selectRaw('v_xml_cdr.start_epoch - (v_xml_cdr.start_epoch % 900) AS bucket_epoch')
            ->selectRaw("{$directionSql} AS direction_key")
            ->selectRaw('COUNT(*) AS total')
            ->groupByRaw('1, 2')
            ->get();

        $localStart = $start->copy()->setTimezone($timezone);
        $localEnd = $end->copy()->setTimezone($timezone);
        $buckets = $this->generateBuckets($localStart, $localEnd, $hourly);

        $seriesMap = [];
        foreach (self::DIRECTIONS as $direction) {
            $seriesMap[$direction] = array_fill_keys($buckets, 0);
        }

        foreach ($rows as $row) {
            $local = Carbon::createFromTimestamp((int) $row->bucket_epoch, 'UTC')
                ->setTimezone($timezone ?: 'UTC');
            $bucket = $hourly ? $local->format('Y-m-d H') : $local->format('Y-m-d');
            $direction = (string) $row->direction_key;
            if (isset($seriesMap[$direction]) && array_key_exists($bucket, $seriesMap[$direction])) {
                $seriesMap[$direction][$bucket] += (int) $row->total;
            }
        }

        $series = [];
        foreach (self::DIRECTIONS as $direction) {
            $series[] = [
                'key' => $direction,
                'data' => array_values($seriesMap[$direction]),
            ];
        }

        return [
            'granularity' => $hourly ? 'hour' : 'day',
            'buckets' => $buckets,
            'series' => $series,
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
        $statusSql = CdrStatus::sql();
        $rows = $query
            ->select("v_xml_cdr.{$column} AS uuid")
            ->selectRaw('COUNT(*) AS total')
            ->selectRaw("SUM(CASE WHEN ({$statusSql}) = 'answered' THEN 1 ELSE 0 END) AS answered")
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
