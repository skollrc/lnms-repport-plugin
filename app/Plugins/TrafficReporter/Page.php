<?php

namespace App\Plugins\TrafficReporter;

use App\Plugins\Hooks\PageHook;
use App\Plugins\TrafficReporter\Services\ArchiveService;
use App\Plugins\TrafficReporter\Services\AvailabilityService;
use App\Plugins\TrafficReporter\Services\InfraReportService;
use App\Plugins\TrafficReporter\Services\ReportGeneratorService;
use App\Plugins\TrafficReporter\Services\TaskStore;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class Page extends PageHook
{
    public function authorize(Authenticatable $user): bool
    {
        if (method_exists($user, 'hasGlobalAdmin')) {
            return (bool) $user->hasGlobalAdmin();
        }
        if (method_exists($user, 'isAdmin')) {
            return (bool) $user->isAdmin();
        }
        if (method_exists($user, 'hasRole')) {
            return (bool) $user->hasRole('admin');
        }
        return true;
    }

    public function data(array $settings = []): array
    {
        $store        = new TaskStore();
        $availability = new AvailabilityService();
        $archives     = new ArchiveService($store->getBaseDir());

        $action = (string) request()->input('action', '');

        // Direct AJAX / HTML Stream Endpoints (never throw HttpResponseException)
        if ($action === 'search_ports') {
            $this->handleAjaxPortSearch((string) request()->query('q', ''));
        }
        if ($action === 'search_devices') {
            $this->handleAjaxDeviceSearch((string) request()->query('q', ''));
        }
        if ($action === 'device_graphs') {
            $this->handleAjaxDeviceGraphs((int) request()->query('device_id', 0));
        }
        if ($action === 'preview') {
            $this->handlePreview((string) request()->query('task_id', ''), $store, $availability, $archives);
        }
        if ($action === 'view_archive') {
            $this->handleViewArchive((string) request()->query('archive_id', ''), $archives);
        }
        if ($action === 'test_send' && request()->query('ajax') === '1') {
            $this->handleTestSendAjax((string) request()->query('task_id', ''), $store, $availability, $archives);
        }

        $flashSuccess = null;
        $flashError   = null;
        $activeTab    = (string) request()->input('tab', 'tasks');
        $editTaskId   = (string) request()->input('task_id', '');

        if ($action !== '') {
            try {
                if (! hash_equals((string) session()->token(), (string) request()->input('_token', ''))) {
                    throw new \RuntimeException('Invalid or expired security token. Please reload and retry.');
                }
                if ($action === 'save_global_config') {
                    $store->saveGlobalConfig(request()->all());
                    $flashSuccess = 'Global API & Mail settings saved successfully.';
                    $activeTab    = 'settings';
                } elseif ($action === 'create_task') {
                    $newId   = preg_replace('/[^a-zA-Z0-9_-]/', '', strtolower(trim((string) request()->input('new_task_id', ''))));
                    $newName = trim((string) request()->input('new_task_name', ''));
                    $tpl     = (string) request()->input('new_task_template', 'daily');
                    if ($newId === '' || ! $store->isValidTaskId($newId)) {
                        $flashError = 'Invalid Task ID (use letters, numbers, - or _).';
                    } elseif ($store->createTask($newId, $newName ?: $newId, $tpl)) {
                        $flashSuccess = "Task [{$newId}] created using the [{$tpl}] template.";
                        $activeTab    = 'edit';
                        $editTaskId   = $newId;
                    } else {
                        $flashError = "Task ID [{$newId}] already exists.";
                    }
                } elseif ($action === 'clone_task') {
                    $srcId   = (string) request()->input('source_task_id', '');
                    $newId   = preg_replace('/[^a-zA-Z0-9_-]/', '', strtolower(trim((string) request()->input('new_task_id', ''))));
                    $newName = trim((string) request()->input('new_task_name', ''));
                    if ($store->cloneTask($srcId, $newId, $newName)) {
                        $flashSuccess = "Task [{$srcId}] cloned to [{$newId}].";
                        $activeTab    = 'edit';
                        $editTaskId   = $newId;
                    } else {
                        $flashError = 'Unable to clone task (check source and destination Task IDs).';
                    }
                } elseif ($action === 'delete_task') {
                    $delId = (string) request()->input('task_id', '');
                    if ($store->deleteTask($delId)) {
                        $flashSuccess = "Task [{$delId}] deleted.";
                    } else {
                        $flashError = "Unable to delete task [{$delId}].";
                    }
                    $activeTab = 'tasks';
                } elseif ($action === 'apply_template') {
                    $task = $store->getTask($editTaskId);
                    $tpl  = (string) request()->input('template', 'daily');
                    if ($task !== null) {
                        $updated = $store->applyTemplateValues($task, $tpl);
                        $store->saveTask($editTaskId, $updated);
                        $flashSuccess = "Applied [{$tpl}] frequency template to [{$editTaskId}].";
                        $activeTab    = 'edit';
                    } else {
                        $flashError = 'Task not found.';
                    }
                } elseif ($action === 'save_task_settings') {
                    $task = $store->getTask($editTaskId);
                    if ($task === null) {
                        $flashError = 'Task not found.';
                    } else {
                        $preset   = (string) request()->input('cron_preset', 'daily');
                        $cronTime = (string) request()->input('cron_time', '08:00');
                        $cronDay  = (string) request()->input('cron_day', '1');
                        $cronExpr = $preset === 'custom'
                            ? trim((string) request()->input('cron_expression', '0 8 * * *'))
                            : $this->buildPresetCron($preset, $cronTime, $cronDay);

                        if (! $store->validateCronExpression($cronExpr)) {
                            throw new \InvalidArgumentException("Invalid cron expression: {$cronExpr}");
                        }

                        $task['name']                    = trim((string) request()->input('name', $task['name'])) ?: $task['id'];
                        $task['frequency_profile']       = (string) request()->input('frequency_profile', $preset);
                        $task['subject']                 = trim((string) request()->input('subject', $task['subject']));
                        $task['receiver_email']          = trim((string) request()->input('receiver_email', ''));
                        $task['from_time']               = (string) request()->input('from_time', '-24h');
                        $task['to_time']                 = (string) request()->input('to_time', 'now');
                        $task['img_width']               = (int) request()->input('img_width', 900);
                        $task['img_height']              = (int) request()->input('img_height', 225);
                        $task['layout_columns']          = (int) request()->input('layout_columns', 1);
                        $task['archive_on_run']          = request()->boolean('archive_on_run');
                        $task['include_kpi_banner']      = request()->boolean('include_kpi_banner');

                        $task['exclude_regex']           = trim((string) request()->input('exclude_regex', ''));
                        $task['exclude_stale_days']      = (int) request()->input('exclude_stale_days', 30);
                        $task['strip_domain']            = trim((string) request()->input('strip_domain', ''));

                        $task['include_sla']             = request()->boolean('include_sla');
                        $task['sla_window']              = (string) request()->input('sla_window', '30d');
                        $task['sla_worst_limit']         = (int) request()->input('sla_worst_limit', 15);

                        $task['include_device_summary']  = request()->boolean('include_device_summary');
                        $task['include_reboots_24h']     = request()->boolean('include_reboots_24h');

                        $task['include_port_errors']     = request()->boolean('include_port_errors');
                        $task['port_errors_limit']       = (int) request()->input('port_errors_limit', 15);
                        $task['include_port_saturation'] = request()->boolean('include_port_saturation');
                        $task['port_sat_threshold']      = (int) request()->input('port_sat_threshold', 70);
                        $task['port_sat_limit']          = (int) request()->input('port_sat_limit', 15);

                        $task['include_routing']         = request()->boolean('include_routing');
                        $task['routing_mode']            = (string) request()->input('routing_mode', 'exceptions');

                        $task['include_security_wifi']   = request()->boolean('include_security_wifi');

                        $task['include_system_health']   = request()->boolean('include_system_health');
                        $task['cpu_warn_pct']            = (int) request()->input('cpu_warn_pct', 85);
                        $task['mem_warn_pct']            = (int) request()->input('mem_warn_pct', 90);
                        $task['disk_warn_pct']           = (int) request()->input('disk_warn_pct', 85);

                        $task['include_power_ups']       = request()->boolean('include_power_ups');
                        $task['power_mode']              = (string) request()->input('power_mode', 'exceptions');

                        $task['cron_enabled']            = request()->boolean('cron_enabled');
                        $task['cron_preset']             = $preset;
                        $task['cron_time']               = $cronTime;
                        $task['cron_day']                = $cronDay;
                        $task['cron_expression']         = $cronExpr;

                        $store->saveTask($editTaskId, $task);
                        $flashSuccess = "Task [{$editTaskId}] settings saved.";
                        $activeTab    = 'edit';
                    }
                } elseif ($action === 'add_port_to_task') {
                    $task   = $store->getTask($editTaskId);
                    $portId = (int) request()->input('port_id', 0);
                    if ($task !== null && $portId > 0) {
                        $task['ports'][] = [
                            'id'         => $portId,
                            'desc1'      => trim((string) request()->input('desc1', "Port {$portId}")) ?: "Port {$portId}",
                            'desc2'      => trim((string) request()->input('desc2', '')),
                            'graph_type' => (string) request()->input('graph_type', 'port_bits'),
                        ];
                        $store->saveTask($editTaskId, $task);
                        $flashSuccess = "Port #{$portId} added to task.";
                        $activeTab    = 'edit';
                    }
                } elseif ($action === 'delete_port_from_task') {
                    $task = $store->getTask($editTaskId);
                    $idx  = (int) request()->input('port_index', -1);
                    if ($task !== null && isset($task['ports'][$idx])) {
                        array_splice($task['ports'], $idx, 1);
                        $store->saveTask($editTaskId, $task);
                        $flashSuccess = 'Port removed from task.';
                        $activeTab    = 'edit';
                    }
                } elseif ($action === 'update_port_in_task') {
                    $task = $store->getTask($editTaskId);
                    $idx  = (int) request()->input('port_index', -1);
                    if ($task !== null && isset($task['ports'][$idx])) {
                        $task['ports'][$idx]['desc1']      = trim((string) request()->input('desc1', $task['ports'][$idx]['desc1'] ?? ''));
                        $task['ports'][$idx]['desc2']      = trim((string) request()->input('desc2', $task['ports'][$idx]['desc2'] ?? ''));
                        $task['ports'][$idx]['graph_type'] = (string) request()->input('graph_type', $task['ports'][$idx]['graph_type'] ?? 'port_bits');
                        $store->saveTask($editTaskId, $task);
                        $flashSuccess = 'Port updated.';
                        $activeTab    = 'edit';
                    }
                } elseif ($action === 'move_port_in_task') {
                    $task = $store->getTask($editTaskId);
                    $idx  = (int) request()->input('port_index', -1);
                    $dir  = (string) request()->input('direction', 'up');
                    $swap = $dir === 'down' ? $idx + 1 : $idx - 1;
                    if ($task !== null && isset($task['ports'][$idx], $task['ports'][$swap])) {
                        $tmp                  = $task['ports'][$idx];
                        $task['ports'][$idx]  = $task['ports'][$swap];
                        $task['ports'][$swap] = $tmp;
                        $store->saveTask($editTaskId, $task);
                        $activeTab = 'edit';
                    }
                } elseif ($action === 'add_graph_to_task') {
                    $task     = $store->getTask($editTaskId);
                    $deviceId = (int) request()->input('device_id', 0);
                    $hostname = trim((string) request()->input('hostname', ''));
                    $graph    = trim((string) request()->input('graph', ''));
                    $label    = trim((string) request()->input('label', ''));
                    if ($task !== null && ($deviceId > 0 || $hostname !== '') && $graph !== '') {
                        $task['pinned_graphs'][] = [
                            'device_id' => $deviceId,
                            'hostname'  => $hostname,
                            'graph'     => $graph,
                            'label'     => $label ?: (($hostname ?: "Device {$deviceId}") . " — {$graph}"),
                        ];
                        $store->saveTask($editTaskId, $task);
                        $flashSuccess = "Pinned graph [{$graph}] added.";
                        $activeTab    = 'edit';
                    }
                } elseif ($action === 'delete_graph_from_task') {
                    $task = $store->getTask($editTaskId);
                    $idx  = (int) request()->input('graph_index', -1);
                    if ($task !== null && isset($task['pinned_graphs'][$idx])) {
                        array_splice($task['pinned_graphs'], $idx, 1);
                        $store->saveTask($editTaskId, $task);
                        $flashSuccess = 'Pinned graph removed.';
                        $activeTab    = 'edit';
                    }
                } elseif ($action === 'move_graph_in_task') {
                    $task = $store->getTask($editTaskId);
                    $idx  = (int) request()->input('graph_index', -1);
                    $dir  = (string) request()->input('direction', 'up');
                    $swap = $dir === 'down' ? $idx + 1 : $idx - 1;
                    if ($task !== null && isset($task['pinned_graphs'][$idx], $task['pinned_graphs'][$swap])) {
                        $tmp                          = $task['pinned_graphs'][$idx];
                        $task['pinned_graphs'][$idx]  = $task['pinned_graphs'][$swap];
                        $task['pinned_graphs'][$swap] = $tmp;
                        $store->saveTask($editTaskId, $task);
                        $activeTab = 'edit';
                    }
                } elseif ($action === 'run_archive_now') {
                    $task = $store->getTask($editTaskId);
                    if ($task !== null) {
                        $gen = new ReportGeneratorService($store->getGlobalConfig(), $availability, new InfraReportService(), $archives);
                        $res = $gen->generateAndSend($task, false, true);
                        $store->appendLog('[MANUAL ARCHIVE] Task [' . $editTaskId . ']: ' . ($res['message'] ?? ''));
                        if (! empty($res['success'])) {
                            $flashSuccess = $res['message'];
                            $activeTab    = 'reports';
                        } else {
                            $flashError = $res['message'] ?? 'Archive failed.';
                        }
                    }
                } elseif ($action === 'test_send') {
                    $task = $store->getTask($editTaskId);
                    if ($task !== null) {
                        $gen = new ReportGeneratorService($store->getGlobalConfig(), $availability, new InfraReportService(), $archives);
                        $res = $gen->generateAndSend($task, false, false);
                        $store->appendLog('[MANUAL SEND] Task [' . $editTaskId . ']: ' . ($res['message'] ?? ''));
                        if (! empty($res['success'])) {
                            $flashSuccess = $res['message'];
                        } else {
                            $flashError = $res['message'] ?? 'Send failed.';
                        }
                    }
                } elseif ($action === 'delete_archive') {
                    $archId = (string) request()->input('archive_id', '');
                    if ($archives->deleteSnapshot($archId)) {
                        $flashSuccess = "Archived report [{$archId}] deleted.";
                    } else {
                        $flashError = 'Unable to delete archived report.';
                    }
                    $activeTab = 'reports';
                } elseif ($action === 'resend_archive') {
                    $archId   = (string) request()->input('archive_id', '');
                    $receiver = trim((string) request()->input('receiver_email', ''));
                    $meta     = $archives->getSnapshotMeta($archId);
                    $html     = $archives->getSnapshotHtml($archId);
                    if ($meta && $html !== null) {
                        $target = $receiver !== '' ? $receiver : (string) ($meta['recipients'] ?? '');
                        $gen    = new ReportGeneratorService($store->getGlobalConfig(), $availability, new InfraReportService(), $archives);
                        $res    = $gen->resendArchivedHtml($target, '[Resent] ' . ($meta['subject'] ?? 'Report'), $html);
                        $store->appendLog('[RESEND ARCHIVE] ' . $archId . ': ' . ($res['message'] ?? ''));
                        if (! empty($res['success'])) {
                            $flashSuccess = $res['message'];
                        } else {
                            $flashError = $res['message'] ?? 'Resend failed.';
                        }
                    } else {
                        $flashError = 'Archive not found.';
                    }
                    $activeTab = 'reports';
                }
            } catch (\Throwable $e) {
                $flashError = $e->getMessage();
            }
        }

        $tasks       = $store->getTasks();
        $currentTask = ($editTaskId !== '' && isset($tasks[$editTaskId])) ? $tasks[$editTaskId] : null;
        if ($activeTab === 'edit' && $currentTask === null) {
            $activeTab = 'tasks';
        }

        // Report Center Archives
        $archiveFreq     = (string) request()->input('archive_freq', 'all');
        $archiveTask     = (string) request()->input('archive_task', 'all');
        $archiveList     = $archives->listSnapshots($archiveFreq, $archiveTask, 150);
        $selectedArchId  = (string) request()->input('selected_archive', '');
        $selectedArchive = null;
        if ($selectedArchId !== '') {
            $selectedArchive = $archives->getSnapshotMeta($selectedArchId);
        } elseif (! empty($archiveList)) {
            $selectedArchive = $archiveList[0];
        }

        // Live SLA (only computed when SLA tab is active)
        $slaFilters = [
            'type'               => trim((string) request()->input('sla_type', '')),
            'os'                 => trim((string) request()->input('sla_os', '')),
            'exclude_regex'      => trim((string) request()->input('sla_exclude_regex', '')),
            'exclude_stale_days' => max(0, (int) request()->input('sla_exclude_stale_days', 0)),
        ];
        $slaSummary = $activeTab === 'sla' ? $availability->getSummary($slaFilters) : null;

        return [
            'plugin_url'      => url('plugin/TrafficReporter'),
            'tab'             => $activeTab,
            'tasks'           => $tasks,
            'currentTask'     => $currentTask,
            'config'          => $store->getGlobalConfig(),
            'librenmsMail'    => $store->getLibreNmsMailSummary(),
            'logs'            => $store->getRecentLogs(120),
            'flashSuccess'    => $flashSuccess,
            'flashError'      => $flashError,
            'sla'             => $slaSummary,
            'slaFilters'      => $slaFilters,
            'archives'        => $archiveList,
            'selectedArchive' => $selectedArchive,
            'archiveFreq'     => $archiveFreq,
            'archiveTask'     => $archiveTask,
        ];
    }

    private function buildPresetCron(string $preset, string $time, string $day): string
    {
        $parts = explode(':', trim($time));
        $hour  = max(0, min(23, (int) ($parts[0] ?? 8)));
        $min   = max(0, min(59, (int) ($parts[1] ?? 0)));
        $dayN  = (int) $day;

        return match ($preset) {
            'weekly'    => "{$min} {$hour} * * " . max(0, min(6, $dayN)),
            'monthly'   => "{$min} {$hour} " . max(1, min(28, $dayN ?: 1)) . ' * *',
            'quarterly' => "{$min} {$hour} " . max(1, min(28, $dayN ?: 1)) . ' 1,4,7,10 *',
            default     => "{$min} {$hour} * * *",
        };
    }

    private function handlePreview(string $taskId, TaskStore $store, AvailabilityService $availability, ArchiveService $archives): void
    {
        $task = $store->getTask($taskId);
        if ($task === null) {
            $this->sendRawResponse('<h3>Task not found.</h3>', 404, 'text/html; charset=UTF-8');
        }
        $gen = new ReportGeneratorService($store->getGlobalConfig(), $availability, new InfraReportService(), $archives);
        $res = $gen->generateAndSend($task, true, false);
        if (! empty($res['success']) && isset($res['html'])) {
            $this->sendRawResponse((string) $res['html'], 200, 'text/html; charset=UTF-8');
        }
        $msg = htmlspecialchars((string) ($res['message'] ?? 'Preview generation failed.'), ENT_QUOTES, 'UTF-8');
        $this->sendRawResponse("<div style='font-family:sans-serif;padding:20px;color:#b91c1c;'><h3>Preview Error</h3><p>{$msg}</p></div>", 200, 'text/html; charset=UTF-8');
    }

    private function handleViewArchive(string $archiveId, ArchiveService $archives): void
    {
        $html = $archives->getSnapshotHtml($archiveId);
        if ($html === null) {
            $this->sendRawResponse('<p style="font-family:sans-serif;padding:20px;color:#64748b;">Archived report not found.</p>', 404, 'text/html; charset=UTF-8');
        }
        $this->sendRawResponse($html, 200, 'text/html; charset=UTF-8');
    }

    private function handleTestSendAjax(string $taskId, TaskStore $store, AvailabilityService $availability, ArchiveService $archives): void
    {
        $task = $store->getTask($taskId);
        if ($task === null) {
            $this->sendJsonResponse(['success' => false, 'message' => 'Task not found.'], 404);
        }
        $gen = new ReportGeneratorService($store->getGlobalConfig(), $availability, new InfraReportService(), $archives);
        $res = $gen->generateAndSend($task, false, false);
        $store->appendLog('[TEST SEND] Task [' . $taskId . ']: ' . ($res['message'] ?? ''));
        $this->sendJsonResponse($res, 200);
    }

    private function handleAjaxPortSearch(string $term): void
    {
        $term = trim($term);
        if (strlen($term) < 2) {
            $this->sendJsonResponse([]);
        }
        $like = '%' . $term . '%';
        try {
            $rows = DB::table('ports as p')
                ->join('devices as d', 'p.device_id', '=', 'd.device_id')
                ->where('p.deleted', 0)
                ->where('d.disabled', 0)
                ->where(function ($q) use ($like) {
                    $q->where('d.hostname', 'LIKE', $like)
                        ->orWhere('d.display', 'LIKE', $like)
                        ->orWhere('p.ifName', 'LIKE', $like)
                        ->orWhere('p.ifDescr', 'LIKE', $like)
                        ->orWhere('p.ifAlias', 'LIKE', $like);
                })
                ->select('p.port_id', 'd.hostname', 'd.display', 'p.ifName', 'p.ifDescr', 'p.ifAlias', 'p.ifSpeed')
                ->orderBy('d.hostname')
                ->limit(30)
                ->get();

            $out = [];
            foreach ($rows as $r) {
                $host = (string) ($r->display ?: $r->hostname);
                $ifn  = (string) ($r->ifName ?: $r->ifDescr);
                $out[] = [
                    'port_id' => (int) $r->port_id,
                    'host'    => $host,
                    'ifName'  => $ifn,
                    'ifAlias' => (string) ($r->ifAlias ?? ''),
                    'speed'   => (int) ($r->ifSpeed ?? 0),
                    'label'   => "{$host} — {$ifn}" . ($r->ifAlias ? " ({$r->ifAlias})" : ''),
                ];
            }
            $this->sendJsonResponse($out);
        } catch (\Throwable $e) {
            $this->sendJsonResponse(['error' => $e->getMessage()], 500);
        }
    }

    private function handleAjaxDeviceSearch(string $term): void
    {
        $term = trim($term);
        if (strlen($term) < 2) {
            $this->sendJsonResponse([]);
        }
        $like = '%' . $term . '%';
        try {
            $rows = DB::table('devices')
                ->where('disabled', 0)
                ->where('ignore', 0)
                ->where(function ($q) use ($like) {
                    $q->where('hostname', 'LIKE', $like)
                        ->orWhere('display', 'LIKE', $like)
                        ->orWhere('sysName', 'LIKE', $like)
                        ->orWhere('type', 'LIKE', $like)
                        ->orWhere('os', 'LIKE', $like);
                })
                ->select('device_id', 'hostname', 'display', 'type', 'os')
                ->orderBy('hostname')
                ->limit(25)
                ->get();

            $out = [];
            foreach ($rows as $r) {
                $host = (string) ($r->display ?: $r->hostname);
                $out[] = [
                    'device_id' => (int) $r->device_id,
                    'hostname'  => $host,
                    'type'      => (string) ($r->type ?: 'unknown'),
                    'os'        => (string) ($r->os ?: 'generic'),
                    'label'     => "{$host} [{$r->type} / {$r->os}]",
                ];
            }
            $this->sendJsonResponse($out);
        } catch (\Throwable $e) {
            $this->sendJsonResponse(['error' => $e->getMessage()], 500);
        }
    }

    private function handleAjaxDeviceGraphs(int $deviceId): void
    {
        if ($deviceId <= 0) {
            $this->sendJsonResponse([]);
        }
        $graphs = [];
        try {
            if (Schema::hasTable('ports') && DB::table('ports')->where('device_id', $deviceId)->where('deleted', 0)->exists()) {
                $graphs['device_bits'] = true;
            }
            if (Schema::hasTable('processors') && DB::table('processors')->where('device_id', $deviceId)->exists()) {
                $graphs['device_processor'] = true;
            }
            if (Schema::hasTable('mempools') && DB::table('mempools')->where('device_id', $deviceId)->exists()) {
                $graphs['device_mempool'] = true;
            }
            if (Schema::hasTable('storage') && DB::table('storage')->where('device_id', $deviceId)->exists()) {
                $graphs['device_storage'] = true;
            }
            if (Schema::hasTable('sensors')) {
                $q = DB::table('sensors')->where('device_id', $deviceId);
                if (Schema::hasColumn('sensors', 'sensor_deleted')) {
                    $q->where('sensor_deleted', 0);
                }
                foreach ($q->distinct()->pluck('sensor_class') as $cls) {
                    if ($cls) {
                        $graphs['device_' . $cls] = true;
                    }
                }
            }
            if (Schema::hasTable('wireless_sensors')) {
                $q = DB::table('wireless_sensors')->where('device_id', $deviceId);
                if (Schema::hasColumn('wireless_sensors', 'sensor_deleted')) {
                    $q->where('sensor_deleted', 0);
                }
                foreach ($q->distinct()->pluck('sensor_class') as $cls) {
                    if ($cls) {
                        $graphs['device_wireless_' . $cls] = true;
                    }
                }
            }
            if (Schema::hasTable('device_graphs')) {
                foreach (DB::table('device_graphs')->where('device_id', $deviceId)->pluck('graph') as $g) {
                    if ($g) {
                        $key = str_starts_with((string) $g, 'device_') ? (string) $g : 'device_' . $g;
                        $graphs[$key] = true;
                    }
                }
            }
        } catch (\Throwable) {
        }

        $list = array_keys($graphs);
        sort($list);
        $this->sendJsonResponse($list);
    }

    private function sendJsonResponse(array $payload, int $status = 200): void
    {
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        response()->json($payload, $status)->send();
        exit;
    }

    private function sendRawResponse(string $body, int $status = 200, string $contentType = 'text/html; charset=UTF-8'): void
    {
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        response($body, $status, ['Content-Type' => $contentType])->send();
        exit;
    }
}
