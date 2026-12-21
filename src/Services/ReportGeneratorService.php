<?php

namespace Skollrc\LnmsRepportPlugin\Services;

use Exception;
use PHPMailer\PHPMailer\PHPMailer;

class ReportGeneratorService
{
    protected array $config;
    protected array $librenmsMail;
    protected AvailabilityService $availabilityService;
    protected InfraReportService $infraReportService;
    protected ArchiveService $archiveService;
    protected CriticalAssetService $criticalAssetService;
    protected PdfReportService $pdfReportService;

    public function __construct(
        array $config,
        ?AvailabilityService $availabilityService = null,
        ?InfraReportService $infraReportService = null,
        ?ArchiveService $archiveService = null,
        ?CriticalAssetService $criticalAssetService = null,
        ?PdfReportService $pdfReportService = null
    ) {
        $this->config               = $config;
        $this->availabilityService  = $availabilityService ?: new AvailabilityService();
        $this->infraReportService   = $infraReportService ?: new InfraReportService();
        $this->archiveService       = $archiveService ?: new ArchiveService();
        $this->criticalAssetService = $criticalAssetService ?: new CriticalAssetService();
        $this->pdfReportService     = $pdfReportService ?: new PdfReportService();
        $this->librenmsMail         = $this->loadLibreNmsMailConfig();
    }

    /**
     * Generate Web preview, PDF binary, archive snapshot, or deliver report email (PDF / HTML).
     */
    public function generateAndSend(array $task, bool $isPreview = false, bool $archiveOnly = false, bool $pdfOnly = false): array
    {
        $librenmsUrl   = rtrim((string) ($this->config['librenms_url'] ?? 'http://127.0.0.1'), '/');
        $apiToken      = (string) ($this->config['api_token'] ?? '');
        $verifyTls     = (bool) ($this->config['verify_tls'] ?? true);
        $ports         = is_array($task['ports'] ?? null) ? $task['ports'] : [];
        $pinnedGraphs  = is_array($task['pinned_graphs'] ?? null) ? $task['pinned_graphs'] : [];
        $includeSla    = ! empty($task['include_sla']);
        $slaWindow     = (string) ($task['sla_window'] ?? '30d');
        $slaWorstLimit = max(5, min(100, (int) ($task['sla_worst_limit'] ?? 15)));
        $receiver      = (string) ($task['receiver_email'] ?? '');
        $subject       = (string) ($task['subject'] ?? 'LibreNMS Infrastructure Report');
        $fromTime      = (string) ($task['from_time'] ?? '-24h');
        $toTime        = (string) ($task['to_time'] ?? 'now');
        $imgWidth      = max(300, min(2000, (int) ($task['img_width'] ?? 900)));
        $imgHeight     = max(100, min(1000, (int) ($task['img_height'] ?? 225)));
        $layoutColumns = ((int) ($task['layout_columns'] ?? 1) === 2) ? 2 : 1;

        $includeInfra = ! empty($task['include_kpi_banner'])
            || ! empty($task['include_device_summary'])
            || ! empty($task['include_port_errors'])
            || ! empty($task['include_port_saturation'])
            || ! empty($task['include_routing'])
            || ! empty($task['include_system_health'])
            || ! empty($task['include_power_ups'])
            || ! empty($task['include_security_wifi']);

        $hasCritAssets = ! empty($task['include_critical_assets']) && ! empty($task['critical_assets']) && is_array($task['critical_assets']);

        if (empty($ports) && empty($pinnedGraphs) && ! $hasCritAssets && ! $includeSla && ! $includeInfra) {
            return [
                'success' => false,
                'message' => 'This task has no enabled report sections, critical assets, ports, or pinned graphs.',
            ];
        }

        if ((! empty($ports) || ! empty($pinnedGraphs)) && $apiToken === '') {
            return [
                'success' => false,
                'message' => 'LibreNMS API Token is missing in Global Settings (required to fetch graphs).',
            ];
        }

        $queryParams = http_build_query([
            'from'       => $fromTime,
            'to'         => $toTime,
            'width'      => $imgWidth,
            'height'     => $imgHeight,
            'graph_type' => 'png',
        ]);

        $fetchedCharts = [];
        $logs          = [];

        // 1. Fetch pinned Port traffic/error graphs
        foreach ($ports as $port) {
            $portId = (int) ($port['id'] ?? 0);
            if ($portId <= 0) {
                continue;
            }
            $desc1     = (string) ($port['desc1'] ?? "Port {$portId}");
            $desc2     = trim((string) ($port['desc2'] ?? ''));
            $graphType = preg_replace('/[^a-zA-Z0-9_-]/', '', (string) ($port['graph_type'] ?? 'port_bits')) ?: 'port_bits';
            $title     = $desc2 !== '' ? "{$desc1} ({$desc2})" : $desc1;

            try {
                $infoUrl  = "{$librenmsUrl}/api/v0/ports/{$portId}";
                $infoData = $this->httpGetJson($infoUrl, $apiToken, $verifyTls);
                if (! $infoData || empty($infoData['port'][0])) {
                    $logs[] = "Port {$portId}: metadata lookup returned empty.";
                    continue;
                }

                $portInfo  = $infoData['port'][0];
                $deviceId  = (int) ($portInfo['device_id'] ?? 0);
                $ifNameRaw = (string) ($portInfo['ifName'] ?? '');
                $ifNameEnc = rawurlencode($ifNameRaw);

                $graphUrl = "{$librenmsUrl}/api/v0/devices/{$deviceId}/ports/{$portId}/{$graphType}?{$queryParams}";
                $imgBytes = $this->httpGetRaw($graphUrl, $apiToken, $verifyTls);
                $subtype  = $imgBytes ? $this->detectRasterSubtype($imgBytes) : null;

                if (! $subtype && $ifNameEnc !== '') {
                    $graphUrlAlt = "{$librenmsUrl}/api/v0/devices/{$deviceId}/ports/{$ifNameEnc}/{$graphType}?{$queryParams}";
                    $imgBytes    = $this->httpGetRaw($graphUrlAlt, $apiToken, $verifyTls);
                    $subtype     = $imgBytes ? $this->detectRasterSubtype($imgBytes) : null;
                }

                if ($imgBytes && $subtype) {
                    $fetchedCharts[] = [
                        'title'   => $title,
                        'cid'     => $this->generateCid(),
                        'bytes'   => $imgBytes,
                        'subtype' => $subtype,
                    ];
                    $kb     = round(strlen($imgBytes) / 1024, 1);
                    $logs[] = "Port {$portId} ({$ifNameRaw}) [{$graphType}]: fetched [{$subtype}, {$kb} KB]";
                } else {
                    $logs[] = "Port {$portId} ({$ifNameRaw}): graph fetch failed or non-image response.";
                }
            } catch (Exception $e) {
                $logs[] = "Port {$portId}: exception ({$e->getMessage()})";
            }

            usleep(120000);
        }

        // 2. Fetch pinned Device graphs (e.g. device_panos_sessions, device_wireless_clients, device_load)
        foreach ($pinnedGraphs as $pg) {
            $deviceId  = (int) ($pg['device_id'] ?? 0);
            $hostname  = trim((string) ($pg['hostname'] ?? ''));
            $rawGraph  = preg_replace('/[^a-zA-Z0-9_-]/', '', (string) ($pg['graph'] ?? ''));
            $label     = trim((string) ($pg['label'] ?? ''));
            if (($deviceId <= 0 && $hostname === '') || $rawGraph === '') {
                continue;
            }

            $graphName = $this->normalizeDeviceGraphName($rawGraph);
            $target    = $deviceId > 0 ? (string) $deviceId : rawurlencode($hostname);
            $title     = $label !== '' ? $label : (($hostname ?: "Device {$deviceId}") . " — {$graphName}");

            try {
                $graphUrl = "{$librenmsUrl}/api/v0/devices/{$target}/{$graphName}?{$queryParams}";
                $imgBytes = $this->httpGetRaw($graphUrl, $apiToken, $verifyTls);
                $subtype  = $imgBytes ? $this->detectRasterSubtype($imgBytes) : null;

                if (! $subtype && $hostname !== '' && $deviceId > 0) {
                    $graphUrlAlt = "{$librenmsUrl}/api/v0/devices/" . rawurlencode($hostname) . "/{$graphName}?{$queryParams}";
                    $imgBytes    = $this->httpGetRaw($graphUrlAlt, $apiToken, $verifyTls);
                    $subtype     = $imgBytes ? $this->detectRasterSubtype($imgBytes) : null;
                }

                if ($imgBytes && $subtype) {
                    $fetchedCharts[] = [
                        'title'   => $title,
                        'cid'     => $this->generateCid(),
                        'bytes'   => $imgBytes,
                        'subtype' => $subtype,
                    ];
                    $kb     = round(strlen($imgBytes) / 1024, 1);
                    $logs[] = "Device {$target} ({$graphName}): fetched [{$subtype}, {$kb} KB]";
                } else {
                    $logs[] = "Device {$target} ({$graphName}): graph unavailable or non-image response.";
                }
            } catch (Exception $e) {
                $logs[] = "Device {$target} ({$graphName}): exception ({$e->getMessage()})";
            }

            usleep(120000);
        }

        // 3. Availability / SLA Summary (with production scope filters)
        $slaData = null;
        if ($includeSla) {
            $slaData = $this->availabilityService->getSummary([
                'exclude_regex'      => (string) ($task['exclude_regex'] ?? ''),
                'exclude_stale_days' => (int) ($task['exclude_stale_days'] ?? 30),
            ]);
        }

        // 4. Critical Assets Auto-Profiling & Key RRD Graphs
        $criticalAssets = $this->criticalAssetService->collectAssets($task, $slaData);
        if (! empty($criticalAssets) && $apiToken !== '') {
            foreach ($criticalAssets as &$ca) {
                $maxG     = max(1, min(4, (int) ($ca['max_graphs'] ?? 2)));
                $did      = (int) ($ca['device_id'] ?? 0);
                $host     = (string) ($ca['hostname'] ?? '');
                $caCharts = [];
                foreach (($ca['graph_candidates'] ?? []) as $cand) {
                    if (count($caCharts) >= $maxG) {
                        break;
                    }
                    $gName = $this->normalizeDeviceGraphName((string) $cand);
                    try {
                        $fetched = $this->fetchSmartDeviceGraph(
                            $librenmsUrl,
                            $did,
                            $host,
                            $gName,
                            $fromTime,
                            $toTime,
                            520,
                            140,
                            $apiToken,
                            $verifyTls,
                            310
                        );
                        if ($fetched !== null) {
                            $caCharts[] = [
                                'graph'   => $gName,
                                'title'   => CriticalAssetService::humanGraphLabel($gName),
                                'cid'     => $this->generateCid(),
                                'bytes'   => $fetched['bytes'],
                                'subtype' => $fetched['subtype'],
                            ];
                            $logs[] = "CriticalAsset {$ca['short_host']} ({$gName}): fetched [{$fetched['subtype']}, {$fetched['dim']}]";
                        }
                    } catch (Exception $e) {
                        $logs[] = "CriticalAsset {$ca['short_host']} ({$gName}): {$e->getMessage()}";
                    }
                    usleep(80000);
                }
                $ca['charts'] = $caCharts;
            }
            unset($ca);
        }

        // 5. KPIs, Delta vs Previous Snapshot & Visual Cockpit / PDF Payload
        $publicBaseUrl = $this->resolvePublicBaseUrl($librenmsUrl);
        $prevSnap      = ! empty($task['id']) ? $this->archiveService->getLatestSnapshotForTask((string) $task['id']) : null;
        $previousKpis  = is_array($prevSnap['kpis'] ?? null) ? $prevSnap['kpis'] : null;
        $currentKpis   = $this->infraReportService->extractKpis($task, $slaData);
        $sections      = $this->collectStructuredSections($task);
        $generatedAt   = date('Y-m-d H:i:s');

        $payload = [
            'task'            => $task,
            'subject'         => $subject,
            'generated_at'    => $generatedAt,
            'current_kpis'    => $currentKpis,
            'previous_kpis'   => $previousKpis,
            'sections'        => $sections,
            'sla_data'        => $slaData,
            'critical_assets' => $criticalAssets,
            'pinned_charts'   => $fetchedCharts,
        ];

        $safeTaskId  = preg_replace('/[^a-zA-Z0-9_-]/', '_', (string) ($task['id'] ?? 'report')) ?: 'report';
        $pdfFilename = 'LibreNMS_Report_' . $safeTaskId . '_' . date('Y-m-d_Hi') . '.pdf';

        if ($pdfOnly) {
            try {
                return [
                    'success'      => true,
                    'message'      => 'PDF generated.',
                    'pdf_bytes'    => $this->pdfReportService->renderPdfBytes($payload),
                    'pdf_filename' => $pdfFilename,
                    'logs'         => $logs,
                ];
            } catch (\Throwable $e) {
                return ['success' => false, 'message' => 'PDF generation failed: ' . $e->getMessage(), 'logs' => $logs];
            }
        }

        $visualHtml = $this->pdfReportService->buildReportHtml($payload, false);

        if ($isPreview) {
            return [
                'success' => true,
                'message' => 'Preview generated.',
                'html'    => $visualHtml,
                'logs'    => $logs,
            ];
        }

        $reportFormat = strtolower((string) ($task['report_format'] ?? 'pdf'));
        $pdfBytes     = null;
        if ($archiveOnly || $reportFormat !== 'html' || ! empty($task['archive_on_run'])) {
            try {
                $pdfBytes = $this->pdfReportService->renderPdfBytes($payload);
                $logs[]   = 'PDF A4 report rendered (' . round(strlen($pdfBytes) / 1024, 1) . ' KB).';
            } catch (\Throwable $e) {
                $logs[] = 'PDF rendering warning: ' . $e->getMessage();
            }
        }

        if ($archiveOnly) {
            $meta = $this->archiveService->saveSnapshot($task, $visualHtml, $currentKpis, 'archived_only', $pdfBytes);
            return [
                'success'    => $meta !== null,
                'message'    => $meta ? "Snapshot archived ({$meta['id']})" . ($pdfBytes ? ' [HTML + PDF].' : '.') : 'Failed to write snapshot to archive directory.',
                'archive_id' => $meta['id'] ?? null,
                'logs'       => $logs,
            ];
        }

        if (trim($receiver) === '') {
            return [
                'success' => false,
                'message' => 'No recipient email addresses configured on this task.',
                'logs'    => $logs,
            ];
        }

        $mailSubject = $subject;
        if (! empty($task['append_date_subject']) && ! preg_match('/\d{4}-\d{2}-\d{2}|\d{2}\/\d{2}\/\d{4}/', $mailSubject)) {
            $mailSubject .= ' — ' . date('Y-m-d');
        }

        $attachments  = [];
        $inlineCharts = [];

        if ($reportFormat === 'pdf' && $pdfBytes !== null) {
            $emailHtml     = $this->pdfReportService->buildCompactEmailSummaryHtml($payload, $pdfFilename);
            $attachments[] = ['bytes' => $pdfBytes, 'filename' => $pdfFilename, 'mime' => 'application/pdf'];
        } else {
            $infraHtml    = $includeInfra ? $this->infraReportService->renderHtmlBlocks($task, $publicBaseUrl, $previousKpis, $currentKpis) : '';
            $stripDomain  = (string) ($task['strip_domain'] ?? '');
            $emailHtml    = $this->buildHtmlReport($subject, $task, $fetchedCharts, $layoutColumns, false, $slaData, $slaWindow, $slaWorstLimit, $infraHtml, $stripDomain);
            $inlineCharts = $fetchedCharts;
            if ($reportFormat === 'pdf_html' && $pdfBytes !== null) {
                $attachments[] = ['bytes' => $pdfBytes, 'filename' => $pdfFilename, 'mime' => 'application/pdf'];
            }
        }

        $plainText = $this->buildPlainTextAlternative($mailSubject, $fetchedCharts, $slaData, $slaWindow, $currentKpis)
            . ($pdfBytes !== null ? "\n\nAttached PDF Report: {$pdfFilename}" : '');
        $mailRes   = $this->sendCompatibleMail($receiver, $mailSubject, $emailHtml, $plainText, $inlineCharts, $attachments);

        if (! empty($task['archive_on_run'])) {
            $status = ! empty($mailRes['success']) ? 'sent' : 'failed';
            $meta   = $this->archiveService->saveSnapshot($task, $visualHtml, $currentKpis, $status, $pdfBytes);
            if ($meta) {
                $mailRes['archive_id'] = $meta['id'];
                $logs[]                = "Archived snapshot: {$meta['id']} ({$status})";
            }
        }

        $mailRes['logs'] = array_merge($logs, [$mailRes['message']]);

        return $mailRes;
    }

    protected function collectStructuredSections(array $task): array
    {
        $s = [];
        if (! empty($task['include_device_summary']) || ! empty($task['include_kpi_banner']) || ! empty($task['include_reboots_24h'])) {
            $fleet = $this->infraReportService->getDeviceSummaryByType($task);
            if (empty($task['include_reboots_24h'])) {
                $fleet['reboots_24h'] = [];
            }
            $s['fleet'] = $fleet;
        }
        if (! empty($task['include_port_errors'])) {
            $s['port_errors'] = $this->infraReportService->getPortErrors($task, (int) ($task['port_errors_limit'] ?? 15));
        }
        if (! empty($task['include_port_saturation'])) {
            $s['port_saturation'] = $this->infraReportService->getPortSaturation($task, (float) ($task['port_sat_threshold'] ?? 70), (int) ($task['port_sat_limit'] ?? 15));
        }
        if (! empty($task['include_routing'])) {
            $s['routing'] = $this->infraReportService->getRoutingSummary($task);
        }
        if (! empty($task['include_system_health'])) {
            $s['system_health'] = $this->infraReportService->getSystemHealth($task);
        }
        if (! empty($task['include_power_ups'])) {
            $s['power'] = $this->infraReportService->getPowerSummary($task);
        }
        if (! empty($task['include_security_wifi'])) {
            $s['security_wifi'] = $this->infraReportService->getSecurityAndAppsSummary($task);
        }
        return $s;
    }

    /**
     * Resend an archived report snapshot via email (attaching archived PDF when available).
     */
    public function resendArchivedHtml(
        string $receiver,
        string $subject,
        string $archivedHtml,
        ?string $pdfBytes = null,
        ?string $pdfFilename = null
    ): array {
        if (trim($receiver) === '') {
            return ['success' => false, 'message' => 'No recipient email address provided.'];
        }

        if ($pdfBytes !== null && $pdfBytes !== '') {
            $fname   = $pdfFilename ?: ('LibreNMS_Archived_Report_' . date('Y-m-d_Hi') . '.pdf');
            $safeSub = htmlspecialchars($subject, ENT_QUOTES, 'UTF-8');
            $safeFn  = htmlspecialchars($fname, ENT_QUOTES, 'UTF-8');
            $body    = '<div style="font-family:Segoe UI,Arial,sans-serif;max-width:640px;margin:0 auto;padding:18px;border:1px solid #cbd5e1;border-radius:8px;background:#fff;">'
                . '<h3 style="margin:0 0 8px 0;color:#0f172a;">' . $safeSub . '</h3>'
                . '<p style="font-size:13px;color:#334155;">This archived infrastructure report was resent from the LibreNMS Report Center. Open the attached PDF <strong>' . $safeFn . '</strong> to view the full A4 visual dashboard.</p></div>';
            $plain   = "{$subject}\n\nArchived PDF report attached: {$fname}";
            return $this->sendCompatibleMail($receiver, $subject, $body, $plain, [], [
                ['bytes' => $pdfBytes, 'filename' => $fname, 'mime' => 'application/pdf'],
            ]);
        }

        $charts  = [];
        $cidHtml = preg_replace_callback(
            '/src="data:image\/(png|jpeg|jpg|gif|webp);base64,([A-Za-z0-9+\/=]+)"/i',
            function (array $m) use (&$charts): string {
                $subtype = strtolower($m[1]) === 'jpg' ? 'jpeg' : strtolower($m[1]);
                $bytes   = base64_decode($m[2], true);
                if ($bytes === false || $bytes === '') {
                    return $m[0];
                }
                $cid      = $this->generateCid();
                $charts[] = ['title' => 'Archived Chart', 'cid' => $cid, 'bytes' => $bytes, 'subtype' => $subtype];
                return 'src="cid:' . $cid . '"';
            },
            $archivedHtml
        ) ?: $archivedHtml;

        $plain = "{$subject}\n\nResent from LibreNMS lnms-repport-plugin Report Center at " . date('Y-m-d H:i:s') . ".\nOpen this message in an HTML-capable email client.";

        return $this->sendCompatibleMail($receiver, $subject, $cidHtml, $plain, $charts);
    }

    protected function formatPct(?float $val): string
    {
        return $val === null ? 'N/A' : number_format($val, 3) . '%';
    }

    protected function buildSlaHtmlSection(array $slaData, string $slaWindow, int $worstLimit, int $tableWidth, string $stripDomain = ''): string
    {
        $g        = $slaData['global'];
        $focusVal = $g[$slaWindow] ?? $g['90d'] ?? null;
        $exclNote = [];
        if (! empty($slaData['excluded_count'])) {
            $exclNote[] = (int) $slaData['excluded_count'] . ' regex-excluded';
        }
        if (! empty($slaData['stale_down_count'])) {
            $exclNote[] = (int) $slaData['stale_down_count'] . ' stale-down excluded';
        }
        $scopeMeta = $exclNote ? ' | Scope filter: ' . implode(', ', $exclNote) : '';

        $html = '<div style="margin:20px 0;font-family:Segoe UI,Arial,sans-serif;">';
        $html .= '<h2 style="margin:0 0 10px 0;font-size:17px;text-align:left;color:#1f2937;border-bottom:2px solid #0284c7;padding-bottom:6px;">';
        $html .= 'IT Infrastructure SLA &amp; Availability (' . (int) $slaData['device_count'] . ' Prod Devices: ' . (int) $slaData['up_count'] . ' Up / ' . (int) $slaData['down_count'] . ' Down)';
        $html .= '</h2>';
        if ($scopeMeta !== '') {
            $html .= '<div style="font-size:11px;color:#64748b;margin:-6px 0 10px 0;">' . htmlspecialchars(ltrim($scopeMeta, ' |'), ENT_QUOTES, 'UTF-8') . '</div>';
        }

        // Global KPI Strip
        $html .= '<table width="100%" cellpadding="7" cellspacing="0" style="border-collapse:collapse;margin-bottom:14px;border:1px solid #cbd5e1;font-size:12px;text-align:center;">';
        $html .= '<tr style="background:#f1f5f9;color:#334155;font-weight:bold;">';
        $html .= '<td>Focus (' . htmlspecialchars($slaWindow, ENT_QUOTES, 'UTF-8') . ')</td><td>24h</td><td>7d</td><td>30d</td><td>90d</td><td>365d</td></tr>';
        $html .= '<tr style="font-size:15px;font-weight:bold;">';
        $html .= '<td style="color:' . $this->slaColor($focusVal) . ';">' . $this->formatPct($focusVal) . '</td>';
        foreach (['24h', '7d', '30d', '90d', '365d'] as $w) {
            $html .= '<td style="color:' . $this->slaColor($g[$w] ?? null) . ';">' . $this->formatPct($g[$w] ?? null) . '</td>';
        }
        $html .= '</tr></table>';

        // Breakdown by Device Type / OS
        if (! empty($slaData['by_type_os'])) {
            $html .= '<h3 style="margin:12px 0 6px 0;font-size:13px;color:#334155;">Availability by Device Type / OS</h3>';
            $html .= '<table width="100%" cellpadding="5" cellspacing="0" style="border-collapse:collapse;font-size:12px;border:1px solid #e2e8f0;margin-bottom:14px;">';
            $html .= '<thead><tr style="background:#f8fafc;color:#334155;text-align:left;"><th>Type / OS</th><th style="text-align:center;">Devices</th><th style="text-align:right;">30d</th><th style="text-align:right;">90d</th><th style="text-align:right;">365d</th></tr></thead><tbody>';
            foreach ($slaData['by_type_os'] as $row) {
                $html .= '<tr style="border-bottom:1px solid #f1f5f9;">';
                $html .= '<td>' . htmlspecialchars((string) $row['label'], ENT_QUOTES, 'UTF-8') . '</td>';
                $html .= '<td style="text-align:center;">' . (int) $row['total'] . ' (' . (int) $row['up'] . ' up)</td>';
                foreach (['30d', '90d', '365d'] as $w) {
                    $v = $row['pct'][$w] ?? null;
                    $html .= '<td style="text-align:right;font-weight:bold;color:' . $this->slaColor($v) . ';">' . $this->formatPct($v) . '</td>';
                }
                $html .= '</tr>';
            }
            $html .= '</tbody></table>';
        }

        // Top Lowest SLA Devices
        $worstDevices = array_slice($slaData['devices'] ?? [], 0, $worstLimit);
        $worstDevices = array_values(array_filter($worstDevices, static fn ($d) => (($d['pct'][$slaWindow] ?? $d['pct']['90d'] ?? 100.0) < 99.999) || ((int) $d['status'] === 0)));

        if (! empty($worstDevices)) {
            $html .= '<h3 style="margin:12px 0 6px 0;font-size:13px;color:#334155;">Lowest Availability Devices (Top ' . count($worstDevices) . ')</h3>';
            $html .= '<table width="100%" cellpadding="5" cellspacing="0" style="border-collapse:collapse;font-size:12px;border:1px solid #e2e8f0;">';
            $html .= '<thead><tr style="background:#f8fafc;color:#334155;text-align:left;"><th>Device</th><th>Type / OS</th><th style="text-align:center;">Status</th><th style="text-align:right;">30d</th><th style="text-align:right;">90d</th><th style="text-align:right;">90d Outage</th></tr></thead><tbody>';
            foreach ($worstDevices as $d) {
                $host = (string) $d['hostname'];
                if ($stripDomain !== '' && str_ends_with(strtolower($host), strtolower($stripDomain))) {
                    $host = substr($host, 0, -strlen($stripDomain));
                }
                $statusBadge = ((int) $d['status'] === 1)
                    ? '<span style="background:#16a34a;color:#fff;padding:1px 6px;border-radius:3px;font-size:10px;">UP</span>'
                    : '<span style="background:#dc2626;color:#fff;padding:1px 6px;border-radius:3px;font-size:10px;">DOWN</span>';
                $html .= '<tr style="border-bottom:1px solid #f1f5f9;">';
                $html .= '<td><strong>' . htmlspecialchars($host, ENT_QUOTES, 'UTF-8') . '</strong></td>';
                $html .= '<td>' . htmlspecialchars($d['type'] . ' / ' . $d['os'], ENT_QUOTES, 'UTF-8') . '</td>';
                $html .= '<td style="text-align:center;">' . $statusBadge . '</td>';
                $html .= '<td style="text-align:right;color:' . $this->slaColor($d['pct']['30d'] ?? null) . ';">' . $this->formatPct($d['pct']['30d'] ?? null) . '</td>';
                $html .= '<td style="text-align:right;font-weight:bold;color:' . $this->slaColor($d['pct']['90d'] ?? null) . ';">' . $this->formatPct($d['pct']['90d'] ?? null) . '</td>';
                $dt90  = ($d['downtime_90d_min'] ?? null) !== null ? (number_format((float) $d['downtime_90d_min'], 1) . ' min') : 'N/A';
                $html .= '<td style="text-align:right;">' . $dt90 . '</td>';
                $html .= '</tr>';
            }
            $html .= '</tbody></table>';
        }

        $html .= '</div>';

        return $html;
    }

    protected function buildHtmlReport(
        string $subject,
        array $task,
        array $charts,
        int $columns,
        bool $embedBase64,
        ?array $slaData,
        string $slaWindow,
        int $slaWorstLimit,
        string $infraHtml = '',
        string $stripDomain = ''
    ): string {
        $safeSubject = htmlspecialchars($subject, ENT_QUOTES, 'UTF-8');
        $freqLabel   = strtoupper((string) ($task['frequency_profile'] ?? $task['cron_preset'] ?? 'REPORT'));
        $tableWidth  = $columns === 2 ? 1240 : 820;
        $cellWidth   = $columns === 2 ? 620 : 820;
        $imgDisplayW = $columns === 2 ? 590 : 780;
        $timestamp   = date('Y-m-d H:i:s');

        $html = "<!DOCTYPE html><html><head><meta charset=\"UTF-8\"><title>{$safeSubject}</title><style>
            body { font-family: 'Segoe UI', Arial, sans-serif; background-color: #f4f6f9; color: #1f2937; padding: 15px; margin: 0; }
            .wrapper { max-width: {$tableWidth}px; margin: 0 auto; background: #ffffff; padding: 24px; border: 1px solid #e2e8f0; border-radius: 6px; }
            .report-header { border-bottom: 2px solid #1e293b; padding-bottom: 12px; margin-bottom: 16px; }
            .report-title { margin: 0; color: #0f172a; font-size: 21px; }
            .report-meta { font-size: 12px; color: #64748b; margin-top: 4px; }
            .badge-freq { display: inline-block; background: #1e40af; color: #ffffff; padding: 2px 8px; border-radius: 3px; font-size: 11px; font-weight: bold; margin-right: 8px; }
            .chart-title { font-size: 13px; font-weight: bold; color: #334155; text-align: center; margin-bottom: 6px; }
            @media print {
                body { background: #ffffff; padding: 0; }
                .wrapper { border: none; max-width: 100%; padding: 0; }
                table { page-break-inside: auto; }
                tr { page-break-inside: avoid; }
            }
        </style></head><body><div class=\"wrapper\">
        <div class=\"report-header\">
            <h1 class=\"report-title\"><span class=\"badge-freq\" style=\"display:inline-block;background:#1e40af;color:#ffffff;padding:2px 8px;border-radius:3px;font-size:11px;font-weight:bold;margin-right:8px;vertical-align:middle;\">" . htmlspecialchars($freqLabel, ENT_QUOTES, 'UTF-8') . "</span>&nbsp;{$safeSubject}</h1>
            <div class=\"report-meta\">Generated at {$timestamp} | Graph Window: " . htmlspecialchars((string) ($task['from_time'] ?? '-24h') . ' -> ' . (string) ($task['to_time'] ?? 'now'), ENT_QUOTES, 'UTF-8') . "</div>
        </div>";

        if ($infraHtml !== '') {
            $html .= $infraHtml;
        }

        if ($slaData !== null) {
            $html .= $this->buildSlaHtmlSection($slaData, $slaWindow, $slaWorstLimit, $tableWidth, $stripDomain);
        }

        if (! empty($charts)) {
            $html .= '<div style="margin:22px 0;"><h2 style="margin:0 0 12px 0;font-size:17px;text-align:left;color:#1f2937;border-bottom:2px solid #2563eb;padding-bottom:6px;">Pinned Graphs (' . count($charts) . ')</h2>';
            $html .= "<table width=\"100%\" align=\"center\" border=\"0\" cellpadding=\"8\" cellspacing=\"0\" style=\"border-collapse:collapse;table-layout:fixed;\">";
            $count = count($charts);
            for ($i = 0; $i < $count; $i += $columns) {
                $html .= '<tr>';
                for ($j = 0; $j < $columns; $j++) {
                    $idx = $i + $j;
                    if ($idx < $count) {
                        $c         = $charts[$idx];
                        $safeTitle = htmlspecialchars($c['title'], ENT_QUOTES, 'UTF-8');
                        $src       = $embedBase64
                            ? 'data:image/' . $c['subtype'] . ';base64,' . base64_encode($c['bytes'])
                            : 'cid:' . $c['cid'];
                        $html .= "<td width=\"{$cellWidth}\" valign=\"top\" align=\"center\" style=\"padding:8px;\">";
                        $html .= "<div class=\"chart-title\">{$safeTitle}</div>";
                        $html .= "<img src=\"{$src}\" width=\"{$imgDisplayW}\" style=\"max-width:100%;height:auto;border:1px solid #cbd5e1;border-radius:4px;\" alt=\"{$safeTitle}\" />";
                        $html .= '</td>';
                    } else {
                        $html .= "<td width=\"{$cellWidth}\"></td>";
                    }
                }
                $html .= '</tr>';
            }
            $html .= '</table></div>';
        }

        $html .= "<div style=\"text-align:center;font-size:11px;color:#94a3b8;margin-top:24px;border-top:1px solid #e2e8f0;padding-top:10px;\">Generated by LibreNMS lnms-repport-plugin v5.1 at {$timestamp}</div></div></body></html>";

        return $html;
    }

    protected function buildPlainTextAlternative(string $subject, array $charts, ?array $slaData, string $slaWindow, array $kpis = []): string
    {
        $lines = [
            $subject,
            'Generated at: ' . date('Y-m-d H:i:s'),
            '',
        ];

        if (! empty($kpis)) {
            $lines[] = sprintf(
                'Summary: Devices Down=%d | Reboots<24h=%d | Ports Sat=%d | Port Errors=%d | BGP Down=%d | OSPF 0-Nbr=%d',
                (int) ($kpis['devices_down'] ?? 0),
                (int) ($kpis['devices_warn'] ?? 0),
                (int) ($kpis['port_sat_count'] ?? 0),
                (int) ($kpis['port_errors_count'] ?? 0),
                (int) ($kpis['bgp_down'] ?? 0),
                (int) ($kpis['ospf_zero_nbr'] ?? 0)
            );
            $lines[] = '';
        }

        if ($slaData !== null) {
            $g       = $slaData['global'];
            $lines[] = "Global IT Availability ({$slaData['device_count']} devices): "
                . '30d=' . $this->formatPct($g['30d'])
                . ' | 90d=' . $this->formatPct($g['90d'])
                . ' | 365d=' . $this->formatPct($g['365d'])
                . " (Focus {$slaWindow}: " . $this->formatPct($g[$slaWindow] ?? null) . ')';
            $lines[] = '';
        }

        if (! empty($charts)) {
            $lines[] = 'Included Graphs:';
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
        array $fetchedCharts,
        array $attachments = []
    ): array {
        $mail      = new PHPMailer(true);
        $tempFiles = [];

        try {
            $mode = (string) ($this->config['mail_mode'] ?? 'librenms');

            if ($mode === 'librenms') {
                $lnms      = $this->librenmsMail;
                $backend   = (string) ($lnms['backend'] ?? 'mail');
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
                $fromName  = (string) ($this->config['from_name'] ?? 'LibreNMS Infrastructure Reporter');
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
                $fromName  = (string) ($this->config['from_name'] ?? 'LibreNMS Infrastructure Reporter');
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

            // Strict RFC 822 parsing for "Display Name <user@domain>" values from LibreNMS config
            $parsedFromEmail = trim((string) $fromEmail);
            $parsedFromName  = trim((string) $fromName);
            if (preg_match('/^\s*(?:"([^"]*)"|([^<]*?))\s*<\s*([^>\s]+)\s*>\s*$/', $parsedFromEmail, $m)) {
                $extractedName   = trim($m[1] !== '' ? $m[1] : $m[2]);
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

            foreach ($attachments as $att) {
                if (! empty($att['bytes']) && ! empty($att['filename'])) {
                    $mail->addStringAttachment(
                        (string) $att['bytes'],
                        (string) $att['filename'],
                        'base64',
                        (string) ($att['mime'] ?? 'application/pdf')
                    );
                }
            }

            $mail->send();

            $attNote = ! empty($attachments) ? ' (PDF attached)' : '';
            return ['success' => true, 'message' => "Report{$attNote} successfully delivered via [{$mode}] mode to: {$receiver}"];
        } catch (Exception $e) {
            return ['success' => false, 'message' => 'Mail delivery failed: ' . ($mail->ErrorInfo ?: $e->getMessage())];
        } finally {
            foreach ($tempFiles as $tmp) {
                @unlink($tmp);
            }
        }
    }

    protected function shouldHideRrdLegend(string $graphName): bool
    {
        foreach ([
            'device_bits',
            'device_storage',
            'device_temperature',
            'device_dbm',
            'device_state',
            'device_fanspeed',
            'device_voltage',
            'device_current',
            'device_airflow',
        ] as $multi) {
            if ($graphName === $multi || str_starts_with($graphName, $multi . '_')) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array{bytes: string, subtype: string, dim: string}|null
     */
    protected function fetchSmartDeviceGraph(
        string $librenmsUrl,
        int $deviceId,
        string $hostname,
        string $graphName,
        string $fromTime,
        string $toTime,
        int $width,
        int $height,
        string $apiToken,
        bool $verifyTls,
        int $maxHeightPx = 310
    ): ?array {
        $hideLegend = $this->shouldHideRrdLegend($graphName);
        $params     = [
            'from'       => $fromTime,
            'to'         => $toTime,
            'width'      => $width,
            'height'     => $height,
            'graph_type' => 'png',
        ];
        if ($hideLegend) {
            $params['legend'] = 'no';
        }

        $pair = $this->requestDeviceGraphPair($librenmsUrl, $deviceId, $hostname, $graphName, $params, $apiToken, $verifyTls);
        if ($pair === null) {
            return null;
        }
        $bytes = $pair['bytes'];
        $sub   = $pair['subtype'];
        $info  = @getimagesizefromstring($bytes);

        if (! $hideLegend && $info !== false && $info[1] > $maxHeightPx) {
            $params['legend'] = 'no';
            $retry = $this->requestDeviceGraphPair($librenmsUrl, $deviceId, $hostname, $graphName, $params, $apiToken, $verifyTls);
            if ($retry !== null) {
                $bytes      = $retry['bytes'];
                $sub        = $retry['subtype'];
                $info       = @getimagesizefromstring($bytes);
                $hideLegend = true;
            }
        }

        if ($hideLegend && $sub === 'png' && $info !== false && $info[1] > $maxHeightPx) {
            $bytes = $this->cropTallRrdPng($bytes, $height);
            $info  = @getimagesizefromstring($bytes);
        }

        return [
            'bytes'   => $bytes,
            'subtype' => $sub,
            'dim'     => $info !== false ? ($info[0] . 'x' . $info[1]) : 'n/a',
        ];
    }

    /**
     * @param array<string, int|string> $params
     * @return array{bytes: string, subtype: string}|null
     */
    protected function requestDeviceGraphPair(
        string $librenmsUrl,
        int $deviceId,
        string $hostname,
        string $graphName,
        array $params,
        string $apiToken,
        bool $verifyTls
    ): ?array {
        $qs     = http_build_query($params);
        $target = $deviceId > 0 ? (string) $deviceId : rawurlencode($hostname);
        $bytes  = $this->httpGetRaw("{$librenmsUrl}/api/v0/devices/{$target}/{$graphName}?{$qs}", $apiToken, $verifyTls);
        $sub    = $bytes !== null ? $this->detectRasterSubtype($bytes) : null;

        if ($sub === null && $hostname !== '' && $deviceId > 0) {
            $bytes = $this->httpGetRaw("{$librenmsUrl}/api/v0/devices/" . rawurlencode($hostname) . "/{$graphName}?{$qs}", $apiToken, $verifyTls);
            $sub   = $bytes !== null ? $this->detectRasterSubtype($bytes) : null;
        }

        if ($bytes !== null && $sub !== null) {
            return ['bytes' => $bytes, 'subtype' => $sub];
        }

        return null;
    }

    protected function cropTallRrdPng(string $bytes, int $canvasHeight): string
    {
        if (! extension_loaded('gd')) {
            return $bytes;
        }
        $src = @imagecreatefromstring($bytes);
        if ($src === false) {
            return $bytes;
        }
        $w      = imagesx($src);
        $h      = imagesy($src);
        $target = $canvasHeight + 34;
        if ($w <= 24 || $h <= $target + 20) {
            unset($src);
            return $bytes;
        }

        $scanStart = max(1, $canvasHeight + 20);
        $scanEnd   = min($h - 1, $canvasHeight + 52);
        $sawLabels = false;
        $cutY      = $target;
        for ($y = $scanStart; $y <= $scanEnd; $y++) {
            $rowWhite = true;
            for ($x = 8; $x < $w - 16; $x += 4) {
                $rgb = imagecolorat($src, $x, $y);
                if ($rgb === false) {
                    continue;
                }
                if ((($rgb >> 16) & 0xFF) < 245 || (($rgb >> 8) & 0xFF) < 245 || ($rgb & 0xFF) < 245) {
                    $rowWhite = false;
                    break;
                }
            }
            if (! $rowWhite) {
                $sawLabels = true;
            } elseif ($sawLabels) {
                $cutY = min($h, $y + 4);
                break;
            }
        }

        $cropW = max(1, $w);
        $cropH = max(1, $cutY);
        $dst   = @imagecreatetruecolor($cropW, $cropH);
        if ($dst === false) {
            unset($src);
            return $bytes;
        }
        $white = imagecolorallocate($dst, 255, 255, 255);
        if ($white !== false) {
            imagefill($dst, 0, 0, $white);
        }
        $border = imagecolorallocate($dst, 226, 232, 240);
        imagecopy($dst, $src, 0, 0, 0, 0, $cropW, $cropH);
        if ($border !== false) {
            imageline($dst, 0, $cropH - 1, $cropW - 1, $cropH - 1, $border);
        }
        unset($src);

        ob_start();
        imagepng($dst);
        $cropped = ob_get_clean();
        unset($dst);

        return (is_string($cropped) && $cropped !== '') ? $cropped : $bytes;
    }

    protected function normalizeDeviceGraphName(string $graph): string
    {
        foreach (['device_', 'port_', 'bgp_', 'cbgp_', 'sensor_', 'wireless_', 'application_', 'processor_', 'mempool_', 'storage_'] as $prefix) {
            if (str_starts_with($graph, $prefix)) {
                return $graph;
            }
        }

        return 'device_' . $graph;
    }

    protected function resolvePublicBaseUrl(string $fallback): string
    {
        if (class_exists(\App\Facades\LibrenmsConfig::class)) {
            try {
                $cfgBase = (string) \App\Facades\LibrenmsConfig::get('base_url');
                if ($cfgBase !== '') {
                    return rtrim($cfgBase, '/');
                }
            } catch (\Throwable) {
            }
        }

        return rtrim($fallback, '/');
    }

    protected function slaColor(?float $val): string
    {
        if ($val === null) return '#64748b';
        if ($val >= 99.9) return '#15803d';
        if ($val >= 99.0) return '#d97706';
        return '#b91c1c';
    }

    protected function loadLibreNmsMailConfig(): array
    {
        $cfg = [
            'backend'       => 'mail',
            'from_email'    => '',
            'from_name'     => '',
            'sendmail_path' => '/usr/sbin/sendmail',
            'smtp_host'     => 'localhost',
            'smtp_port'     => 25,
            'smtp_timeout'  => 15,
            'smtp_autotls'  => false,
            'smtp_secure'   => '',
            'smtp_auth'     => false,
            'smtp_username' => '',
            'smtp_password' => '',
        ];

        if (class_exists(\App\Facades\LibrenmsConfig::class)) {
            try {
                $cfg['backend']       = (string) (\App\Facades\LibrenmsConfig::get('email_backend') ?: 'mail');
                $cfg['from_email']    = (string) (\App\Facades\LibrenmsConfig::get('email_from') ?: '');
                $cfg['from_name']     = (string) (\App\Facades\LibrenmsConfig::get('email_user') ?: '');
                $cfg['sendmail_path'] = (string) (\App\Facades\LibrenmsConfig::get('email_sendmail_path') ?: '/usr/sbin/sendmail');
                $cfg['smtp_host']     = (string) (\App\Facades\LibrenmsConfig::get('email_smtp_host') ?: 'localhost');
                $cfg['smtp_port']     = (int) (\App\Facades\LibrenmsConfig::get('email_smtp_port') ?: 25);
                $cfg['smtp_timeout']  = (int) (\App\Facades\LibrenmsConfig::get('email_smtp_timeout') ?: 15);
                $cfg['smtp_autotls']  = (bool) \App\Facades\LibrenmsConfig::get('email_auto_tls');
                $cfg['smtp_secure']   = (string) (\App\Facades\LibrenmsConfig::get('email_smtp_secure') ?: '');
                $cfg['smtp_auth']     = (bool) \App\Facades\LibrenmsConfig::get('email_smtp_auth');
                $cfg['smtp_username'] = (string) (\App\Facades\LibrenmsConfig::get('email_smtp_username') ?: '');
                $cfg['smtp_password'] = (string) (\App\Facades\LibrenmsConfig::get('email_smtp_password') ?: '');
            } catch (\Throwable) {
            }
        }

        return $cfg;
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

    protected function httpGetRaw(string $url, string $token, bool $verifyTls): ?string
    {
        $raw = @file_get_contents($url, false, $this->buildStreamContext($token, $verifyTls));
        return ($raw !== false && $raw !== '') ? $raw : null;
    }

    protected function httpGetJson(string $url, string $token, bool $verifyTls): ?array
    {
        $raw = $this->httpGetRaw($url, $token, $verifyTls);
        if ($raw === null) {
            return null;
        }
        $decoded = json_decode($raw, true);
        return is_array($decoded) ? $decoded : null;
    }

    protected function detectRasterSubtype(string $bytes): ?string
    {
        if (str_starts_with($bytes, "\x89PNG\r\n\x1a\n")) return 'png';
        if (str_starts_with($bytes, "\xFF\xD8\xFF")) return 'jpeg';
        if (str_starts_with($bytes, 'GIF87a') || str_starts_with($bytes, 'GIF89a')) return 'gif';
        if (strlen($bytes) >= 12 && substr($bytes, 0, 4) === 'RIFF' && substr($bytes, 8, 4) === 'WEBP') return 'webp';
        return null;
    }

    protected function generateCid(): string
    {
        return 'tr_' . bin2hex(random_bytes(8)) . '@librenms.local';
    }
}
