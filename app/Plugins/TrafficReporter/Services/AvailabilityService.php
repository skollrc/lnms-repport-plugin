<?php

namespace App\Plugins\TrafficReporter\Services;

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
        $now = time();
        $window90Start = $now - (90 * 86400);

        $filterType = trim((string) ($filters['type'] ?? ''));
        $filterOs   = trim((string) ($filters['os'] ?? ''));

        $devicesQuery = DB::table('devices')
            ->select('device_id', 'hostname', 'sysName', 'type', 'os', 'status', 'inserted', 'uptime')
            ->where('disabled', 0)
            ->where('ignore', 0);

        if ($filterType !== '') {
            $devicesQuery->where('type', $filterType);
        }
        if ($filterOs !== '') {
            $devicesQuery->where('os', $filterOs);
        }

        $devices = $devicesQuery->orderBy('hostname')->get();

        if ($devices->isEmpty()) {
            return [
                'device_count' => 0,
                'up_count'     => 0,
                'down_count'   => 0,
                'global'       => ['24h' => null, '7d' => null, '30d' => null, '90d' => null, '365d' => null],
                'by_type'      => [],
                'by_os'        => [],
                'by_type_os'   => [],
                'devices'      => [],
                'available_types' => $this->listDistinctColumn('type'),
                'available_oses'  => $this->listDistinctColumn('os'),
            ];
        }

        $deviceIds = $devices->pluck('device_id')->map(fn ($id) => (int) $id)->all();

        // 1. Load precomputed windows from LibreNMS `availability` table (24h, 7d, 30d, 365d)
        $precomputedMap = [];
        if (Schema::hasTable('availability')) {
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
        }

        // 2. Compute exact rolling 90-day (and fallback 24h/7d/30d/365d) downtime from `device_outages`
        $outagesByDevice = [];
        $hasOutagesTable = Schema::hasTable('device_outages');
        if ($hasOutagesTable) {
            $maxLookback = $now - (365 * 86400);
            $outageRows = DB::table('device_outages')
                ->select('device_id', 'going_down', 'up_again')
                ->whereIn('device_id', $deviceIds)
                ->where(function ($q) use ($maxLookback) {
                    $q->whereNull('up_again')
                      ->orWhere('up_again', '>', $maxLookback);
                })
                ->orderBy('going_down')
                ->get();

            foreach ($outageRows as $o) {
                $dId = (int) $o->device_id;
                $down = (int) $o->going_down;
                $up = $o->up_again !== null ? (int) $o->up_again : $now;
                if ($up > $down) {
                    $outagesByDevice[$dId][] = [$down, min($up, $now)];
                }
            }
        }

        $windowsSeconds = [
            '24h'  => 86400,
            '7d'   => 7 * 86400,
            '30d'  => 30 * 86400,
            '90d'  => 90 * 86400,
            '365d' => 365 * 86400,
        ];

        $deviceMetrics = [];
        $upCount = 0;
        $downCount = 0;

        foreach ($devices as $dev) {
            $dId = (int) $dev->device_id;
            $type = trim((string) ($dev->type ?: 'unknown')) ?: 'unknown';
            $os   = trim((string) ($dev->os ?: 'unknown')) ?: 'unknown';
            $isUp = ((int) ($dev->status ?? 1)) === 1;
            if ($isUp) {
                $upCount++;
            } else {
                $downCount++;
            }

            $insertedTs = null;
            if (! empty($dev->inserted) && $dev->inserted !== '0000-00-00 00:00:00') {
                $parsed = strtotime((string) $dev->inserted);
                if ($parsed !== false && $parsed > 0 && $parsed < $now) {
                    $insertedTs = $parsed;
                }
            }

            $intervals = $this->mergeIntervals($outagesByDevice[$dId] ?? []);

            $avail = [];
            foreach ($windowsSeconds as $wKey => $wSec) {
                if ($wKey !== '90d' && isset($precomputedMap[$dId][$wKey])) {
                    $avail[$wKey] = round($precomputedMap[$dId][$wKey], 4);
                    continue;
                }

                if ($hasOutagesTable) {
                    $winStart = $now - $wSec;
                    if ($insertedTs !== null && $insertedTs > $winStart) {
                        $winStart = $insertedTs;
                    }
                    $effectiveSpan = max(1, $now - $winStart);
                    $downSec = $this->sumOverlap($intervals, $winStart, $now);
                    $pct = max(0.0, min(100.0, (1.0 - ($downSec / $effectiveSpan)) * 100.0));
                    $avail[$wKey] = round($pct, 4);
                } else {
                    $avail[$wKey] = null;
                }
            }

            // Compute 90d total downtime minutes for display clarity
            $win90EffectiveStart = ($insertedTs !== null && $insertedTs > $window90Start) ? $insertedTs : $window90Start;
            $downtime90Sec = $hasOutagesTable ? $this->sumOverlap($intervals, $win90EffectiveStart, $now) : 0;

            $deviceMetrics[] = [
                'device_id'        => $dId,
                'hostname'         => (string) $dev->hostname,
                'sysName'          => (string) ($dev->sysName ?? ''),
                'type'             => $type,
                'os'               => $os,
                'status'           => $isUp ? 'up' : 'down',
                'downtime_90d_min' => round($downtime90Sec / 60, 1),
                'availability'     => $avail,
            ];
        }

        // Sort devices by 90d availability ascending (most impacted first), then 30d
        usort($deviceMetrics, static function (array $a, array $b): int {
            $a90 = $a['availability']['90d'] ?? ($a['availability']['30d'] ?? 101.0);
            $b90 = $b['availability']['90d'] ?? ($b['availability']['30d'] ?? 101.0);
            if ($a90 === $b90) {
                return strcmp($a['hostname'], $b['hostname']);
            }
            return $a90 <=> $b90;
        });

        return [
            'device_count'    => count($deviceMetrics),
            'up_count'        => $upCount,
            'down_count'      => $downCount,
            'global'          => $this->averageGroup($deviceMetrics),
            'by_type'         => $this->groupAndAverage($deviceMetrics, fn ($d) => $d['type'], 'type'),
            'by_os'           => $this->groupAndAverage($deviceMetrics, fn ($d) => $d['os'], 'os'),
            'by_type_os'      => $this->groupAndAverage($deviceMetrics, fn ($d) => $d['type'] . ' / ' . $d['os'], 'group'),
            'devices'         => $deviceMetrics,
            'available_types' => $this->listDistinctColumn('type'),
            'available_oses'  => $this->listDistinctColumn('os'),
        ];
    }

    private function listDistinctColumn(string $column): array
    {
        return DB::table('devices')
            ->where('disabled', 0)
            ->where('ignore', 0)
            ->whereNotNull($column)
            ->where($column, '!=', '')
            ->distinct()
            ->orderBy($column)
            ->pluck($column)
            ->map(fn ($v) => (string) $v)
            ->all();
    }

    /**
     * Merge overlapping outage intervals [[start, end], ...]
     */
    private function mergeIntervals(array $intervals): array
    {
        if (empty($intervals)) {
            return [];
        }
        usort($intervals, static fn ($a, $b) => $a[0] <=> $b[0]);
        $merged = [$intervals[0]];
        foreach ($intervals as $current) {
            $lastIdx = count($merged) - 1;
            if ($current[0] <= $merged[$lastIdx][1]) {
                $merged[$lastIdx][1] = max($merged[$lastIdx][1], $current[1]);
            } else {
                $merged[] = $current;
            }
        }
        return $merged;
    }

    private function sumOverlap(array $mergedIntervals, int $winStart, int $winEnd): int
    {
        $total = 0;
        foreach ($mergedIntervals as [$start, $end]) {
            if ($end <= $winStart || $start >= $winEnd) {
                continue;
            }
            $s = max($start, $winStart);
            $e = min($end, $winEnd);
            if ($e > $s) {
                $total += ($e - $s);
            }
        }
        return $total;
    }

    private function averageGroup(array $items): array
    {
        $result = [];
        foreach (['24h', '7d', '30d', '90d', '365d'] as $w) {
            $vals = [];
            foreach ($items as $item) {
                if (isset($item['availability'][$w]) && $item['availability'][$w] !== null) {
                    $vals[] = (float) $item['availability'][$w];
                }
            }
            $result[$w] = ! empty($vals) ? round(array_sum($vals) / count($vals), 3) : null;
        }
        return $result;
    }

    private function groupAndAverage(array $devices, callable $keyExtractor, string $labelKey): array
    {
        $buckets = [];
        foreach ($devices as $d) {
            $k = (string) $keyExtractor($d);
            $buckets[$k][] = $d;
        }

        $rows = [];
        foreach ($buckets as $key => $items) {
            $up = count(array_filter($items, static fn ($i) => $i['status'] === 'up'));
            $rows[] = [
                $labelKey      => $key,
                'count'        => count($items),
                'up_count'     => $up,
                'down_count'   => count($items) - $up,
                'availability' => $this->averageGroup($items),
            ];
        }

        usort($rows, static function (array $a, array $b): int {
            $a90 = $a['availability']['90d'] ?? ($a['availability']['30d'] ?? 101.0);
            $b90 = $b['availability']['90d'] ?? ($b['availability']['30d'] ?? 101.0);
            return $a90 <=> $b90;
        });

        return $rows;
    }
}
