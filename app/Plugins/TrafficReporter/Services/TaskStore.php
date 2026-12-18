<?php

namespace App\Plugins\TrafficReporter\Services;

use Cron\CronExpression;
use Illuminate\Support\Facades\Crypt;

class TaskStore
{
    private string $baseDir;
    private string $tasksDir;
    private string $globalFile;
    private string $logFile;

    public function __construct()
    {
        $this->baseDir = storage_path('app/traffic-reporter');
        $this->tasksDir = $this->baseDir . '/tasks';
        $this->globalFile = $this->baseDir . '/global_settings.json';
        $this->logFile = $this->baseDir . '/run.log';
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
        return (bool) preg_match('/^[a-zA-Z0-9_-]{1,64}$/', $taskId);
    }

    public function appendLog(string $line): void
    {
        $timestamp = date('Y-m-d H:i:s');
        $entry = "[{$timestamp}] {$line}\n";
        @file_put_contents($this->logFile, $entry, FILE_APPEND | LOCK_EX);
        @chmod($this->logFile, 0640);
    }

    public function getRecentLogs(int $maxLines = 100): string
    {
        if (! is_file($this->logFile) || ! is_readable($this->logFile)) {
            return 'No scheduled or manual execution logs recorded yet.';
        }
        $lines = file($this->logFile) ?: [];
        return implode('', array_slice($lines, -$maxLines));
    }

    public static function readLibreNmsMailConfig(): array
    {
        $get = static function (string $key, $default = null) {
            if (class_exists(\App\Facades\LibrenmsConfig::class)) {
                return \App\Facades\LibrenmsConfig::get($key, $default);
            }
            if (class_exists(\LibreNMS\Config::class)) {
                return \LibreNMS\Config::get($key, $default);
            }
            return $default;
        };

        return [
            'backend'       => strtolower((string) $get('email_backend', 'mail')),
            'from_email'    => (string) $get('email_from', 'librenms@localhost'),
            'from_name'     => (string) $get('email_user', 'LibreNMS'),
            'sendmail_path' => (string) $get('email_sendmail_path', '/usr/sbin/sendmail'),
            'smtp_host'     => (string) $get('email_smtp_host', 'localhost'),
            'smtp_port'     => (int) $get('email_smtp_port', 25),
            'smtp_timeout'  => (int) $get('email_smtp_timeout', 15),
            'smtp_secure'   => strtolower((string) $get('email_smtp_secure', '')),
            'smtp_autotls'  => (bool) $get('email_smtp_autotls', false),
            'smtp_auth'     => (bool) $get('email_smtp_auth', false),
            'smtp_username' => (string) $get('email_smtp_username', ''),
            'smtp_password' => (string) $get('email_smtp_password', ''),
        ];
    }

    public function getLibreNmsMailSummary(): array
    {
        $cfg = self::readLibreNmsMailConfig();
        $cfg['has_password'] = ! empty($cfg['smtp_password']);
        unset($cfg['smtp_password']);
        return $cfg;
    }

    public function getGlobalConfig(): array
    {
        $defaultUrl = function_exists('url') ? url('/') : 'http://127.0.0.1';
        $defaults = [
            'librenms_url'         => $defaultUrl,
            'api_token'            => '',
            'verify_tls'           => true,
            'mail_mode'            => 'librenms', // librenms | local | custom
            'local_transport'      => 'smtp',     // smtp | sendmail
            'sendmail_path'        => '/usr/sbin/sendmail',
            'smtp_server'          => '127.0.0.1',
            'smtp_port'            => 25,
            'smtp_encryption'      => 'none',     // none | tls | ssl
            'smtp_auth'            => false,
            'smtp_username'        => '',
            'smtp_password'        => '',
            'from_email'           => 'librenms@localhost',
            'from_name'            => 'LibreNMS Traffic Reporter',
        ];

        if (! is_file($this->globalFile)) {
            return $defaults;
        }

        $raw = json_decode((string) file_get_contents($this->globalFile), true);
        if (! is_array($raw)) {
            return $defaults;
        }

        $merged = array_merge($defaults, $raw);
        $merged['api_token'] = $this->decryptValue((string) ($raw['api_token_enc'] ?? ($raw['api_token'] ?? '')));
        $merged['smtp_password'] = $this->decryptValue((string) ($raw['smtp_password_enc'] ?? ($raw['smtp_password'] ?? '')));
        unset($merged['api_token_enc'], $merged['smtp_password_enc']);

        return $merged;
    }

    public function saveGlobalConfig(array $input): void
    {
        $existing = $this->getGlobalConfig();

        $url = trim((string) ($input['librenms_url'] ?? $existing['librenms_url']));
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
        if ($fromEmail !== '' && ! filter_var($fromEmail, FILTER_VALIDATE_EMAIL)) {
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

        $newPass = (string) ($input['smtp_password'] ?? '');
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
            'from_name'         => trim((string) ($input['from_name'] ?? 'LibreNMS Traffic Reporter')),
        ];

        $this->writeAtomicJson($this->globalFile, $toSave);
    }

    public function getTasks(): array
    {
        $tasks = [];
        $files = glob($this->tasksDir . '/*.json') ?: [];

        foreach ($files as $file) {
            $task = json_decode((string) file_get_contents($file), true);
            if (! is_array($task) || ! isset($task['id']) || ! $this->isValidTaskId((string) $task['id'])) {
                continue;
            }
            $tasks[$task['id']] = $this->normalizeTask($task);
        }

        ksort($tasks);
        return $tasks;
    }

    public function getTask(string $taskId): ?array
    {
        $path = $this->resolveTaskPath($taskId);
        if (! $path || ! is_file($path)) {
            return null;
        }
        $task = json_decode((string) file_get_contents($path), true);
        return is_array($task) ? $this->normalizeTask($task) : null;
    }

    public function createTask(string $taskId, string $taskName): bool
    {
        $path = $this->resolveTaskPath($taskId);
        if (! $path || is_file($path)) {
            return false;
        }

        $task = $this->normalizeTask([
            'id'   => $taskId,
            'name' => $taskName,
            'subject' => "Traffic & SLA Report - {$taskName}",
        ]);

        $this->writeAtomicJson($path, $task);
        return true;
    }

    public function cloneTask(string $sourceId, string $newId, string $newName): bool
    {
        $source = $this->getTask($sourceId);
        $targetPath = $this->resolveTaskPath($newId);
        if (! $source || ! $targetPath || is_file($targetPath)) {
            return false;
        }

        $source['id'] = $newId;
        $source['name'] = $newName;
        $source['cron_enabled'] = false;
        $source['last_run_at'] = null;
        $source['last_run_minute'] = null;

        $this->writeAtomicJson($targetPath, $source);
        return true;
    }

    public function deleteTask(string $taskId): bool
    {
        $path = $this->resolveTaskPath($taskId);
        if (! $path || ! is_file($path)) {
            return false;
        }
        return @unlink($path);
    }

    public function saveTask(string $taskId, array $task): void
    {
        $path = $this->resolveTaskPath($taskId);
        if (! $path) {
            throw new \InvalidArgumentException('Invalid Task ID.');
        }
        $this->writeAtomicJson($path, $this->normalizeTask($task));
    }

    public function validateCronExpression(string $expr): bool
    {
        $expr = trim($expr);
        if (class_exists(CronExpression::class)) {
            return CronExpression::isValidExpression($expr);
        }

        $parts = preg_split('/\s+/', $expr);
        if (! $parts || count($parts) !== 5) {
            return false;
        }
        foreach ($parts as $part) {
            if (! preg_match('/^(?:\*|\d+(?:-\d+)?)(?:\/\d+)?(?:,(?:\*|\d+(?:-\d+)?)(?:\/\d+)?)*$/', $part)) {
                return false;
            }
        }
        return true;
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
        $id = (string) ($task['id'] ?? 'task');
        $name = (string) ($task['name'] ?? $id);
        $slaWindow = (string) ($task['sla_window'] ?? '90d');
        if (! in_array($slaWindow, ['24h', '7d', '30d', '90d', '365d'], true)) {
            $slaWindow = '90d';
        }

        return [
            'id'                  => $id,
            'name'                => $name,
            'subject'             => (string) ($task['subject'] ?? "Traffic & SLA Report - {$name}"),
            'receiver_email'      => (string) ($task['receiver_email'] ?? ''),
            'from_time'           => (string) ($task['from_time'] ?? '-24h'),
            'to_time'             => (string) ($task['to_time'] ?? 'now'),
            'img_width'           => max(300, min(2000, (int) ($task['img_width'] ?? 900))),
            'img_height'          => max(100, min(1000, (int) ($task['img_height'] ?? 225))),
            'layout_columns'      => ((int) ($task['layout_columns'] ?? 1) === 2) ? 2 : 1,
            'include_sla'         => (bool) ($task['include_sla'] ?? false),
            'sla_window'          => $slaWindow,
            'sla_worst_limit'     => max(5, min(100, (int) ($task['sla_worst_limit'] ?? 15))),
            'include_device_summary' => array_key_exists('include_device_summary', $task) ? (bool) $task['include_device_summary'] : true,
            'include_port_errors'    => array_key_exists('include_port_errors', $task) ? (bool) $task['include_port_errors'] : true,
            'port_errors_limit'      => max(5, min(100, (int) ($task['port_errors_limit'] ?? 15))),
            'include_routing'        => array_key_exists('include_routing', $task) ? (bool) $task['include_routing'] : true,
            'cron_enabled'        => (bool) ($task['cron_enabled'] ?? false),
            'cron_preset'         => (string) ($task['cron_preset'] ?? 'daily'),
            'cron_time'           => (string) ($task['cron_time'] ?? '08:00'),
            'cron_day'            => (string) ($task['cron_day'] ?? '1'),
            'cron_expression'     => (string) ($task['cron_expression'] ?? '0 8 * * *'),
            'last_run_at'         => $task['last_run_at'] ?? null,
            'last_run_status'     => $task['last_run_status'] ?? null,
            'last_run_minute'     => $task['last_run_minute'] ?? null,
            'ports'               => is_array($task['ports'] ?? null) ? array_values($task['ports']) : [],
        ];
    }

    private function resolveTaskPath(string $taskId): ?string
    {
        if (! $this->isValidTaskId($taskId)) {
            return null;
        }
        $baseReal = realpath($this->tasksDir);
        if ($baseReal === false) {
            return null;
        }
        return $baseReal . DIRECTORY_SEPARATOR . $taskId . '.json';
    }

    private function ensureDirectories(): void
    {
        if (! is_dir($this->baseDir)) {
            @mkdir($this->baseDir, 0750, true);
        }
        if (! is_dir($this->tasksDir)) {
            @mkdir($this->tasksDir, 0750, true);
        }
    }

    private function writeAtomicJson(string $path, array $data): void
    {
        $tmp = $path . '.tmp.' . bin2hex(random_bytes(4));
        $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if (file_put_contents($tmp, $json) === false) {
            throw new \RuntimeException("Unable to write configuration file: {$path}");
        }
        @chmod($tmp, 0640);
        if (! @rename($tmp, $path)) {
            @unlink($tmp);
            throw new \RuntimeException("Unable to finalize configuration file: {$path}");
        }
    }

    private function encryptValue(string $plain): string
    {
        if ($plain === '') {
            return '';
        }
        try {
            return 'enc:' . Crypt::encryptString($plain);
        } catch (\Throwable) {
            return $plain;
        }
    }

    private function decryptValue(string $stored): string
    {
        if ($stored === '') {
            return '';
        }
        if (str_starts_with($stored, 'enc:')) {
            try {
                return Crypt::decryptString(substr($stored, 4));
            } catch (\Throwable) {
                return '';
            }
        }
        return $stored;
    }
}
