<?php

namespace Skollrc\LnmsRepportPlugin\Console;

use Cron\CronExpression;
use Illuminate\Console\Command;
use Skollrc\LnmsRepportPlugin\Services\ArchiveService;
use Skollrc\LnmsRepportPlugin\Services\AvailabilityService;
use Skollrc\LnmsRepportPlugin\Services\InfraReportService;
use Skollrc\LnmsRepportPlugin\Services\ReportGeneratorService;
use Skollrc\LnmsRepportPlugin\Services\TaskStore;

class RunScheduledCommand extends Command
{
    protected $signature = 'lnms-repport-plugin:run
        {--force : Execute tasks even if their cron schedule is not currently due}
        {--task= : Execute only a specific task ID}
        {--archive-only : Generate and archive snapshots in Report Center without sending email}';

    protected $description = 'Run scheduled lnms-repport-plugin reports';

    public function handle(): int
    {
        $store        = new TaskStore();
        $availability = new AvailabilityService();
        $archives     = new ArchiveService($store->getBaseDir());
        $generator    = new ReportGeneratorService(
            $store->getGlobalConfig(),
            $availability,
            new InfraReportService(),
            $archives
        );

        $force       = (bool) $this->option('force');
        $onlyTask    = trim((string) ($this->option('task') ?? ''));
        $archiveOnly = (bool) $this->option('archive-only');
        $nowMinute   = date('Y-m-d H:i');

        $tasks = $store->getTasks();
        if (empty($tasks)) {
            $this->info('No tasks configured.');
            return self::SUCCESS;
        }

        foreach ($tasks as $taskId => $task) {
            $id = (string) ($task['id'] ?? $taskId);
            if ($onlyTask !== '' && $onlyTask !== $id) {
                continue;
            }

            if (! $force) {
                if (empty($task['cron_enabled'])) {
                    continue;
                }
                $expr = trim((string) ($task['cron_expression'] ?? ''));
                if ($expr === '' || ! CronExpression::isValidExpression($expr)) {
                    $store->appendLog("[CRON SKIP] Task [{$id}]: invalid cron expression [{$expr}].");
                    continue;
                }
                if (! (new CronExpression($expr))->isDue()) {
                    continue;
                }
                if (($task['last_cron_minute'] ?? '') === $nowMinute) {
                    continue;
                }
            }

            $this->line("Running task [{$id}]...");
            $res = $generator->generateAndSend($task, false, $archiveOnly);

            $task['last_cron_minute'] = $nowMinute;
            $task['last_run_at']      = date('Y-m-d H:i:s');
            $task['last_run_status']  = ! empty($res['success']) ? 'ok' : 'error';
            $store->saveTask($id, $task);

            $modeTag = $archiveOnly ? 'CLI ARCHIVE' : ($force ? 'CLI FORCE' : 'CRON RUN');
            $msg     = (string) ($res['message'] ?? '');
            $store->appendLog("[{$modeTag}] Task [{$id}]: {$msg}");
            $this->line(" -> {$msg}");
        }

        return self::SUCCESS;
    }
}
