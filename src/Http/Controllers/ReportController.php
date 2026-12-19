<?php

namespace Skollrc\LnmsRepportPlugin\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use Illuminate\Contracts\View\View;
use Skollrc\LnmsRepportPlugin\Services\ArchiveService;
use Skollrc\LnmsRepportPlugin\Services\CriticalAssetService;
use Skollrc\LnmsRepportPlugin\Services\PdfReportService;
use Skollrc\LnmsRepportPlugin\Services\AvailabilityService;
use Skollrc\LnmsRepportPlugin\Services\InfraReportService;
use Skollrc\LnmsRepportPlugin\Services\ReportGeneratorService;
use Skollrc\LnmsRepportPlugin\Services\TaskStore;

class ReportController extends Controller
{
    private function ensureAdmin(): void
    {
        $user = Auth::user();
        if (! $user) {
            abort(403);
        }
        if (Gate::allows('admin')) {
            return;
        }
        if (method_exists($user, 'hasGlobalAdmin') && $user->hasGlobalAdmin()) {
            return;
        }
        if (method_exists($user, 'isAdmin') && $user->isAdmin()) {
            return;
        }
        if (method_exists($user, 'hasRole') && $user->hasRole('admin')) {
            return;
        }

        abort(403, 'Admin privileges required.');
    }

    public function index(Request $request): View|Response|JsonResponse
    {
        $this->ensureAdmin();

        $store        = new TaskStore();
        $availability = new AvailabilityService();
        $archives     = new ArchiveService($store->getBaseDir());

        $action = (string) $request->query('action', '');
        if ($action === 'search_ports') {
            return $this->searchPorts((string) $request->query('q', ''));
        }
        if ($action === 'search_devices') {
            return $this->searchDevices((string) $request->query('q', ''));
        }
        if ($action === 'device_graphs') {
            return $this->deviceGraphs((int) $request->query('device_id', '0'));
        }
        if ($action === 'preview') {
            return $this->preview((string) $request->query('task_id', ''), $store, $availability, $archives);
        }
        if ($action === 'view_archive') {
            return $this->viewArchive((string) $request->query('archive_id', ''), $archives);
        }
        if ($action === 'download_pdf') {
            return $this->downloadPdf((string) $request->query('task_id', ''), $request->boolean('dl'), $store, $availability, $archives);
        }
        if ($action === 'download_archive_pdf') {
            return $this->downloadArchivePdf((string) $request->query('archive_id', ''), $request->boolean('dl'), $archives);
        }
        if ($action === 'test_send' && $request->query('ajax') === '1') {
            return $this->testSendAjax((string) $request->query('task_id', ''), $store, $availability, $archives);
        }

        $activeTab  = (string) $request->query('tab', 'tasks');
        $editTaskId = (string) $request->query('task_id', '');

        $tasks       = $store->getTasks();
        $currentTask = ($editTaskId !== '' && isset($tasks[$editTaskId])) ? $tasks[$editTaskId] : null;
        if ($activeTab === 'edit' && $currentTask === null) {
            $activeTab = 'tasks';
        }

        $archiveFreq     = (string) $request->query('archive_freq', 'all');
        $archiveTask     = (string) $request->query('archive_task', 'all');
        $archiveList     = $archives->listSnapshots($archiveFreq, $archiveTask, 150);
        $selectedArchId  = (string) $request->query('selected_archive', '');
        $selectedArchive = $selectedArchId !== ''
            ? $archives->getSnapshotMeta($selectedArchId)
            : ($archiveList[0] ?? null);

        $slaFilters = [
            'type'               => trim((string) $request->query('sla_type', '')),
            'os'                 => trim((string) $request->query('sla_os', '')),
            'exclude_regex'      => trim((string) $request->query('sla_exclude_regex', '')),
            'exclude_stale_days' => max(0, (int) $request->query('sla_exclude_stale_days', '0')),
        ];
        $slaSummary = $activeTab === 'sla' ? $availability->getSummary($slaFilters) : null;

        return view('lnms-repport-plugin::wrapper', [
            'plugin_url'      => route('lnms-repport-plugin.index'),
            'action_url'      => route('lnms-repport-plugin.action'),
            'tab'             => $activeTab,
            'tasks'           => $tasks,
            'currentTask'     => $currentTask,
            'config'          => $store->getGlobalConfig(),
            'librenmsMail'    => $store->getLibreNmsMailSummary(),
            'logs'            => $store->getRecentLogs(120),
            'flashSuccess'    => session('flashSuccess'),
            'flashError'      => session('flashError'),
            'sla'             => $slaSummary,
            'slaFilters'      => $slaFilters,
            'archives'        => $archiveList,
            'selectedArchive' => $selectedArchive,
            'archiveFreq'     => $archiveFreq,
            'archiveTask'     => $archiveTask,
        ]);
    }

    public function handleAction(Request $request): RedirectResponse
    {
        $this->ensureAdmin();

        $store        = new TaskStore();
        $availability = new AvailabilityService();
        $archives     = new ArchiveService($store->getBaseDir());

        $action       = (string) $request->input('action', '');
        $activeTab    = (string) $request->input('tab', 'tasks');
        $editTaskId   = (string) $request->input('task_id', '');
        $flashSuccess = null;
        $flashError   = null;

        try {
            if ($action === 'save_global_config') {
                $store->saveGlobalConfig($request->all());
                $flashSuccess = 'Global API & Mail settings saved successfully.';
                $activeTab    = 'settings';
            } elseif ($action === 'create_task') {
                $newId   = preg_replace('/[^a-zA-Z0-9_-]/', '', strtolower(trim((string) $request->input('new_task_id', ''))));
                $newName = trim((string) $request->input('new_task_name', ''));
                $tpl     = (string) $request->input('new_task_template', 'daily');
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
                $srcId   = (string) $request->input('source_task_id', '');
                $newId   = preg_replace('/[^a-zA-Z0-9_-]/', '', strtolower(trim((string) $request->input('new_task_id', ''))));
                $newName = trim((string) $request->input('new_task_name', ''));
                if ($store->cloneTask($srcId, $newId, $newName)) {
                    $flashSuccess = "Task [{$srcId}] cloned to [{$newId}].";
                    $activeTab    = 'edit';
                    $editTaskId   = $newId;
                } else {
                    $flashError = 'Unable to clone task (check source and destination Task IDs).';
                }
            } elseif ($action === 'delete_task') {
                $delId = (string) $request->input('task_id', '');
                if ($store->deleteTask($delId)) {
                    $flashSuccess = "Task [{$delId}] deleted.";
                } else {
                    $flashError = "Unable to delete task [{$delId}].";
                }
                $activeTab  = 'tasks';
                $editTaskId = '';
            } elseif ($action === 'apply_template') {
                $task = $store->getTask($editTaskId);
                $tpl  = (string) $request->input('template', 'daily');
                if ($task !== null) {
                    $store->saveTask($editTaskId, $store->applyTemplateValues($task, $tpl));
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
                    $preset   = (string) $request->input('cron_preset', 'daily');
                    $cronTime = (string) $request->input('cron_time', '08:00');
                    $cronDay  = (string) $request->input('cron_day', '1');
                    $cronExpr = $preset === 'custom'
                        ? trim((string) $request->input('cron_expression', '0 8 * * *'))
                        : $this->buildPresetCron($preset, $cronTime, $cronDay);

                    if (! $store->validateCronExpression($cronExpr)) {
                        throw new \InvalidArgumentException("Invalid cron expression: {$cronExpr}");
                    }

                    $task['name']                    = trim((string) $request->input('name', $task['name'])) ?: $task['id'];
                    $task['frequency_profile']       = (string) $request->input('frequency_profile', $preset);
                    $task['subject']                 = trim((string) $request->input('subject', $task['subject']));
                    $task['receiver_email']          = trim((string) $request->input('receiver_email', ''));
                    $task['from_time']               = (string) $request->input('from_time', '-24h');
                    $task['to_time']                 = (string) $request->input('to_time', 'now');
                    $task['img_width']               = (int) $request->input('img_width', 900);
                    $task['img_height']              = (int) $request->input('img_height', 225);
                    $task['layout_columns']          = (int) $request->input('layout_columns', 1);
                    $task['report_format']           = (string) $request->input('report_format', 'pdf');
                    $task['append_date_subject']     = $request->boolean('append_date_subject');
                    $task['archive_on_run']          = $request->boolean('archive_on_run');
                    $task['include_kpi_banner']      = $request->boolean('include_kpi_banner');
                    $task['include_critical_assets'] = $request->boolean('include_critical_assets');
                    $task['exclude_regex']           = trim((string) $request->input('exclude_regex', ''));
                    $task['exclude_stale_days']      = (int) $request->input('exclude_stale_days', 30);
                    $task['strip_domain']            = trim((string) $request->input('strip_domain', ''));
                    $task['include_sla']             = $request->boolean('include_sla');
                    $task['sla_window']              = (string) $request->input('sla_window', '30d');
                    $task['sla_worst_limit']         = (int) $request->input('sla_worst_limit', 15);
                    $task['include_device_summary']  = $request->boolean('include_device_summary');
                    $task['include_reboots_24h']     = $request->boolean('include_reboots_24h');
                    $task['include_port_errors']     = $request->boolean('include_port_errors');
                    $task['port_errors_limit']       = (int) $request->input('port_errors_limit', 15);
                    $task['include_port_saturation'] = $request->boolean('include_port_saturation');
                    $task['port_sat_threshold']      = (int) $request->input('port_sat_threshold', 70);
                    $task['port_sat_limit']          = (int) $request->input('port_sat_limit', 15);
                    $task['include_routing']         = $request->boolean('include_routing');
                    $task['routing_mode']            = (string) $request->input('routing_mode', 'exceptions');
                    $task['include_security_wifi']   = $request->boolean('include_security_wifi');
                    $task['include_system_health']   = $request->boolean('include_system_health');
                    $task['cpu_warn_pct']            = (int) $request->input('cpu_warn_pct', 85);
                    $task['mem_warn_pct']            = (int) $request->input('mem_warn_pct', 90);
                    $task['disk_warn_pct']           = (int) $request->input('disk_warn_pct', 85);
                    $task['include_power_ups']       = $request->boolean('include_power_ups');
                    $task['power_mode']              = (string) $request->input('power_mode', 'exceptions');
                    $task['cron_enabled']            = $request->boolean('cron_enabled');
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
                $portId = (int) $request->input('port_id', 0);
                if ($task !== null && $portId > 0) {
                    $task['ports'][] = [
                        'id'         => $portId,
                        'desc1'      => trim((string) $request->input('desc1', "Port {$portId}")) ?: "Port {$portId}",
                        'desc2'      => trim((string) $request->input('desc2', '')),
                        'graph_type' => (string) $request->input('graph_type', 'port_bits'),
                    ];
                    $store->saveTask($editTaskId, $task);
                    $flashSuccess = "Port #{$portId} added to task.";
                    $activeTab    = 'edit';
                }
            } elseif ($action === 'delete_port_from_task') {
                $task = $store->getTask($editTaskId);
                $idx  = (int) $request->input('port_index', -1);
                if ($task !== null && isset($task['ports'][$idx])) {
                    array_splice($task['ports'], $idx, 1);
                    $store->saveTask($editTaskId, $task);
                    $flashSuccess = 'Port removed from task.';
                    $activeTab    = 'edit';
                }
            } elseif ($action === 'update_port_in_task') {
                $task = $store->getTask($editTaskId);
                $idx  = (int) $request->input('port_index', -1);
                if ($task !== null && isset($task['ports'][$idx])) {
                    $task['ports'][$idx]['desc1']      = trim((string) $request->input('desc1', $task['ports'][$idx]['desc1'] ?? ''));
                    $task['ports'][$idx]['desc2']      = trim((string) $request->input('desc2', $task['ports'][$idx]['desc2'] ?? ''));
                    $task['ports'][$idx]['graph_type'] = (string) $request->input('graph_type', $task['ports'][$idx]['graph_type'] ?? 'port_bits');
                    $store->saveTask($editTaskId, $task);
                    $flashSuccess = 'Port updated.';
                    $activeTab    = 'edit';
                }
            } elseif ($action === 'move_port_in_task') {
                $task = $store->getTask($editTaskId);
                $idx  = (int) $request->input('port_index', -1);
                $dir  = (string) $request->input('direction', 'up');
                $swap = $dir === 'down' ? $idx + 1 : $idx - 1;
                if ($task !== null && isset($task['ports'][$idx], $task['ports'][$swap])) {
                    [$task['ports'][$idx], $task['ports'][$swap]] = [$task['ports'][$swap], $task['ports'][$idx]];
                    $store->saveTask($editTaskId, $task);
                    $activeTab = 'edit';
                }
            } elseif ($action === 'add_critical_asset_to_task') {
                $task     = $store->getTask($editTaskId);
                $deviceId = (int) $request->input('device_id', 0);
                $hostname = trim((string) $request->input('hostname', ''));
                $role     = strtolower(trim((string) $request->input('role', 'auto')));
                $label    = trim((string) $request->input('label', ''));
                $maxG     = max(1, min(4, (int) $request->input('max_graphs', 2)));
                $graphs   = $request->input('graphs', []);
                if (! is_array($graphs)) {
                    $graphs = preg_split('/[\s,;]+/', trim((string) $graphs)) ?: [];
                }
                if ($task !== null && ($deviceId > 0 || $hostname !== '')) {
                    $task['critical_assets'] = is_array($task['critical_assets'] ?? null) ? $task['critical_assets'] : [];
                    $entry = [
                        'device_id'  => $deviceId,
                        'hostname'   => $hostname,
                        'role'       => $role,
                        'label'      => $label,
                        'max_graphs' => $maxG,
                        'graphs'     => array_values(array_filter(array_map('strval', $graphs))),
                    ];
                    $updated = false;
                    foreach ($task['critical_assets'] as $k => $existing) {
                        if (($deviceId > 0 && (int) ($existing['device_id'] ?? 0) === $deviceId)
                            || ($hostname !== '' && strcasecmp((string) ($existing['hostname'] ?? ''), $hostname) === 0)) {
                            $task['critical_assets'][$k] = $entry;
                            $updated = true;
                            break;
                        }
                    }
                    if (! $updated) {
                        $task['critical_assets'][] = $entry;
                    }
                    $task['include_critical_assets'] = true;
                    $store->saveTask($editTaskId, $task);
                    $flashSuccess = ($updated ? 'Updated' : 'Added') . ' critical asset [' . ($hostname ?: "Device #{$deviceId}") . '].';
                    $activeTab    = 'edit';
                }
            } elseif ($action === 'update_critical_asset_in_task') {
                $task = $store->getTask($editTaskId);
                $idx  = (int) $request->input('asset_index', -1);
                if ($task !== null && isset($task['critical_assets'][$idx])) {
                    $task['critical_assets'][$idx]['role']       = strtolower(trim((string) $request->input('role', 'auto')));
                    $task['critical_assets'][$idx]['label']      = trim((string) $request->input('label', ''));
                    $task['critical_assets'][$idx]['max_graphs'] = max(1, min(4, (int) $request->input('max_graphs', 2)));
                    if ($request->has('graphs_csv')) {
                        $rawCsv = trim((string) $request->input('graphs_csv', ''));
                        $task['critical_assets'][$idx]['graphs'] = $rawCsv !== ''
                            ? array_values(array_filter(preg_split('/[\s,;]+/', $rawCsv) ?: []))
                            : [];
                    }
                    $store->saveTask($editTaskId, $task);
                    $flashSuccess = 'Critical asset updated.';
                    $activeTab    = 'edit';
                }
            } elseif ($action === 'delete_critical_asset_from_task') {
                $task = $store->getTask($editTaskId);
                $idx  = (int) $request->input('asset_index', -1);
                if ($task !== null && isset($task['critical_assets'][$idx])) {
                    array_splice($task['critical_assets'], $idx, 1);
                    $store->saveTask($editTaskId, $task);
                    $flashSuccess = 'Critical asset removed.';
                    $activeTab    = 'edit';
                }
            } elseif ($action === 'move_critical_asset_in_task') {
                $task = $store->getTask($editTaskId);
                $idx  = (int) $request->input('asset_index', -1);
                $dir  = (string) $request->input('direction', 'up');
                $swap = $dir === 'down' ? $idx + 1 : $idx - 1;
                if ($task !== null && isset($task['critical_assets'][$idx], $task['critical_assets'][$swap])) {
                    [$task['critical_assets'][$idx], $task['critical_assets'][$swap]] = [$task['critical_assets'][$swap], $task['critical_assets'][$idx]];
                    $store->saveTask($editTaskId, $task);
                    $activeTab = 'edit';
                }
            } elseif ($action === 'add_graph_to_task') {
                $task     = $store->getTask($editTaskId);
                $deviceId = (int) $request->input('device_id', 0);
                $hostname = trim((string) $request->input('hostname', ''));
                $graph    = trim((string) $request->input('graph', ''));
                $label    = trim((string) $request->input('label', ''));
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
                $idx  = (int) $request->input('graph_index', -1);
                if ($task !== null && isset($task['pinned_graphs'][$idx])) {
                    array_splice($task['pinned_graphs'], $idx, 1);
                    $store->saveTask($editTaskId, $task);
                    $flashSuccess = 'Pinned graph removed.';
                    $activeTab    = 'edit';
                }
            } elseif ($action === 'move_graph_in_task') {
                $task = $store->getTask($editTaskId);
                $idx  = (int) $request->input('graph_index', -1);
                $dir  = (string) $request->input('direction', 'up');
                $swap = $dir === 'down' ? $idx + 1 : $idx - 1;
                if ($task !== null && isset($task['pinned_graphs'][$idx], $task['pinned_graphs'][$swap])) {
                    [$task['pinned_graphs'][$idx], $task['pinned_graphs'][$swap]] = [$task['pinned_graphs'][$swap], $task['pinned_graphs'][$idx]];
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
                $archId = (string) $request->input('archive_id', '');
                if ($archives->deleteSnapshot($archId)) {
                    $flashSuccess = "Archived report [{$archId}] deleted.";
                } else {
                    $flashError = 'Unable to delete archived report.';
                }
                $activeTab = 'reports';
            } elseif ($action === 'resend_archive') {
                $archId   = (string) $request->input('archive_id', '');
                $receiver = trim((string) $request->input('receiver_email', ''));
                $meta     = $archives->getSnapshotMeta($archId);
                $html     = $archives->getSnapshotHtml($archId);
                if ($meta && $html !== null) {
                    $target = $receiver !== '' ? $receiver : (string) ($meta['recipients'] ?? '');
                    $gen    = new ReportGeneratorService($store->getGlobalConfig(), $availability, new InfraReportService(), $archives);
                    $pdfBin = $archives->getSnapshotPdf($archId);
                    $res    = $gen->resendArchivedHtml($target, '[Resent] ' . ($meta['subject'] ?? 'Report'), $html, $pdfBin, 'LibreNMS_Report_' . $archId . '.pdf');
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
            } else {
                $flashError = 'Unknown action.';
            }
        } catch (\Throwable $e) {
            $flashError = $e->getMessage();
        }

        $params = ['tab' => $activeTab];
        if ($activeTab === 'edit' && $editTaskId !== '') {
            $params['task_id'] = $editTaskId;
        }

        $redirect = redirect()->route('lnms-repport-plugin.index', $params);
        if ($flashSuccess !== null) {
            $redirect->with('flashSuccess', $flashSuccess);
        }
        if ($flashError !== null) {
            $redirect->with('flashError', $flashError);
        }

        return $redirect;
    }

    private function preview(string $taskId, TaskStore $store, AvailabilityService $availability, ArchiveService $archives): Response
    {
        $task = $store->getTask($taskId);
        if ($task === null) {
            return response('<h3>Task not found.</h3>', 404, ['Content-Type' => 'text/html; charset=UTF-8']);
        }
        $gen = new ReportGeneratorService($store->getGlobalConfig(), $availability, new InfraReportService(), $archives);
        $res = $gen->generateAndSend($task, true, false);
        if (! empty($res['success']) && isset($res['html'])) {
            return response((string) $res['html'], 200, ['Content-Type' => 'text/html; charset=UTF-8']);
        }
        $msg = htmlspecialchars((string) ($res['message'] ?? 'Preview generation failed.'), ENT_QUOTES, 'UTF-8');
        return response("<div style='font-family:sans-serif;padding:20px;color:#b91c1c;'><h3>Preview Error</h3><p>{$msg}</p></div>", 200, ['Content-Type' => 'text/html; charset=UTF-8']);
    }

    private function viewArchive(string $archiveId, ArchiveService $archives): Response
    {
        $html = $archives->getSnapshotHtml($archiveId);
        if ($html === null) {
            return response('<p style="font-family:sans-serif;padding:20px;color:#64748b;">Archived report not found.</p>', 404, ['Content-Type' => 'text/html; charset=UTF-8']);
        }
        return response($html, 200, ['Content-Type' => 'text/html; charset=UTF-8']);
    }

    private function downloadPdf(string $taskId, bool $forceDownload, TaskStore $store, AvailabilityService $availability, ArchiveService $archives): Response
    {
        $task = $store->getTask($taskId);
        if ($task === null) {
            return response('<h3>Task not found.</h3>', 404, ['Content-Type' => 'text/html; charset=UTF-8']);
        }
        $gen = new ReportGeneratorService($store->getGlobalConfig(), $availability, new InfraReportService(), $archives);
        $res = $gen->generateAndSend($task, false, false, true);
        if (! empty($res['success']) && ! empty($res['pdf_bytes'])) {
            $fname = (string) ($res['pdf_filename'] ?? ('LibreNMS_Report_' . $taskId . '.pdf'));
            $disp  = ($forceDownload ? 'attachment' : 'inline') . '; filename="' . addslashes($fname) . '"';
            return response((string) $res['pdf_bytes'], 200, [
                'Content-Type'        => 'application/pdf',
                'Content-Disposition' => $disp,
                'Cache-Control'       => 'private, max-age=0, must-revalidate',
            ]);
        }
        $msg = htmlspecialchars((string) ($res['message'] ?? 'PDF generation failed.'), ENT_QUOTES, 'UTF-8');
        return response("<div style='font-family:sans-serif;padding:20px;color:#b91c1c;'><h3>PDF Error</h3><p>{$msg}</p></div>", 500, ['Content-Type' => 'text/html; charset=UTF-8']);
    }

    private function downloadArchivePdf(string $archiveId, bool $forceDownload, ArchiveService $archives): Response
    {
        $pdf = $archives->getSnapshotPdf($archiveId);
        if ($pdf === null) {
            $html = $archives->getSnapshotHtml($archiveId);
            if ($html !== null && class_exists(\Dompdf\Dompdf::class) && class_exists(\Dompdf\Options::class)) {
                try {
                    $opt = new \Dompdf\Options();
                    $opt->setIsRemoteEnabled(false);
                    $opt->setDefaultFont('DejaVu Sans');
                    $dom = new \Dompdf\Dompdf($opt);
                    $dom->loadHtml($html, 'UTF-8');
                    $dom->setPaper('A4', 'portrait');
                    $dom->render();
                    $pdf = (string) $dom->output();
                } catch (\Throwable) {
                    $pdf = null;
                }
            }
        }
        if ($pdf === null) {
            return response('<p style="font-family:sans-serif;padding:20px;color:#b91c1c;">Archived PDF report not available.</p>', 404, ['Content-Type' => 'text/html; charset=UTF-8']);
        }
        $fname = 'LibreNMS_Archive_' . preg_replace('/[^a-zA-Z0-9_-]/', '_', $archiveId) . '.pdf';
        $disp  = ($forceDownload ? 'attachment' : 'inline') . '; filename="' . $fname . '"';
        return response($pdf, 200, [
            'Content-Type'        => 'application/pdf',
            'Content-Disposition' => $disp,
        ]);
    }

    private function testSendAjax(string $taskId, TaskStore $store, AvailabilityService $availability, ArchiveService $archives): JsonResponse
    {
        $task = $store->getTask($taskId);
        if ($task === null) {
            return response()->json(['success' => false, 'message' => 'Task not found.'], 404);
        }
        $gen = new ReportGeneratorService($store->getGlobalConfig(), $availability, new InfraReportService(), $archives);
        $res = $gen->generateAndSend($task, false, false);
        $store->appendLog('[TEST SEND] Task [' . $taskId . ']: ' . ($res['message'] ?? ''));
        return response()->json($res, 200);
    }

    private function searchPorts(string $term): JsonResponse
    {
        $term = trim($term);
        if (strlen($term) < 2) {
            return response()->json([]);
        }
        $like = '%' . $term . '%';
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
            $host  = (string) ($r->display ?: $r->hostname);
            $ifn   = (string) ($r->ifName ?: $r->ifDescr);
            $out[] = [
                'port_id' => (int) $r->port_id,
                'host'    => $host,
                'ifName'  => $ifn,
                'ifAlias' => (string) ($r->ifAlias ?? ''),
                'speed'   => (int) ($r->ifSpeed ?? 0),
                'label'   => "{$host} — {$ifn}" . ($r->ifAlias ? " ({$r->ifAlias})" : ''),
            ];
        }
        return response()->json($out);
    }

    private function searchDevices(string $term): JsonResponse
    {
        $term = trim($term);
        if (strlen($term) < 2) {
            return response()->json([]);
        }
        $like = '%' . $term . '%';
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
            $host  = (string) ($r->display ?: $r->hostname);
            $out[] = [
                'device_id' => (int) $r->device_id,
                'hostname'  => $host,
                'type'      => (string) ($r->type ?: 'unknown'),
                'os'        => (string) ($r->os ?: 'generic'),
                'label'     => "{$host} [{$r->type} / {$r->os}]",
            ];
        }
        return response()->json($out);
    }

    private function deviceGraphs(int $deviceId): JsonResponse
    {
        if ($deviceId <= 0) {
            return response()->json([]);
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
        return response()->json($list);
    }

    private function buildPresetCron(string $preset, string $time, string $day): string
    {
        $parts = explode(':', trim($time));
        $hour  = max(0, min(23, (int) ($parts[0] !== '' ? $parts[0] : 8)));
        $min   = max(0, min(59, (int) ($parts[1] ?? 0)));
        $dayN  = (int) $day;

        return match ($preset) {
            'weekly'    => "{$min} {$hour} * * " . max(0, min(6, $dayN)),
            'monthly'   => "{$min} {$hour} " . max(1, min(28, $dayN ?: 1)) . ' * *',
            'quarterly' => "{$min} {$hour} " . max(1, min(28, $dayN ?: 1)) . ' 1,4,7,10 *',
            default     => "{$min} {$hour} * * *",
        };
    }
}
