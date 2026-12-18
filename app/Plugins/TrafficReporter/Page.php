<?php

namespace App\Plugins\TrafficReporter;

use App\Plugins\Hooks\PageHook;
use App\Plugins\TrafficReporter\Services\AvailabilityService;
use App\Plugins\TrafficReporter\Services\ReportGeneratorService;
use App\Plugins\TrafficReporter\Services\TaskStore;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\DB;

class Page extends PageHook
{
    public function authorize(Authenticatable $user): bool
    {
        if (method_exists($user, 'hasGlobalAdmin')) {
            return (bool) $user->hasGlobalAdmin();
        }

        return method_exists($user, 'can') ? (bool) $user->can('admin') : false;
    }

    public function data(array $settings = []): array
    {
        $store = new TaskStore();
        $availability = new AvailabilityService();

        $action = (string) request()->input('action', '');
        $activeTab = (string) request()->input('tab', 'reports');
        $currentTaskId = trim((string) request()->input('task_id', ''));
        $message = '';
        $error = '';

        if ($action === 'search_ports') {
            $this->handleAjaxSearch((string) request()->input('q', ''));
        }

        if ($action === 'preview') {
            $this->handlePreview($currentTaskId, $store, $availability);
        }

        if ($action === 'test_send') {
            $this->handleTestSend($currentTaskId, $store, $availability);
        }

        if ($action !== '') {
            try {
                if ($action === 'save_global_config') {
                    $store->saveGlobalConfig(request()->all());
                    $message = 'Global API and mail delivery settings saved.';
                    $activeTab = 'global_settings';
                } elseif ($action === 'create_task') {
                    $taskId = trim((string) request()->input('task_id', ''));
                    $taskName = trim((string) request()->input('task_name', ''));
                    if (! $store->isValidTaskId($taskId) || $taskName === '') {
                        $error = 'Invalid Task ID or empty name.';
                    } elseif (! $store->createTask($taskId, $taskName)) {
                        $error = "Task ID [{$taskId}] already exists.";
                    } else {
                        $message = "Report task [{$taskName}] created.";
                        $currentTaskId = $taskId;
                        $activeTab = 'task_detail';
                    }
                } elseif ($action === 'clone_task') {
                    $sourceId = trim((string) request()->input('source_task_id', ''));
                    $newId = trim((string) request()->input('new_task_id', ''));
                    $newName = trim((string) request()->input('new_task_name', ''));
                    if (! $store->cloneTask($sourceId, $newId, $newName)) {
                        $error = 'Clone failed: check IDs or source task.';
                    } else {
                        $message = "Task [{$sourceId}] cloned as [{$newName}].";
                        $activeTab = 'reports';
                    }
                } elseif ($action === 'delete_task') {
                    $store->deleteTask($currentTaskId);
                    $message = "Report task [{$currentTaskId}] deleted.";
                    $currentTaskId = '';
                    $activeTab = 'reports';
                } elseif ($action === 'save_task_settings') {
                    $task = $store->getTask($currentTaskId);
                    if (! $task) {
                        throw new \RuntimeException('Task not found.');
                    }
                    $task['name'] = trim((string) request()->input('task_name', $task['name'])) ?: $task['name'];
                    $task['subject'] = trim((string) request()->input('subject', $task['subject'])) ?: $task['subject'];
                    $task['receiver_email'] = trim((string) request()->input('receiver_email', ''));
                    $task['from_time'] = (string) request()->input('from_time', '-24h');
                    $task['img_width'] = max(300, min(2000, (int) request()->input('img_width', 900)));
                    $task['img_height'] = max(100, min(1000, (int) request()->input('img_height', 225)));
                    $task['layout_columns'] = ((int) request()->input('layout_columns', 1) === 2) ? 2 : 1;
                    $task['include_sla'] = request()->boolean('include_sla');
                    $task['sla_window'] = (string) request()->input('sla_window', '90d');
                    $task['sla_worst_limit'] = max(5, min(100, (int) request()->input('sla_worst_limit', 15)));
                    $task['include_device_summary'] = request()->boolean('include_device_summary');
                    $task['include_port_errors'] = request()->boolean('include_port_errors');
                    $task['port_errors_limit'] = max(5, min(100, (int) request()->input('port_errors_limit', 15)));
                    $task['include_routing'] = request()->boolean('include_routing');
                    $task['cron_enabled'] = request()->boolean('cron_enabled');
                    $task['cron_preset'] = (string) request()->input('cron_preset', 'daily');
                    $task['cron_time'] = (string) request()->input('cron_time', '08:00');
                    $task['cron_day'] = (string) ((int) request()->input('cron_day', 1));
                    $expr = $task['cron_preset'] === 'custom'
                        ? trim((string) request()->input('cron_expression', '0 8 * * *'))
                        : $this->buildPresetCron($task['cron_preset'], $task['cron_time'], $task['cron_day']);
                    if ($task['cron_enabled'] && ! $store->validateCronExpression($expr)) {
                        throw new \InvalidArgumentException("Invalid Cron expression: [{$expr}]");
                    }
                    $task['cron_expression'] = $expr;
                    $store->saveTask($currentTaskId, $task);
                    $message = "Task [{$currentTaskId}] saved.";
                    $activeTab = 'task_detail';
                } elseif ($action === 'add_port_to_task') {
                    $task = $store->getTask($currentTaskId);
                    $portId = (int) request()->input('port_id', 0);
                    $desc1 = trim((string) request()->input('desc1', ''));
                    $desc2 = trim((string) request()->input('desc2', ''));
                    if ($task && $portId > 0 && $desc1 !== '') {
                        $exists = array_filter($task['ports'], static fn ($p) => (int) ($p['id'] ?? 0) === $portId);
                        if (! $exists) {
                            $task['ports'][] = ['id' => $portId, 'desc1' => $desc1, 'desc2' => $desc2];
                            $store->saveTask($currentTaskId, $task);
                            $message = "Port #{$portId} added.";
                        } else {
                            $error = "Port #{$portId} already in task.";
                        }
                    }
                    $activeTab = 'task_detail';
                } elseif ($action === 'delete_port_from_task') {
                    $task = $store->getTask($currentTaskId);
                    $portId = (int) request()->input('port_id', 0);
                    if ($task && $portId > 0) {
                        $task['ports'] = array_values(array_filter($task['ports'], static fn ($p) => (int) ($p['id'] ?? 0) !== $portId));
                        $store->saveTask($currentTaskId, $task);
                        $message = "Port #{$portId} removed.";
                    }
                    $activeTab = 'task_detail';
                } elseif ($action === 'update_port_in_task') {
                    $task = $store->getTask($currentTaskId);
                    $portId = (int) request()->input('port_id', 0);
                    $desc1 = trim((string) request()->input('desc1', ''));
                    $desc2 = trim((string) request()->input('desc2', ''));
                    if ($task && $portId > 0 && $desc1 !== '') {
                        foreach ($task['ports'] as &$p) {
                            if ((int) ($p['id'] ?? 0) === $portId) {
                                $p['desc1'] = $desc1;
                                $p['desc2'] = $desc2;
                            }
                        }
                        unset($p);
                        $store->saveTask($currentTaskId, $task);
                        $message = "Port #{$portId} updated.";
                    }
                    $activeTab = 'task_detail';
                } elseif ($action === 'move_port_in_task') {
                    $task = $store->getTask($currentTaskId);
                    $portId = (int) request()->input('port_id', 0);
                    $dir = (string) request()->input('direction', '');
                    if ($task && $portId > 0 && in_array($dir, ['up', 'down'], true)) {
                        $ports = array_values($task['ports']);
                        foreach ($ports as $i => $p) {
                            if ((int) ($p['id'] ?? 0) === $portId) {
                                if ($dir === 'up' && $i > 0) {
                                    [$ports[$i - 1], $ports[$i]] = [$ports[$i], $ports[$i - 1]];
                                } elseif ($dir === 'down' && $i < count($ports) - 1) {
                                    [$ports[$i + 1], $ports[$i]] = [$ports[$i], $ports[$i + 1]];
                                }
                                break;
                            }
                        }
                        $task['ports'] = $ports;
                        $store->saveTask($currentTaskId, $task);
                    }
                    $activeTab = 'task_detail';
                }
            } catch (\Throwable $e) {
                $error = $e->getMessage();
            }
        }

        $globalConfig = $store->getGlobalConfig();
        $safeGlobal = $globalConfig;
        $safeGlobal['has_api_token'] = ! empty($globalConfig['api_token']);
        $safeGlobal['has_smtp_password'] = ! empty($globalConfig['smtp_password']);
        $safeGlobal['api_token'] = '';
        $safeGlobal['smtp_password'] = '';

        $tasks = $store->getTasks();
        foreach ($tasks as &$t) {
            $t['next_run'] = $store->getNextRunFormatted($t);
        }
        unset($t);

        $currentTask = ($currentTaskId !== '' && isset($tasks[$currentTaskId])) ? $tasks[$currentTaskId] : null;
        if ($currentTask) {
            $activeTab = 'task_detail';
        }

        $slaFilters = [
            'type' => (string) request()->input('sla_type', ''),
            'os'   => (string) request()->input('sla_os', ''),
        ];
        $slaSummary = $availability->getSummary($slaFilters);

        $runtimeUser = function_exists('posix_geteuid') && function_exists('posix_getpwuid')
            ? (posix_getpwuid(posix_geteuid())['name'] ?? get_current_user())
            : get_current_user();

        return [
            'globalConfig'        => $safeGlobal,
            'librenmsMailSummary' => $store->getLibreNmsMailSummary(),
            'tasks'               => $tasks,
            'currentTask'         => $currentTask,
            'activeTab'           => $activeTab,
            'slaSummary'          => $slaSummary,
            'slaFilters'          => $slaFilters,
            'logs'                => $store->getRecentLogs(120),
            'diagnostics'         => [
                'current_user'     => $runtimeUser,
                'storage_dir'      => $store->getBaseDir(),
                'storage_writable' => is_writable($store->getTasksDir()),
                'phpmailer_loaded' => class_exists(\PHPMailer\PHPMailer\PHPMailer::class),
                'cron_lib_loaded'  => class_exists(\Cron\CronExpression::class),
            ],
            'message'             => $message,
            'error'               => $error,
        ];
    }

    private function buildPresetCron(string $preset, string $time, string $day): string
    {
        [$h, $m] = array_pad(explode(':', $time ?: '08:00'), 2, '0');
        $hour = max(0, min(23, (int) $h));
        $minute = max(0, min(59, (int) $m));
        $d = (int) $day;

        if ($preset === 'weekly') {
            return "{$minute} {$hour} * * " . max(0, min(7, $d));
        }
        if ($preset === 'monthly') {
            return "{$minute} {$hour} " . max(1, min(31, $d)) . " * *";
        }
        return "{$minute} {$hour} * * *";
    }

    private function handlePreview(string $taskId, TaskStore $store, AvailabilityService $availability): void
    {
        $task = $store->getTask($taskId);
        if (! $task) {
            while (ob_get_level() > 0) { ob_end_clean(); } (response('<h3>Task not found.</h3>', 404))->send(); exit;
        }
        $generator = new ReportGeneratorService($store->getGlobalConfig(), TaskStore::readLibreNmsMailConfig(), $availability);
        $res = $generator->generateAndSend($task, true);
        $body = ! empty($res['success']) && isset($res['html'])
            ? $res['html']
            : '<h3>Preview failed</h3><p>' . htmlspecialchars((string) ($res['message'] ?? 'Error'), ENT_QUOTES, 'UTF-8') . '</p>';
        while (ob_get_level() > 0) { ob_end_clean(); } (response($body, 200)->header('Content-Type', 'text/html; charset=UTF-8'))->send(); exit;
    }

    private function handleTestSend(string $taskId, TaskStore $store, AvailabilityService $availability): void
    {
        $task = $store->getTask($taskId);
        if (! $task) {
            while (ob_get_level() > 0) { ob_end_clean(); } (response()->json(['success' => false, 'output' => 'Task not found.'], 404))->send(); exit;
        }
        $generator = new ReportGeneratorService($store->getGlobalConfig(), TaskStore::readLibreNmsMailConfig(), $availability);
        $res = $generator->generateAndSend($task, false);
        $lines = array_merge(["Task: {$taskId}"], $res['logs'] ?? [], [! empty($res['success']) ? '[OK]' : '[FAIL]']);
        while (ob_get_level() > 0) { ob_end_clean(); } (response()->json(['success' => ! empty($res['success']), 'output' => implode("\n", $lines)]))->send(); exit;
    }

    private function handleAjaxSearch(string $term): void
    {
        $term = trim($term);
        if (mb_strlen($term) < 2) {
            while (ob_get_level() > 0) { ob_end_clean(); } (response()->json(['results' => []]))->send(); exit;
        }
        $like = '%' . addcslashes($term, '%_\\') . '%';
        $rows = DB::table('ports')
            ->join('devices', 'ports.device_id', '=', 'devices.device_id')
            ->select('ports.port_id', 'ports.ifName', 'ports.ifAlias', 'ports.ifDescr', 'devices.hostname')
            ->where('ports.deleted', 0)
            ->where(function ($q) use ($like) {
                $q->where('ports.port_id', 'like', $like)
                    ->orWhere('ports.ifName', 'like', $like)
                    ->orWhere('ports.ifAlias', 'like', $like)
                    ->orWhere('ports.ifDescr', 'like', $like)
                    ->orWhere('devices.hostname', 'like', $like);
            })
            ->limit(50)
            ->get();

        $results = [];
        foreach ($rows as $port) {
            $desc = $port->ifAlias ?: $port->ifDescr;
            $results[] = [
                'id'    => (int) $port->port_id,
                'text'  => "[ID: {$port->port_id}] {$port->hostname} - {$port->ifName} (" . ($desc ?: 'No description') . ')',
                'desc1' => trim($port->hostname . ' - ' . ($desc ?: $port->ifName)),
            ];
        }
        while (ob_get_level() > 0) { ob_end_clean(); } (response()->json(['results' => $results]))->send(); exit;
    }
}
