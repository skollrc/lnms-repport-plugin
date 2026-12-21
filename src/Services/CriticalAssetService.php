<?php

namespace Skollrc\LnmsRepportPlugin\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class CriticalAssetService
{
    public static function supportedRoles(): array
    {
        return [
            'auto'     => ['label' => 'Auto-Detect Profile',  'badge' => 'AUTO',     'color' => '#475569'],
            'firewall' => ['label' => 'Firewall / Security',  'badge' => 'FIREWALL', 'color' => '#dc2626'],
            'network'  => ['label' => 'Core Switch / Router', 'badge' => 'NETWORK',  'color' => '#0284c7'],
            'wireless' => ['label' => 'Wireless Controller',  'badge' => 'WI-FI',    'color' => '#7c3aed'],
            'storage'  => ['label' => 'Storage SAN / NAS',    'badge' => 'STORAGE',  'color' => '#d97706'],
            'power'    => ['label' => 'UPS / PDU Power',      'badge' => 'POWER',    'color' => '#059669'],
            'server'   => ['label' => 'Server / Hypervisor',  'badge' => 'SERVER',   'color' => '#2563eb'],
        ];
    }

    public static function humanGraphLabel(string $graph): string
    {
        $map = [
            'device_bits'               => 'Global Traffic (In/Out)',
            'device_processor'          => 'CPU Utilization (%)',
            'device_mempool'            => 'Memory Pool Usage (%)',
            'device_storage'            => 'Storage Pool Usage (%)',
            'device_temperature'        => 'Chassis Temperature (°C)',
            'device_dbm'                => 'Optical Transceiver Power (dBm)',
            'device_power'              => 'Electrical Power Draw (W)',
            'device_load'               => 'UPS / Power Load (%)',
            'device_current'            => 'Electrical Current (A)',
            'device_voltage'            => 'Input / Output Voltage (V)',
            'device_runtime'            => 'Battery Runtime Remaining',
            'device_charge'             => 'Battery Charge (%)',
            'device_state'              => 'Hardware State Sensors',
            'device_ucd_load'           => 'System Load Average',
            'device_panos_sessions'     => 'PAN-OS Active Sessions',
            'device_fortigate_sessions' => 'FortiGate Active Sessions',
            'device_asa_conns'          => 'Cisco ASA Connections',
            'device_pfsense_states'     => 'pfSense State Table',
            'device_wireless_ap-count'  => 'Managed Access Points',
            'device_wireless_clients'   => 'Active Wireless Clients',
        ];
        if (isset($map[$graph])) {
            return $map[$graph];
        }
        $clean = preg_replace('/^device_(wireless_)?/', '', $graph) ?: $graph;
        return ucwords(str_replace(['_', '-'], ' ', $clean));
    }

    public function collectAssets(array $task, ?array $slaData = null): array
    {
        if (empty($task['include_critical_assets']) || empty($task['critical_assets']) || ! is_array($task['critical_assets'])) {
            return [];
        }

        $stripDomain  = trim((string) ($task['strip_domain'] ?? ''));
        $satThreshold = max(1.0, min(100.0, (float) ($task['port_sat_threshold'] ?? 70)));
        $satLabel     = rtrim(rtrim(number_format($satThreshold, 1, '.', ''), '0'), '.');
        $slaWindow    = (string) ($task['sla_window'] ?? '90d');
        $rolesMeta   = self::supportedRoles();
        $slaIndex    = $this->indexSlaDevices($slaData);
        $assets      = [];

        foreach ($task['critical_assets'] as $entry) {
            if (! is_array($entry)) {
                continue;
            }
            $dev = $this->findDevice((int) ($entry['device_id'] ?? 0), trim((string) ($entry['hostname'] ?? '')));
            if ($dev === null) {
                continue;
            }

            $deviceId  = (int) $dev->device_id;
            $fullHost  = (string) ($dev->display ?: $dev->hostname);
            $shortHost = ($stripDomain !== '' && str_ends_with(strtolower($fullHost), strtolower($stripDomain)))
                ? substr($fullHost, 0, -strlen($stripDomain))
                : $fullHost;
            $type      = strtolower(trim((string) ($dev->type ?? 'unknown')));
            $os        = strtolower(trim((string) ($dev->os ?? 'generic')));
            $isUp      = ((int) ($dev->status ?? 1) === 1);
            $uptimeSec = (int) ($dev->uptime ?? 0);
            $wifi      = $this->queryWirelessStats($deviceId);

            $profile  = $this->resolveProfile($type, $os, $fullHost, (string) ($entry['role'] ?? 'auto'), $wifi['has_wifi']);
            $roleInfo = $rolesMeta[$profile] ?? $rolesMeta['server'];
            $sla      = $this->resolveDeviceSla($deviceId, (string) $dev->hostname, $fullHost, $slaIndex);
            $cpu      = $this->queryCpuStats($deviceId);
            $mem      = $this->queryMemoryStats($deviceId);
            $disk     = $this->queryStorageStats($deviceId);
            $ports    = $this->queryPortStats($deviceId, $satThreshold);
            $routing  = $this->queryRoutingStats($deviceId);
            $power    = $this->queryPowerSensorStats($deviceId);
            $alerts   = $this->queryDeviceSensorAlerts($deviceId);
            $apps     = ($profile === 'server') ? $this->queryDeviceApps($deviceId) : [];

            if (! $isUp) {
                $reason = trim((string) ($dev->status_reason ?? ''));
                array_unshift($alerts, 'CRITICAL: Device is currently DOWN' . ($reason !== '' ? " ({$reason})" : ''));
            }
            if ($routing['bgp_down'] > 0) {
                $alerts[] = "BGP: {$routing['bgp_down']}/{$routing['bgp_total']} peer(s) down/idle";
            }
            if ($ports['sat_count'] > 0) {
                $alerts[] = "Network: {$ports['sat_count']} link(s) >= {$satLabel}% util (peak {$ports['peak_port']} @ {$ports['peak_pct']}%)";
            }
            if ($disk['crit_count'] > 0) {
                $alerts[] = "Storage: {$disk['crit_count']} volume(s) >= 90% full (max {$disk['max_pct']}%)";
            }

            $customGraphs = is_array($entry['graphs'] ?? null) ? $entry['graphs'] : [];
            $assets[] = [
                'device_id'        => $deviceId,
                'hostname'         => $fullHost,
                'short_host'       => $shortHost,
                'custom_label'     => trim((string) ($entry['label'] ?? '')),
                'type'             => $type ?: 'unknown',
                'os'               => $os ?: 'generic',
                'hardware'         => trim((string) ($dev->hardware ?? '')),
                'version'          => trim((string) ($dev->version ?? '')),
                'profile'          => $profile,
                'profile_label'    => $roleInfo['label'],
                'profile_badge'    => $roleInfo['badge'],
                'profile_color'    => $roleInfo['color'],
                'is_up'            => $isUp,
                'uptime_human'     => $uptimeSec > 0 ? $this->formatDuration($uptimeSec) : 'N/A',
                'sla'              => $sla,
                'metrics'          => $this->buildProfileMetrics($profile, $isUp, $uptimeSec, $sla, $cpu, $mem, $disk, $ports, $routing, $wifi, $power, $apps, count($alerts), $slaWindow),
                'alerts'           => array_slice(array_values(array_unique($alerts)), 0, 5),
                'graph_candidates' => $this->resolveGraphCandidates($deviceId, $profile, $os, $customGraphs),
                'max_graphs'       => max(1, min(4, (int) ($entry['max_graphs'] ?? 2))),
                'charts'           => [],
            ];
        }

        return $assets;
    }

    private function findDevice(int $id, string $host): ?object
    {
        try {
            if (! Schema::hasTable('devices')) {
                return null;
            }
            if ($id > 0 && ($row = DB::table('devices')->where('device_id', $id)->first())) {
                return $row;
            }
            if ($host !== '') {
                return DB::table('devices')->where('hostname', $host)->orWhere('display', $host)->orWhere('sysName', $host)->first();
            }
        } catch (\Throwable) {
        }
        return null;
    }

    private function resolveProfile(string $type, string $os, string $host, string $override, bool $hasWifi): string
    {
        $ov = strtolower(trim($override));
        if (in_array($ov, ['firewall', 'network', 'wireless', 'storage', 'power', 'server'], true)) {
            return $ov;
        }
        if ($type === 'firewall' || in_array($os, ['panos', 'fortigate', 'fortios', 'asa', 'ftd', 'pfsense', 'opnsense', 'checkpoint', 'gaia', 'sonicwall', 'watchguard', 'sophos'], true) || preg_match('/(^|[-_.])fw([-_.]|$)/i', $host)) {
            return 'firewall';
        }
        if ($type === 'wireless' || in_array($os, ['ciscowlc', 'arubaos', 'aireos', 'unifi', 'ruckuswireless', 'meraki'], true) || ($hasWifi && $type !== 'network')) {
            return 'wireless';
        }
        if ($type === 'storage' || in_array($os, ['equallogic', 'dell-compellent', 'dell-powervault', 'netapp', 'synology', 'qnap', 'truenas', 'freenas', 'nimbleos', 'purestorage', 'isilon'], true)) {
            return 'storage';
        }
        if ($type === 'power' || in_array($os, ['apc', 'generex-ups', 'eatonups', 'eatonupsm2', 'mgeups', 'rfc1628', 'cyberpower', 'raritan', 'servertech'], true)) {
            return 'power';
        }
        if ($type === 'network' || in_array($os, ['ios', 'iosxe', 'iosxr', 'nxos', 'junos', 'dnos', 'os10', 'powerconnect', 'vrp', 'comware', 'procurve', 'arubaos-cx', 'eos'], true)) {
            return 'network';
        }
        return 'server';
    }

    private function buildProfileMetrics(string $p, bool $up, int $upSec, array $sla, array $cpu, array $mem, array $disk, array $ports, array $rtg, array $wifi, array $pwr, array $apps, int $nAlerts, string $slaWin = '90d'): array
    {
        $effWin = $slaWin;
        $sVal   = $sla[$slaWin] ?? null;
        if ($sVal === null) {
            foreach (['90d', '30d', '7d', '24h', '365d'] as $candWin) {
                if (($sla[$candWin] ?? null) !== null) {
                    $effWin = $candWin;
                    $sVal   = $sla[$candWin];
                    break;
                }
            }
        }
        $slaSev  = ! $up ? 'crit' : ($sVal === null ? 'info' : ($sVal >= 99.8 ? 'ok' : ($sVal >= 99.0 ? 'warn' : 'crit')));
        $satThr  = (float) ($ports['sat_threshold'] ?? 70.0);
        $satLbl  = rtrim(rtrim(number_format($satThr, 1, '.', ''), '0'), '.');
        $bpsPct  = isset($ports['peak_bps_pct']) ? (float) $ports['peak_bps_pct'] : null;
        $peakTxt = $ports['peak_bps'] > 0 ? ($this->formatBits((float) $ports['peak_bps']) . ($bpsPct !== null ? " ({$bpsPct}%)" : '')) : '0 bps';
        $peakSev = $bpsPct === null ? 'info' : ($bpsPct >= min(100.0, $satThr + 15.0) ? 'crit' : ($bpsPct >= $satThr ? 'warn' : 'ok'));
        $cpuTxt  = $cpu['count'] > 0 ? "{$cpu['avg']}% avg / {$cpu['max']}% max" : 'N/A';
        $cpuSev  = $cpu['count'] === 0 ? 'info' : ($cpu['max'] >= 90 ? 'crit' : ($cpu['max'] >= 80 ? 'warn' : 'ok'));
        $memTxt  = $mem['ram_pct'] !== null ? ($mem['ram_pct'] . '%' . (($mem['swap_pct'] ?? 0) >= 50 ? " (Swap {$mem['swap_pct']}%)" : '')) : 'N/A';
        $memSev  = $mem['ram_pct'] === null ? 'info' : ($mem['ram_pct'] >= 92 ? 'crit' : ($mem['ram_pct'] >= 82 ? 'warn' : 'ok'));
        $m       = [['label' => "SLA ({$effWin})", 'value' => $sVal !== null ? number_format((float) $sVal, 3) . '%' : 'N/A', 'severity' => $slaSev]];

        if ($p === 'firewall') {
            $m[] = ['label' => 'CPU Load', 'value' => $cpuTxt, 'severity' => $cpuSev];
            $m[] = ['label' => 'Memory', 'value' => $memTxt, 'severity' => $memSev];
            $m[] = ['label' => 'Active Links', 'value' => "{$ports['up']}/{$ports['total']} UP" . ($ports['err_count'] > 0 ? " ({$ports['err_count']} err)" : ''), 'severity' => $ports['err_count'] > 0 ? 'warn' : 'ok'];
            $m[] = ['label' => 'Peak Link', 'value' => $peakTxt, 'severity' => $peakSev];
            $m[] = ($rtg['bgp_total'] > 0 || $rtg['ospf_nbrs'] > 0)
                ? ['label' => 'Routing Peers', 'value' => "BGP {$rtg['bgp_est']}/{$rtg['bgp_total']} | OSPF {$rtg['ospf_nbrs']}", 'severity' => $rtg['bgp_down'] > 0 ? 'crit' : 'ok']
                : ['label' => 'HW / HA Health', 'value' => $nAlerts === 0 ? 'Nominal' : "{$nAlerts} alert(s)", 'severity' => $nAlerts === 0 ? 'ok' : 'crit'];
        } elseif ($p === 'network') {
            $m[] = ['label' => 'Ports Status', 'value' => "{$ports['up']} / {$ports['total']} UP", 'severity' => 'info'];
            $m[] = ['label' => "Sat >={$satLbl}% / Err", 'value' => "{$ports['sat_count']} sat | {$ports['err_count']} err", 'severity' => $ports['sat_count'] > 0 ? 'crit' : ($ports['err_count'] > 0 ? 'warn' : 'ok')];
            $m[] = ['label' => 'Hottest Port', 'value' => $ports['peak_port'] !== '' ? "{$ports['peak_port']} ({$ports['peak_pct']}%)" : 'Nominal', 'severity' => $ports['peak_pct'] >= min(100.0, $satThr + 10.0) ? 'crit' : ($ports['peak_pct'] >= $satThr ? 'warn' : 'ok')];
            $m[] = ['label' => 'BGP / OSPF', 'value' => ($rtg['bgp_total'] > 0 || $rtg['ospf_nbrs'] > 0) ? "BGP {$rtg['bgp_est']}/{$rtg['bgp_total']} | OSPF {$rtg['ospf_nbrs']}" : 'L2 / Static', 'severity' => $rtg['bgp_down'] > 0 ? 'crit' : 'ok'];
            $m[] = ['label' => 'CPU / Memory', 'value' => ($cpu['count'] > 0 ? "{$cpu['max']}% CPU" : 'N/A') . ' | ' . ($mem['ram_pct'] !== null ? "{$mem['ram_pct']}% RAM" : 'N/A'), 'severity' => ($cpu['max'] >= 85 || ($mem['ram_pct'] ?? 0) >= 90) ? 'warn' : 'ok'];
        } elseif ($p === 'wireless') {
            $m[] = ['label' => 'Managed APs', 'value' => $wifi['ap_count'] !== null ? (string) (int) round($wifi['ap_count']) : 'N/A', 'severity' => ($wifi['ap_count'] ?? 0) > 0 ? 'ok' : 'warn'];
            $m[] = ['label' => 'Wireless Clients', 'value' => $wifi['clients'] !== null ? (string) (int) round($wifi['clients']) : 'N/A', 'severity' => 'info'];
            $m[] = ['label' => 'Uplink Traffic', 'value' => $ports['peak_bps'] > 0 ? $peakTxt : 'N/A', 'severity' => ($bpsPct !== null && $bpsPct >= $satThr) ? 'warn' : 'ok'];
            $m[] = ['label' => 'CPU Load', 'value' => $cpuTxt, 'severity' => $cpuSev];
            $m[] = ['label' => 'Memory', 'value' => $memTxt, 'severity' => $memSev];
        } elseif ($p === 'storage') {
            $sv  = strlen($disk['max_descr']) > 18 ? substr($disk['max_descr'], 0, 17) . '…' : $disk['max_descr'];
            $m[] = ['label' => 'Volumes / Pools', 'value' => "{$disk['count']} total" . ($disk['crit_count'] > 0 ? " ({$disk['crit_count']} >=90%)" : ''), 'severity' => $disk['crit_count'] > 0 ? 'crit' : 'ok'];
            $m[] = ['label' => 'Fullest Volume', 'value' => $disk['count'] > 0 ? "{$disk['max_pct']}% ({$sv})" : 'N/A', 'severity' => $disk['max_pct'] >= 95 ? 'crit' : ($disk['max_pct'] >= 85 ? 'warn' : 'ok')];
            $m[] = ['label' => 'SAN Throughput', 'value' => $ports['peak_bps'] > 0 ? $peakTxt : "{$ports['up']}/{$ports['total']} links", 'severity' => ($bpsPct !== null && $bpsPct >= $satThr) ? 'warn' : 'ok'];
            $m[] = ['label' => 'Disk / Repl. State', 'value' => $nAlerts === 0 ? 'Healthy' : "{$nAlerts} critical alert(s)", 'severity' => $nAlerts === 0 ? 'ok' : 'crit'];
            $m[] = ['label' => 'Controller CPU', 'value' => $cpuTxt, 'severity' => $cpuSev];
        } elseif ($p === 'power') {
            $wTxt = $pwr['watts'] !== null ? ($pwr['watts'] >= 1000 ? number_format($pwr['watts'] / 1000, 2) . ' kW' : round($pwr['watts']) . ' W') : 'N/A';
            $rt   = array_filter([$pwr['runtime_min'] !== null ? round($pwr['runtime_min']) . ' min' : null, $pwr['charge_pct'] !== null ? round($pwr['charge_pct']) . '%' : null]);
            $m[]  = ['label' => 'Power Draw', 'value' => $wTxt, 'severity' => 'info'];
            $m[]  = ['label' => 'Output Load', 'value' => $pwr['load_pct'] !== null ? round($pwr['load_pct'], 1) . '%' : 'N/A', 'severity' => ($pwr['load_pct'] ?? 0) >= 80 ? 'crit' : (($pwr['load_pct'] ?? 0) >= 60 ? 'warn' : 'ok')];
            $m[]  = ['label' => 'Runtime / Charge', 'value' => ! empty($rt) ? implode(' | ', $rt) : 'N/A', 'severity' => ($pwr['runtime_min'] !== null && $pwr['runtime_min'] < 10) ? 'crit' : 'ok'];
            $m[]  = ['label' => 'Input Voltage', 'value' => $pwr['voltage_in'] !== null ? round($pwr['voltage_in'], 1) . ' V' : 'N/A', 'severity' => 'info'];
            $m[]  = ['label' => 'Battery / Alarms', 'value' => $nAlerts === 0 ? 'Nominal' : "{$nAlerts} alarm(s)", 'severity' => $nAlerts === 0 ? 'ok' : 'crit'];
        } else {
            $sv  = strlen($disk['max_descr']) > 16 ? substr($disk['max_descr'], 0, 15) . '…' : $disk['max_descr'];
            $m[] = ['label' => 'CPU Load', 'value' => $cpuTxt, 'severity' => $cpuSev];
            $m[] = ['label' => 'Memory', 'value' => $memTxt, 'severity' => $memSev];
            $m[] = ['label' => 'Fullest Disk', 'value' => $disk['count'] > 0 ? "{$disk['max_pct']}% ({$sv})" : 'N/A', 'severity' => $disk['max_pct'] >= 92 ? 'crit' : ($disk['max_pct'] >= 85 ? 'warn' : 'ok')];
            $m[] = ['label' => 'Network Traffic', 'value' => $ports['peak_bps'] > 0 ? $peakTxt : "{$ports['up']}/{$ports['total']} UP", 'severity' => ($bpsPct !== null && $bpsPct >= $satThr) ? 'warn' : 'ok'];
            $m[] = ['label' => 'Monitored Apps', 'value' => ! empty($apps) ? implode(', ', array_slice($apps, 0, 3)) : ($upSec > 0 ? 'Up ' . $this->formatDuration($upSec) : 'None'), 'severity' => 'info'];
        }
        return $m;
    }

    public function discoverAvailableGraphs(int $deviceId): array
    {
        $g = [];
        if ($deviceId <= 0) {
            return $g;
        }
        try {
            if (Schema::hasTable('ports') && DB::table('ports')->where('device_id', $deviceId)->where('deleted', 0)->exists()) $g['device_bits'] = true;
            if (Schema::hasTable('processors') && DB::table('processors')->where('device_id', $deviceId)->exists()) $g['device_processor'] = true;
            if (Schema::hasTable('mempools') && DB::table('mempools')->where('device_id', $deviceId)->exists()) $g['device_mempool'] = true;
            if (Schema::hasTable('storage') && DB::table('storage')->where('device_id', $deviceId)->exists()) $g['device_storage'] = true;
            if (Schema::hasTable('sensors')) {
                $q = DB::table('sensors')->where('device_id', $deviceId);
                if (Schema::hasColumn('sensors', 'sensor_deleted')) $q->where('sensor_deleted', 0);
                foreach ($q->distinct()->pluck('sensor_class') as $cls) {
                    if ($cls) $g['device_' . $cls] = true;
                }
            }
            if (Schema::hasTable('wireless_sensors')) {
                $q = DB::table('wireless_sensors')->where('device_id', $deviceId);
                if (Schema::hasColumn('wireless_sensors', 'sensor_deleted')) $q->where('sensor_deleted', 0);
                foreach ($q->distinct()->pluck('sensor_class') as $cls) {
                    if ($cls) $g['device_wireless_' . $cls] = true;
                }
            }
            if (Schema::hasTable('device_graphs')) {
                foreach (DB::table('device_graphs')->where('device_id', $deviceId)->pluck('graph') as $rg) {
                    if ($rg) $g[str_starts_with((string) $rg, 'device_') ? (string) $rg : 'device_' . $rg] = true;
                }
            }
        } catch (\Throwable) {
        }
        return $g;
    }

    private function resolveGraphCandidates(int $deviceId, string $profile, string $os, array $customList): array
    {
        if (! empty($customList)) {
            $out = [];
            foreach ($customList as $g) {
                $c = preg_replace('/[^a-zA-Z0-9_-]/', '', (string) $g);
                if ($c !== '') $out[] = str_starts_with($c, 'device_') ? $c : 'device_' . $c;
            }
            if (! empty($out)) return array_values(array_unique($out));
        }

        $avail = $this->discoverAvailableGraphs($deviceId);
        $pref  = match ($profile) {
            'firewall' => ['device_panos_sessions', 'device_fortigate_sessions', 'device_asa_conns', 'device_pfsense_states', 'device_bits', 'device_processor', 'device_mempool', 'device_temperature'],
            'network'  => ['device_bits', 'device_processor', 'device_mempool', 'device_temperature', 'device_dbm'],
            'wireless' => ['device_wireless_ap-count', 'device_wireless_clients', 'device_bits', 'device_processor', 'device_mempool'],
            'storage'  => ['device_storage', 'device_bits', 'device_processor', 'device_mempool', 'device_temperature'],
            'power'    => ['device_power', 'device_load', 'device_runtime', 'device_current', 'device_voltage', 'device_charge', 'device_temperature'],
            default    => ['device_processor', 'device_mempool', 'device_storage', 'device_bits', 'device_ucd_load'],
        };

        $ordered = [];
        foreach ($pref as $k) {
            if (isset($avail[$k])) {
                $ordered[] = $k;
            }
        }
        if ($os === 'panos') {
            array_unshift($ordered, 'device_panos_sessions');
        } elseif (in_array($os, ['fortigate', 'fortios'], true)) {
            array_unshift($ordered, 'device_fortigate_sessions');
        }
        foreach (['device_bits', 'device_processor', 'device_mempool', 'device_storage'] as $fb) {
            if (isset($avail[$fb])) {
                $ordered[] = $fb;
            }
        }
        $unique = array_values(array_unique($ordered));

        return $unique !== [] ? $unique : ['device_bits', 'device_processor'];
    }

    private function indexSlaDevices(?array $slaData): array
    {
        $idx = ['by_id' => [], 'by_host' => []];
        foreach (($slaData['devices'] ?? []) as $d) {
            if (! empty($d['device_id'])) $idx['by_id'][(int) $d['device_id']] = $d['pct'] ?? [];
            if (! empty($d['hostname'])) $idx['by_host'][strtolower((string) $d['hostname'])] = $d['pct'] ?? [];
        }
        return $idx;
    }

    private function resolveDeviceSla(int $id, string $host, string $disp, array $idx): array
    {
        if (isset($idx['by_id'][$id])) return $idx['by_id'][$id];
        foreach ([strtolower($host), strtolower($disp)] as $hk) {
            if ($hk !== '' && isset($idx['by_host'][$hk])) return $idx['by_host'][$hk];
        }
        $out = [];
        try {
            if (Schema::hasTable('availability')) {
                $map = [86400 => '24h', 604800 => '7d', 2592000 => '30d', 7776000 => '90d', 31536000 => '365d'];
                foreach (DB::table('availability')->where('device_id', $id)->get() as $r) {
                    $dur = (int) ($r->duration ?? 0);
                    if (isset($map[$dur], $r->availability_perc)) $out[$map[$dur]] = (float) $r->availability_perc;
                }
            }
        } catch (\Throwable) {
        }
        return $out;
    }

    private function queryCpuStats(int $id): array
    {
        try {
            if (Schema::hasTable('processors')) {
                $vals = array_map('floatval', DB::table('processors')->where('device_id', $id)->pluck('processor_usage')->all());
                if (! empty($vals)) return ['count' => count($vals), 'avg' => round(array_sum($vals) / count($vals), 1), 'max' => round(max($vals), 1)];
            }
        } catch (\Throwable) {
        }
        return ['count' => 0, 'avg' => 0.0, 'max' => 0.0];
    }

    private function queryMemoryStats(int $id): array
    {
        $res = ['ram_pct' => null, 'ram_descr' => '', 'swap_pct' => null];
        try {
            if (Schema::hasTable('mempools')) {
                foreach (DB::table('mempools')->where('device_id', $id)->orderByDesc('mempool_perc')->get() as $r) {
                    $d = (string) ($r->mempool_descr ?? '');
                    $p = round((float) ($r->mempool_perc ?? 0), 1);
                    if (stripos($d, 'swap') !== false) {
                        $res['swap_pct'] = max($res['swap_pct'] ?? 0.0, $p);
                    } elseif (stripos($d, 'virtual') === false || $res['ram_pct'] === null) {
                        if ($res['ram_pct'] === null || (stripos($d, 'virtual') === false && $p > $res['ram_pct'])) {
                            $res['ram_pct']   = $p;
                            $res['ram_descr'] = $d;
                        }
                    }
                }
            }
        } catch (\Throwable) {
        }
        return $res;
    }

    private function queryStorageStats(int $id): array
    {
        $res = ['count' => 0, 'max_pct' => 0.0, 'max_descr' => '', 'crit_count' => 0];
        try {
            if (Schema::hasTable('storage')) {
                $q = DB::table('storage')->where('device_id', $id);
                if (Schema::hasColumn('storage', 'storage_deleted')) $q->where('storage_deleted', 0);
                $rows         = $q->orderByDesc('storage_perc')->get();
                $res['count'] = count($rows);
                foreach ($rows as $i => $r) {
                    $p = round((float) ($r->storage_perc ?? 0), 1);
                    if ($i === 0) {
                        $res['max_pct']   = $p;
                        $res['max_descr'] = (string) ($r->storage_descr ?? '');
                    }
                    if ($p >= 90.0) $res['crit_count']++;
                }
            }
        } catch (\Throwable) {
        }
        return $res;
    }

    private function queryPortStats(int $id, float $satThreshold = 70.0): array
    {
        $satThreshold = max(1.0, min(100.0, $satThreshold));
        $res = [
            'total'         => 0,
            'up'            => 0,
            'sat_count'     => 0,
            'sat_threshold' => $satThreshold,
            'err_count'     => 0,
            'peak_pct'      => 0.0,
            'peak_port'     => '',
            'peak_port_bps' => 0.0,
            'peak_bps'      => 0.0,
            'peak_bps_port' => '',
            'peak_bps_pct'  => null,
        ];
        try {
            if (Schema::hasTable('ports')) {
                $q = DB::table('ports')->where('device_id', $id);
                if (Schema::hasColumn('ports', 'deleted')) {
                    $q->where('deleted', 0);
                }
                if (Schema::hasColumn('ports', 'disabled')) {
                    $q->where('disabled', 0);
                }
                if (Schema::hasColumn('ports', 'ignore')) {
                    $q->where('ignore', 0);
                }
                foreach ($q->get() as $p) {
                    $res['total']++;
                    $up = strtolower((string) ($p->ifOperStatus ?? '')) === 'up';
                    if ($up) {
                        $res['up']++;
                    }
                    if ((float) ($p->ifInErrors_delta ?? 0) > 0 || (float) ($p->ifOutErrors_delta ?? 0) > 0) {
                        $res['err_count']++;
                    }
                    if (! $up) {
                        continue;
                    }
                    $pName = (string) ($p->ifName ?: $p->ifDescr ?: '');
                    if ($pName !== '' && preg_match('/^(lo\d*|loopback|vl(an)?\d+|bvi|irb|null|tun(nel)?|tap|veth|docker|br-|virbr|sit|gre|svi|unrouted)/i', $pName)) {
                        continue;
                    }
                    $bps = max(0.0, (float) ($p->ifInOctets_rate ?? 0) * 8.0, (float) ($p->ifOutOctets_rate ?? 0) * 8.0);
                    $spd = (float) ($p->ifSpeed ?? 0);
                    $pct = null;
                    if ($spd > 0) {
                        $rawPct = ($bps / $spd) * 100.0;
                        if ($rawPct > InfraReportService::MAX_VALID_PORT_UTIL_PCT) {
                            continue;
                        }
                        $pct = round($rawPct, 1);
                        if ($pct >= $satThreshold) {
                            $res['sat_count']++;
                        }
                        if ($pct > $res['peak_pct'] || ($pct === $res['peak_pct'] && $bps > $res['peak_port_bps'])) {
                            $res['peak_pct']      = $pct;
                            $res['peak_port']     = $pName;
                            $res['peak_port_bps'] = $bps;
                        }
                    }
                    if ($bps > $res['peak_bps']) {
                        $res['peak_bps']      = $bps;
                        $res['peak_bps_port'] = $pName;
                        $res['peak_bps_pct']  = $pct;
                    }
                }
            }
        } catch (\Throwable) {
        }

        return $res;
    }

    private function queryRoutingStats(int $id): array
    {
        $res = ['bgp_total' => 0, 'bgp_est' => 0, 'bgp_down' => 0, 'ospf_nbrs' => 0];
        try {
            if (Schema::hasTable('bgpPeers')) {
                foreach (DB::table('bgpPeers')->where('device_id', $id)->get() as $b) {
                    if (in_array(strtolower((string) ($b->bgpPeerAdminStatus ?? 'start')), ['stop', 'halted', '0'], true)) continue;
                    $res['bgp_total']++;
                    if (strtolower((string) ($b->bgpPeerState ?? '')) === 'established') $res['bgp_est']++;
                    else $res['bgp_down']++;
                }
            }
            if (Schema::hasTable('ospf_nbrs')) $res['ospf_nbrs'] = (int) DB::table('ospf_nbrs')->where('device_id', $id)->count();
        } catch (\Throwable) {
        }
        return $res;
    }

    private function queryWirelessStats(int $id): array
    {
        $res = ['has_wifi' => false, 'ap_count' => null, 'clients' => null];
        try {
            if (Schema::hasTable('wireless_sensors')) {
                $q = DB::table('wireless_sensors')->where('device_id', $id);
                if (Schema::hasColumn('wireless_sensors', 'sensor_deleted')) $q->where('sensor_deleted', 0);
                foreach ($q->select('sensor_class', DB::raw('SUM(sensor_current) as total_val'))->groupBy('sensor_class')->get() as $r) {
                    $res['has_wifi'] = true;
                    $cls = strtolower((string) ($r->sensor_class ?? ''));
                    if (in_array($cls, ['ap-count', 'aps'], true)) $res['ap_count'] = (float) $r->total_val;
                    elseif ($cls === 'clients') $res['clients'] = (float) $r->total_val;
                }
            }
        } catch (\Throwable) {
        }
        return $res;
    }

    private function queryPowerSensorStats(int $id): array
    {
        $res = ['watts' => null, 'load_pct' => null, 'runtime_min' => null, 'charge_pct' => null, 'voltage_in' => null, 'temp_max' => null];
        try {
            if (Schema::hasTable('sensors')) {
                $q = DB::table('sensors')->where('device_id', $id);
                if (Schema::hasColumn('sensors', 'sensor_deleted')) $q->where('sensor_deleted', 0);
                foreach ($q->whereIn('sensor_class', ['power', 'load', 'runtime', 'charge', 'voltage', 'temperature'])->get() as $r) {
                    $cls = strtolower((string) ($r->sensor_class ?? ''));
                    $val = (float) ($r->sensor_current ?? 0);
                    $dsc = strtolower((string) ($r->sensor_descr ?? ''));
                    if ($cls === 'power' && ($res['watts'] === null || $val > $res['watts'])) $res['watts'] = $val;
                    elseif ($cls === 'load' && ($res['load_pct'] === null || $val > $res['load_pct'])) $res['load_pct'] = $val;
                    elseif ($cls === 'runtime' && $val > 0 && ($res['runtime_min'] === null || $val < $res['runtime_min'])) $res['runtime_min'] = $val;
                    elseif ($cls === 'charge' && ($res['charge_pct'] === null || $val < $res['charge_pct'])) $res['charge_pct'] = $val;
                    elseif ($cls === 'voltage' && ($res['voltage_in'] === null || str_contains($dsc, 'in'))) $res['voltage_in'] = $val;
                    elseif ($cls === 'temperature' && ($res['temp_max'] === null || $val > $res['temp_max'])) $res['temp_max'] = $val;
                }
            }
        } catch (\Throwable) {
        }
        return $res;
    }

    private function queryDeviceSensorAlerts(int $id): array
    {
        $alerts = [];
        try {
            if (! Schema::hasTable('sensors')) return [];
            if (Schema::hasTable('sensors_to_state_indexes') && Schema::hasTable('state_translations')) {
                $sq = DB::table('sensors as s')
                    ->join('sensors_to_state_indexes as ssi', 's.sensor_id', '=', 'ssi.sensor_id')
                    ->join('state_translations as st', fn ($j) => $j->on('ssi.state_index_id', '=', 'st.state_index_id')->on('s.sensor_current', '=', 'st.state_value'))
                    ->where('s.device_id', $id)->where('s.sensor_class', 'state')->whereIn('st.state_generic_value', [1, 2]);
                if (Schema::hasColumn('sensors', 'sensor_deleted')) $sq->where('s.sensor_deleted', 0);
                if (Schema::hasColumn('sensors', 'sensor_alert')) $sq->where('s.sensor_alert', 1);
                foreach ($sq->select('s.sensor_descr', 'st.state_descr', 'st.state_generic_value')->limit(6)->get() as $r) {
                    $alerts[] = (((int) $r->state_generic_value === 2) ? 'CRIT' : 'WARN') . ": {$r->sensor_descr} ({$r->state_descr})";
                }
            }
            $nq = DB::table('sensors')->where('device_id', $id)->whereIn('sensor_class', ['dbm', 'temperature']);
            if (Schema::hasColumn('sensors', 'sensor_deleted')) $nq->where('sensor_deleted', 0);
            if (Schema::hasColumn('sensors', 'sensor_alert')) $nq->where('sensor_alert', 1);
            foreach ($nq->get() as $r) {
                $cur = (float) ($r->sensor_current ?? 0);
                $lowLim = isset($r->sensor_limit_low) ? (float) $r->sensor_limit_low : -25.0;
                if ($r->sensor_class === 'dbm' && $cur < $lowLim && $cur > -39.5) $alerts[] = "Optical: {$r->sensor_descr} (" . round($cur, 2) . ' dBm)';
                elseif ($r->sensor_class === 'temperature' && (float) ($r->sensor_limit ?? 0) > 0 && $cur >= (float) $r->sensor_limit) $alerts[] = "Thermal: {$r->sensor_descr} (" . round($cur, 1) . '°C)';
            }
        } catch (\Throwable) {
        }
        return $alerts;
    }

    private function queryDeviceApps(int $id): array
    {
        try {
            return Schema::hasTable('applications')
                ? DB::table('applications')->where('device_id', $id)->pluck('app_type')->filter()->unique()->values()->all()
                : [];
        } catch (\Throwable) {
            return [];
        }
    }

    private function formatBits(float $bps): string
    {
        if ($bps >= 1_000_000_000) return number_format($bps / 1_000_000_000, 2) . ' Gbps';
        if ($bps >= 1_000_000) return number_format($bps / 1_000_000, 1) . ' Mbps';
        if ($bps >= 1_000) return number_format($bps / 1_000, 1) . ' Kbps';
        return round($bps) . ' bps';
    }

    private function formatDuration(int $sec): string
    {
        if ($sec <= 0) return '0m';
        $d = intdiv($sec, 86400);
        $h = intdiv($sec % 86400, 3600);
        $m = intdiv($sec % 3600, 60);
        return $d > 0 ? "{$d}d {$h}h" : ($h > 0 ? "{$h}h {$m}m" : "{$m}m");
    }
}
