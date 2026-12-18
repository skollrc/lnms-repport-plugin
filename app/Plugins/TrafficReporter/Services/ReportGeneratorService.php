<?php

namespace App\Plugins\TrafficReporter\Services;

use Exception;
use PHPMailer\PHPMailer\PHPMailer;

class ReportGeneratorService
{
    protected array $config;
    protected array $librenmsMail;
    protected AvailabilityService $availabilityService;

    public function __construct(array $config, array $librenmsMail, AvailabilityService $availabilityService)
    {
        $this->config = $config;
        $this->librenmsMail = $librenmsMail;
        $this->availabilityService = $availabilityService;
    }

    public function detectRasterSubtype(string $bytes): ?string
    {
        if (str_starts_with($bytes, "\x89PNG\r\n\x1a\n")) {
            return 'png';
        }
        if (str_starts_with($bytes, "\xff\xd8\xff")) {
            return 'jpeg';
        }
        if (str_starts_with($bytes, 'GIF87a') || str_starts_with($bytes, 'GIF89a')) {
            return 'gif';
        }
        return null;
    }

    public function generateCid(string $domain = 'librenms.local'): string
    {
        return 'chart_' . bin2hex(random_bytes(12)) . '@' . $domain;
    }

    /**
     * Generate HTML preview or send the report email (Traffic charts + optional SLA section).
     */
    public function generateAndSend(array $task, bool $isPreview = false): array
    {
        $librenmsUrl    = rtrim((string) ($this->config['librenms_url'] ?? 'http://127.0.0.1'), '/');
        $apiToken       = (string) ($this->config['api_token'] ?? '');
        $verifyTls      = (bool) ($this->config['verify_tls'] ?? true);
        $ports          = is_array($task['ports'] ?? null) ? $task['ports'] : [];
        $includeSla     = ! empty($task['include_sla']);
        $includeInfra   = (bool) ($task['include_device_summary'] ?? true)
            || (bool) ($task['include_port_errors'] ?? true)
            || (bool) ($task['include_routing'] ?? true);
        $slaWindow      = (string) ($task['sla_window'] ?? '90d');
        $slaWorstLimit  = max(5, min(100, (int) ($task['sla_worst_limit'] ?? 15)));
        $receiver       = (string) ($task['receiver_email'] ?? '');
        $subject        = (string) ($task['subject'] ?? 'LibreNMS Traffic & SLA Report');
        $fromTime       = (string) ($task['from_time'] ?? '-24h');
        $toTime         = (string) ($task['to_time'] ?? 'now');
        $imgWidth       = max(300, min(2000, (int) ($task['img_width'] ?? 900)));
        $imgHeight      = max(100, min(1000, (int) ($task['img_height'] ?? 225)));
        $layoutColumns  = ((int) ($task['layout_columns'] ?? 1) === 2) ? 2 : 1;

        if (empty($ports) && ! $includeSla && ! $includeInfra) {
            return [
                'success' => false,
                'message' => 'This task has neither monitored ports nor SLA Availability summary enabled.',
            ];
        }

        if (! empty($ports) && $apiToken === '') {
            return [
                'success' => false,
                'message' => 'LibreNMS API Token is missing in Global Settings (required to fetch port graphs).',
            ];
        }

        $fetchedCharts = [];
        $logs = [];

        foreach ($ports as $port) {
            $portId = (int) ($port['id'] ?? 0);
            if ($portId <= 0) {
                continue;
            }
            $desc1 = (string) ($port['desc1'] ?? "Port {$portId}");
            $desc2 = trim((string) ($port['desc2'] ?? ''));
            $title = $desc2 !== '' ? "{$desc1} ({$desc2})" : $desc1;

            try {
                $infoUrl = "{$librenmsUrl}/api/v0/ports/{$portId}";
                $infoData = $this->httpGetJson($infoUrl, $apiToken, $verifyTls);
                if (! $infoData || empty($infoData['port'][0])) {
                    $logs[] = "Port {$portId}: metadata lookup returned empty.";
                    continue;
                }

                $portInfo = $infoData['port'][0];
                $deviceId = (int) ($portInfo['device_id'] ?? 0);
                $ifNameRaw = (string) ($portInfo['ifName'] ?? '');
                $ifNameEnc = rawurlencode($ifNameRaw);

                $queryParams = http_build_query([
                    'from'   => $fromTime,
                    'to'     => $toTime,
                    'width'  => $imgWidth,
                    'height' => $imgHeight,
                ]);

                $graphUrl = "{$librenmsUrl}/api/v0/devices/{$deviceId}/ports/{$portId}/port_bits?{$queryParams}";
                $imgBytes = $this->httpGetRaw($graphUrl, $apiToken, $verifyTls);
                $subtype  = $imgBytes ? $this->detectRasterSubtype($imgBytes) : null;

                if (! $subtype && $ifNameEnc !== '') {
                    $graphUrlAlt = "{$librenmsUrl}/api/v0/devices/{$deviceId}/ports/{$ifNameEnc}/port_bits?{$queryParams}";
                    $imgBytes = $this->httpGetRaw($graphUrlAlt, $apiToken, $verifyTls);
                    $subtype  = $imgBytes ? $this->detectRasterSubtype($imgBytes) : null;
                }

                if ($imgBytes && $subtype) {
                    $fetchedCharts[] = [
                        'title'   => $title,
                        'cid'     => $this->generateCid(),
                        'bytes'   => $imgBytes,
                        'subtype' => $subtype,
                    ];
                    $kb = round(strlen($imgBytes) / 1024, 1);
                    $logs[] = "Port {$portId} ({$ifNameRaw}): fetched [{$subtype}, {$kb} KB]";
                } else {
                    $logs[] = "Port {$portId} ({$ifNameRaw}): graph fetch failed or returned non-image response.";
                }
            } catch (Exception $e) {
                $logs[] = "Port {$portId}: exception ({$e->getMessage()})";
            }

            usleep(150000);
        }

        $slaData = $includeSla ? $this->availabilityService->getSummary() : null;

        $infraHtml = '';
        if ($includeInfra) {
            $publicBaseUrl = $librenmsUrl;
            if (class_exists(\App\Facades\LibrenmsConfig::class)) {
                $cfgBase = (string) \App\Facades\LibrenmsConfig::get('base_url');
                if ($cfgBase !== '') {
                    $publicBaseUrl = rtrim($cfgBase, '/');
                }
            }
            $infraHtml = (new InfraReportService())->renderHtmlBlocks($task, $publicBaseUrl);
        }

        if (empty($fetchedCharts) && ! $slaData && $infraHtml === '') {
            return [
                'success' => false,
                'message' => 'No valid port graphs could be retrieved from LibreNMS API.',
                'logs'    => $logs,
            ];
        }

        $htmlBody = $this->buildHtmlReport(
            $subject,
            $fetchedCharts,
            $layoutColumns,
            $isPreview,
            $slaData,
            $slaWindow,
            $slaWorstLimit,
            $infraHtml
        );

        if ($isPreview) {
            return [
                'success' => true,
                'message' => 'Preview generated.',
                'html'    => $htmlBody,
                'logs'    => $logs,
            ];
        }

        if (trim($receiver) === '') {
            return [
                'success' => false,
                'message' => 'No recipient email addresses configured on this task.',
                'logs'    => $logs,
            ];
        }

        $plainText = $this->buildPlainTextAlternative($subject, $fetchedCharts, $slaData, $slaWindow);
        $mailRes = $this->sendCompatibleMail($receiver, $subject, $htmlBody, $plainText, $fetchedCharts);
        $mailRes['logs'] = array_merge($logs, [$mailRes['message']]);

        return $mailRes;
    }

    protected function formatPct(?float $val): string
    {
        return $val === null ? 'N/A' : number_format($val, 3) . '%';
    }

    protected function badgeColor(?float $val): string
    {
        if ($val === null) {
            return '#7f8c8d';
        }
        if ($val >= 99.9) {
            return '#1e8449';
        }
        if ($val >= 99.0) {
            return '#d68910';
        }
        return '#c0392b';
    }

    protected function buildSlaHtmlSection(array $sla, string $primaryWindow, int $worstLimit, int $tableWidth): string
    {
        $g = $sla['global'];
        $primaryVal = $g[$primaryWindow] ?? $g['30d'] ?? null;
        $primaryColor = $this->badgeColor($primaryVal);

        $html = "<table width=\"{$tableWidth}\" align=\"center\" border=\"0\" cellpadding=\"8\" cellspacing=\"0\" style=\"width:{$tableWidth}px; margin:0 auto 22px auto; border:1px solid #dce1e5; background:#fafbfc;\">"
            . "<tr style=\"background:#2c3e50; color:#ffffff;\">"
            . "<td colspan=\"6\" style=\"font-size:15px; font-weight:bold; padding:10px 12px;\">"
            . "IT Infrastructure SLA &amp; Availability Summary ({$sla['device_count']} Active Devices: {$sla['up_count']} Up / {$sla['down_count']} Down)"
            . "</td></tr>"
            . "<tr style=\"background:#ecf0f1; font-size:12px; font-weight:bold; text-align:center;\">"
            . "<td>Global IT Focus ({$primaryWindow})</td><td>Last 24h</td><td>Last 7d</td><td>Last 30d</td><td>Last 90d</td><td>Last 365d</td>"
            . "</tr>"
            . "<tr style=\"text-align:center; font-size:14px; font-weight:bold; background:#ffffff;\">"
            . "<td style=\"color:{$primaryColor}; font-size:16px;\">{$this->formatPct($primaryVal)}</td>"
            . "<td>{$this->formatPct($g['24h'])}</td>"
            . "<td>{$this->formatPct($g['7d'])}</td>"
            . "<td>{$this->formatPct($g['30d'])}</td>"
            . "<td>{$this->formatPct($g['90d'])}</td>"
            . "<td>{$this->formatPct($g['365d'])}</td>"
            . "</tr></table>";

        // Breakdown by Device Type & OS
        if (! empty($sla['by_type_os'])) {
            $html .= "<table width=\"{$tableWidth}\" align=\"center\" border=\"0\" cellpadding=\"6\" cellspacing=\"0\" style=\"width:{$tableWidth}px; margin:0 auto 22px auto; border:1px solid #dce1e5; font-size:12px;\">"
                . "<tr style=\"background:#34495e; color:#ffffff; font-weight:bold;\">"
                . "<td style=\"width:34%;\">Availability by Device Type / OS</td>"
                . "<td align=\"center\">Devices</td>"
                . "<td align=\"center\">30 Days</td>"
                . "<td align=\"center\">90 Days</td>"
                . "<td align=\"center\">365 Days</td>"
                . "</tr>";

            foreach ($sla['by_type_os'] as $idx => $row) {
                $bg = ($idx % 2 === 0) ? '#ffffff' : '#f7f9fb';
                $label = htmlspecialchars($row['group'], ENT_QUOTES, 'UTF-8');
                $c90 = $this->badgeColor($row['availability']['90d']);
                $html .= "<tr style=\"background:{$bg};\">"
                    . "<td><b>{$label}</b></td>"
                    . "<td align=\"center\">{$row['count']} ({$row['up_count']} up)</td>"
                    . "<td align=\"center\">{$this->formatPct($row['availability']['30d'])}</td>"
                    . "<td align=\"center\" style=\"font-weight:bold; color:{$c90};\">{$this->formatPct($row['availability']['90d'])}</td>"
                    . "<td align=\"center\">{$this->formatPct($row['availability']['365d'])}</td>"
                    . "</tr>";
            }
            $html .= "</table>";
        }

        // Top Lowest-Availability Devices
        $devicesSlice = array_slice($sla['devices'], 0, $worstLimit);
        if (! empty($devicesSlice)) {
            $html .= "<table width=\"{$tableWidth}\" align=\"center\" border=\"0\" cellpadding=\"6\" cellspacing=\"0\" style=\"width:{$tableWidth}px; margin:0 auto 25px auto; border:1px solid #dce1e5; font-size:12px;\">"
                . "<tr style=\"background:#34495e; color:#ffffff; font-weight:bold;\">"
                . "<td style=\"width:28%;\">Device (Top {$worstLimit} Lowest SLA)</td>"
                . "<td style=\"width:18%;\">Type / OS</td>"
                . "<td align=\"center\">Status</td>"
                . "<td align=\"center\">30d</td>"
                . "<td align=\"center\">90d</td>"
                . "<td align=\"center\">365d</td>"
                . "<td align=\"right\">90d Downtime</td>"
                . "</tr>";

            foreach ($devicesSlice as $idx => $d) {
                $bg = ($idx % 2 === 0) ? '#ffffff' : '#f7f9fb';
                $host = htmlspecialchars($d['hostname'], ENT_QUOTES, 'UTF-8');
                $typeOs = htmlspecialchars($d['type'] . ' / ' . $d['os'], ENT_QUOTES, 'UTF-8');
                $stColor = $d['status'] === 'up' ? '#1e8449' : '#c0392b';
                $c90 = $this->badgeColor($d['availability']['90d']);
                $html .= "<tr style=\"background:{$bg};\">"
                    . "<td><b>{$host}</b></td>"
                    . "<td>{$typeOs}</td>"
                    . "<td align=\"center\" style=\"color:{$stColor}; font-weight:bold;\">" . strtoupper($d['status']) . "</td>"
                    . "<td align=\"center\">{$this->formatPct($d['availability']['30d'])}</td>"
                    . "<td align=\"center\" style=\"font-weight:bold; color:{$c90};\">{$this->formatPct($d['availability']['90d'])}</td>"
                    . "<td align=\"center\">{$this->formatPct($d['availability']['365d'])}</td>"
                    . "<td align=\"right\">{$d['downtime_90d_min']} min</td>"
                    . "</tr>";
            }
            $html .= "</table>";
        }

        return $html;
    }

    protected function buildHtmlReport(
        string $subject,
        array $charts,
        int $columns,
        bool $isPreview,
        ?array $slaData,
        string $slaWindow,
        int $slaWorstLimit,
        string $infraHtml = ''
    ): string {
        $safeSubject = htmlspecialchars($subject, ENT_QUOTES, 'UTF-8');
        $tableWidth  = $columns === 2 ? 1240 : 740;
        $cellWidth   = $columns === 2 ? 620 : 740;
        $imgDisplayW = $columns === 2 ? 590 : 720;

        $html = "<!DOCTYPE html><html><head><meta charset=\"UTF-8\"><style>
            body { font-family: 'Segoe UI', Arial, sans-serif; background-color: #f4f6f9; color: #2c3e50; padding: 15px; margin: 0; }
            .wrapper { width: {$tableWidth}px; margin: 0 auto; background: #ffffff; padding: 20px; border: 1px solid #e1e8ed; }
            h2 { text-align: center; color: #1f2d3d; margin: 0 0 20px 0; font-size: 22px; }
            .chart-title { font-size: 14px; font-weight: bold; color: #34495e; text-align: center; margin-bottom: 6px; }
        </style></head><body>
        <div class=\"wrapper\"><h2>{$safeSubject}</h2>";

        if ($slaData !== null) {
            $html .= $this->buildSlaHtmlSection($slaData, $slaWindow, $slaWorstLimit, $tableWidth);
        }

        if ($infraHtml !== '') {
            $html .= $infraHtml;
        }

        if (! empty($charts)) {
            $html .= "<table width=\"{$tableWidth}\" align=\"center\" border=\"0\" cellpadding=\"8\" cellspacing=\"0\" style=\"width: {$tableWidth}px; margin: 0 auto; table-layout: fixed;\">";
            $count = count($charts);
            for ($i = 0; $i < $count; $i += $columns) {
                $html .= '<tr>';
                for ($j = 0; $j < $columns; $j++) {
                    if ($i + $j < $count) {
                        $chart = $charts[$i + $j];
                        $safeTitle = htmlspecialchars($chart['title'], ENT_QUOTES, 'UTF-8');
                        $imgSrc = $isPreview
                            ? "data:image/{$chart['subtype']};base64," . base64_encode($chart['bytes'])
                            : "cid:{$chart['cid']}";
                        $html .= "<td width=\"{$cellWidth}\" valign=\"top\" align=\"center\" style=\"width: {$cellWidth}px;\">"
                            . "<div class=\"chart-title\">{$safeTitle}</div>"
                            . "<img src=\"{$imgSrc}\" width=\"{$imgDisplayW}\" style=\"display: block; border: 1px solid #d2d6de;\">"
                            . "</td>";
                    } else {
                        $html .= "<td width=\"{$cellWidth}\" style=\"width: {$cellWidth}px;\"></td>";
                    }
                }
                $html .= '</tr>';
            }
            $html .= '</table>';
        }

        $timestamp = date('Y-m-d H:i:s');
        $html .= "<div style=\"text-align: center; font-size: 12px; color: #888; margin-top: 25px;\">Generated by LibreNMS TrafficReporter v3.0 at {$timestamp}</div></div></body></html>";

        return $html;
    }

    protected function buildPlainTextAlternative(string $subject, array $charts, ?array $slaData, string $slaWindow): string
    {
        $lines = [
            $subject,
            'Generated at: ' . date('Y-m-d H:i:s'),
            '',
        ];

        if ($slaData !== null) {
            $g = $slaData['global'];
            $lines[] = "Global IT Availability ({$slaData['device_count']} devices): "
                . "30d=" . $this->formatPct($g['30d'])
                . " | 90d=" . $this->formatPct($g['90d'])
                . " | 365d=" . $this->formatPct($g['365d'])
                . " (Focus {$slaWindow}: " . $this->formatPct($g[$slaWindow] ?? null) . ")";
            $lines[] = '';
        }

        if (! empty($charts)) {
            $lines[] = 'Included Interface Traffic Charts:';
            foreach ($charts as $c) {
                $lines[] = '- ' . $c['title'];
            }
            $lines[] = '';
        }

        $lines[] = 'Open this message in an HTML-capable email client to view full tables and inline RRD graphs.';
        return implode("\n", $lines);
    }

    protected function sendCompatibleMail(
        string $receiver,
        string $subject,
        string $htmlBody,
        string $plainText,
        array $fetchedCharts
    ): array {
        $mail = new PHPMailer(true);
        $tempFiles = [];

        try {
            $mode = (string) ($this->config['mail_mode'] ?? 'librenms');

            if ($mode === 'librenms') {
                $lnms = $this->librenmsMail;
                $backend = (string) ($lnms['backend'] ?? 'mail');
                $fromEmail = (string) ($lnms['from_email'] ?: ($this->config['from_email'] ?? 'librenms@localhost'));
                $fromName  = (string) ($lnms['from_name'] ?: 'LibreNMS');

                if ($backend === 'sendmail') {
                    $mail->isSendmail();
                    $mail->Sendmail = (string) ($lnms['sendmail_path'] ?: '/usr/sbin/sendmail');
                } elseif ($backend === 'smtp') {
                    $mail->isSMTP();
                    $mail->Host        = (string) ($lnms['smtp_host'] ?: 'localhost');
                    $mail->Port        = (int) ($lnms['smtp_port'] ?: 25);
                    $mail->Timeout     = (int) ($lnms['smtp_timeout'] ?: 15);
                    $mail->SMTPAutoTLS = (bool) ($lnms['smtp_autotls'] ?? false);
                    $secure            = strtolower((string) ($lnms['smtp_secure'] ?? ''));
                    $mail->SMTPSecure  = in_array($secure, ['tls', 'ssl'], true) ? $secure : '';
                    $mail->SMTPAuth    = (bool) ($lnms['smtp_auth'] ?? false);
                    if ($mail->SMTPAuth) {
                        $mail->Username = (string) ($lnms['smtp_username'] ?? '');
                        $mail->Password = (string) ($lnms['smtp_password'] ?? '');
                    }
                } else {
                    $mail->isMail();
                }
            } elseif ($mode === 'local') {
                $fromEmail = (string) ($this->config['from_email'] ?? 'librenms@localhost');
                $fromName  = (string) ($this->config['from_name'] ?? 'LibreNMS Traffic Reporter');
                if (($this->config['local_transport'] ?? 'smtp') === 'sendmail') {
                    $mail->isSendmail();
                    $mail->Sendmail = (string) ($this->config['sendmail_path'] ?? '/usr/sbin/sendmail');
                } else {
                    $mail->isSMTP();
                    $mail->Host        = '127.0.0.1';
                    $mail->Port        = 25;
                    $mail->SMTPAuth    = false;
                    $mail->SMTPSecure  = '';
                    $mail->SMTPAutoTLS = false;
                }
            } else {
                $fromEmail = (string) ($this->config['from_email'] ?? 'librenms@localhost');
                $fromName  = (string) ($this->config['from_name'] ?? 'LibreNMS Traffic Reporter');
                $mail->isSMTP();
                $mail->Host        = (string) ($this->config['smtp_server'] ?? '127.0.0.1');
                $mail->Port        = (int) ($this->config['smtp_port'] ?? 25);
                $enc               = (string) ($this->config['smtp_encryption'] ?? 'none');
                $mail->SMTPSecure  = in_array($enc, ['tls', 'ssl'], true) ? $enc : '';
                $mail->SMTPAutoTLS = ($enc === 'tls');
                $mail->SMTPAuth    = ! empty($this->config['smtp_auth']);
                if ($mail->SMTPAuth) {
                    $mail->Username = (string) ($this->config['smtp_username'] ?? '');
                    $mail->Password = (string) ($this->config['smtp_password'] ?? '');
                }
            }

            $parsedFromEmail = trim((string) $fromEmail);
            $parsedFromName = trim((string) $fromName);
            if (preg_match('/^\s*(?:"([^"]*)"|([^<]*?))\s*<\s*([^>\s]+)\s*>\s*$/', $parsedFromEmail, $m)) {
                $extractedName = trim($m[1] !== '' ? $m[1] : $m[2]);
                $parsedFromEmail = $m[3];
                if ($parsedFromName === '' && $extractedName !== '') {
                    $parsedFromName = $extractedName;
                }
            }
            $mail->setFrom($parsedFromEmail, $parsedFromName);

            $validCount = 0;
            foreach (preg_split('/[,;]+/', $receiver) as $r) {
                $r = trim($r);
                if ($r !== '' && filter_var($r, FILTER_VALIDATE_EMAIL)) {
                    $mail->addAddress($r);
                    $validCount++;
                }
            }

            if ($validCount === 0) {
                return ['success' => false, 'message' => 'No valid recipient email addresses found.'];
            }

            $mail->isHTML(true);
            $mail->CharSet = 'UTF-8';
            $mail->Subject = $subject;
            $mail->Body    = $htmlBody;
            $mail->AltBody = $plainText;

            foreach ($fetchedCharts as $chart) {
                $tempPath = tempnam(sys_get_temp_dir(), 'tr_chart_');
                if ($tempPath === false) {
                    continue;
                }
                $tempFiles[] = $tempPath;
                file_put_contents($tempPath, $chart['bytes']);
                $mail->addEmbeddedImage($tempPath, $chart['cid'], '', 'base64', 'image/' . $chart['subtype'], 'inline');
            }

            $mail->send();
            return ['success' => true, 'message' => "Report successfully delivered via [{$mode}] mode to: {$receiver}"];
        } catch (Exception $e) {
            return ['success' => false, 'message' => 'Mail delivery failed: ' . ($mail->ErrorInfo ?: $e->getMessage())];
        } finally {
            foreach ($tempFiles as $tmp) {
                @unlink($tmp);
            }
        }
    }

    protected function buildStreamContext(string $token, bool $verifyTls)
    {
        return stream_context_create([
            'http' => [
                'method'  => 'GET',
                'header'  => "X-Auth-Token: {$token}\r\nAccept: application/json, image/*\r\n",
                'timeout' => 20,
            ],
            'ssl' => [
                'verify_peer'      => $verifyTls,
                'verify_peer_name' => $verifyTls,
            ],
        ]);
    }

    protected function httpGetJson(string $url, string $token, bool $verifyTls): ?array
    {
        $res = @file_get_contents($url, false, $this->buildStreamContext($token, $verifyTls));
        if ($res === false) {
            return null;
        }
        $decoded = json_decode($res, true);
        return is_array($decoded) ? $decoded : null;
    }

    protected function httpGetRaw(string $url, string $token, bool $verifyTls): ?string
    {
        $res = @file_get_contents($url, false, $this->buildStreamContext($token, $verifyTls));
        return ($res !== false && strlen($res) > 100) ? $res : null;
    }
}
