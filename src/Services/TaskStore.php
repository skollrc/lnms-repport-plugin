<?php

namespace Skollrc\LnmsRepportPlugin\Services;

use Cron\CronExpression;

class TaskStore
{
    private string $baseDir;
    private string $tasksDir;
    private string $globalFile;
    private string $logFile;

    public function __construct(?string $baseDir = null)
    {
        $this->baseDir    = $baseDir ?: storage_path('app/lnms-repport-plugin');
        $this->tasksDir   = $this->baseDir . '/tasks';
        $this->globalFile = $this->baseDir . '/config.json';
        $this->logFile    = $this->baseDir . '/run.log';
        $this->ensureDirectories();
    }

    public function getBaseDir(): string
    {
        return $this->baseDir;
    }

    public function getTasksDir(): string
    {
        return $this->tasksDir;
    }

    public function isValidTaskId(string $taskId): bool
    {
        return (bool) preg_match('/^[a-zA-Z0-9_-]{1,50}$/', $taskId);
    }

    public function appendLog(string $line): void
    {
        $this->ensureDirectories();
        $entry = '[' . date('Y-m-d H:i:s') . '] ' . trim($line) . PHP_EOL;
        @file_put_contents($this->logFile, $entry, FILE_APPEND | LOCK_EX);
        @chmod($this->logFile, 0664);
    }

    public function getRecentLogs(int $maxLines = 100): string
    {
        if (! is_file($this->logFile)) {
            return 'No execution logs recorded yet.';
        }

        $content = @file_get_contents($this->logFile);
        if ($content === false || trim($content) === '') {
            return 'Log file is empty.';
        }

        $lines = explode("\n", trim($content));
        if (count($lines) > $maxLines) {
            $lines = array_slice($lines, -$maxLines);
        }

        return implode("\n", $lines);
    }

    public function getLibreNmsMailSummary(): array
    {
        $summary = [
            'transport' => 'mail',
            'from'      => '',
            'smtp_host' => '',
            'smtp_port' => '',
        ];

        if (class_exists(\App\Facades\LibrenmsConfig::class)) {
            try {
                $summary['transport'] = (string) (\App\Facades\LibrenmsConfig::get('email_backend') ?: 'mail');
                $summary['from']      = (string) (\App\Facades\LibrenmsConfig::get('email_from') ?: '');
                $summary['smtp_host'] = (string) (\App\Facades\LibrenmsConfig::get('email_smtp_host') ?: '');
                $summary['smtp_port'] = (string) (\App\Facades\LibrenmsConfig::get('email_smtp_port') ?: '');
            } catch (\Throwable) {
            }
        }

        return $summary;
    }

    public function getGlobalConfig(): array
    {
        $defaults = [
            'librenms_url'    => 'http://127.0.0.1',
            'api_token'       => '',
            'verify_tls'      => true,
            'mail_mode'       => 'librenms', // librenms | local | custom
            'local_transport' => 'smtp',     // smtp | sendmail
            'sendmail_path'   => '/usr/sbin/sendmail',
            'smtp_server'     => '127.0.0.1',
            'smtp_port'       => 25,
            'smtp_encryption' => 'none',     // none | tls | ssl
            'smtp_auth'       => false,
            'smtp_username'   => '',
            'smtp_password'   => '',
            'from_email'      => 'librenms@localhost',
            'from_name'       => 'LibreNMS Infrastructure Reporter',
        ];

        if (! is_file($this->globalFile)) {
            return $defaults;
        }

        $raw = json_decode((string) @file_get_contents($this->globalFile), true);
        if (! is_array($raw)) {
            return $defaults;
        }

        $merged                  = array_merge($defaults, $raw);
        $merged['api_token']     = $this->decryptValue((string) ($raw['api_token_enc'] ?? ($raw['api_token'] ?? '')));
        $merged['smtp_password'] = $this->decryptValue((string) ($raw['smtp_password_enc'] ?? ($raw['smtp_password'] ?? '')));
        unset($merged['api_token_enc'], $merged['smtp_password_enc']);

        return $merged;
    }

    public function saveGlobalConfig(array $input): void
    {
        $existing = $this->getGlobalConfig();

        $url   = trim((string) ($input['librenms_url'] ?? $existing['librenms_url']));
        $parts = parse_url($url);
        if (! $parts || ! in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true)) {
            throw new \InvalidArgumentException('LibreNMS Base URL must start with http:// or https://');
        }

        $mailMode = (string) ($input['mail_mode'] ?? 'librenms');
        if (! in_array($mailMode, ['librenms', 'local', 'custom'], true)) {
            $mailMode = 'librenms';
        }

        $localTransport = (string) ($input['local_transport'] ?? 'smtp');
        if (! in_array($localTransport, ['smtp', 'sendmail'], true)) {
            $localTransport = 'smtp';
        }

        $encryption = (string) ($input['smtp_encryption'] ?? 'none');
        if (! in_array($encryption, ['none', 'tls', 'ssl'], true)) {
            $encryption = 'none';
        }

        $fromEmail = trim((string) ($input['from_email'] ?? $existing['from_email']));
        if (
            $mailMode !== 'librenms'
            && $fromEmail !== ''
            && ! filter_var($fromEmail, FILTER_VALIDATE_EMAIL)
            && ! preg_match('/^[a-zA-Z0-9._%+-]+@localhost$/', $fromEmail)
        ) {
            throw new \InvalidArgumentException('Invalid Sender (From) email address.');
        }

        $smtpPort = (int) ($input['smtp_port'] ?? 25);
        if ($smtpPort < 1 || $smtpPort > 65535) {
            throw new \InvalidArgumentException('SMTP port must be between 1 and 65535.');
        }

        $sendmailPath = trim((string) ($input['sendmail_path'] ?? '/usr/sbin/sendmail'));
        if (! preg_match('#^/[a-zA-Z0-9._/-]+$#', $sendmailPath)) {
            throw new \InvalidArgumentException('Invalid sendmail binary path.');
        }

        $newToken = trim((string) ($input['api_token'] ?? ''));
        $apiToken = $newToken !== '' ? $newToken : $existing['api_token'];

        $newPass      = (string) ($input['smtp_password'] ?? '');
        $smtpPassword = $newPass !== '' ? $newPass : $existing['smtp_password'];

        $toSave = [
            'librenms_url'      => rtrim($url, '/'),
            'api_token_enc'     => $this->encryptValue($apiToken),
            'verify_tls'        => ! empty($input['verify_tls']),
            'mail_mode'         => $mailMode,
            'local_transport'   => $localTransport,
            'sendmail_path'     => $sendmailPath,
            'smtp_server'       => trim((string) ($input['smtp_server'] ?? '127.0.0.1')) ?: '127.0.0.1',
            'smtp_port'         => $smtpPort,
            'smtp_encryption'   => $encryption,
            'smtp_auth'         => ! empty($input['smtp_auth']),
            'smtp_username'     => trim((string) ($input['smtp_username'] ?? '')),
            'smtp_password_enc' => $this->encryptValue($smtpPassword),
            'from_email'        => $fromEmail ?: 'librenms@localhost',
            'from_name'         => trim((string) ($input['from_name'] ?? 'LibreNMS Infrastructure Reporter')),
        ];

        $this->writeAtomicJson($this->globalFile, $toSave);
    }

    public function getTasks(): array
    {
        $this->ensureDirectories();
        $files = glob($this->tasksDir . '/*.json') ?: [];
        sort($files);

        $tasks = [];
        foreach ($files as $file) {
            $data = json_decode((string) @file_get_contents($file), true);
            if (is_array($data) && ! empty($data['id'])) {
                $norm             = $this->normalizeTask($data);
                $norm['next_run'] = $this->getNextRunFormatted($norm);
                $tasks[$norm['id']] = $norm;
            }
        }

        return $tasks;
    }

    public function getTask(string $taskId): ?array
    {
        $path = $this->resolveTaskPath($taskId);
        if ($path === null || ! is_file($path)) {
            return null;
        }

        $data = json_decode((string) @file_get_contents($path), true);
        if (! is_array($data)) {
            return null;
        }

        $data['id']       = $taskId;
        $norm             = $this->normalizeTask($data);
        $norm['next_run'] = $this->getNextRunFormatted($norm);

        return $norm;
    }

    public function createTask(string $taskId, string $taskName, string $template = 'daily'): bool
    {
        if (! $this->isValidTaskId($taskId) || $this->getTask($taskId) !== null) {
            return false;
        }

        $base = $this->normalizeTask([
            'id'   => $taskId,
            'name' => trim($taskName) ?: $taskId,
        ]);

        $configured = $this->applyTemplateValues($base, $template);
        $this->saveTask($taskId, $configured);

        return true;
    }

    public function cloneTask(string $sourceId, string $newId, string $newName): bool
    {
        $source = $this->getTask($sourceId);
        if ($source === null || ! $this->isValidTaskId($newId) || $this->getTask($newId) !== null) {
            return false;
        }

        $source['id']              = $newId;
        $source['name']            = trim($newName) ?: $newId;
        $source['cron_enabled']    = false;
        $source['last_run_at']     = null;
        $source['last_run_status'] = null;
        $source['last_run_minute'] = null;

        $this->saveTask($newId, $source);

        return true;
    }

    public function deleteTask(string $taskId): bool
    {
        $path = $this->resolveTaskPath($taskId);
        if ($path === null || ! is_file($path)) {
            return false;
        }

        return @unlink($path);
    }

    public function saveTask(string $taskId, array $task): void
    {
        if (! $this->isValidTaskId($taskId)) {
            throw new \InvalidArgumentException('Invalid task ID.');
        }

        $task['id'] = $taskId;
        $normalized = $this->normalizeTask($task);
        $path       = $this->tasksDir . DIRECTORY_SEPARATOR . $taskId . '.json';
        $this->writeAtomicJson($path, $normalized);
    }

    /**
     * Apply one of the 4 recommended frequency presets while preserving ports, graphs & recipients.
     */
    public function applyTemplateValues(array $task, string $template): array
    {
        $tpl  = strtolower(trim($template));
        $name = (string) ($task['name'] ?? $task['id'] ?? 'Report');

        $presets = [
            'daily' => [
                'frequency_profile'       => 'daily',
                'subject'                 => "[Daily Ops] Infrastructure Health & Alerts - {$name}",
                'from_time'               => '-24h',
                'cron_preset'             => 'daily',
                'cron_expression'         => '0 8 * * *',
                'include_kpi_banner'      => true,
                'include_sla'             => false,
                'sla_window'              => '24h',
                'sla_worst_limit'         => 10,
                'include_device_summary'  => true,
                'include_reboots_24h'     => true,
                'include_port_errors'     => true,
                'port_errors_limit'       => 15,
                'include_port_saturation' => false,
                'include_routing'         => true,
                'routing_mode'            => 'exceptions',
                'include_security_wifi'   => false,
                'include_system_health'   => true,
                'cpu_warn_pct'            => 85,
                'mem_warn_pct'            => 90,
                'disk_warn_pct'           => 85,
                'include_power_ups'       => true,
                'power_mode'              => 'exceptions',
                'exclude_stale_days'      => 30,
            ],
            'weekly' => [
                'frequency_profile'       => 'weekly',
                'subject'                 => "[Weekly] Network, Security & Hygiene Report - {$name}",
                'from_time'               => '-7d',
                'cron_preset'             => 'weekly',
                'cron_day'                => '1',
                'cron_expression'         => '30 7 * * 1',
                'include_kpi_banner'      => true,
                'include_sla'             => true,
                'sla_window'              => '7d',
                'sla_worst_limit'         => 10,
                'include_device_summary'  => true,
                'include_reboots_24h'     => false,
                'include_port_errors'     => true,
                'port_errors_limit'       => 15,
                'include_port_saturation' => true,
                'port_sat_threshold'      => 70,
                'include_routing'         => true,
                'routing_mode'            => 'exceptions',
                'include_security_wifi'   => true,
                'include_system_health'   => true,
                'cpu_warn_pct'            => 85,
                'mem_warn_pct'            => 85,
                'disk_warn_pct'           => 85,
                'include_power_ups'       => true,
                'power_mode'              => 'exceptions',
                'exclude_stale_days'      => 30,
            ],
            'monthly' => [
                'frequency_profile'       => 'monthly',
                'subject'                 => "[Monthly] SLA, Capacity Planning & Power Report - {$name}",
                'from_time'               => '-30d',
                'cron_preset'             => 'monthly',
                'cron_day'                => '1',
                'cron_expression'         => '0 7 1 * *',
                'include_kpi_banner'      => true,
                'include_sla'             => true,
                'sla_window'              => '30d',
                'sla_worst_limit'         => 15,
                'include_device_summary'  => true,
                'include_reboots_24h'     => false,
                'include_port_errors'     => false,
                'include_port_saturation' => true,
                'port_sat_threshold'      => 65,
                'include_routing'         => true,
                'routing_mode'            => 'full',
                'include_security_wifi'   => true,
                'include_system_health'   => true,
                'cpu_warn_pct'            => 80,
                'mem_warn_pct'            => 85,
                'disk_warn_pct'           => 80,
                'include_power_ups'       => true,
                'power_mode'              => 'full',
                'exclude_stale_days'      => 30,
            ],
            'quarterly' => [
                'frequency_profile'       => 'quarterly',
                'subject'                 => "[Quarterly Executive] SLA, Trends & Risk Summary - {$name}",
                'from_time'               => '-90d',
                'cron_preset'             => 'quarterly',
                'cron_expression'         => '0 7 1 1,4,7,10 *',
                'include_kpi_banner'      => true,
                'include_sla'             => true,
                'sla_window'              => '90d',
                'sla_worst_limit'         => 15,
                'include_device_summary'  => true,
                'include_reboots_24h'     => false,
                'include_port_errors'     => false,
                'include_port_saturation' => true,
                'port_sat_threshold'      => 70,
                'include_routing'         => false,
                'include_security_wifi'   => true,
                'include_system_health'   => true,
                'cpu_warn_pct'            => 85,
                'mem_warn_pct'            => 85,
                'disk_warn_pct'           => 80,
                'include_power_ups'       => true,
                'power_mode'              => 'full',
                'exclude_stale_days'      => 30,
            ],
        ];

        if (isset($presets[$tpl])) {
            $task = array_merge($task, $presets[$tpl]);
        }

        return $this->normalizeTask($task);
    }

    public function validateCronExpression(string $expr): bool
    {
        $expr = trim($expr);
        if ($expr === '') {
            return false;
        }
        if (class_exists(CronExpression::class)) {
            return CronExpression::isValidExpression($expr);
        }

        return (bool) preg_match('/^(\S+\s+){4}\S+$/', $expr);
    }

    public function getNextRunFormatted(array $task): ?string
    {
        if (empty($task['cron_enabled']) || empty($task['cron_expression'])) {
            return null;
        }
        if (class_exists(CronExpression::class) && CronExpression::isValidExpression($task['cron_expression'])) {
            try {
                $cron = new CronExpression($task['cron_expression']);
                return $cron->getNextRunDate()->format('Y-m-d H:i');
            } catch (\Throwable) {
                return null;
            }
        }

        return null;
    }

    private function normalizeTask(array $task): array
    {
        $id   = (string) ($task['id'] ?? 'task');
        $name = (string) ($task['name'] ?? $id);

        $slaWindow = (string) ($task['sla_window'] ?? '30d');
        if (! in_array($slaWindow, ['24h', '7d', '30d', '90d', '365d'], true)) {
            $slaWindow = '30d';
        }

        $freqProfile = strtolower((string) ($task['frequency_profile'] ?? ($task['cron_preset'] ?? 'daily')));
        if (! in_array($freqProfile, ['daily', 'weekly', 'monthly', 'quarterly', 'custom'], true)) {
            $freqProfile = 'daily';
        }

        $routingMode = (string) ($task['routing_mode'] ?? 'exceptions');
        if (! in_array($routingMode, ['exceptions', 'full'], true)) {
            $routingMode = 'exceptions';
        }

        $powerMode = (string) ($task['power_mode'] ?? 'exceptions');
        if (! in_array($powerMode, ['exceptions', 'full'], true)) {
            $powerMode = 'exceptions';
        }

        $reportFormat = strtolower((string) ($task['report_format'] ?? 'pdf'));
        if (! in_array($reportFormat, ['pdf', 'pdf_html', 'html'], true)) {
            $reportFormat = 'pdf';
        }

        $criticalAssets = [];
        if (is_array($task['critical_assets'] ?? null)) {
            foreach ($task['critical_assets'] as $ca) {
                if (! is_array($ca)) {
                    continue;
                }
                $did  = (int) ($ca['device_id'] ?? 0);
                $host = trim((string) ($ca['hostname'] ?? ''));
                if ($did <= 0 && $host === '') {
                    continue;
                }
                $role = strtolower(trim((string) ($ca['role'] ?? 'auto')));
                if (! in_array($role, ['auto', 'firewall', 'network', 'wireless', 'storage', 'power', 'server'], true)) {
                    $role = 'auto';
                }
                $rawGraphs = $ca['graphs'] ?? [];
                if (is_string($rawGraphs)) {
                    $rawGraphs = preg_split('/[\s,;]+/', trim($rawGraphs)) ?: [];
                }
                $graphs = [];
                if (is_array($rawGraphs)) {
                    foreach ($rawGraphs as $g) {
                        $cg = preg_replace('/[^a-zA-Z0-9_-]/', '', (string) $g);
                        if ($cg !== '') {
                            $graphs[] = $cg;
                        }
                    }
                }
                $criticalAssets[] = [
                    'device_id'  => $did,
                    'hostname'   => $host,
                    'role'       => $role,
                    'label'      => trim((string) ($ca['label'] ?? '')),
                    'graphs'     => array_values(array_unique($graphs)),
                    'max_graphs' => max(1, min(4, (int) ($ca['max_graphs'] ?? 2))),
                ];
            }
        }

        return [
            'id'                      => $id,
            'name'                    => $name,
            'frequency_profile'       => $freqProfile,
            'subject'                 => (string) ($task['subject'] ?? "Infrastructure Report - {$name}"),
            'receiver_email'          => (string) ($task['receiver_email'] ?? ''),
            'from_time'               => (string) ($task['from_time'] ?? '-24h'),
            'to_time'                 => (string) ($task['to_time'] ?? 'now'),
            'img_width'               => max(300, min(2000, (int) ($task['img_width'] ?? 900))),
            'img_height'              => max(100, min(1000, (int) ($task['img_height'] ?? 225))),
            'layout_columns'          => ((int) ($task['layout_columns'] ?? 1) === 2) ? 2 : 1,
            'report_format'           => $reportFormat,
            'append_date_subject'     => array_key_exists('append_date_subject', $task) ? (bool) $task['append_date_subject'] : true,
            'archive_on_run'          => array_key_exists('archive_on_run', $task) ? (bool) $task['archive_on_run'] : true,
            'include_kpi_banner'      => array_key_exists('include_kpi_banner', $task) ? (bool) $task['include_kpi_banner'] : true,
            'include_critical_assets' => array_key_exists('include_critical_assets', $task) ? (bool) $task['include_critical_assets'] : true,

            // Scope & Hygiene Filters
            'exclude_regex'           => trim((string) ($task['exclude_regex'] ?? '')),
            'exclude_stale_days'      => max(0, min(365, (int) ($task['exclude_stale_days'] ?? 30))),
            'strip_domain'            => trim((string) ($task['strip_domain'] ?? '')),

            // Category 1: Availability & SLA
            'include_sla'             => (bool) ($task['include_sla'] ?? false),
            'sla_window'              => $slaWindow,
            'sla_worst_limit'         => max(5, min(100, (int) ($task['sla_worst_limit'] ?? 15))),

            // Category 2: Fleet Status & Reboots
            'include_device_summary'  => array_key_exists('include_device_summary', $task) ? (bool) $task['include_device_summary'] : true,
            'include_reboots_24h'     => array_key_exists('include_reboots_24h', $task) ? (bool) $task['include_reboots_24h'] : true,

            // Category 3: Interfaces, Errors & Saturation
            'include_port_errors'     => array_key_exists('include_port_errors', $task) ? (bool) $task['include_port_errors'] : true,
            'port_errors_limit'       => max(5, min(100, (int) ($task['port_errors_limit'] ?? 15))),
            'include_port_saturation' => (bool) ($task['include_port_saturation'] ?? false),
            'port_sat_threshold'      => max(10, min(100, (int) ($task['port_sat_threshold'] ?? 70))),
            'port_sat_limit'          => max(5, min(50, (int) ($task['port_sat_limit'] ?? 15))),

            // Category 4: Routing & Core
            'include_routing'         => array_key_exists('include_routing', $task) ? (bool) $task['include_routing'] : true,
            'routing_mode'            => $routingMode, // exceptions | full

            // Category 5: Security (PAN-OS), Wi-Fi & Linux Apps
            'include_security_wifi'   => (bool) ($task['include_security_wifi'] ?? false),

            // Category 6: Compute, Storage, OOB Hardware (iDRAC/CIMC/SAN) & SFP dBm
            'include_system_health'   => array_key_exists('include_system_health', $task) ? (bool) $task['include_system_health'] : true,
            'cpu_warn_pct'            => max(50, min(100, (int) ($task['cpu_warn_pct'] ?? 85))),
            'mem_warn_pct'            => max(50, min(100, (int) ($task['mem_warn_pct'] ?? 90))),
            'disk_warn_pct'           => max(50, min(100, (int) ($task['disk_warn_pct'] ?? 85))),

            // Category 7: Power, UPS & PDU
            'include_power_ups'       => array_key_exists('include_power_ups', $task) ? (bool) $task['include_power_ups'] : true,
            'power_mode'              => $powerMode, // exceptions | full

            // Schedule & Execution State
            'cron_enabled'            => (bool) ($task['cron_enabled'] ?? false),
            'cron_preset'             => (string) ($task['cron_preset'] ?? 'daily'),
            'cron_time'               => (string) ($task['cron_time'] ?? '08:00'),
            'cron_day'                => (string) ($task['cron_day'] ?? '1'),
            'cron_expression'         => (string) ($task['cron_expression'] ?? '0 8 * * *'),
            'last_run_at'             => $task['last_run_at'] ?? null,
            'last_run_status'         => $task['last_run_status'] ?? null,
            'last_run_minute'         => $task['last_run_minute'] ?? null,

            // Critical Assets & Pinned Charts
            'critical_assets'         => $criticalAssets,
            'ports'                   => is_array($task['ports'] ?? null) ? array_values($task['ports']) : [],
            'pinned_graphs'           => is_array($task['pinned_graphs'] ?? null) ? array_values($task['pinned_graphs']) : [],
        ];
    }

    private function resolveTaskPath(string $taskId): ?string
    {
        if (! $this->isValidTaskId($taskId)) {
            return null;
        }
        $this->ensureDirectories();
        $baseReal = realpath($this->tasksDir);
        if ($baseReal === false) {
            return null;
        }

        return $baseReal . DIRECTORY_SEPARATOR . $taskId . '.json';
    }

    private function ensureDirectories(): void
    {
        if (! is_dir($this->baseDir)) {
            @mkdir($this->baseDir, 0775, true);
        }
        if (! is_dir($this->tasksDir)) {
            @mkdir($this->tasksDir, 0775, true);
        }
    }

    private function writeAtomicJson(string $path, array $data): void
    {
        $this->ensureDirectories();
        $tmp  = $path . '.tmp.' . uniqid('', true);
        $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        if ($json === false || @file_put_contents($tmp, $json) === false) {
            @unlink($tmp);
            throw new \RuntimeException("Unable to write configuration file: {$path}");
        }
        @chmod($tmp, 0664);
        if (! @rename($tmp, $path)) {
            @unlink($tmp);
            throw new \RuntimeException("Unable to commit configuration file: {$path}");
        }
    }

    private function encryptValue(string $plain): string
    {
        if ($plain === '') {
            return '';
        }
        try {
            return encrypt($plain);
        } catch (\Throwable) {
            return base64_encode($plain);
        }
    }

    private function decryptValue(string $stored): string
    {
        if ($stored === '') {
            return '';
        }
        try {
            return (string) decrypt($stored);
        } catch (\Throwable) {
            $decoded = base64_decode($stored, true);
            return ($decoded !== false && preg_match('//u', $decoded)) ? $decoded : $stored;
        }
    }
}
