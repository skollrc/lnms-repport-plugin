<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit(1);
}

$librenmsRoot = realpath(__DIR__ . '/../../../..');
if (! $librenmsRoot || ! is_file($librenmsRoot . '/bootstrap/app.php')) {
    fwrite(STDERR, "Unable to locate LibreNMS root.\n");
    exit(1);
}

chdir($librenmsRoot);
require $librenmsRoot . '/vendor/autoload.php';
$app = require_once $librenmsRoot . '/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Plugins\TrafficReporter\Services\ArchiveService;
use App\Plugins\TrafficReporter\Services\AvailabilityService;
use App\Plugins\TrafficReporter\Services\InfraReportService;
use App\Plugins\TrafficReporter\Services\ReportGeneratorService;
use App\Plugins\TrafficReporter\Services\TaskStore;
use Cron\CronExpression;

$args        = array_slice($argv, 1);
$force       = in_array('--force', $args, true);
$archiveOnly = in_array('--archive-only', $args, true);
$onlyTaskId  = null;

foreach ($args as $arg) {
    if (str_starts_with($arg, '--task=')) {
        $onlyTaskId = substr($arg, 7);
    }
}

$store        = new TaskStore();
$availability = new AvailabilityService();
$infra        = new InfraReportService();
$archives     = new ArchiveService($store->getBaseDir());
$config       = $store->getGlobalConfig();
$generator    = new ReportGeneratorService($config, $availability, $infra, $archives);

$tasks      = $store->getTasks();
$now        = new DateTimeImmutable('now');
$thisMinute = $now->format('Y-m-d H:i');

if (empty($tasks)) {
    exit(0);
}

foreach ($tasks as $taskId => $task) {
    if ($onlyTaskId !== null && $onlyTaskId !== '' && $taskId !== $onlyTaskId) {
        continue;
    }

    if (! $force) {
        if (empty($task['cron_enabled'])) {
            continue;
        }
        if (($task['last_run_minute'] ?? '') === $thisMinute) {
            continue;
        }
        $expr = trim((string) ($task['cron_expression'] ?? ''));
        if ($expr === '' || ! CronExpression::isValidExpression($expr)) {
            continue;
        }
        $cron = new CronExpression($expr);
        if (! $cron->isDue($now)) {
            continue;
        }
    }

    $store->appendLog("Running task [{$taskId}] (force=" . ($force ? 'yes' : 'no') . ", archive_only=" . ($archiveOnly ? 'yes' : 'no') . ')...');

    try {
        $res = $generator->generateAndSend($task, false, $archiveOnly);
        $ok  = ! empty($res['success']);
        $msg = (string) ($res['message'] ?? '');

        $task['last_run_at']     = date('Y-m-d H:i:s');
        $task['last_run_status'] = $ok ? 'ok' : 'error';
        $task['last_run_minute'] = $thisMinute;
        $store->saveTask($taskId, $task);

        $prefix = $ok ? '[OK]' : '[ERR]';
        $store->appendLog("{$prefix} Task [{$taskId}] finished: {$msg}");
        echo "{$prefix} Task [{$taskId}]: {$msg}\n";
    } catch (Throwable $e) {
        $task['last_run_at']     = date('Y-m-d H:i:s');
        $task['last_run_status'] = 'error';
        $task['last_run_minute'] = $thisMinute;
        $store->saveTask($taskId, $task);

        $store->appendLog("[ERR] Task [{$taskId}] exception: " . $e->getMessage());
        fwrite(STDERR, "[ERR] Task [{$taskId}]: " . $e->getMessage() . "\n");
    }
}
