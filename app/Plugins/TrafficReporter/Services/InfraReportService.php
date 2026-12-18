<?php

namespace App\Plugins\TrafficReporter\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class InfraReportService
{
    /**
     * Résumé des équipements actifs groupés par type + liste des équipements down.
     */
    public function getDeviceSummaryByType(): array
    {
        $byType = [];
        $downDevices = [];
        $totals = ['total' => 0, 'up' => 0, 'warn' => 0, 'down' => 0];

        try {
            $devices = DB::table('devices')
                ->select('device_id', 'hostname', 'display', 'sysName', 'type', 'os', 'status', 'status_reason', 'uptime', 'last_polled')
                ->where('disabled', 0)
                ->where('ignore', 0)
                ->orderBy('type')
                ->orderBy('hostname')
                ->get();

            foreach ($devices as $d) {
                $type = trim((string) ($d->type ?: 'unknown'));
                if (! isset($byType[$type])) {
                    $byType[$type] = ['type' => $type, 'total' => 0, 'up' => 0, 'warn' => 0, 'down' => 0];
                }

                $byType[$type]['total']++;
                $totals['total']++;

                if ((int) $d->status === 0) {
                    $byType[$type]['down']++;
                    $totals['down']++;
                    $downDevices[] = [
                        'device_id'     => (int) $d->device_id,
                        'hostname'      => (string) ($d->display ?: $d->hostname),
                        'type'          => $type,
                        'os'            => (string) ($d->os ?? ''),
                        'status_reason' => (string) ($d->status_reason ?? 'down'),
                        'last_polled'   => (string) ($d->last_polled ?? ''),
                    ];
                } elseif ((int) ($d->uptime ?? 0) > 0 && (int) $d->uptime < 86400) {
                    $byType[$type]['warn']++;
                    $totals['warn']++;
                } else {
                    $byType[$type]['up']++;
                    $totals['up']++;
                }
            }

            uasort($byType, static function (array $a, array $b): int {
                if ($a['down'] !== $b['down']) {
                    return $b['down'] <=> $a['down'];
                }
                return $b['total'] <=> $a['total'];
            });
        } catch (\Throwable $e) {
            return ['error' => $e->getMessage(), 'totals' => $totals, 'by_type' => [], 'down_devices' => []];
        }

        return [
            'totals'       => $totals,
            'by_type'      => array_values($byType),
            'down_devices' => $downDevices,
        ];
    }

    /**
     * Top des ports présentant des erreurs actives (taux In/Out > 0).
     */
    public function getPortErrors(int $limit = 15): array
    {
        $limit = max(5, min(100, $limit));
        try {
            $base = DB::table('ports')
                ->join('devices', 'ports.device_id', '=', 'devices.device_id')
                ->where('ports.deleted', 0)
                ->where('ports.disabled', 0)
                ->where('ports.ignore', 0)
                ->where('devices.disabled', 0)
                ->where('devices.ignore', 0)
                ->where(function ($q) {
                    $q->where('ports.ifInErrors_rate', '>', 0)
                        ->orWhere('ports.ifOutErrors_rate', '>', 0);
                });

            $totalCount = (clone $base)->count();

            $rows = (clone $base)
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
                ->limit($limit)
                ->get();

            $items = [];
            foreach ($rows as $r) {
                $items[] = [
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

            return ['total' => $totalCount, 'items' => $items];
        } catch (\Throwable $e) {
            return ['error' => $e->getMessage(), 'total' => 0, 'items' => []];
        }
    }

    /**
     * Synthèse du routage : BGP, OSPF, OSPFv3 et compteurs VRF.
     */
    public function getRoutingSummary(): array
    {
        $summary = [
            'vrf_count' => 0,
            'bgp'       => ['total' => 0, 'established' => 0, 'down' => 0, 'shutdown' => 0, 'flapped_24h' => 0, 'issues' => []],
            'ospf'      => ['instances' => 0, 'zero_nbr' => 0, 'total_nbrs' => 0, 'rows' => []],
            'ospfv3'    => ['instances' => 0, 'zero_nbr' => 0, 'total_nbrs' => 0, 'rows' => []],
        ];

        // 1. VRFs
        try {
            if (Schema::hasTable('vrfs')) {
                $summary['vrf_count'] = (int) DB::table('vrfs')
                    ->join('devices', 'vrfs.device_id', '=', 'devices.device_id')
                    ->where('devices.disabled', 0)
                    ->where('devices.ignore', 0)
                    ->count();
            }
        } catch (\Throwable $e) {
            // Non bloquant
        }

        // 2. BGP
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
                    $summary['bgp']['total']++;
                    $state = strtolower(trim((string) ($p->bgpPeerState ?? 'unknown')));
                    $admin = strtolower(trim((string) ($p->bgpPeerAdminStatus ?? '')));
                    $uptime = (int) ($p->bgpPeerFsmEstablishedTime ?? 0);
                    $isStopped = in_array($admin, ['stop', 'stopped', 'shutdown', 'disabled'], true);

                    if ($isStopped) {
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

                usort($summary['bgp']['issues'], static function (array $a, array $b): int {
                    if ($a['severity'] !== $b['severity']) {
                        return $a['severity'] === 'down' ? -1 : 1;
                    }
                    return strcmp($a['hostname'], $b['hostname']);
                });
            }
        } catch (\Throwable $e) {
            $summary['bgp']['error'] = $e->getMessage();
        }

        // 3. OSPF (v2)
        try {
            if (Schema::hasTable('ospf_instances')) {
                $nbrCounts = [];
                if (Schema::hasTable('ospf_nbrs')) {
                    $nbrs = DB::table('ospf_nbrs')
                        ->select('device_id', DB::raw('COUNT(*) as cnt'))
                        ->groupBy('device_id')
                        ->get();
                    foreach ($nbrs as $n) {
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

                foreach ($instances as $inst) {
                    $did = (int) $inst->device_id;
                    $cnt = $nbrCounts[$did] ?? 0;
                    $summary['ospf']['instances']++;
                    $summary['ospf']['total_nbrs'] += $cnt;
                    if ($cnt === 0) {
                        $summary['ospf']['zero_nbr']++;
                    }
                    $summary['ospf']['rows'][] = [
                        'device_id' => $did,
                        'hostname'  => (string) ($inst->display ?: $inst->hostname),
                        'router_id' => $this->formatRouterId($inst->ospfRouterId ?? ''),
                        'status'    => (string) ($inst->ospfAdminStat ?? 'enabled'),
                        'abr'       => (string) ($inst->ospfAreaBdrRtrStatus ?? ''),
                        'asbr'      => (string) ($inst->ospfASBdrRtrStatus ?? ''),
                        'nbrs'      => $cnt,
                    ];
                }
            }
        } catch (\Throwable $e) {
            $summary['ospf']['error'] = $e->getMessage();
        }

        // 4. OSPFv3
        try {
            if (Schema::hasTable('ospfv3_instances')) {
                $nbrCounts = [];
                if (Schema::hasTable('ospfv3_nbrs')) {
                    $nbrs = DB::table('ospfv3_nbrs')
                        ->select('device_id', DB::raw('COUNT(*) as cnt'))
                        ->groupBy('device_id')
                        ->get();
                    foreach ($nbrs as $n) {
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
                    $did = (int) $inst->device_id;
                    $cnt = $nbrCounts[$did] ?? 0;
                    $summary['ospfv3']['instances']++;
                    $summary['ospfv3']['total_nbrs'] += $cnt;
                    if ($cnt === 0) {
                        $summary['ospfv3']['zero_nbr']++;
                    }
                    $rawRid = $inst->router_id ?? $inst->ospfv3RouterId ?? '';
                    $summary['ospfv3']['rows'][] = [
                        'device_id' => $did,
                        'hostname'  => (string) ($inst->display ?: $inst->hostname),
                        'router_id' => $this->formatRouterId($rawRid),
                        'status'    => (string) ($inst->ospfv3AdminStatus ?? 'enabled'),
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
     * Génère les sections HTML email-safe activées sur la tâche.
     */
    public function renderHtmlBlocks(array $task, string $baseUrl = ''): string
    {
        $baseUrl = rtrim($baseUrl, '/');
        $html = '';

        if ((bool) ($task['include_device_summary'] ?? true)) {
            $html .= $this->renderDeviceSummaryHtml($this->getDeviceSummaryByType(), $baseUrl);
        }

        if ((bool) ($task['include_port_errors'] ?? true)) {
            $limit = (int) ($task['port_errors_limit'] ?? 15);
            $html .= $this->renderPortErrorsHtml($this->getPortErrors($limit), $baseUrl);
        }

        if ((bool) ($task['include_routing'] ?? true)) {
            $html .= $this->renderRoutingHtml($this->getRoutingSummary(), $baseUrl);
        }

        return $html;
    }

    private function renderDeviceSummaryHtml(array $data, string $baseUrl): string
    {
        $t = $data['totals'];
        $out = '<div style="margin:24px 0;font-family:Segoe UI,Arial,sans-serif;">';
        $out .= '<h2 style="margin:0 0 10px 0;font-size:17px;text-align:left;color:#1f2937;border-bottom:2px solid #2563eb;padding-bottom:6px;">';
        $out .= 'Infrastructure Overview by Device Type';
        $out .= '</h2>';

        // Bandeau KPI
        $out .= '<table width="100%" cellpadding="8" cellspacing="0" style="border-collapse:collapse;margin-bottom:12px;background:#f8fafc;border:1px solid #e2e8f0;font-size:13px;">';
        $out .= '<tr>';
        $out .= '<td><strong>Total Active:</strong> ' . (int) $t['total'] . '</td>';
        $out .= '<td style="color:#15803d;"><strong>Up:</strong> ' . (int) $t['up'] . '</td>';
        $out .= '<td style="color:#b45309;"><strong>Warn (&lt;24h):</strong> ' . (int) $t['warn'] . '</td>';
        $out .= '<td style="color:#b91c1c;"><strong>Down:</strong> ' . (int) $t['down'] . '</td>';
        $out .= '</tr></table>';

        // Tableau par type
        $out .= '<table width="100%" cellpadding="6" cellspacing="0" style="border-collapse:collapse;font-size:12px;border:1px solid #e2e8f0;">';
        $out .= '<thead><tr style="background:#f1f5f9;color:#334155;text-align:left;">';
        $out .= '<th style="border-bottom:1px solid #cbd5e1;">Device Type</th>';
        $out .= '<th style="border-bottom:1px solid #cbd5e1;text-align:right;">Total</th>';
        $out .= '<th style="border-bottom:1px solid #cbd5e1;text-align:right;">Up</th>';
        $out .= '<th style="border-bottom:1px solid #cbd5e1;text-align:right;">Warn</th>';
        $out .= '<th style="border-bottom:1px solid #cbd5e1;text-align:right;">Down</th>';
        $out .= '</tr></thead><tbody>';

        foreach ($data['by_type'] as $row) {
            $downStyle = $row['down'] > 0 ? 'color:#b91c1c;font-weight:bold;' : 'color:#64748b;';
            $warnStyle = $row['warn'] > 0 ? 'color:#b45309;font-weight:bold;' : 'color:#64748b;';
            $out .= '<tr style="border-bottom:1px solid #f1f5f9;">';
            $out .= '<td><strong>' . $this->e(ucfirst($row['type'])) . '</strong></td>';
            $out .= '<td style="text-align:right;">' . (int) $row['total'] . '</td>';
            $out .= '<td style="text-align:right;color:#15803d;">' . (int) $row['up'] . '</td>';
            $out .= '<td style="text-align:right;' . $warnStyle . '">' . (int) $row['warn'] . '</td>';
            $out .= '<td style="text-align:right;' . $downStyle . '">' . (int) $row['down'] . '</td>';
            $out .= '</tr>';
        }
        $out .= '</tbody></table>';

        // Liste des équipements Down
        if (! empty($data['down_devices'])) {
            $out .= '<h3 style="margin:14px 0 6px 0;font-size:14px;color:#b91c1c;">Currently Down Devices (' . count($data['down_devices']) . ')</h3>';
            $out .= '<table width="100%" cellpadding="5" cellspacing="0" style="border-collapse:collapse;font-size:12px;border:1px solid #fecaca;">';
            $out .= '<thead><tr style="background:#fef2f2;color:#991b1b;text-align:left;">';
            $out .= '<th>Device</th><th>Type</th><th>OS</th><th>Reason</th><th>Last Polled</th>';
            $out .= '</tr></thead><tbody>';
            foreach ($data['down_devices'] as $d) {
                $label = $this->deviceLink($d['hostname'], $d['device_id'], $baseUrl);
                $out .= '<tr style="border-bottom:1px solid #fee2e2;">';
                $out .= '<td>' . $label . '</td>';
                $out .= '<td>' . $this->e($d['type']) . '</td>';
                $out .= '<td>' . $this->e($d['os']) . '</td>';
                $out .= '<td>' . $this->e($d['status_reason']) . '</td>';
                $out .= '<td>' . $this->e($d['last_polled']) . '</td>';
                $out .= '</tr>';
            }
            $out .= '</tbody></table>';
        }

        $out .= '</div>';
        return $out;
    }

    private function renderPortErrorsHtml(array $data, string $baseUrl): string
    {
        $out = '<div style="margin:24px 0;font-family:Segoe UI,Arial,sans-serif;">';
        $out .= '<h2 style="margin:0 0 10px 0;font-size:17px;text-align:left;color:#1f2937;border-bottom:2px solid #d97706;padding-bottom:6px;">';
        $out .= 'Active Port Errors (' . (int) $data['total'] . ' port(s) affected)';
        $out .= '</h2>';

        if (empty($data['items'])) {
            $out .= '<p style="font-size:13px;color:#15803d;margin:6px 0;">No active port errors detected across monitored devices.</p></div>';
            return $out;
        }

        $out .= '<table width="100%" cellpadding="5" cellspacing="0" style="border-collapse:collapse;font-size:12px;border:1px solid #e2e8f0;">';
        $out .= '<thead><tr style="background:#fffbeb;color:#92400e;text-align:left;">';
        $out .= '<th>Device</th><th>Port</th><th>Speed</th><th>In / Out</th><th>Err In Rate</th><th>Err Out Rate</th><th>Totals (In/Out)</th><th>Description</th>';
        $out .= '</tr></thead><tbody>';

        foreach ($data['items'] as $p) {
            $inErrStyle = $p['in_errors_rate'] >= 1.0 ? 'color:#b91c1c;font-weight:bold;' : 'color:#b45309;';
            $outErrStyle = $p['out_errors_rate'] >= 1.0 ? 'color:#b91c1c;font-weight:bold;' : 'color:#b45309;';
            $out .= '<tr style="border-bottom:1px solid #f1f5f9;">';
            $out .= '<td>' . $this->deviceLink($p['hostname'], $p['device_id'], $baseUrl) . '</td>';
            $out .= '<td>' . $this->e($p['port_name']) . '</td>';
            $out .= '<td>' . $this->e($this->formatSpeed($p['speed'])) . '</td>';
            $out .= '<td>' . $this->e($this->formatBits($p['in_bps']) . ' / ' . $this->formatBits($p['out_bps'])) . '</td>';
            $out .= '<td style="' . $inErrStyle . '">' . $this->e($this->formatEps($p['in_errors_rate'])) . '</td>';
            $out .= '<td style="' . $outErrStyle . '">' . $this->e($this->formatEps($p['out_errors_rate'])) . '</td>';
            $out .= '<td>' . number_format($p['in_errors_total']) . ' / ' . number_format($p['out_errors_total']) . '</td>';
            $out .= '<td>' . $this->e($p['description'] ?: '-') . '</td>';
            $out .= '</tr>';
        }

        $out .= '</tbody></table></div>';
        return $out;
    }

    private function renderRoutingHtml(array $data, string $baseUrl): string
    {
        $bgp = $data['bgp'];
        $ospf = $data['ospf'];
        $ospfv3 = $data['ospfv3'];

        $out = '<div style="margin:24px 0;font-family:Segoe UI,Arial,sans-serif;">';
        $out .= '<h2 style="margin:0 0 10px 0;font-size:17px;text-align:left;color:#1f2937;border-bottom:2px solid #7c3aed;padding-bottom:6px;">';
        $out .= 'Routing Health (BGP / OSPF / OSPFv3 / VRFs)';
        $out .= '</h2>';

        // Bandeau KPI routage
        $bgpDownColor = $bgp['down'] > 0 ? '#b91c1c' : '#15803d';
        $out .= '<table width="100%" cellpadding="7" cellspacing="0" style="border-collapse:collapse;margin-bottom:12px;background:#f8fafc;border:1px solid #e2e8f0;font-size:12px;">';
        $out .= '<tr>';
        $out .= '<td><strong>BGP Peers:</strong> ' . (int) $bgp['established'] . '/' . (int) $bgp['total'] . ' established (<span style="color:' . $bgpDownColor . ';font-weight:bold;">' . (int) $bgp['down'] . ' down/idle</span>, ' . (int) $bgp['flapped_24h'] . ' flapped &lt;24h)</td>';
        $out .= '<td><strong>OSPF:</strong> ' . (int) $ospf['instances'] . ' inst. (' . (int) $ospf['total_nbrs'] . ' nbrs, ' . (int) $ospf['zero_nbr'] . ' with 0 nbr)</td>';
        $out .= '<td><strong>OSPFv3:</strong> ' . (int) $ospfv3['instances'] . ' inst. (' . (int) $ospfv3['total_nbrs'] . ' nbrs)</td>';
        $out .= '<td><strong>VRFs:</strong> ' . (int) $data['vrf_count'] . '</td>';
        $out .= '</tr></table>';

        // Anomalies BGP (down/idle ou flap <24h)
        if (! empty($bgp['issues'])) {
            $out .= '<h3 style="margin:12px 0 6px 0;font-size:14px;color:#b91c1c;">BGP Alerts (Non-Established or Flapped &lt;24h)</h3>';
            $out .= '<table width="100%" cellpadding="5" cellspacing="0" style="border-collapse:collapse;font-size:12px;border:1px solid #fecaca;">';
            $out .= '<thead><tr style="background:#fef2f2;color:#991b1b;text-align:left;">';
            $out .= '<th>Device</th><th>Peer IP</th><th>Remote AS</th><th>Admin / State</th><th>Uptime</th><th>Last Error</th>';
            $out .= '</tr></thead><tbody>';

            foreach ($bgp['issues'] as $p) {
                $badgeBg = $p['severity'] === 'down' ? '#dc2626' : '#d97706';
                $out .= '<tr style="border-bottom:1px solid #fee2e2;">';
                $out .= '<td>' . $this->deviceLink($p['hostname'], $p['device_id'], $baseUrl) . '</td>';
                $out .= '<td>' . $this->e($p['peer_ip']) . '</td>';
                $out .= '<td>AS' . $this->e((string) $p['remote_as']) . ($p['astext'] ? ' <span style="color:#64748b;">(' . $this->e($p['astext']) . ')</span>' : '') . '</td>';
                $out .= '<td><span style="display:inline-block;padding:2px 6px;border-radius:3px;background:' . $badgeBg . ';color:#fff;font-size:11px;">' . $this->e($p['admin_status'] . ' / ' . $p['state']) . '</span></td>';
                $out .= '<td>' . $this->e($this->formatDuration($p['uptime'])) . '</td>';
                $out .= '<td>' . $this->e($p['last_error'] ?: '-') . '</td>';
                $out .= '</tr>';
            }
            $out .= '</tbody></table>';
        } elseif ($bgp['total'] > 0) {
            $out .= '<p style="font-size:12px;color:#15803d;margin:6px 0;">All active BGP sessions (' . (int) $bgp['established'] . ') are established and stable over the last 24h.</p>';
        }

        // Instances OSPF / OSPFv3 avec attention sur celles à 0 voisin
        $ospfRows = [];
        foreach ($ospf['rows'] as $r) {
            $r['proto'] = 'OSPFv2';
            $ospfRows[] = $r;
        }
        foreach ($ospfv3['rows'] as $r) {
            $r['proto'] = 'OSPFv3';
            $ospfRows[] = $r;
        }

        if (! empty($ospfRows)) {
            $out .= '<h3 style="margin:14px 0 6px 0;font-size:14px;color:#334155;">OSPF / OSPFv3 Instances</h3>';
            $out .= '<table width="100%" cellpadding="5" cellspacing="0" style="border-collapse:collapse;font-size:12px;border:1px solid #e2e8f0;">';
            $out .= '<thead><tr style="background:#f1f5f9;color:#334155;text-align:left;">';
            $out .= '<th>Proto</th><th>Device</th><th>Router ID</th><th>Status</th><th style="text-align:right;">Neighbours</th>';
            $out .= '</tr></thead><tbody>';

            foreach ($ospfRows as $r) {
                $nbrStyle = $r['nbrs'] === 0 ? 'color:#b45309;font-weight:bold;' : 'color:#15803d;font-weight:bold;';
                $out .= '<tr style="border-bottom:1px solid #f1f5f9;">';
                $out .= '<td>' . $this->e($r['proto']) . '</td>';
                $out .= '<td>' . $this->deviceLink($r['hostname'], $r['device_id'], $baseUrl) . '</td>';
                $out .= '<td>' . $this->e($r['router_id'] ?: '-') . '</td>';
                $out .= '<td>' . $this->e($r['status']) . '</td>';
                $out .= '<td style="text-align:right;' . $nbrStyle . '">' . (int) $r['nbrs'] . '</td>';
                $out .= '</tr>';
            }
            $out .= '</tbody></table>';
        }

        $out .= '</div>';
        return $out;
    }

    private function formatBgpRow(object $p, string $severity): array
    {
        return [
            'severity'     => $severity,
            'device_id'    => (int) $p->device_id,
            'hostname'     => (string) ($p->display ?: $p->hostname),
            'peer_ip'      => (string) ($p->bgpPeerIdentifier ?? ''),
            'remote_as'    => (string) ($p->bgpPeerRemoteAs ?? ''),
            'astext'       => (string) ($p->astext ?? ''),
            'admin_status' => (string) ($p->bgpPeerAdminStatus ?? ''),
            'state'        => (string) ($p->bgpPeerState ?? ''),
            'uptime'       => (int) ($p->bgpPeerFsmEstablishedTime ?? 0),
            'last_error'   => trim((string) ($p->bgpPeerLastErrorText ?? '')),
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
        if ($bps >= 1e9) {
            return number_format($bps / 1e9, 2) . ' Gbps';
        }
        if ($bps >= 1e6) {
            return number_format($bps / 1e6, 2) . ' Mbps';
        }
        if ($bps >= 1e3) {
            return number_format($bps / 1e3, 1) . ' Kbps';
        }
        return number_format($bps, 0) . ' bps';
    }

    private function formatSpeed(int $bps): string
    {
        if ($bps >= 1e9) {
            return round($bps / 1e9, 1) . ' Gbps';
        }
        if ($bps >= 1e6) {
            return round($bps / 1e6, 0) . ' Mbps';
        }
        return $bps > 0 ? $bps . ' bps' : '-';
    }

    private function formatEps(float $eps): string
    {
        if ($eps <= 0.0) {
            return '0 EPS';
        }
        if ($eps < 1.0) {
            return number_format($eps * 1000.0, 2) . ' mEPS';
        }
        return number_format($eps, 2) . ' EPS';
    }

    private function formatDuration(int $seconds): string
    {
        if ($seconds <= 0) {
            return '-';
        }
        $days = intdiv($seconds, 86400);
        $hours = intdiv($seconds % 86400, 3600);
        $mins = intdiv($seconds % 3600, 60);
        if ($days > 0) {
            return "{$days}d {$hours}h {$mins}m";
        }
        if ($hours > 0) {
            return "{$hours}h {$mins}m";
        }
        return "{$mins}m";
    }

    private function deviceLink(string $label, int $deviceId, string $baseUrl): string
    {
        $safe = $this->e($label);
        if ($baseUrl !== '' && $deviceId > 0) {
            $href = $this->e($baseUrl . '/device/device=' . $deviceId . '/');
            return '<a href="' . $href . '" style="color:#1d4ed8;text-decoration:none;font-weight:bold;">' . $safe . '</a>';
        }
        return '<strong>' . $safe . '</strong>';
    }

    private function e(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
    }
}
