<?php

namespace NetOps\TrafficReporter\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;
use NetOps\TrafficReporter\Services\AvailabilityService;
use NetOps\TrafficReporter\Services\ReportGeneratorService;
use NetOps\TrafficReporter\Services\TaskStore;
use NetOps\TrafficReporter\TrafficReporterServiceProvider;

class TrafficReporterController extends Controller
{
    public function index(Request $request, TaskStore $store, AvailabilityService $availability)
    {
        $activeTab = (string) $request->query('tab', 'reports');
        $currentTaskId = trim((string) $request->query('task_id', ''));

        $globalConfig = $store->getGlobalConfig();
        $safeGlobal = $globalConfig;
        $safeGlobal['has_api_token'] = ! empty($globalConfig['api_token']);
        $safeGlobal['has_smtp_password'] = ! empty($globalConfig['smtp_password']);
        $safeGlobal['api_token'] = '';
        $safeGlobal['smtp_password'] = '';

        $tasks = $store->getTasks();
        foreach ($tasks as $id => &$t) {
            $t['next_run'] = $store->getNextRunFormatted($t);
        }
        unset($t);

        $currentTask = null;
        if ($currentTaskId !== '' && isset($tasks[$currentTaskId])) {
            $currentTask = $tasks[$currentTaskId];
            $activeTab = 'task_detail';
        }

        $slaFilters = [
            'type' => (string) $request->query('sla_type', ''),
            'os'   => (string) $request->query('sla_os', ''),
        ];
        $slaSummary = $availability->getSummary($slaFilters);

        $runtimeUser = function_exists('posix_geteuid') && function_exists('posix_getpwuid')
            ? (posix_getpwuid(posix_geteuid())['name'] ?? get_current_user())
            : get_current_user();

        $diagnostics = [
            'current_user'     => $runtimeUser,
            'storage_dir'      => $store->getBaseDir(),
            'storage_writable' => is_writable($store->getTasksDir()),
            'phpmailer_loaded' => class_exists(\PHPMailer\PHPMailer\PHPMailer::class),
            'cron_lib_loaded'  => class_exists(\Cron\CronExpression::class),
        ];

        return view(TrafficReporterServiceProvider::PLUGIN_NAME . '::page', [
            'globalConfig'        => $safeGlobal,
            'librenmsMailSummary' => $store->getLibreNmsMailSummary(),
            'tasks'               => $tasks,
            'currentTask'         => $currentTask,
            'activeTab'           => $activeTab,
            'slaSummary'          => $slaSummary,
            'slaFilters'          => $slaFilters,
            'logs'                => $store->getRecentLogs(120),
            'diagnostics'         => $diagnostics,
        ]);
    }

    public function saveGlobalSettings(Request $request, TaskStore $store): RedirectResponse
    {
        try {
            $store->saveGlobalConfig($request->all());
            return redirect()
                ->route('traffic-reporter.index', ['tab' => 'global_settings'])
                ->with('tr_message', 'Global API and mail delivery settings saved.');
        } catch (\Throwable $e) {
            return redirect()
                ->route('traffic-reporter.index', ['tab' => 'global_settings'])
                ->with('tr_error', $e->getMessage());
        }
    }

    public function createTask(Request $request, TaskStore $store): RedirectResponse
    {
        $taskId = trim((string) $request->input('task_id', ''));
        $taskName = trim((string) $request->input('task_name', ''));

        if (! $store->isValidTaskId($taskId) || $taskName === '') {
            return redirect()
                ->route('traffic-reporter.index', ['tab' => 'reports'])
                ->with('tr_error', 'Invalid Task ID (use letters, numbers, hyphens, or underscores) or empty name.');
        }

        if (! $store->createTask($taskId, $taskName)) {
            return redirect()
                ->route('traffic-reporter.index', ['tab' => 'reports'])
                ->with('tr_error', "Task ID [{$taskId}] already exists.");
        }

        return redirect()
            ->route('traffic-reporter.index', ['tab' => 'task_detail', 'task_id' => $taskId])
            ->with('tr_message', "Report task [{$taskName}] created.");
    }

    public function cloneTask(Request $request, TaskStore $store): RedirectResponse
    {
        $sourceId = trim((string) $request->input('source_task_id', ''));
        $newId = trim((string) $request->input('new_task_id', ''));
        $newName = trim((string) $request->input('new_task_name', ''));

        if (! $store->isValidTaskId($sourceId) || ! $store->isValidTaskId($newId) || $newName === '') {
            return redirect()
                ->route('traffic-reporter.index', ['tab' => 'reports'])
                ->with('tr_error', 'Invalid clone parameters.');
        }

        if (! $store->cloneTask($sourceId, $newId, $newName)) {
            return redirect()
                ->route('traffic-reporter.index', ['tab' => 'reports'])
                ->with('tr_error', "Clone failed: target ID [{$newId}] already exists or source task is missing.");
        }

        return redirect()
            ->route('traffic-reporter.index', ['tab' => 'reports'])
            ->with('tr_message', "Task [{$sourceId}] cloned as [{$newName}] (schedule disabled by default).");
    }

    public function deleteTask(string $taskId, TaskStore $store): RedirectResponse
    {
        $store->deleteTask($taskId);
        return redirect()
            ->route('traffic-reporter.index', ['tab' => 'reports'])
            ->with('tr_message', "Report task [{$taskId}] deleted.");
    }

    public function saveTaskSettings(Request $request, string $taskId, TaskStore $store): RedirectResponse
    {
        $task = $store->getTask($taskId);
        if (! $task) {
            return redirect()
                ->route('traffic-reporter.index', ['tab' => 'reports'])
                ->with('tr_error', 'Task not found.');
        }

        try {
            $receiversRaw = trim((string) $request->input('receiver_email', ''));
            $validReceivers = [];
            if ($receiversRaw !== '') {
                foreach (preg_split('/[,;]+/', $receiversRaw) as $addr) {
                    $addr = trim($addr);
                    if ($addr === '') {
                        continue;
                    }
                    if (! filter_var($addr, FILTER_VALIDATE_EMAIL)) {
                        throw new \InvalidArgumentException("Invalid recipient email address: {$addr}");
                    }
                    $validReceivers[] = $addr;
                }
            }

            $fromTime = trim((string) $request->input('from_time', '-24h'));
            if (! preg_match('/^-\d+[smhdwy]$/', $fromTime)) {
                $fromTime = '-24h';
            }

            $cronEnabled = $request->boolean('cron_enabled');
            $cronPreset  = (string) $request->input('cron_preset', 'daily');
            $cronTime    = (string) $request->input('cron_time', '08:00');
            $cronDay     = (string) ((int) $request->input('cron_day', 1));
            $customExpr  = trim((string) $request->input('cron_expression', '0 8 * * *'));

            if ($cronPreset === 'custom') {
                $cronExpr = $customExpr;
            } else {
                $parts = explode(':', $cronTime ?: '08:00');
                $hour = max(0, min(23, (int) ($parts[0] ?? 8)));
                $minute = max(0, min(59, (int) ($parts[1] ?? 0)));
                $dayInt = (int) $cronDay;

                if ($cronPreset === 'weekly') {
                    $dow = max(0, min(7, $dayInt));
                    $cronExpr = "{$minute} {$hour} * * {$dow}";
                } elseif ($cronPreset === 'monthly') {
                    $dom = max(1, min(31, $dayInt));
                    $cronExpr = "{$minute} {$hour} {$dom} * *";
                } else {
                    $cronExpr = "{$minute} {$hour} * * *";
                }
            }

            if ($cronEnabled && ! $store->validateCronExpression($cronExpr)) {
                throw new \InvalidArgumentException("Invalid 5-field Cron expression: [{$cronExpr}]");
            }

            $task['name']            = trim((string) $request->input('task_name', $task['name'])) ?: $task['name'];
            $task['subject']         = trim((string) $request->input('subject', $task['subject'])) ?: $task['subject'];
            $task['receiver_email']  = implode(', ', $validReceivers);
            $task['from_time']       = $fromTime;
            $task['img_width']       = max(300, min(2000, (int) $request->input('img_width', 900)));
            $task['img_height']      = max(100, min(1000, (int) $request->input('img_height', 225)));
            $task['layout_columns']  = ((int) $request->input('layout_columns', 1) === 2) ? 2 : 1;
            $task['include_sla']     = $request->boolean('include_sla');
            $task['sla_window']      = (string) $request->input('sla_window', '90d');
            $task['sla_worst_limit'] = max(5, min(100, (int) $request->input('sla_worst_limit', 15)));
            $task['cron_enabled']    = $cronEnabled;
            $task['cron_preset']     = $cronPreset;
            $task['cron_time']       = $cronTime;
            $task['cron_day']        = $cronDay;
            $task['cron_expression'] = $cronExpr;

            $store->saveTask($taskId, $task);

            return redirect()
                ->route('traffic-reporter.index', ['tab' => 'task_detail', 'task_id' => $taskId])
                ->with('tr_message', "Task [{$taskId}] settings and Laravel schedule updated.");
        } catch (\Throwable $e) {
            return redirect()
                ->route('traffic-reporter.index', ['tab' => 'task_detail', 'task_id' => $taskId])
                ->with('tr_error', $e->getMessage());
        }
    }

    public function addPort(Request $request, string $taskId, TaskStore $store): RedirectResponse
    {
        $task = $store->getTask($taskId);
        $portId = (int) $request->input('port_id', 0);
        $desc1 = trim((string) $request->input('desc1', ''));
        $desc2 = trim((string) $request->input('desc2', ''));

        if (! $task || $portId <= 0 || $desc1 === '') {
            return redirect()
                ->route('traffic-reporter.index', ['tab' => 'task_detail', 'task_id' => $taskId])
                ->with('tr_error', 'Please select a valid port from search results and enter a circuit label.');
        }

        foreach ($task['ports'] as $p) {
            if ((int) ($p['id'] ?? 0) === $portId) {
                return redirect()
                    ->route('traffic-reporter.index', ['tab' => 'task_detail', 'task_id' => $taskId])
                    ->with('tr_error', "Port #{$portId} is already in this report.");
            }
        }

        $task['ports'][] = ['id' => $portId, 'desc1' => $desc1, 'desc2' => $desc2];
        $store->saveTask($taskId, $task);

        return redirect()
            ->route('traffic-reporter.index', ['tab' => 'task_detail', 'task_id' => $taskId])
            ->with('tr_message', "Port #{$portId} added.");
    }

    public function updatePort(Request $request, string $taskId, TaskStore $store): RedirectResponse
    {
        $task = $store->getTask($taskId);
        $portId = (int) $request->input('port_id', 0);
        $desc1 = trim((string) $request->input('desc1', ''));
        $desc2 = trim((string) $request->input('desc2', ''));

        if ($task && $portId > 0 && $desc1 !== '') {
            foreach ($task['ports'] as &$p) {
                if ((int) ($p['id'] ?? 0) === $portId) {
                    $p['desc1'] = $desc1;
                    $p['desc2'] = $desc2;
                    break;
                }
            }
            unset($p);
            $store->saveTask($taskId, $task);
        }

        return redirect()
            ->route('traffic-reporter.index', ['tab' => 'task_detail', 'task_id' => $taskId])
            ->with('tr_message', "Port #{$portId} updated.");
    }

    public function movePort(Request $request, string $taskId, TaskStore $store): RedirectResponse
    {
        $task = $store->getTask($taskId);
        $portId = (int) $request->input('port_id', 0);
        $direction = (string) $request->input('direction', '');

        if ($task && $portId > 0 && in_array($direction, ['up', 'down'], true)) {
            $ports = array_values($task['ports']);
            foreach ($ports as $i => $p) {
                if ((int) ($p['id'] ?? 0) === $portId) {
                    if ($direction === 'up' && $i > 0) {
                        [$ports[$i - 1], $ports[$i]] = [$ports[$i], $ports[$i - 1]];
                    } elseif ($direction === 'down' && $i < count($ports) - 1) {
                        [$ports[$i + 1], $ports[$i]] = [$ports[$i], $ports[$i + 1]];
                    }
                    break;
                }
            }
            $task['ports'] = $ports;
            $store->saveTask($taskId, $task);
        }

        return redirect()->route('traffic-reporter.index', ['tab' => 'task_detail', 'task_id' => $taskId]);
    }

    public function deletePort(Request $request, string $taskId, TaskStore $store): RedirectResponse
    {
        $task = $store->getTask($taskId);
        $portId = (int) $request->input('port_id', 0);

        if ($task && $portId > 0) {
            $task['ports'] = array_values(array_filter(
                $task['ports'],
                static fn ($p) => (int) ($p['id'] ?? 0) !== $portId
            ));
            $store->saveTask($taskId, $task);
        }

        return redirect()
            ->route('traffic-reporter.index', ['tab' => 'task_detail', 'task_id' => $taskId])
            ->with('tr_message', "Port #{$portId} removed.");
    }

    public function preview(string $taskId, TaskStore $store, AvailabilityService $availability): Response
    {
        $task = $store->getTask($taskId);
        if (! $task) {
            return response('<h3>Preview failed: Task not found.</h3>', 404);
        }

        $generator = new ReportGeneratorService(
            $store->getGlobalConfig(),
            TaskStore::readLibreNmsMailConfig(),
            $availability
        );

        $res = $generator->generateAndSend($task, true);
        if (! empty($res['success']) && isset($res['html'])) {
            return response($res['html'], 200)->header('Content-Type', 'text/html; charset=UTF-8');
        }

        $err = htmlspecialchars((string) ($res['message'] ?? 'Preview generation error'), ENT_QUOTES, 'UTF-8');
        return response("<div style='font-family:Arial,sans-serif;padding:30px;'><h3 style='color:#c0392b;'>Preview Failed</h3><p>{$err}</p></div>", 400);
    }

    public function testSend(string $taskId, TaskStore $store, AvailabilityService $availability): JsonResponse
    {
        $task = $store->getTask($taskId);
        if (! $task) {
            return response()->json(['success' => false, 'output' => 'Task not found.'], 404);
        }

        $store->appendLog("[TEST-SEND] Manual test delivery triggered for task [{$taskId}]");
        $generator = new ReportGeneratorService(
            $store->getGlobalConfig(),
            TaskStore::readLibreNmsMailConfig(),
            $availability
        );

        $res = $generator->generateAndSend($task, false);
        $lines = array_merge(
            ["Task: {$taskId} ({$task['name']})"],
            $res['logs'] ?? [],
            [! empty($res['success']) ? '[RESULT] SUCCESS' : ('[RESULT] FAILED: ' . ($res['message'] ?? ''))]
        );

        foreach ($res['logs'] ?? [] as $l) {
            $store->appendLog("  - {$l}");
        }

        return response()->json([
            'success' => ! empty($res['success']),
            'output'  => implode("\n", $lines),
        ]);
    }

    public function searchPorts(Request $request): JsonResponse
    {
        $term = trim((string) $request->query('q', ''));
        if (mb_strlen($term) < 2) {
            return response()->json(['results' => []]);
        }

        $escaped = addcslashes($term, '%_\\');
        $like = "%{$escaped}%";

        $rows = DB::table('ports')
            ->join('devices', 'ports.device_id', '=', 'devices.device_id')
            ->select('ports.port_id', 'ports.ifName', 'ports.ifAlias', 'ports.ifDescr', 'devices.hostname', 'devices.sysName')
            ->where('ports.deleted', 0)
            ->where(function ($q) use ($like) {
                $q->where('ports.port_id', 'like', $like)
                    ->orWhere('ports.ifName', 'like', $like)
                    ->orWhere('ports.ifAlias', 'like', $like)
                    ->orWhere('ports.ifDescr', 'like', $like)
                    ->orWhere('devices.hostname', 'like', $like)
                    ->orWhere('devices.sysName', 'like', $like);
            })
            ->limit(50)
            ->get();

        $results = [];
        foreach ($rows as $port) {
            $desc = $port->ifAlias ?: $port->ifDescr;
            $labelDesc = $desc ?: 'No description';
            $results[] = [
                'id'    => (int) $port->port_id,
                'text'  => "[ID: {$port->port_id}] {$port->hostname} - {$port->ifName} ({$labelDesc})",
                'desc1' => trim($port->hostname . ' - ' . ($desc ?: $port->ifName)),
            ];
        }

        return response()->json(['results' => $results]);
    }
}
