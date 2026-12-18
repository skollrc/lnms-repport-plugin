<?php

namespace NetOps\TrafficReporter\Console;

use Cron\CronExpression;
use DateTimeImmutable;
use Illuminate\Console\Command;
use NetOps\TrafficReporter\Services\AvailabilityService;
use NetOps\TrafficReporter\Services\ReportGeneratorService;
use NetOps\TrafficReporter\Services\TaskStore;

class RunScheduledReportsCommand extends Command
{
    protected $signature = 'traffic-reporter:run
                            {--task= : Optional specific Task ID to run}
                            {--force : Force immediate send regardless of Cron schedule}';

    protected $description = 'Evaluate and send scheduled LibreNMS Traffic & SLA email reports';

    public function handle(TaskStore $store, AvailabilityService $availability): int
    {
        $specificTaskId = trim((string) ($this->option('task') ?? ''));
        $force = (bool) $this->option('force');

        $tasks = $store->getTasks();
        if ($specificTaskId !== '') {
            if (! isset($tasks[$specificTaskId])) {
                $this->error("Task [{$specificTaskId}] not found.");
                return self::FAILURE;
            }
            $tasks = [$specificTaskId => $tasks[$specificTaskId]];
        }

        $now = new DateTimeImmutable('now');
        $currentMinuteKey = $now->format('Y-m-d H:i');
        $globalConfig = $store->getGlobalConfig();
        $lnmsMail = TaskStore::readLibreNmsMailConfig();
        $generator = new ReportGeneratorService($globalConfig, $lnmsMail, $availability);

        $exitCode = self::SUCCESS;

        foreach ($tasks as $taskId => $task) {
            if (! $force) {
                if (empty($task['cron_enabled']) || empty($task['cron_expression'])) {
                    continue;
                }
                if (($task['last_run_minute'] ?? '') === $currentMinuteKey) {
                    continue;
                }
                if (! $this->isCronDue((string) $task['cron_expression'], $now)) {
                    continue;
                }
            }

            $store->appendLog("[START] Executing report task [{$taskId}] ({$task['name']})...");
            $this->info("Running task [{$taskId}]...");

            $result = $generator->generateAndSend($task, false);

            foreach ($result['logs'] ?? [] as $line) {
                $store->appendLog("  - {$line}");
                $this->line("  - {$line}");
            }

            $task['last_run_at'] = $now->format('Y-m-d H:i:s');
            $task['last_run_minute'] = $currentMinuteKey;
            $task['last_run_status'] = ! empty($result['success']) ? 'ok' : ('error: ' . ($result['message'] ?? 'failed'));
            $store->saveTask($taskId, $task);

            if (! empty($result['success'])) {
                $store->appendLog("[OK] Task [{$taskId}] finished successfully.");
                $this->info("[OK] {$result['message']}");
            } else {
                $err = $result['message'] ?? 'Unknown failure';
                $store->appendLog("[ERROR] Task [{$taskId}] failed: {$err}");
                $this->error("[ERROR] {$err}");
                $exitCode = self::FAILURE;
            }
        }

        return $exitCode;
    }

    private function isCronDue(string $expr, DateTimeImmutable $now): bool
    {
        if (class_exists(CronExpression::class)) {
            try {
                return (new CronExpression($expr))->isDue($now);
            } catch (\Throwable) {
                return false;
            }
        }
        return false;
    }
}
