#!/usr/bin/env php
<?php

require '/opt/librenms/vendor/autoload.php';
$app = require '/opt/librenms/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Cron\CronExpression;
use App\Plugins\TrafficReporter\Services\AvailabilityService;
use App\Plugins\TrafficReporter\Services\ReportGeneratorService;
use App\Plugins\TrafficReporter\Services\TaskStore;

$options = getopt('', ['task::', 'force']);
$specificTaskId = trim((string) ($options['task'] ?? ''));
$force = array_key_exists('force', $options);

$store = new TaskStore();
$availability = new AvailabilityService();
$tasks = $store->getTasks();

if ($specificTaskId !== '') {
    if (! isset($tasks[$specificTaskId])) {
        fwrite(STDERR, "Task [{$specificTaskId}] not found.\n");
        exit(1);
    }
    $tasks = [$specificTaskId => $tasks[$specificTaskId]];
}

$now = new DateTimeImmutable('now');
$minuteKey = $now->format('Y-m-d H:i');
$generator = new ReportGeneratorService(
    $store->getGlobalConfig(),
    TaskStore::readLibreNmsMailConfig(),
    $availability
);

$exitCode = 0;

foreach ($tasks as $taskId => $task) {
    if (! $force) {
        if (empty($task['cron_enabled']) || empty($task['cron_expression'])) {
            continue;
        }
        if (($task['last_run_minute'] ?? '') === $minuteKey) {
            continue;
        }
        if (! class_exists(CronExpression::class) || ! (new CronExpression($task['cron_expression']))->isDue($now)) {
            continue;
        }
    }

    $store->appendLog("[START] Executing task [{$taskId}] ({$task['name']})...");
    $result = $generator->generateAndSend($task, false);

    foreach ($result['logs'] ?? [] as $line) {
        $store->appendLog("  - {$line}");
    }

    $task['last_run_at'] = $now->format('Y-m-d H:i:s');
    $task['last_run_minute'] = $minuteKey;
    $task['last_run_status'] = ! empty($result['success']) ? 'ok' : ('error: ' . ($result['message'] ?? 'failed'));
    $store->saveTask($taskId, $task);

    if (! empty($result['success'])) {
        $store->appendLog("[OK] Task [{$taskId}] finished successfully.");
    } else {
        $store->appendLog("[ERROR] Task [{$taskId}] failed: " . ($result['message'] ?? 'Unknown failure'));
        $exitCode = 1;
    }
}

exit($exitCode);
