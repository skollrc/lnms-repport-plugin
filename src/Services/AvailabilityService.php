<?php

namespace Skollrc\LnmsRepportPlugin\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class AvailabilityService
{
    private const PRECOMPUTED_DURATIONS = [
        '24h'  => 86400,
        '7d'   => 604800,
        '30d'  => 2592000,
        '365d' => 31536000,
    ];

    /**
     * Compute IT-wide, per-Type, per-OS, and per-Device availability across
     * 24h, 7d, 30d, 90d (exact from device_outages), and 365d windows.
     */
    public function getSummary(array $filters = []): array
    {
        $now           = time();
        $window90Start = $now - (90 * 86400);

        $filterType       = trim((string) ($filters['type'] ?? ''));
        $filterOs         = trim((string) ($filters['os'] ?? ''));
        $excludeRegex     = trim((string) ($filters['exclude_regex'] ?? ''));
        $excludeStaleDays = max(0, (int) ($filters['exclude_stale_days'] ?? 0));
        $staleCutoffTs    = $excludeStaleDays > 0 ? ($now - ($excludeStaleDays * 86400)) : 0;

        $selectCols = ['device_id', 'hostname', 'sysName', 'type', 'os', 'status', 'inserted', 'uptime'];
        if (Schema::hasColumn('devices', 'last_polled')) {
            $selectCols[] = 'last_polled';
        }

        $devicesQuery = DB::table('devices')
            ->select($selectCols)
            ->where('disabled', 0)
            ->where('ignore', 0);

        if ($filterType !== '') {
            $devicesQuery->where('type', $filterType);
        }
        if ($filterOs !== '') {
            $devicesQuery->where('os', $filterOs);
        }

        $rawDevices = $devicesQuery->orderBy('hostname')->get();

        $regexPattern = null;
        if ($excludeRegex !== '') {
            $delimited = str_contains($excludeRegex, '/') ? '#' . str_replace('#', '\#', $excludeRegex) . '#i' : '/' . $excludeRegex . '/i';
            if (@preg_match($delimited, '') !== false) {
                $regexPattern = $delimited;
            }
        }

        $lastPolledMap  = [];
        $devices        = [];
        $excludedCount  = 0;
        $staleDownCount = 0;

        foreach ($rawDevices as $dev) {
            $dId      = (int) $dev->device_id;
            $hostname = (string) $dev->hostname;
            $sysName  = (string) ($dev->sysName ?? '');

            if ($regexPattern !== null && (preg_match($regexPattern, $hostname) || ($sysName !== '' && preg_match($regexPattern, $sysName)))) {
                $excludedCount++;
                continue;
            }

            $lastPolledTs = 0;
            if (isset($dev->last_polled) && $dev->last_polled !== null && $dev->last_polled !== '') {
                $lastPolledTs = is_numeric($dev->last_polled) ? (int) $dev->last_polled : (int) strtotime((string) $dev->last_polled);
            }
            $lastPolledMap[$dId] = $lastPolledTs;

            $isDown = ((int) $dev->status === 0);
            if ($isDown && $staleCutoffTs > 0 && $lastPolledTs > 0 && $lastPolledTs < $staleCutoffTs) {
                $staleDownCount++;
                continue;
            }

            $devices[] = $dev;
        }

        if (empty($devices)) {
            return [
                'device_count'     => 0,
                'up_count'         => 0,
                'down_count'       => 0,
                'excluded_count'   => $excludedCount,
                'stale_down_count' => $staleDownCount,
                'global'           => ['24h' => null, '7d' => null, '30d' => null, '90d' => null, '365d' => null],
                'by_type'          => [],
                'by_os'            => [],
                'by_type_os'       => [],
                'devices'          => [],
                'available_types'  => $this->listDistinctColumn('type'),
                'available_oses'   => $this->listDistinctColumn('os'),
            ];
        }

        $deviceIds = array_map(static fn ($d) => (int) $d->device_id, $devices);

        // 1. Precomputed windows from `availability` (24h, 7d, 30d, 365d)
        $precomputedMap = [];
        if (Schema::hasTable('availability')) {
            try {
                $rows = DB::table('availability')
                    ->select('device_id', 'duration', 'availability_perc')
                    ->whereIn('device_id', $deviceIds)
                    ->whereIn('duration', array_values(self::PRECOMPUTED_DURATIONS))
                    ->get();

                $durationToKey = array_flip(self::PRECOMPUTED_DURATIONS);
                foreach ($rows as $row) {
                    $dId = (int) $row->device_id;
                    $dur = (int) $row->duration;
                    if (isset($durationToKey[$dur])) {
                        $precomputedMap[$dId][$durationToKey[$dur]] = (float) $row->availability_perc;
                    }
                }
            } catch (\Throwable) {
            }
        }

        // 2. Exact rolling outages from `device_outages`
        $outagesByDevice = [];
        $hasOutagesTable = Schema::hasTable('device_outages');
        if ($hasOutagesTable) {
            try {
                $maxLookback = $now - (365 * 86400);
                $outageRows  = DB::table('device_outages')
                    ->select('device_id', 'going_down', 'up_again')
                    ->whereIn('device_id', $deviceIds)
                    ->where(function ($q) use ($maxLookback) {
                        $q->whereNull('up_again')
                            ->orWhere('up_again', '>', $maxLookback);
                    })
                    ->get();

                foreach ($outageRows as $row) {
                    $dId     = (int) $row->device_id;
                    $startTs = is_numeric($row->going_down) ? (int) $row->going_down : (int) strtotime((string) $row->going_down);
                    $endTs   = ($row->up_again === null || $row->up_again === '' || (int) $row->up_again === 0)
                        ? $now
                        : (is_numeric($row->up_again) ? (int) $row->up_again : (int) strtotime((string) $row->up_again));

                    if ($startTs > 0 && $endTs >= $startTs) {
                        $outagesByDevice[$dId][] = [$startTs, $endTs];
                    }
                }
            } catch (\Throwable) {
                $hasOutagesTable = false;
            }
        }

        // 3. Per-device calculations & aggregations
        $deviceRows = [];
        $byTypeAgg  = [];
        $byOsAgg    = [];
        $byTypeOs   = [];

        $upCount   = 0;
        $downCount = 0;

        $globalSums = ['24h' => 0.0, '7d' => 0.0, '30d' => 0.0, '90d' => 0.0, '365d' => 0.0];
        $globalCnts = ['24h' => 0, '7d' => 0, '30d' => 0, '90d' => 0, '365d' => 0];

        foreach ($devices as $dev) {
            $dId      = (int) $dev->device_id;
            $type     = (string) ($dev->type ?: 'unknown');
            $os       = (string) ($dev->os ?: 'generic');
            $isUp     = ((int) $dev->status === 1);
            $inserted = $dev->inserted ? (int) strtotime((string) $dev->inserted) : 0;

            if ($isUp) {
                $upCount++;
            } else {
                $downCount++;
            }

            $intervals     = $outagesByDevice[$dId] ?? [];
            $canUseOutages = $hasOutagesTable && (($lastPolledMap[$dId] ?? 0) > 0 || $intervals !== [] || isset($precomputedMap[$dId]));
            $pct           = [];

            foreach (['24h' => 86400, '7d' => 604800, '30d' => 2592000, '365d' => 31536000] as $key => $secs) {
                if (isset($precomputedMap[$dId][$key])) {
                    $pct[$key] = $precomputedMap[$dId][$key];
                } elseif ($canUseOutages) {
                    $pct[$key] = $this->computeWindowAvailability($intervals, $now - $secs, $now, $inserted);
                } else {
                    $pct[$key] = null;
                }
            }

            if (isset($precomputedMap[$dId]['90d'])) {
                $pct['90d'] = $precomputedMap[$dId]['90d'];
            } elseif ($canUseOutages) {
                $pct['90d'] = $this->computeWindowAvailability($intervals, $window90Start, $now, $inserted);
            } else {
                $pct['90d'] = null;
            }

            $downtime90Min = $canUseOutages
                ? round($this->computeWindowDowntimeSeconds($intervals, $window90Start, $now) / 60.0, 1)
                : null;

            foreach ($pct as $k => $v) {
                if ($v !== null) {
                    $globalSums[$k] += (float) $v;
                    $globalCnts[$k]++;
                }
            }

            $deviceRows[] = [
                'device_id'       => $dId,
                'hostname'        => (string) $dev->hostname,
                'sysName'         => (string) ($dev->sysName ?? ''),
                'type'            => $type,
                'os'              => $os,
                'status'          => $isUp ? 1 : 0,
                'uptime'          => (int) ($dev->uptime ?? 0),
                'last_polled_ts'  => $lastPolledMap[$dId] ?? 0,
                'pct'             => $pct,
                'downtime_90d_min'=> $downtime90Min,
            ];

            $this->accumulateGroup($byTypeAgg, $type, $isUp, $pct);
            $this->accumulateGroup($byOsAgg, $os, $isUp, $pct);

            $comboKey = $type . ' / ' . $os;
            if (! isset($byTypeOs[$comboKey])) {
                $byTypeOs[$comboKey] = [
                    'label'  => $comboKey,
                    'type'   => $type,
                    'os'     => $os,
                    'total'  => 0,
                    'up'     => 0,
                    'sums'   => ['30d' => 0.0, '90d' => 0.0, '365d' => 0.0],
                    'counts' => ['30d' => 0, '90d' => 0, '365d' => 0],
                ];
            }
            $byTypeOs[$comboKey]['total']++;
            if ($isUp) {
                $byTypeOs[$comboKey]['up']++;
            }
            foreach (['30d', '90d', '365d'] as $w) {
                if ($pct[$w] !== null) {
                    $byTypeOs[$comboKey]['sums'][$w] += (float) $pct[$w];
                    $byTypeOs[$comboKey]['counts'][$w]++;
                }
            }
        }

        usort($deviceRows, static function (array $a, array $b): int {
            $va = $a['pct']['90d'] ?? $a['pct']['30d'] ?? $a['pct']['24h'] ?? 999.0;
            $vb = $b['pct']['90d'] ?? $b['pct']['30d'] ?? $b['pct']['24h'] ?? 999.0;
            if ($va === $vb) {
                return strcmp($a['hostname'], $b['hostname']);
            }
            return $va <=> $vb;
        });

        $byType = $this->finalizeGroups($byTypeAgg, 'type');
        $byOs   = $this->finalizeGroups($byOsAgg, 'os');

        $byTypeOsList = [];
        foreach ($byTypeOs as $row) {
            $byTypeOsList[] = [
                'label' => $row['label'],
                'type'  => $row['type'],
                'os'    => $row['os'],
                'total' => $row['total'],
                'up'    => $row['up'],
                'pct'   => [
                    '30d'  => $row['counts']['30d'] > 0 ? round($row['sums']['30d'] / $row['counts']['30d'], 3) : null,
                    '90d'  => $row['counts']['90d'] > 0 ? round($row['sums']['90d'] / $row['counts']['90d'], 3) : null,
                    '365d' => $row['counts']['365d'] > 0 ? round($row['sums']['365d'] / $row['counts']['365d'], 3) : null,
                ],
            ];
        }
        usort($byTypeOsList, static fn (array $a, array $b): int => ($a['pct']['90d'] ?? 999.0) <=> ($b['pct']['90d'] ?? 999.0));

        $global = [];
        foreach ($globalSums as $k => $sum) {
            $global[$k] = $globalCnts[$k] > 0 ? round($sum / $globalCnts[$k], 3) : null;
        }

        return [
            'device_count'     => count($deviceRows),
            'up_count'         => $upCount,
            'down_count'       => $downCount,
            'excluded_count'   => $excludedCount,
            'stale_down_count' => $staleDownCount,
            'global'           => $global,
            'by_type'          => $byType,
            'by_os'            => $byOs,
            'by_type_os'       => $byTypeOsList,
            'devices'          => $deviceRows,
            'available_types'  => $this->listDistinctColumn('type'),
            'available_oses'   => $this->listDistinctColumn('os'),
        ];
    }

    private function accumulateGroup(array &$agg, string $key, bool $isUp, array $pct): void
    {
        if (! isset($agg[$key])) {
            $agg[$key] = [
                'total'  => 0,
                'up'     => 0,
                'sums'   => ['24h' => 0.0, '7d' => 0.0, '30d' => 0.0, '90d' => 0.0, '365d' => 0.0],
                'counts' => ['24h' => 0, '7d' => 0, '30d' => 0, '90d' => 0, '365d' => 0],
            ];
        }
        $agg[$key]['total']++;
        if ($isUp) {
            $agg[$key]['up']++;
        }
        foreach ($pct as $w => $val) {
            if ($val !== null) {
                $agg[$key]['sums'][$w] += (float) $val;
                $agg[$key]['counts'][$w]++;
            }
        }
    }

    private function finalizeGroups(array $agg, string $labelKey): array
    {
        $out = [];
        foreach ($agg as $name => $row) {
            $pct = [];
            foreach ($row['sums'] as $w => $sum) {
                $pct[$w] = $row['counts'][$w] > 0 ? round($sum / $row['counts'][$w], 3) : null;
            }
            $out[] = [
                $labelKey => $name,
                'total'   => $row['total'],
                'up'      => $row['up'],
                'pct'     => $pct,
            ];
        }
        usort($out, static fn (array $a, array $b): int => ($a['pct']['90d'] ?? 999.0) <=> ($b['pct']['90d'] ?? 999.0));

        return $out;
    }

    private function computeWindowDowntimeSeconds(array $intervals, int $startTs, int $endTs): int
    {
        if (empty($intervals) || $endTs <= $startTs) {
            return 0;
        }

        $clipped = [];
        foreach ($intervals as [$s, $e]) {
            $cs = max($s, $startTs);
            $ce = min($e, $endTs);
            if ($ce > $cs) {
                $clipped[] = [$cs, $ce];
            }
        }
        if (empty($clipped)) {
            return 0;
        }

        usort($clipped, static fn (array $a, array $b): int => $a[0] <=> $b[0]);
        $merged = [$clipped[0]];
        for ($i = 1, $n = count($clipped); $i < $n; $i++) {
            $lastIdx = count($merged) - 1;
            if ($clipped[$i][0] <= $merged[$lastIdx][1]) {
                $merged[$lastIdx][1] = max($merged[$lastIdx][1], $clipped[$i][1]);
            } else {
                $merged[] = $clipped[$i];
            }
        }

        $total = 0;
        foreach ($merged as [$s, $e]) {
            $total += ($e - $s);
        }

        return $total;
    }

    private function computeWindowAvailability(array $intervals, int $startTs, int $endTs, int $insertedTs = 0): float
    {
        $effectiveStart = ($insertedTs > $startTs && $insertedTs < $endTs) ? $insertedTs : $startTs;
        $totalSecs      = max(1, $endTs - $effectiveStart);
        $downSecs       = $this->computeWindowDowntimeSeconds($intervals, $effectiveStart, $endTs);
        $avail          = (($totalSecs - $downSecs) / $totalSecs) * 100.0;

        return round(max(0.0, min(100.0, $avail)), 3);
    }

    private function listDistinctColumn(string $col): array
    {
        try {
            return DB::table('devices')
                ->where('disabled', 0)
                ->where('ignore', 0)
                ->whereNotNull($col)
                ->where($col, '!=', '')
                ->distinct()
                ->orderBy($col)
                ->pluck($col)
                ->map(static fn ($v) => (string) $v)
                ->all();
        } catch (\Throwable) {
            return [];
        }
    }
}
