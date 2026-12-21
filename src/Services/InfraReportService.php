<?php

namespace Skollrc\LnmsRepportPlugin\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class InfraReportService
{
    public const MAX_VALID_PORT_UTIL_PCT = 120.0;

    /**
     * Extract compact KPIs stored alongside each archived HTML snapshot.
     */
    public function extractKpis(array $task, ?array $slaSummary = null, array $portSat = []): array
    {
        $fleet   = $this->getDeviceSummaryByType($task);
        $ports   = $this->getPortErrors($task, 100);
        $routing = $this->getRoutingSummary($task);

        $totals = $fleet['totals'] ?? ['total' => 0, 'up' => 0, 'warn' => 0, 'down' => 0, 'stale_down' => 0];
        $bgp    = $routing['bgp'] ?? ['total' => 0, 'established' => 0, 'down' => 0];
        $ospf   = $routing['ospf'] ?? ['instances' => 0, 'zero_nbr' => 0];

        $slaWindow = (string) ($task['sla_window'] ?? '30d');
        $slaGlobal = is_array($slaSummary) ? ($slaSummary['global'][$slaWindow] ?? $slaSummary['global']['90d'] ?? null) : null;

        return [
            'devices_total'     => (int) ($totals['total'] ?? 0),
            'devices_up'        => (int) ($totals['up'] ?? 0),
            'devices_warn'      => (int) ($totals['warn'] ?? 0),
            'devices_down'      => (int) ($totals['down'] ?? 0),
            'devices_stale'     => (int) ($totals['stale_down'] ?? 0),
            'port_sat_count'    => (int) ($portSat['total'] ?? count($portSat['items'] ?? [])),
            'port_errors_count' => (int) ($ports['total'] ?? 0),
            'bgp_total'         => (int) ($bgp['total'] ?? 0),
            'bgp_established'   => (int) ($bgp['established'] ?? 0),
            'bgp_down'          => (int) ($bgp['down'] ?? 0),
            'ospf_zero_nbr'     => (int) ($ospf['zero_nbr'] ?? 0),
            'sla_window'        => $slaWindow,
            'sla_global'        => $slaGlobal !== null ? (float) $slaGlobal : null,
        ];
    }

    /**
     * Device summary by type, separating recent down, stale down, and <24h reboots.
     */
    public function getDeviceSummaryByType(array $task = []): array
    {
        $byType         = [];
        $recentDown     = [];
        $staleDown      = [];
        $reboots24h     = [];
        $totals         = ['total' => 0, 'up' => 0, 'warn' => 0, 'down' => 0, 'stale_down' => 0, 'excluded' => 0];
        $staleDays      = max(0, (int) ($task['exclude_stale_days'] ?? 30));
        $staleCutoffTs  = $staleDays > 0 ? (time() - ($staleDays * 86400)) : 0;
        $regexPattern   = $this->compileExcludeRegex((string) ($task['exclude_regex'] ?? ''));

        try {
            $cols = ['device_id', 'hostname', 'display', 'sysName', 'type', 'os', 'status', 'uptime'];
            if (Schema::hasColumn('devices', 'status_reason')) {
                $cols[] = 'status_reason';
            }
            if (Schema::hasColumn('devices', 'last_polled')) {
                $cols[] = 'last_polled';
            }

            $devices = DB::table('devices')
                ->select($cols)
                ->where('disabled', 0)
                ->where('ignore', 0)
                ->orderBy('type')
                ->orderBy('hostname')
                ->get();

            foreach ($devices as $d) {
                $rawHost = (string) ($d->display ?: $d->hostname);
                $sysName = (string) ($d->sysName ?? '');

                if ($regexPattern !== null && ($this->matchesPattern($regexPattern, (string) $d->hostname) || $this->matchesPattern($regexPattern, $sysName))) {
                    $totals['excluded']++;
                    continue;
                }

                $type = trim((string) ($d->type ?: 'unknown'));
                if (! isset($byType[$type])) {
                    $byType[$type] = ['type' => $type, 'total' => 0, 'up' => 0, 'warn' => 0, 'down' => 0, 'stale' => 0];
                }

                $byType[$type]['total']++;
                $totals['total']++;

                $lastPolledStr = (string) ($d->last_polled ?? '');
                $lastPolledTs  = $lastPolledStr !== '' ? (is_numeric($lastPolledStr) ? (int) $lastPolledStr : (int) strtotime($lastPolledStr)) : 0;
                $uptime        = (int) ($d->uptime ?? 0);

                if ((int) $d->status === 0) {
                    $entry = [
                        'device_id'     => (int) $d->device_id,
                        'hostname'      => $rawHost,
                        'type'          => $type,
                        'os'            => (string) ($d->os ?? ''),
                        'status_reason' => (string) ($d->status_reason ?? 'down'),
                        'last_polled'   => $lastPolledStr,
                    ];

                    if ($staleCutoffTs > 0 && $lastPolledTs > 0 && $lastPolledTs < $staleCutoffTs) {
                        $byType[$type]['stale']++;
                        $totals['stale_down']++;
                        $staleDown[] = $entry;
                    } else {
                        $byType[$type]['down']++;
                        $totals['down']++;
                        $recentDown[] = $entry;
                    }
                } else {
                    if ($uptime > 0 && $uptime < 86400) {
                        $byType[$type]['warn']++;
                        $totals['warn']++;
                        $reboots24h[] = [
                            'device_id' => (int) $d->device_id,
                            'hostname'  => $rawHost,
                            'type'      => $type,
                            'os'        => (string) ($d->os ?? ''),
                            'uptime'    => $uptime,
                        ];
                    } else {
                        $byType[$type]['up']++;
                    }
                }
            }

            $totals['up'] = max(0, $totals['total'] - $totals['down'] - $totals['warn'] - $totals['stale_down']);

            uasort($byType, static function (array $a, array $b): int {
                if ($a['down'] !== $b['down']) {
                    return $b['down'] <=> $a['down'];
                }
                return $b['total'] <=> $a['total'];
            });
        } catch (\Throwable $e) {
            return [
                'error'       => $e->getMessage(),
                'totals'      => $totals,
                'by_type'     => [],
                'recent_down' => [],
                'stale_down'  => [],
                'reboots_24h' => [],
            ];
        }

        return [
            'totals'      => $totals,
            'by_type'     => array_values($byType),
            'recent_down' => $recentDown,
            'stale_down'  => $staleDown,
            'reboots_24h' => $reboots24h,
        ];
    }

    /**
     * Top ports with active In/Out error rates.
     */
    public function getPortErrors(array $task = [], int $limit = 15): array
    {
        $limit        = max(5, min(100, $limit));
        $regexPattern = $this->compileExcludeRegex((string) ($task['exclude_regex'] ?? ''));

        try {
            $rows = DB::table('ports')
                ->join('devices', 'ports.device_id', '=', 'devices.device_id')
                ->where('ports.deleted', 0)
                ->where('ports.disabled', 0)
                ->where('ports.ignore', 0)
                ->where('devices.disabled', 0)
                ->where('devices.ignore', 0)
                ->where(function ($q) {
                    $q->where('ports.ifInErrors_rate', '>', 0)
                        ->orWhere('ports.ifOutErrors_rate', '>', 0);
                })
                ->select(
                    'ports.port_id',
                    'ports.device_id',
                    'devices.hostname',
                    'devices.display',
                    'ports.ifName',
                    'ports.ifDescr',
                    'ports.ifAlias',
                    'ports.ifSpeed',
                    'ports.ifInOctets_rate',
                    'ports.ifOutOctets_rate',
                    'ports.ifInErrors_rate',
                    'ports.ifOutErrors_rate',
                    'ports.ifInErrors',
                    'ports.ifOutErrors'
                )
                ->orderByRaw('(COALESCE(ports.ifInErrors_rate, 0) + COALESCE(ports.ifOutErrors_rate, 0)) DESC')
                ->get();

            $filtered = [];
            foreach ($rows as $r) {
                if ($regexPattern !== null && $this->matchesPattern($regexPattern, (string) $r->hostname)) {
                    continue;
                }
                $filtered[] = [
                    'port_id'          => (int) $r->port_id,
                    'device_id'        => (int) $r->device_id,
                    'hostname'         => (string) ($r->display ?: $r->hostname),
                    'port_name'        => (string) ($r->ifName ?: $r->ifDescr),
                    'description'      => (string) ($r->ifAlias ?: ''),
                    'speed'            => (int) ($r->ifSpeed ?? 0),
                    'in_bps'           => (float) ($r->ifInOctets_rate ?? 0) * 8.0,
                    'out_bps'          => (float) ($r->ifOutOctets_rate ?? 0) * 8.0,
                    'in_errors_rate'   => (float) ($r->ifInErrors_rate ?? 0),
                    'out_errors_rate'  => (float) ($r->ifOutErrors_rate ?? 0),
                    'in_errors_total'  => (int) ($r->ifInErrors ?? 0),
                    'out_errors_total' => (int) ($r->ifOutErrors ?? 0),
                ];
            }

            return [
                'total' => count($filtered),
                'items' => array_slice($filtered, 0, $limit),
            ];
        } catch (\Throwable $e) {
            return ['error' => $e->getMessage(), 'total' => 0, 'items' => []];
        }
    }

    /**
     * Top ports by utilization percentage relative to ifSpeed.
     */
    public function getPortSaturation(array $task = [], float $minPct = 70.0, int $limit = 15): array
    {
        $minPct       = max(1.0, min(100.0, $minPct));
        $limit        = max(5, min(50, $limit));
        $regexPattern = $this->compileExcludeRegex((string) ($task['exclude_regex'] ?? ''));

        try {
            $q = DB::table('ports')
                ->join('devices', 'ports.device_id', '=', 'devices.device_id')
                ->where('ports.deleted', 0)
                ->where('ports.disabled', 0)
                ->where('ports.ignore', 0)
                ->where('devices.disabled', 0)
                ->where('devices.ignore', 0)
                ->where('ports.ifSpeed', '>', 0);

            if (Schema::hasColumn('ports', 'ifOperStatus')) {
                $q->where('ports.ifOperStatus', 'up');
            }
            if (Schema::hasColumn('ports', 'ifType')) {
                $q->whereIn('ports.ifType', [
                    'ethernetCsmacd',
                    'ieee8023adLag',
                    'gigabitEthernet',
                    'fastEther',
                    'fastEtherFX',
                    'fibreChannel',
                    'opticalChannel',
                    'pos',
                ]);
            }

            $cols = [
                'ports.port_id',
                'ports.device_id',
                'devices.hostname',
                'devices.display',
                'ports.ifName',
                'ports.ifDescr',
                'ports.ifAlias',
                'ports.ifSpeed',
                'ports.ifInOctets_rate',
                'ports.ifOutOctets_rate',
            ];
            $hasPortPoll = Schema::hasColumn('ports', 'poll_time');
            $hasDevPoll  = Schema::hasColumn('devices', 'last_polled');
            if ($hasPortPoll) {
                $cols[] = 'ports.poll_time';
            }
            if ($hasDevPoll) {
                $cols[] = 'devices.last_polled';
            }
            $rows = $q->select($cols)->get();

            $items        = [];
            $latestPollTs = 0;
            foreach ($rows as $r) {
                if ($regexPattern !== null && $this->matchesPattern($regexPattern, (string) $r->hostname)) {
                    continue;
                }
                $portName = (string) ($r->ifName ?: $r->ifDescr);
                if (preg_match('/^(lo\d*|loopback|vl(an)?\d+|bvi|irb|null|tun(nel)?|tap|veth|docker|br-|virbr|sit|gre|svi|unrouted)/i', $portName)) {
                    continue;
                }
                $pollTs = 0;
                if ($hasPortPoll && ! empty($r->poll_time)) {
                    $pollTs = (int) $r->poll_time;
                } elseif ($hasDevPoll && ! empty($r->last_polled)) {
                    $pollTs = (int) strtotime((string) $r->last_polled);
                }
                if ($pollTs > $latestPollTs) {
                    $latestPollTs = $pollTs;
                }

                $speedBps = (float) $r->ifSpeed;
                $inPct    = (((float) ($r->ifInOctets_rate ?? 0) * 8.0) / $speedBps) * 100.0;
                $outPct   = (((float) ($r->ifOutOctets_rate ?? 0) * 8.0) / $speedBps) * 100.0;
                $maxPct   = max($inPct, $outPct);

                // Ignore bogus SNMP ifSpeed/counter-wrap spikes (>120%)
                if ($maxPct < $minPct || $maxPct > self::MAX_VALID_PORT_UTIL_PCT) {
                    continue;
                }

                $items[] = [
                    'device_id'   => (int) $r->device_id,
                    'hostname'    => (string) ($r->display ?: $r->hostname),
                    'port_name'   => (string) ($r->ifName ?: $r->ifDescr),
                    'description' => (string) ($r->ifAlias ?: ''),
                    'speed'       => (int) $r->ifSpeed,
                    'in_pct'      => round($inPct, 1),
                    'out_pct'     => round($outPct, 1),
                    'max_pct'     => round($maxPct, 1),
                    'polled_ts'   => $pollTs,
                ];
            }

            usort($items, static fn (array $a, array $b): int => $b['max_pct'] <=> $a['max_pct']);

            return [
                'total'     => count($items),
                'polled_at' => $latestPollTs > 0 ? date('Y-m-d H:i:s', $latestPollTs) : date('Y-m-d H:i:s'),
                'items'     => array_slice($items, 0, $limit),
            ];
        } catch (\Throwable $e) {
            return ['error' => $e->getMessage(), 'total' => 0, 'polled_at' => null, 'items' => []];
        }
    }

    /**
     * BGP, OSPF, OSPFv3, and VRF routing summary.
     */
    public function getRoutingSummary(array $task = []): array
    {
        $regexPattern = $this->compileExcludeRegex((string) ($task['exclude_regex'] ?? ''));
        $summary      = [
            'vrf_count' => 0,
            'bgp'       => ['total' => 0, 'established' => 0, 'down' => 0, 'shutdown' => 0, 'flapped_24h' => 0, 'issues' => []],
            'ospf'      => ['instances' => 0, 'zero_nbr' => 0, 'total_nbrs' => 0, 'rows' => []],
            'ospfv3'    => ['instances' => 0, 'zero_nbr' => 0, 'total_nbrs' => 0, 'rows' => []],
        ];

        try {
            if (Schema::hasTable('vrfs')) {
                $summary['vrf_count'] = (int) DB::table('vrfs')
                    ->join('devices', 'vrfs.device_id', '=', 'devices.device_id')
                    ->where('devices.disabled', 0)
                    ->where('devices.ignore', 0)
                    ->count();
            }
        } catch (\Throwable) {
        }

        try {
            if (Schema::hasTable('bgpPeers')) {
                $peers = DB::table('bgpPeers as b')
                    ->join('devices as d', 'b.device_id', '=', 'd.device_id')
                    ->select('b.*', 'd.hostname', 'd.display')
                    ->where('d.disabled', 0)
                    ->where('d.ignore', 0)
                    ->orderBy('d.hostname')
                    ->get();

                foreach ($peers as $p) {
                    if ($regexPattern !== null && $this->matchesPattern($regexPattern, (string) $p->hostname)) {
                        continue;
                    }
                    $summary['bgp']['total']++;
                    $state    = strtolower(trim((string) ($p->bgpPeerState ?? 'unknown')));
                    $admin    = strtolower(trim((string) ($p->bgpPeerAdminStatus ?? '')));
                    $uptime   = (int) ($p->bgpPeerFsmEstablishedTime ?? 0);
                    $isStop   = in_array($admin, ['stop', 'stopped', 'shutdown', 'disabled'], true);

                    if ($isStop) {
                        $summary['bgp']['shutdown']++;
                        continue;
                    }

                    if ($state === 'established') {
                        $summary['bgp']['established']++;
                        if ($uptime > 0 && $uptime < 86400) {
                            $summary['bgp']['flapped_24h']++;
                            $summary['bgp']['issues'][] = $this->formatBgpRow($p, 'flapped_24h');
                        }
                    } else {
                        $summary['bgp']['down']++;
                        $summary['bgp']['issues'][] = $this->formatBgpRow($p, 'down');
                    }
                }
            }
        } catch (\Throwable $e) {
            $summary['bgp']['error'] = $e->getMessage();
        }

        try {
            if (Schema::hasTable('ospf_instances')) {
                $nbrCounts = [];
                if (Schema::hasTable('ospf_nbrs')) {
                    foreach (DB::table('ospf_nbrs')->select('device_id', DB::raw('COUNT(*) as cnt'))->groupBy('device_id')->get() as $n) {
                        $nbrCounts[(int) $n->device_id] = (int) $n->cnt;
                    }
                }

                $instances = DB::table('ospf_instances as o')
                    ->join('devices as d', 'o.device_id', '=', 'd.device_id')
                    ->select('o.*', 'd.hostname', 'd.display')
                    ->where('d.disabled', 0)
                    ->where('d.ignore', 0)
                    ->orderBy('d.hostname')
                    ->get();

                $seenOspf = [];
                foreach ($instances as $inst) {
                    if ($regexPattern !== null && $this->matchesPattern($regexPattern, (string) $inst->hostname)) {
                        continue;
                    }
                    $did      = (int) $inst->device_id;
                    $routerId = $this->formatRouterId($inst->ospfRouterId ?? '');
                    $status   = strtolower(trim((string) ($inst->ospfAdminStat ?? 'enabled'))) ?: 'enabled';
                    $dedupKey = $did . '|' . $routerId . '|' . $status;
                    if (isset($seenOspf[$dedupKey])) {
                        continue;
                    }
                    $seenOspf[$dedupKey] = true;
                    $cnt = $nbrCounts[$did] ?? 0;
                    $summary['ospf']['instances']++;
                    $summary['ospf']['total_nbrs'] += $cnt;
                    if ($cnt === 0 && $status !== 'disabled') {
                        $summary['ospf']['zero_nbr']++;
                    }
                    $summary['ospf']['rows'][] = [
                        'device_id' => $did,
                        'hostname'  => (string) ($inst->display ?: $inst->hostname),
                        'router_id' => $routerId,
                        'status'    => $status,
                        'nbrs'      => $cnt,
                    ];
                }
            }
        } catch (\Throwable $e) {
            $summary['ospf']['error'] = $e->getMessage();
        }

        try {
            if (Schema::hasTable('ospfv3_instances')) {
                $nbrCounts = [];
                if (Schema::hasTable('ospfv3_nbrs')) {
                    foreach (DB::table('ospfv3_nbrs')->select('device_id', DB::raw('COUNT(*) as cnt'))->groupBy('device_id')->get() as $n) {
                        $nbrCounts[(int) $n->device_id] = (int) $n->cnt;
                    }
                }

                $instances = DB::table('ospfv3_instances as o')
                    ->join('devices as d', 'o.device_id', '=', 'd.device_id')
                    ->select('o.*', 'd.hostname', 'd.display')
                    ->where('d.disabled', 0)
                    ->where('d.ignore', 0)
                    ->orderBy('d.hostname')
                    ->get();

                foreach ($instances as $inst) {
                    if ($regexPattern !== null && $this->matchesPattern($regexPattern, (string) $inst->hostname)) {
                        continue;
                    }
                    $did    = (int) $inst->device_id;
                    $cnt    = $nbrCounts[$did] ?? 0;
                    $status = strtolower(trim((string) ($inst->ospfv3AdminStatus ?? 'enabled')));
                    $summary['ospfv3']['instances']++;
                    $summary['ospfv3']['total_nbrs'] += $cnt;
                    if ($cnt === 0 && $status !== 'disabled') {
                        $summary['ospfv3']['zero_nbr']++;
                    }
                    $summary['ospfv3']['rows'][] = [
                        'device_id' => $did,
                        'hostname'  => (string) ($inst->display ?: $inst->hostname),
                        'router_id' => $this->formatRouterId($inst->router_id ?? $inst->ospfv3RouterId ?? ''),
                        'status'    => $status ?: 'enabled',
                        'nbrs'      => $cnt,
                    ];
                }
            }
        } catch (\Throwable $e) {
            $summary['ospfv3']['error'] = $e->getMessage();
        }

        return $summary;
    }

    /**
     * System capacity thresholds, OOB hardware states (iDRAC/CIMC/SAN), and SFP dBm alerts.
     */
    public function getSystemHealth(array $task = []): array
    {
        $cpuThresh    = (float) ($task['cpu_warn_pct'] ?? 85);
        $memThresh    = (float) ($task['mem_warn_pct'] ?? 90);
        $diskThresh   = (float) ($task['disk_warn_pct'] ?? 85);
        $regexPattern = $this->compileExcludeRegex((string) ($task['exclude_regex'] ?? ''));

        $cpuHigh = [];
        $memHigh = [];
        $disks   = [];
        $states  = [];
        $optics  = [];

        try {
            if (Schema::hasTable('processors')) {
                $rows = DB::table('processors as p')
                    ->join('devices as d', 'p.device_id', '=', 'd.device_id')
                    ->where('d.disabled', 0)->where('d.ignore', 0)
                    ->where('p.processor_usage', '>=', $cpuThresh)
                    ->select('d.device_id', 'd.hostname', 'd.display', 'p.processor_descr', 'p.processor_usage')
                    ->orderByDesc('p.processor_usage')->limit(20)->get();
                foreach ($rows as $r) {
                    if ($regexPattern && $this->matchesPattern($regexPattern, (string) $r->hostname)) continue;
                    $cpuHigh[] = ['device_id' => (int) $r->device_id, 'hostname' => (string) ($r->display ?: $r->hostname), 'descr' => (string) $r->processor_descr, 'pct' => round((float) $r->processor_usage, 1)];
                }
            }
        } catch (\Throwable) {
        }

        try {
            if (Schema::hasTable('mempools')) {
                $mq = DB::table('mempools as m')
                    ->join('devices as d', 'm.device_id', '=', 'd.device_id')
                    ->where('d.disabled', 0)->where('d.ignore', 0)
                    ->where('m.mempool_perc', '>=', $memThresh)
                    ->where('m.mempool_perc', '<=', 100);
                if (Schema::hasColumn('mempools', 'mempool_class')) {
                    $mq->whereNotIn('m.mempool_class', ['cached', 'buffers']);
                }
                $rows = $mq->select('d.device_id', 'd.hostname', 'd.display', 'm.mempool_descr', 'm.mempool_perc')
                    ->orderByDesc('m.mempool_perc')->limit(30)->get();
                foreach ($rows as $r) {
                    if ($regexPattern && $this->matchesPattern($regexPattern, (string) $r->hostname)) continue;
                    if (preg_match('/\b(cached|buffers?)\b/i', (string) $r->mempool_descr)) continue;
                    $memHigh[] = ['device_id' => (int) $r->device_id, 'hostname' => (string) ($r->display ?: $r->hostname), 'descr' => (string) $r->mempool_descr, 'pct' => round((float) $r->mempool_perc, 1)];
                    if (count($memHigh) >= 20) break;
                }
            }
        } catch (\Throwable) {
        }

        try {
            if (Schema::hasTable('storage')) {
                $sq = DB::table('storage as s')
                    ->join('devices as d', 's.device_id', '=', 'd.device_id')
                    ->where('d.disabled', 0)->where('d.ignore', 0)
                    ->where('s.storage_perc', '>=', $diskThresh)
                    ->where('s.storage_perc', '<=', 100);
                if (Schema::hasColumn('storage', 'storage_deleted')) {
                    $sq->where('s.storage_deleted', 0);
                }
                $rows = $sq->select('d.device_id', 'd.hostname', 'd.display', 's.storage_descr', 's.storage_perc')
                    ->orderByDesc('s.storage_perc')->limit(25)->get();
                foreach ($rows as $r) {
                    if ($regexPattern && $this->matchesPattern($regexPattern, (string) $r->hostname)) continue;
                    $disks[] = ['device_id' => (int) $r->device_id, 'hostname' => (string) ($r->display ?: $r->hostname), 'descr' => (string) $r->storage_descr, 'pct' => round((float) $r->storage_perc, 1)];
                }
            }
        } catch (\Throwable) {
        }

        try {
            if (Schema::hasTable('sensors')) {
                $q = DB::table('sensors as s')
                    ->join('devices as d', 's.device_id', '=', 'd.device_id')
                    ->where('d.disabled', 0)->where('d.ignore', 0)
                    ->where('s.sensor_alert', 1)
                    ->whereNotNull('s.sensor_current');
                if (Schema::hasColumn('sensors', 'sensor_deleted')) {
                    $q->where('s.sensor_deleted', 0);
                }

                // True state alerts via state_translations (generic_value: 1=Warning, 2=Critical)
                if (Schema::hasTable('sensors_to_state_indexes') && Schema::hasTable('state_translations')) {
                    $rows = (clone $q)
                        ->join('sensors_to_state_indexes as stsi', 's.sensor_id', '=', 'stsi.sensor_id')
                        ->join('state_translations as st', 'stsi.state_index_id', '=', 'st.state_index_id')
                        ->where('s.sensor_class', 'state')
                        ->where('d.type', '!=', 'power')
                        ->whereRaw('st.state_value = CAST(ROUND(s.sensor_current) AS SIGNED)')
                        ->whereIn('st.state_generic_value', [1, 2])
                        ->select('d.device_id', 'd.hostname', 'd.display', 'd.type', 's.sensor_descr', 'st.state_descr', 'st.state_generic_value')
                        ->orderByDesc('st.state_generic_value')
                        ->limit(25)->get();
                    foreach ($rows as $r) {
                        if ($regexPattern && $this->matchesPattern($regexPattern, (string) $r->hostname)) continue;
                        $sev = ((int) $r->state_generic_value === 2) ? 'CRIT' : 'WARN';
                        $states[] = ['device_id' => (int) $r->device_id, 'hostname' => (string) ($r->display ?: $r->hostname), 'type' => (string) $r->type, 'descr' => (string) $r->sensor_descr, 'val' => $sev . ': ' . (string) $r->state_descr];
                    }
                }

                // True optical SFP dBm threshold breaches (ignore -40 dBm unlit/unused lanes)
                $optRows = (clone $q)
                    ->where('s.sensor_class', 'dbm')
                    ->where('s.sensor_current', '>', -39.0)
                    ->where(function ($w) {
                        $w->where(function ($hi) {
                            $hi->whereNotNull('s.sensor_limit')->whereColumn('s.sensor_current', '>', 's.sensor_limit');
                        })->orWhere(function ($lo) {
                            $lo->whereNotNull('s.sensor_limit_low')->whereColumn('s.sensor_current', '<', 's.sensor_limit_low');
                        });
                    })
                    ->select('d.device_id', 'd.hostname', 'd.display', 's.sensor_descr', 's.sensor_current', 's.sensor_limit', 's.sensor_limit_low')
                    ->orderBy('s.sensor_current')
                    ->limit(20)->get();
                foreach ($optRows as $r) {
                    if ($regexPattern && $this->matchesPattern($regexPattern, (string) $r->hostname)) continue;
                    $optics[] = ['device_id' => (int) $r->device_id, 'hostname' => (string) ($r->display ?: $r->hostname), 'descr' => (string) $r->sensor_descr, 'dbm' => round((float) $r->sensor_current, 2)];
                }
            }
        } catch (\Throwable) {
        }

        return compact('cpuHigh', 'memHigh', 'disks', 'states', 'optics');
    }

    /**
     * UPS & PDU power summary.
     */
    public function getPowerSummary(array $task = []): array
    {
        $regexPattern = $this->compileExcludeRegex((string) ($task['exclude_regex'] ?? ''));
        $alerts        = [];
        $topLoad       = [];
        $topPower      = [];
        $upsPower      = [];
        $pduPower      = [];
        $upsWattsTotal = 0.0;
        $pduWattsTotal = 0.0;

        try {
            if (Schema::hasTable('sensors')) {
                $q = DB::table('sensors as s')
                    ->join('devices as d', 's.device_id', '=', 'd.device_id')
                    ->where('d.disabled', 0)->where('d.ignore', 0)
                    ->where('d.type', 'power');
                if (Schema::hasColumn('sensors', 'sensor_deleted')) {
                    $q->where('s.sensor_deleted', 0);
                }

                // 1) True state sensor alerts on UPS/PDU (Warning=1, Critical=2)
                if (Schema::hasTable('sensors_to_state_indexes') && Schema::hasTable('state_translations')) {
                    $stRows = (clone $q)
                        ->join('sensors_to_state_indexes as stsi', 's.sensor_id', '=', 'stsi.sensor_id')
                        ->join('state_translations as st', 'stsi.state_index_id', '=', 'st.state_index_id')
                        ->where('s.sensor_alert', 1)
                        ->where('s.sensor_class', 'state')
                        ->whereNotNull('s.sensor_current')
                        ->whereRaw('st.state_value = CAST(ROUND(s.sensor_current) AS SIGNED)')
                        ->whereIn('st.state_generic_value', [1, 2])
                        ->select('d.device_id', 'd.hostname', 'd.display', 's.sensor_class', 's.sensor_descr', 'st.state_descr')
                        ->limit(15)->get();
                    foreach ($stRows as $r) {
                        if ($regexPattern && $this->matchesPattern($regexPattern, (string) $r->hostname)) continue;
                        $alerts[] = ['device_id' => (int) $r->device_id, 'hostname' => (string) ($r->display ?: $r->hostname), 'class' => 'state', 'descr' => (string) $r->sensor_descr, 'val' => (string) $r->state_descr];
                    }
                }

                // 2) True numeric threshold breaches on UPS/PDU
                $numRows = (clone $q)
                    ->where('s.sensor_alert', 1)
                    ->where('s.sensor_class', '!=', 'state')
                    ->whereNotNull('s.sensor_current')
                    ->where(function ($w) {
                        $w->where(function ($hi) {
                            $hi->whereNotNull('s.sensor_limit')->whereColumn('s.sensor_current', '>', 's.sensor_limit');
                        })->orWhere(function ($lo) {
                            $lo->whereNotNull('s.sensor_limit_low')->whereColumn('s.sensor_current', '<', 's.sensor_limit_low');
                        });
                    })
                    ->select('d.device_id', 'd.hostname', 'd.display', 's.sensor_class', 's.sensor_descr', 's.sensor_current')
                    ->limit(15)->get();
                foreach ($numRows as $r) {
                    if ($regexPattern && $this->matchesPattern($regexPattern, (string) $r->hostname)) continue;
                    $alerts[] = ['device_id' => (int) $r->device_id, 'hostname' => (string) ($r->display ?: $r->hostname), 'class' => (string) $r->sensor_class, 'descr' => (string) $r->sensor_descr, 'val' => (string) round((float) $r->sensor_current, 1)];
                }

                // Top UPS Load (deduplicated per device, max phase/total)
                $seenLoad = [];
                foreach ((clone $q)->where('s.sensor_class', 'load')->where('s.sensor_current', '<=', 100)->orderByDesc('s.sensor_current')->select('d.device_id', 'd.hostname', 'd.display', 's.sensor_descr', 's.sensor_current')->limit(50)->get() as $r) {
                    if ($regexPattern && $this->matchesPattern($regexPattern, (string) $r->hostname)) continue;
                    $did = (int) $r->device_id;
                    if (isset($seenLoad[$did])) continue;
                    $seenLoad[$did] = true;
                    $topLoad[] = ['device_id' => $did, 'hostname' => (string) ($r->display ?: $r->hostname), 'descr' => (string) $r->sensor_descr, 'pct' => round((float) $r->sensor_current, 1)];
                    if (count($topLoad) >= 10) break;
                }

                // Active Power Draw separated by electrical tier (UPS upstream vs PDU downstream)
                $seenPwr  = [];
                $allPower = [];
                $pwrCols  = ['d.device_id', 'd.hostname', 'd.display', 'd.os', 'd.hardware', 'd.sysName', 's.sensor_descr', 's.sensor_current'];
                $pwrRows  = (clone $q)
                    ->where('s.sensor_class', 'power')
                    ->where('s.sensor_current', '>', 0)
                    ->orderByDesc('s.sensor_current')
                    ->select($pwrCols)
                    ->get();

                foreach ($pwrRows as $r) {
                    if ($regexPattern && $this->matchesPattern($regexPattern, (string) $r->hostname)) {
                        continue;
                    }
                    $did = (int) $r->device_id;
                    if (isset($seenPwr[$did])) {
                        continue;
                    }
                    $seenPwr[$did] = true;
                    $tier  = $this->classifyPowerTier($r);
                    $watts = round((float) $r->sensor_current, 0);
                    $entry = [
                        'device_id' => $did,
                        'hostname'  => (string) ($r->display ?: $r->hostname),
                        'descr'     => (string) $r->sensor_descr,
                        'watts'     => $watts,
                        'tier'      => $tier,
                    ];
                    $allPower[] = $entry;
                    if ($tier === 'pdu') {
                        $pduWattsTotal += $watts;
                        $pduPower[]     = $entry;
                    } else {
                        $upsWattsTotal += $watts;
                        $upsPower[]     = $entry;
                    }
                }
                $topPower = array_slice($allPower, 0, 10);
            }
        } catch (\Throwable) {
        }

        $primaryTier  = $upsWattsTotal > 0.0 ? 'ups' : ($pduWattsTotal > 0.0 ? 'pdu' : 'ups');
        $primaryWatts = $primaryTier === 'ups' ? $upsWattsTotal : $pduWattsTotal;

        return [
            'alerts'          => $alerts,
            'topLoad'         => $topLoad,
            'topPower'        => $topPower,
            'topUpsPower'     => array_slice($upsPower, 0, 10),
            'topPduPower'     => array_slice($pduPower, 0, 10),
            'ups_watts_total' => $upsWattsTotal,
            'pdu_watts_total' => $pduWattsTotal,
            'ups_count'       => count($upsPower),
            'pdu_count'       => count($pduPower),
            'primary_tier'    => $primaryTier,
            'primary_watts'   => $primaryWatts,
        ];
    }

    private function classifyPowerTier(object $r): string
    {
        $host = strtolower(trim((string) ($r->hostname ?? '') . ' ' . (string) ($r->display ?? '') . ' ' . (string) ($r->sysName ?? '')));
        $os   = strtolower(trim((string) ($r->os ?? '')));
        $hw   = strtolower(trim((string) ($r->hardware ?? '')));

        if (preg_match('/(^|[\s\-_.])pdu([\s\-_.\d]|$)/i', $host)) {
            return 'pdu';
        }
        if (preg_match('/(^|[\s\-_.])ups([\s\-_.\d]|$)/i', $host)) {
            return 'ups';
        }
        if (str_contains($os, 'pdu') || in_array($os, ['raritan', 'servertech', 'sentry3', 'sentry4', 'aten', 'gude', 'netio', 'geist', 'schleifenbauer'], true)) {
            return 'pdu';
        }
        if (str_contains($hw, 'pdu') || str_contains($hw, 'rack pdu') || str_contains($hw, 'switched rack') || str_contains($hw, 'metered rack')) {
            return 'pdu';
        }

        return 'ups';
    }

    /**
     * Compact summary of active Linux applications, Nagios services, and wireless probes.
     */
    public function getSecurityAndAppsSummary(array $task = []): array
    {
        $apps     = [];
        $services = [];
        $wireless = [];

        try {
            if (Schema::hasTable('applications')) {
                $rows = DB::table('applications as a')
                    ->join('devices as d', 'a.device_id', '=', 'd.device_id')
                    ->where('d.disabled', 0)->where('d.ignore', 0)
                    ->select('a.app_type', DB::raw('COUNT(*) as cnt'))
                    ->groupBy('a.app_type')->orderByDesc('cnt')->get();
                foreach ($rows as $r) {
                    $apps[] = ['type' => (string) $r->app_type, 'count' => (int) $r->cnt];
                }
            }
        } catch (\Throwable) {
        }

        try {
            if (Schema::hasTable('services')) {
                $rows = DB::table('services')
                    ->select('service_type', 'service_status', DB::raw('COUNT(*) as cnt'))
                    ->groupBy('service_type', 'service_status')->get();
                foreach ($rows as $r) {
                    $services[] = ['type' => (string) $r->service_type, 'status' => (int) $r->service_status, 'count' => (int) $r->cnt];
                }
            }
        } catch (\Throwable) {
        }

        try {
            if (Schema::hasTable('wireless_sensors')) {
                $q = DB::table('wireless_sensors as w')
                    ->join('devices as d', 'w.device_id', '=', 'd.device_id')
                    ->where('d.disabled', 0)->where('d.ignore', 0);
                if (Schema::hasColumn('wireless_sensors', 'sensor_deleted')) {
                    $q->where('w.sensor_deleted', 0);
                }
                $rows = (clone $q)->select('d.hostname', 'w.sensor_class', DB::raw('SUM(w.sensor_current) as total_val'), DB::raw('COUNT(*) as probes'))
                    ->groupBy('d.hostname', 'w.sensor_class')->orderBy('d.hostname')->get();
                foreach ($rows as $r) {
                    $wireless[] = ['hostname' => (string) $r->hostname, 'class' => (string) $r->sensor_class, 'value' => round((float) $r->total_val, 1), 'probes' => (int) $r->probes];
                }
            }
        } catch (\Throwable) {
        }

        return compact('apps', 'services', 'wireless');
    }

    /**
     * Render all enabled modular HTML sections for a report task.
     */
    public function renderHtmlBlocks(array $task, string $baseUrl = '', ?array $previousKpis = null, ?array $currentKpis = null): string
    {
        $baseUrl     = rtrim($baseUrl, '/');
        $stripDomain = (string) ($task['strip_domain'] ?? '');
        $html        = '';

        if (! empty($task['include_kpi_banner']) && is_array($currentKpis)) {
            $html .= $this->renderKpiBannerHtml($currentKpis, $previousKpis);
        }

        if (! empty($task['include_device_summary'])) {
            $html .= $this->renderDeviceSummaryHtml($this->getDeviceSummaryByType($task), $task, $baseUrl, $stripDomain);
        }

        if (! empty($task['include_port_errors'])) {
            $html .= $this->renderPortErrorsHtml($this->getPortErrors($task, (int) ($task['port_errors_limit'] ?? 15)), $baseUrl, $stripDomain);
        }

        if (! empty($task['include_port_saturation'])) {
            $html .= $this->renderPortSaturationHtml($this->getPortSaturation($task, (float) ($task['port_sat_threshold'] ?? 70), (int) ($task['port_sat_limit'] ?? 15)), $baseUrl, $stripDomain);
        }

        if (! empty($task['include_routing'])) {
            $html .= $this->renderRoutingHtml($this->getRoutingSummary($task), (string) ($task['routing_mode'] ?? 'exceptions'), $baseUrl, $stripDomain);
        }

        if (! empty($task['include_system_health'])) {
            $html .= $this->renderSystemHealthHtml($this->getSystemHealth($task), $baseUrl, $stripDomain);
        }

        if (! empty($task['include_power_ups'])) {
            $html .= $this->renderPowerHtml($this->getPowerSummary($task), (string) ($task['power_mode'] ?? 'exceptions'), $baseUrl, $stripDomain);
        }

        if (! empty($task['include_security_wifi'])) {
            $html .= $this->renderSecurityAndAppsHtml($this->getSecurityAndAppsSummary($task), $stripDomain);
        }

        return $html;
    }

    private function renderKpiBannerHtml(array $curr, ?array $prev): string
    {
        $delta = static function (string $key, bool $lowerIsBetter = false) use ($curr, $prev): string {
            if (! is_array($prev) || ! isset($curr[$key], $prev[$key]) || ! is_numeric($curr[$key]) || ! is_numeric($prev[$key])) {
                return '';
            }
            $diff = (float) $curr[$key] - (float) $prev[$key];
            if (abs($diff) < 0.001) {
                return ' <span style="color:#64748b;font-size:11px;">(=)</span>';
            }
            $good  = $lowerIsBetter ? ($diff < 0) : ($diff > 0);
            $color = $good ? '#15803d' : '#b91c1c';
            $sign  = $diff > 0 ? '+' : '';
            $fmt   = (floor($diff) == $diff && floor($prev[$key]) == $prev[$key]) ? number_format($diff, 0) : number_format($diff, 2);
            return ' <span style="color:' . $color . ';font-size:11px;font-weight:bold;">(' . $sign . $fmt . ')</span>';
        };

        $cards = [
            ['label' => 'Devices Down', 'val' => (int) ($curr['devices_down'] ?? 0), 'd' => $delta('devices_down', true), 'bad' => ((int) ($curr['devices_down'] ?? 0)) > 0],
            ['label' => 'Reboots &lt;24h', 'val' => (int) ($curr['devices_warn'] ?? 0), 'd' => $delta('devices_warn', true), 'bad' => false],
            ['label' => 'Ports Saturated', 'val' => (int) ($curr['port_sat_count'] ?? 0), 'd' => $delta('port_sat_count', true), 'bad' => ((int) ($curr['port_sat_count'] ?? 0)) > 0],
            ['label' => 'Port Errors', 'val' => (int) ($curr['port_errors_count'] ?? 0), 'd' => $delta('port_errors_count', true), 'bad' => ((int) ($curr['port_errors_count'] ?? 0)) > 0],
            ['label' => 'BGP Down/Idle', 'val' => (int) ($curr['bgp_down'] ?? 0), 'd' => $delta('bgp_down', true), 'bad' => ((int) ($curr['bgp_down'] ?? 0)) > 0],
            ['label' => 'OSPF 0-Nbr', 'val' => (int) ($curr['ospf_zero_nbr'] ?? 0), 'd' => $delta('ospf_zero_nbr', true), 'bad' => ((int) ($curr['ospf_zero_nbr'] ?? 0)) > 0],
        ];

        $out = '<table width="100%" cellpadding="8" cellspacing="6" style="border-collapse:separate;margin:12px 0 20px 0;font-family:Segoe UI,Arial,sans-serif;"><tr>';
        foreach ($cards as $c) {
            $border = $c['bad'] ? '#fca5a5' : '#cbd5e1';
            $bg     = $c['bad'] ? '#fef2f2' : '#f8fafc';
            $numCol = $c['bad'] ? '#b91c1c' : '#0f172a';
            $out .= '<td style="background:' . $bg . ';border:1px solid ' . $border . ';border-radius:5px;text-align:center;width:20%;">';
            $out .= '<div style="font-size:11px;color:#475569;text-transform:uppercase;">' . $c['label'] . '</div>';
            $out .= '<div style="font-size:20px;font-weight:bold;color:' . $numCol . ';margin-top:2px;">' . $c['val'] . $c['d'] . '</div>';
            $out .= '</td>';
        }
        $out .= '</tr></table>';

        return $out;
    }

    private function renderDeviceSummaryHtml(array $data, array $task, string $baseUrl, string $stripDomain): string
    {
        $t   = $data['totals'];
        $out = '<div style="margin:22px 0;font-family:Segoe UI,Arial,sans-serif;">';
        $out .= '<h2 style="margin:0 0 10px 0;font-size:17px;text-align:left;color:#1f2937;border-bottom:2px solid #2563eb;padding-bottom:6px;">Fleet Status by Device Type</h2>';

        $out .= '<table width="100%" cellpadding="6" cellspacing="0" style="border-collapse:collapse;font-size:12px;border:1px solid #e2e8f0;">';
        $out .= '<thead><tr style="background:#f1f5f9;color:#334155;text-align:left;"><th>Type</th><th style="text-align:right;">Total</th><th style="text-align:right;">Active OK</th><th style="text-align:right;">&lt;24h</th><th style="text-align:right;">Down</th><th style="text-align:right;">Stale</th></tr></thead><tbody>';
        foreach ($data['by_type'] as $r) {
            $out .= '<tr style="border-bottom:1px solid #f1f5f9;">';
            $out .= '<td><strong>' . $this->e(ucfirst($r['type'])) . '</strong></td>';
            $out .= '<td style="text-align:right;">' . (int) $r['total'] . '</td>';
            $out .= '<td style="text-align:right;color:#15803d;">' . (int) ($r['total'] - $r['down'] - $r['warn'] - $r['stale']) . '</td>';
            $out .= '<td style="text-align:right;color:#b45309;">' . (int) $r['warn'] . '</td>';
            $out .= '<td style="text-align:right;color:' . ($r['down'] > 0 ? '#b91c1c;font-weight:bold;' : '#64748b;') . '">' . (int) $r['down'] . '</td>';
            $out .= '<td style="text-align:right;color:#64748b;">' . (int) $r['stale'] . '</td>';
            $out .= '</tr>';
        }
        $out .= '</tbody></table>';

        if (! empty($data['recent_down'])) {
            $out .= '<h3 style="margin:12px 0 6px 0;font-size:13px;color:#b91c1c;">Recent / Active Down Devices (' . count($data['recent_down']) . ')</h3>';
            $out .= '<table width="100%" cellpadding="5" cellspacing="0" style="border-collapse:collapse;font-size:12px;border:1px solid #fecaca;"><thead><tr style="background:#fef2f2;color:#991b1b;text-align:left;"><th>Device</th><th>Type/OS</th><th>Reason</th><th>Last Polled</th></tr></thead><tbody>';
            foreach ($data['recent_down'] as $d) {
                $out .= '<tr style="border-bottom:1px solid #fee2e2;"><td>' . $this->deviceLink($this->shortHost($d['hostname'], $stripDomain), $d['device_id'], $baseUrl) . '</td><td>' . $this->e($d['type'] . '/' . $d['os']) . '</td><td>' . $this->e($d['status_reason']) . '</td><td>' . $this->e($d['last_polled']) . '</td></tr>';
            }
            $out .= '</tbody></table>';
        }

        if (! empty($data['stale_down'])) {
            $names = array_map(fn ($d) => $this->shortHost($d['hostname'], $stripDomain), $data['stale_down']);
            $out .= '<p style="font-size:11px;color:#64748b;margin:8px 0 0 0;">Long-term down (&gt;' . (int) ($task['exclude_stale_days'] ?? 30) . 'd, excluded from SLA/alerts): ' . $this->e(implode(', ', $names)) . '</p>';
        }

        if (! empty($task['include_reboots_24h']) && ! empty($data['reboots_24h'])) {
            $parts = array_map(fn ($r) => $this->shortHost($r['hostname'], $stripDomain) . ' (' . $this->formatDuration($r['uptime']) . ')', $data['reboots_24h']);
            $out .= '<p style="font-size:12px;color:#b45309;margin:8px 0 0 0;"><strong>Rebooted &lt;24h (' . count($parts) . '):</strong> ' . $this->e(implode(', ', $parts)) . '</p>';
        }

        $out .= '</div>';
        return $out;
    }

    private function renderPortErrorsHtml(array $data, string $baseUrl, string $stripDomain): string
    {
        $out = '<div style="margin:22px 0;font-family:Segoe UI,Arial,sans-serif;">';
        $out .= '<h2 style="margin:0 0 10px 0;font-size:17px;text-align:left;color:#1f2937;border-bottom:2px solid #d97706;padding-bottom:6px;">Active Port Errors (' . (int) $data['total'] . ')</h2>';
        if (empty($data['items'])) {
            return $out . '<p style="font-size:12px;color:#15803d;">No active port errors detected.</p></div>';
        }
        $out .= '<table width="100%" cellpadding="5" cellspacing="0" style="border-collapse:collapse;font-size:12px;border:1px solid #e2e8f0;"><thead><tr style="background:#fffbeb;color:#92400e;text-align:left;"><th>Device</th><th>Port</th><th>Speed</th><th>In/Out</th><th>Err In</th><th>Err Out</th><th>Description</th></tr></thead><tbody>';
        foreach ($data['items'] as $p) {
            $out .= '<tr style="border-bottom:1px solid #f1f5f9;">';
            $out .= '<td>' . $this->deviceLink($this->shortHost($p['hostname'], $stripDomain), $p['device_id'], $baseUrl) . '</td>';
            $out .= '<td>' . $this->e($p['port_name']) . '</td>';
            $out .= '<td>' . $this->e($this->formatSpeed($p['speed'])) . '</td>';
            $out .= '<td>' . $this->e($this->formatBits($p['in_bps']) . ' / ' . $this->formatBits($p['out_bps'])) . '</td>';
            $out .= '<td style="color:#b91c1c;font-weight:bold;">' . $this->e($this->formatEps($p['in_errors_rate'])) . '</td>';
            $out .= '<td style="color:#b91c1c;font-weight:bold;">' . $this->e($this->formatEps($p['out_errors_rate'])) . '</td>';
            $out .= '<td>' . $this->e($p['description'] ?: '-') . '</td></tr>';
        }
        return $out . '</tbody></table></div>';
    }

    private function renderPortSaturationHtml(array $data, string $baseUrl, string $stripDomain): string
    {
        $out = '<div style="margin:22px 0;font-family:Segoe UI,Arial,sans-serif;">';
        $out .= '<h2 style="margin:0 0 10px 0;font-size:17px;text-align:left;color:#1f2937;border-bottom:2px solid #0284c7;padding-bottom:6px;">High-Utilization Interfaces (' . (int) $data['total'] . ')</h2>';
        if (empty($data['items'])) {
            return $out . '<p style="font-size:12px;color:#15803d;">No interfaces above the configured utilization threshold.</p></div>';
        }
        $out .= '<table width="100%" cellpadding="5" cellspacing="0" style="border-collapse:collapse;font-size:12px;border:1px solid #e2e8f0;"><thead><tr style="background:#f0f9ff;color:#0369a1;text-align:left;"><th>Device</th><th>Port</th><th>Speed</th><th>In %</th><th>Out %</th><th>Description</th></tr></thead><tbody>';
        foreach ($data['items'] as $p) {
            $out .= '<tr style="border-bottom:1px solid #f1f5f9;"><td>' . $this->deviceLink($this->shortHost($p['hostname'], $stripDomain), $p['device_id'], $baseUrl) . '</td><td>' . $this->e($p['port_name']) . '</td><td>' . $this->e($this->formatSpeed($p['speed'])) . '</td><td>' . $p['in_pct'] . '%</td><td>' . $p['out_pct'] . '%</td><td>' . $this->e($p['description'] ?: '-') . '</td></tr>';
        }
        return $out . '</tbody></table></div>';
    }

    private function renderRoutingHtml(array $data, string $mode, string $baseUrl, string $stripDomain): string
    {
        $bgp    = $data['bgp'];
        $ospf   = $data['ospf'];
        $ospfv3 = $data['ospfv3'];

        $out = '<div style="margin:22px 0;font-family:Segoe UI,Arial,sans-serif;">';
        $out .= '<h2 style="margin:0 0 10px 0;font-size:17px;text-align:left;color:#1f2937;border-bottom:2px solid #7c3aed;padding-bottom:6px;">Routing Health (BGP / OSPF / OSPFv3 / VRFs)</h2>';
        $out .= '<p style="font-size:12px;background:#f8fafc;border:1px solid #e2e8f0;padding:8px;"><strong>BGP:</strong> ' . (int) $bgp['established'] . '/' . (int) $bgp['total'] . ' established (' . (int) $bgp['down'] . ' down/idle, ' . (int) $bgp['flapped_24h'] . ' flapped &lt;24h) | <strong>OSPFv2:</strong> ' . (int) $ospf['instances'] . ' inst. (' . (int) $ospf['zero_nbr'] . ' active with 0 nbr) | <strong>OSPFv3:</strong> ' . (int) $ospfv3['instances'] . ' inst. | <strong>VRFs:</strong> ' . (int) $data['vrf_count'] . '</p>';

        if (! empty($bgp['issues'])) {
            $out .= '<h3 style="margin:10px 0 6px 0;font-size:13px;color:#b91c1c;">BGP Alerts</h3><table width="100%" cellpadding="5" cellspacing="0" style="border-collapse:collapse;font-size:12px;border:1px solid #fecaca;"><thead><tr style="background:#fef2f2;color:#991b1b;text-align:left;"><th>Device</th><th>Peer</th><th>Remote AS</th><th>Admin/State</th><th>Uptime</th></tr></thead><tbody>';
            foreach ($bgp['issues'] as $p) {
                $out .= '<tr><td>' . $this->deviceLink($this->shortHost($p['hostname'], $stripDomain), $p['device_id'], $baseUrl) . '</td><td>' . $this->e($p['peer_ip']) . '</td><td>AS' . $this->e($p['remote_as']) . '</td><td>' . $this->e($p['admin_status'] . '/' . $p['state']) . '</td><td>' . $this->e($this->formatDuration($p['uptime'])) . '</td></tr>';
            }
            $out .= '</tbody></table>';
        } elseif ($mode === 'exceptions') {
            $out .= '<p style="font-size:12px;color:#15803d;">All active BGP sessions stable.</p>';
        }

        $rows = [];
        foreach ($ospf['rows'] as $r) {
            if ($mode === 'exceptions' && ($r['status'] === 'disabled' || $r['nbrs'] > 0)) continue;
            $r['proto'] = 'OSPFv2';
            $rows[] = $r;
        }
        foreach ($ospfv3['rows'] as $r) {
            if ($mode === 'exceptions' && ($r['status'] === 'disabled' || $r['nbrs'] > 0)) continue;
            $r['proto'] = 'OSPFv3';
            $rows[] = $r;
        }

        if (! empty($rows)) {
            $out .= '<h3 style="margin:10px 0 6px 0;font-size:13px;color:#334155;">OSPF / OSPFv3 (' . ($mode === 'exceptions' ? 'Exceptions' : 'All Instances') . ')</h3><table width="100%" cellpadding="5" cellspacing="0" style="border-collapse:collapse;font-size:12px;border:1px solid #e2e8f0;"><thead><tr style="background:#f1f5f9;text-align:left;"><th>Proto</th><th>Device</th><th>Router ID</th><th>Status</th><th style="text-align:right;">Neighbours</th></tr></thead><tbody>';
            foreach ($rows as $r) {
                $out .= '<tr><td>' . $this->e($r['proto']) . '</td><td>' . $this->deviceLink($this->shortHost($r['hostname'], $stripDomain), $r['device_id'], $baseUrl) . '</td><td>' . $this->e($r['router_id']) . '</td><td>' . $this->e($r['status']) . '</td><td style="text-align:right;color:' . ($r['nbrs'] === 0 ? '#b45309;font-weight:bold;' : '#15803d;') . '">' . (int) $r['nbrs'] . '</td></tr>';
            }
            $out .= '</tbody></table>';
        } elseif ($mode === 'exceptions') {
            $out .= '<p style="font-size:12px;color:#15803d;">All enabled OSPF/OSPFv3 instances have active neighbours.</p>';
        }

        return $out . '</div>';
    }

    private function renderSystemHealthHtml(array $h, string $baseUrl, string $stripDomain): string
    {
        $hasAny = ! empty($h['cpuHigh']) || ! empty($h['memHigh']) || ! empty($h['disks']) || ! empty($h['states']) || ! empty($h['optics']);
        $out = '<div style="margin:22px 0;font-family:Segoe UI,Arial,sans-serif;">';
        $out .= '<h2 style="margin:0 0 10px 0;font-size:17px;text-align:left;color:#1f2937;border-bottom:2px solid #0d9488;padding-bottom:6px;">System, Storage, OOB Hardware &amp; Optical Alerts</h2>';
        if (! $hasAny) {
            return $out . '<p style="font-size:12px;color:#15803d;">No CPU, RAM, storage, hardware state, or SFP dBm threshold alerts.</p></div>';
        }
        foreach ([
            'Hardware State Alerts (iDRAC / CIMC / SAN / PSU)' => $h['states'],
            'Optical SFP dBm Alerts' => $h['optics'],
            'Storage Capacity Alerts' => $h['disks'],
            'Memory Pool Alerts' => $h['memHigh'],
            'CPU Load Alerts' => $h['cpuHigh'],
        ] as $title => $items) {
            if (empty($items)) continue;
            $out .= '<h3 style="margin:10px 0 4px 0;font-size:13px;color:#334155;">' . $this->e($title) . ' (' . count($items) . ')</h3><ul style="margin:0 0 8px 18px;font-size:12px;">';
            foreach (array_slice($items, 0, 12) as $it) {
                $host = $this->deviceLink($this->shortHost($it['hostname'], $stripDomain), $it['device_id'], $baseUrl);
                $metric = $it['pct'] ?? ($it['dbm'] ?? $it['val'] ?? '');
                $unit = isset($it['pct']) ? '%' : (isset($it['dbm']) ? ' dBm' : '');
                $out .= '<li>' . $host . ' — ' . $this->e((string) ($it['descr'] ?? '')) . ': <strong>' . $this->e((string) $metric . $unit) . '</strong></li>';
            }
            $out .= '</ul>';
        }
        return $out . '</div>';
    }

    private function renderPowerHtml(array $p, string $mode, string $baseUrl, string $stripDomain): string
    {
        $out = '<div style="margin:22px 0;font-family:Segoe UI,Arial,sans-serif;">';
        $out .= '<h2 style="margin:0 0 10px 0;font-size:17px;text-align:left;color:#1f2937;border-bottom:2px solid #ca8a04;padding-bottom:6px;">Power, UPS &amp; PDU Summary</h2>';
        if (! empty($p['alerts'])) {
            $out .= '<p style="font-size:12px;color:#b91c1c;"><strong>Power Alerts (' . count($p['alerts']) . '):</strong> ';
            $parts = array_map(fn ($a) => $this->shortHost($a['hostname'], $stripDomain) . ' [' . $a['descr'] . '=' . $a['val'] . ']', array_slice($p['alerts'], 0, 10));
            $out .= $this->e(implode(', ', $parts)) . '</p>';
        } elseif ($mode === 'exceptions') {
            $out .= '<p style="font-size:12px;color:#15803d;">No active UPS/PDU sensor alerts.</p>';
        }
        if ($mode === 'full') {
            if (! empty($p['topLoad'])) {
                $parts = array_map(fn ($r) => $this->shortHost($r['hostname'], $stripDomain) . ' (' . $r['pct'] . '%)', $p['topLoad']);
                $out .= '<p style="font-size:12px;"><strong>Top UPS Load:</strong> ' . $this->e(implode(', ', $parts)) . '</p>';
            }
            if (($p['ups_watts_total'] ?? 0) > 0 || ($p['pdu_watts_total'] ?? 0) > 0) {
                $tierParts = [];
                if (($p['ups_watts_total'] ?? 0) > 0) {
                    $tierParts[] = 'UPS Output Total: ' . number_format(((float) $p['ups_watts_total']) / 1000, 2) . ' kW';
                }
                if (($p['pdu_watts_total'] ?? 0) > 0) {
                    $tierParts[] = 'PDU Downstream Measured: ' . number_format(((float) $p['pdu_watts_total']) / 1000, 2) . ' kW';
                }
                $out .= '<p style="font-size:12px;"><strong>Electrical Tiers (non-cumulative):</strong> ' . $this->e(implode(' | ', $tierParts)) . '</p>';
            }
            if (! empty($p['topPower'])) {
                $parts = array_map(fn ($r) => $this->shortHost($r['hostname'], $stripDomain) . ' (' . $r['watts'] . 'W)', $p['topPower']);
                $out .= '<p style="font-size:12px;"><strong>Top Power Draw:</strong> ' . $this->e(implode(', ', $parts)) . '</p>';
            }
        }
        return $out . '</div>';
    }

    private function renderSecurityAndAppsHtml(array $s, string $stripDomain): string
    {
        $out = '<div style="margin:22px 0;font-family:Segoe UI,Arial,sans-serif;">';
        $out .= '<h2 style="margin:0 0 10px 0;font-size:17px;text-align:left;color:#1f2937;border-bottom:2px solid #4f46e5;padding-bottom:6px;">Wireless Controllers &amp; Active Applications</h2>';
        if (! empty($s['wireless'])) {
            $parts = array_map(fn ($w) => $this->shortHost($w['hostname'], $stripDomain) . ' [' . $w['class'] . '=' . $w['value'] . ']', $s['wireless']);
            $out .= '<p style="font-size:12px;"><strong>Wireless:</strong> ' . $this->e(implode(', ', $parts)) . '</p>';
        }
        if (! empty($s['apps'])) {
            $parts = array_map(fn ($a) => $a['type'] . ' (' . $a['count'] . ')', $s['apps']);
            $out .= '<p style="font-size:12px;"><strong>Linux Apps:</strong> ' . $this->e(implode(', ', $parts)) . '</p>';
        }
        return $out . '</div>';
    }

    private function compileExcludeRegex(string $raw): ?string
    {
        $raw = trim($raw);
        if ($raw === '') return null;
        $pattern = str_contains($raw, '/') ? '#' . str_replace('#', '\#', $raw) . '#i' : '/' . $raw . '/i';
        return @preg_match($pattern, '') !== false ? $pattern : null;
    }

    private function matchesPattern(string $pattern, string $value): bool
    {
        return $value !== '' && (bool) @preg_match($pattern, $value);
    }

    private function shortHost(string $host, string $suffix): string
    {
        if ($suffix !== '' && str_ends_with(strtolower($host), strtolower($suffix))) {
            return substr($host, 0, -strlen($suffix));
        }
        return $host;
    }

    private function formatBgpRow(object $p, string $severity): array
    {
        return [
            'severity'     => $severity,
            'device_id'    => (int) $p->device_id,
            'hostname'     => (string) ($p->display ?: $p->hostname),
            'peer_ip'      => (string) ($p->bgpPeerIdentifier ?? ''),
            'remote_as'    => (string) ($p->bgpPeerRemoteAs ?? ''),
            'admin_status' => (string) ($p->bgpPeerAdminStatus ?? ''),
            'state'        => (string) ($p->bgpPeerState ?? ''),
            'uptime'       => (int) ($p->bgpPeerFsmEstablishedTime ?? 0),
        ];
    }

    private function formatRouterId($raw): string
    {
        $val = trim((string) $raw);
        if ($val !== '' && ctype_digit($val)) {
            $ip = long2ip((int) $val);
            return $ip !== false ? $ip : $val;
        }
        return $val;
    }

    private function formatBits(float $bps): string
    {
        if ($bps >= 1e9) return number_format($bps / 1e9, 2) . ' Gbps';
        if ($bps >= 1e6) return number_format($bps / 1e6, 2) . ' Mbps';
        if ($bps >= 1e3) return number_format($bps / 1e3, 1) . ' Kbps';
        return number_format($bps, 0) . ' bps';
    }

    private function formatSpeed(int $bps): string
    {
        if ($bps >= 1e9) return round($bps / 1e9, 1) . ' Gbps';
        if ($bps >= 1e6) return round($bps / 1e6, 0) . ' Mbps';
        return $bps > 0 ? $bps . ' bps' : '-';
    }

    private function formatEps(float $eps): string
    {
        if ($eps <= 0.0) return '0 EPS';
        if ($eps < 1.0) return number_format($eps * 1000.0, 2) . ' mEPS';
        return number_format($eps, 2) . ' EPS';
    }

    private function formatDuration(int $seconds): string
    {
        if ($seconds <= 0) return '-';
        $days  = intdiv($seconds, 86400);
        $hours = intdiv($seconds % 86400, 3600);
        $mins  = intdiv($seconds % 3600, 60);
        if ($days > 0) return "{$days}d {$hours}h {$mins}m";
        if ($hours > 0) return "{$hours}h {$mins}m";
        return "{$mins}m";
    }

    private function deviceLink(string $label, int $deviceId, string $baseUrl): string
    {
        $safe = $this->e($label);
        if ($baseUrl !== '' && $deviceId > 0) {
            return '<a href="' . $this->e($baseUrl . '/device/device=' . $deviceId . '/') . '" style="color:#1d4ed8;text-decoration:none;font-weight:bold;">' . $safe . '</a>';
        }
        return '<strong>' . $safe . '</strong>';
    }

    private function e(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
    }
}
