<?php

namespace Skollrc\LnmsRepportPlugin\Services;

class ArchiveService
{
    protected string $archiveDir;

    /** Retention limits per frequency preset */
    protected array $retentionByFrequency = [
        'daily'     => 60,
        'weekly'    => 52,
        'monthly'   => 36,
        'quarterly' => 20,
        'custom'    => 40,
    ];

    public function __construct(?string $baseDir = null)
    {
        $base = $baseDir ?: storage_path('app/lnms-repport-plugin');
        $this->archiveDir = rtrim($base, '/') . '/archives';
        if (! is_dir($this->archiveDir)) {
            @mkdir($this->archiveDir, 0775, true);
        }
    }

    public function getArchiveDir(): string
    {
        return $this->archiveDir;
    }

    public function isValidArchiveId(string $id): bool
    {
        return (bool) preg_match('/^[a-zA-Z0-9_-]{8,80}$/', $id);
    }

    /**
     * Save an HTML snapshot, optional PDF binary, and KPI metadata JSON, then apply retention.
     */
    public function saveSnapshot(
        array $task,
        string $html,
        array $kpis = [],
        string $deliveryStatus = 'archived',
        ?string $pdfBytes = null
    ): ?array {
        if (! is_dir($this->archiveDir) && ! @mkdir($this->archiveDir, 0775, true)) {
            return null;
        }

        $taskId    = preg_replace('/[^a-zA-Z0-9_-]/', '', (string) ($task['id'] ?? 'task')) ?: 'task';
        $frequency = $this->normalizeFrequency((string) ($task['frequency_profile'] ?? $task['cron_preset'] ?? 'daily'));
        $now       = time();
        $stamp     = date('Ymd_His', $now);
        $rand      = substr(bin2hex(random_bytes(3)), 0, 6);
        $id        = "{$stamp}_{$frequency}_{$taskId}_{$rand}";

        $htmlPath = "{$this->archiveDir}/{$id}.html";
        $pdfPath  = "{$this->archiveDir}/{$id}.pdf";
        $metaPath = "{$this->archiveDir}/{$id}.json";

        if (@file_put_contents($htmlPath, $html) === false) {
            return null;
        }
        @chmod($htmlPath, 0664);

        $hasPdf  = false;
        $pdfSize = 0;
        if ($pdfBytes !== null && $pdfBytes !== '') {
            if (@file_put_contents($pdfPath, $pdfBytes) !== false) {
                @chmod($pdfPath, 0664);
                $hasPdf  = true;
                $pdfSize = strlen($pdfBytes);
            }
        }

        $meta = [
            'id'              => $id,
            'task_id'         => (string) ($task['id'] ?? $taskId),
            'task_name'       => (string) ($task['name'] ?? $taskId),
            'subject'         => (string) ($task['subject'] ?? 'Infrastructure Report'),
            'frequency'       => $frequency,
            'created_at'      => date('Y-m-d H:i:s', $now),
            'timestamp'       => $now,
            'delivery_status' => $deliveryStatus,
            'recipients'      => (string) ($task['receiver_email'] ?? ''),
            'size_bytes'      => strlen($html),
            'has_pdf'         => $hasPdf,
            'pdf_size_bytes'  => $pdfSize,
            'kpis'            => $kpis,
        ];

        @file_put_contents($metaPath, json_encode($meta, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        @chmod($metaPath, 0664);

        $this->enforceRetention($frequency);

        return $meta;
    }

    /**
     * List archived reports, optionally filtered by frequency or task_id.
     */
    public function listSnapshots(?string $frequency = null, ?string $taskId = null, int $limit = 150): array
    {
        if (! is_dir($this->archiveDir)) {
            return [];
        }

        $files = glob($this->archiveDir . '/*.json') ?: [];
        rsort($files);

        $items = [];
        foreach ($files as $file) {
            $raw = @file_get_contents($file);
            if ($raw === false) {
                continue;
            }
            $meta = json_decode($raw, true);
            if (! is_array($meta) || empty($meta['id'])) {
                continue;
            }

            if ($frequency !== null && $frequency !== '' && $frequency !== 'all') {
                if (($meta['frequency'] ?? '') !== $frequency) {
                    continue;
                }
            }

            if ($taskId !== null && $taskId !== '' && $taskId !== 'all') {
                if (($meta['task_id'] ?? '') !== $taskId) {
                    continue;
                }
            }

            $meta['has_pdf'] = ! empty($meta['has_pdf']) || is_file("{$this->archiveDir}/{$meta['id']}.pdf");
            $items[]         = $meta;
            if (count($items) >= $limit) {
                break;
            }
        }

        usort($items, static fn (array $a, array $b): int => ((int) ($b['timestamp'] ?? 0)) <=> ((int) ($a['timestamp'] ?? 0)));

        return $items;
    }

    /**
     * Return the most recent previous snapshot for a given task (to compute KPI deltas).
     */
    public function getLatestSnapshotForTask(string $taskId): ?array
    {
        $list = $this->listSnapshots(null, $taskId, 1);
        return $list[0] ?? null;
    }

    public function getSnapshotMeta(string $id): ?array
    {
        if (! $this->isValidArchiveId($id)) {
            return null;
        }
        $metaPath = "{$this->archiveDir}/{$id}.json";
        if (! is_file($metaPath)) {
            return null;
        }
        $data = json_decode((string) @file_get_contents($metaPath), true);
        if (! is_array($data)) {
            return null;
        }
        $data['has_pdf'] = ! empty($data['has_pdf']) || is_file("{$this->archiveDir}/{$id}.pdf");
        return $data;
    }

    public function getSnapshotHtml(string $id): ?string
    {
        if (! $this->isValidArchiveId($id)) {
            return null;
        }
        $htmlPath = "{$this->archiveDir}/{$id}.html";
        if (! is_file($htmlPath)) {
            return null;
        }
        $content = @file_get_contents($htmlPath);
        return $content !== false ? $content : null;
    }

    public function getSnapshotPdf(string $id): ?string
    {
        if (! $this->isValidArchiveId($id)) {
            return null;
        }
        $pdfPath = "{$this->archiveDir}/{$id}.pdf";
        if (! is_file($pdfPath)) {
            return null;
        }
        $content = @file_get_contents($pdfPath);
        return ($content !== false && $content !== '') ? $content : null;
    }

    public function deleteSnapshot(string $id): bool
    {
        if (! $this->isValidArchiveId($id)) {
            return false;
        }
        $htmlPath = "{$this->archiveDir}/{$id}.html";
        $pdfPath  = "{$this->archiveDir}/{$id}.pdf";
        $metaPath = "{$this->archiveDir}/{$id}.json";
        $deleted  = false;

        if (is_file($htmlPath)) {
            $deleted = @unlink($htmlPath) || $deleted;
        }
        if (is_file($pdfPath)) {
            $deleted = @unlink($pdfPath) || $deleted;
        }
        if (is_file($metaPath)) {
            $deleted = @unlink($metaPath) || $deleted;
        }

        return $deleted;
    }

    protected function normalizeFrequency(string $freq): string
    {
        $freq = strtolower(trim($freq));
        if (in_array($freq, ['daily', 'weekly', 'monthly', 'quarterly'], true)) {
            return $freq;
        }
        return 'custom';
    }

    protected function enforceRetention(string $frequency): void
    {
        $max  = $this->retentionByFrequency[$frequency] ?? 40;
        $list = $this->listSnapshots($frequency, null, 1000);
        if (count($list) <= $max) {
            return;
        }

        $toRemove = array_slice($list, $max);
        foreach ($toRemove as $item) {
            if (! empty($item['id'])) {
                $this->deleteSnapshot((string) $item['id']);
            }
        }
    }
}
