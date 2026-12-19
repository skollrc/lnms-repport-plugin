<?php

namespace Skollrc\LnmsRepportPlugin\Services;

class ChartSvgService
{
    /**
     * Build a Dompdf-safe vector SVG Donut encoded as a base64 data URI.
     * Uses pure filled <path> arcs and <circle> (no <text> or stroke-dasharray quirks).
     *
     * @param array<int, array{label:string, value:float|int, color:string, display?:string}> $slices
     */
    public function donutDataUri(array $slices, int $size = 112, string $holeColor = '#ffffff'): string
    {
        $valid = [];
        $total = 0.0;
        foreach ($slices as $s) {
            $v = (float) ($s['value'] ?? 0);
            if ($v > 0) {
                $valid[] = [
                    'value' => $v,
                    'color' => preg_match('/^#[0-9a-fA-F]{3,6}$/', (string) ($s['color'] ?? '')) ? (string) $s['color'] : '#0284c7',
                ];
                $total += $v;
            }
        }

        $cx  = 60.0;
        $cy  = 60.0;
        $r   = 54.0;
        $ri  = 33.0;
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" width="' . $size . '" height="' . $size . '" viewBox="0 0 120 120">';

        if ($total <= 0 || empty($valid)) {
            $svg .= '<circle cx="60" cy="60" r="54" fill="#e2e8f0"/>';
        } elseif (count($valid) === 1 || ($valid[0]['value'] / $total) >= 0.9995) {
            $svg .= '<circle cx="60" cy="60" r="54" fill="' . $valid[0]['color'] . '"/>';
        } else {
            $angle = -M_PI / 2;
            foreach ($valid as $item) {
                $ratio = $item['value'] / $total;
                $sweep = $ratio * 2.0 * M_PI;
                $end   = $angle + $sweep;
                $x1    = round($cx + $r * cos($angle), 3);
                $y1    = round($cy + $r * sin($angle), 3);
                $x2    = round($cx + $r * cos($end), 3);
                $y2    = round($cy + $r * sin($end), 3);
                $large = $sweep > M_PI ? 1 : 0;
                $svg  .= '<path d="M ' . $cx . ' ' . $cy . ' L ' . $x1 . ' ' . $y1 . ' A ' . $r . ' ' . $r . ' 0 ' . $large . ' 1 ' . $x2 . ' ' . $y2 . ' Z" fill="' . $item['color'] . '" stroke="#ffffff" stroke-width="1"/>';
                $angle = $end;
            }
        }

        $svg .= '<circle cx="60" cy="60" r="' . $ri . '" fill="' . $holeColor . '"/>';
        $svg .= '</svg>';

        return 'data:image/svg+xml;base64,' . base64_encode($svg);
    }

    /**
     * Render a CSS-2.1 table card pairing a Donut SVG with a legend and headline metric.
     *
     * @param array<int, array{label:string, value:float|int, color:string, display?:string}> $slices
     */
    public function renderDonutCardHtml(string $title, string $headlineValue, string $headlineSub, array $slices): string
    {
        $total = 0.0;
        foreach ($slices as $s) {
            $total += max(0.0, (float) ($s['value'] ?? 0));
        }

        $uri  = $this->donutDataUri($slices, 106, '#ffffff');
        $html = '<div style="border:1px solid #cbd5e1;border-radius:6px;background:#ffffff;padding:9px 11px;">';
        $html .= '<div style="font-size:11px;font-weight:bold;color:#0f172a;text-transform:uppercase;letter-spacing:0.4px;margin-bottom:6px;border-bottom:1px solid #f1f5f9;padding-bottom:4px;">'
            . $this->e($title) . '</div>';
        $html .= '<table width="100%" cellpadding="0" cellspacing="0" style="border-collapse:collapse;"><tr>';
        $html .= '<td width="114" valign="middle" style="text-align:center;padding-right:8px;">';
        $html .= '<img src="' . $uri . '" width="104" height="104" style="display:block;margin:0 auto;" />';
        $html .= '</td>';
        $html .= '<td valign="middle">';
        $html .= '<div style="margin-bottom:6px;"><span style="font-size:16px;font-weight:bold;color:#0f172a;">' . $this->e($headlineValue) . '</span> ';
        $html .= '<span style="font-size:10px;color:#64748b;">' . $this->e($headlineSub) . '</span></div>';
        $html .= '<table width="100%" cellpadding="2" cellspacing="0" style="border-collapse:collapse;font-size:10px;">';

        foreach ($slices as $s) {
            $val = max(0.0, (float) ($s['value'] ?? 0));
            if ($val <= 0 && count($slices) > 3) {
                continue;
            }
            $pct     = $total > 0 ? round(($val / $total) * 100) : 0;
            $color   = (string) ($s['color'] ?? '#0284c7');
            $disp    = isset($s['display']) ? (string) $s['display'] : (string) $val;
            $html   .= '<tr>';
            $html   .= '<td width="11" valign="middle"><span style="display:inline-block;width:8px;height:8px;background:' . $this->e($color) . ';border-radius:2px;"></span></td>';
            $html   .= '<td style="color:#334155;">' . $this->e((string) ($s['label'] ?? '')) . '</td>';
            $html   .= '<td style="text-align:right;font-weight:bold;color:#0f172a;white-space:nowrap;">' . $this->e($disp) . ' <span style="color:#64748b;font-weight:normal;">(' . $pct . '%)</span></td>';
            $html   .= '</tr>';
        }

        $html .= '</table></td></tr></table></div>';

        return $html;
    }

    /**
     * Render a CSS-2.1 horizontal bar chart card.
     *
     * @param array<int, array{label:string, value:float|int, display:string, color?:string}> $bars
     */
    public function renderBarListHtml(string $title, array $bars, ?float $fixedMax = null): string
    {
        $max = $fixedMax !== null && $fixedMax > 0 ? $fixedMax : 0.0;
        if ($max <= 0) {
            foreach ($bars as $b) {
                $v = (float) ($b['value'] ?? 0);
                if ($v > $max) {
                    $max = $v;
                }
            }
        }
        if ($max <= 0) {
            $max = 1.0;
        }

        $html = '<div style="border:1px solid #cbd5e1;border-radius:6px;background:#ffffff;padding:9px 11px;">';
        $html .= '<div style="font-size:11px;font-weight:bold;color:#0f172a;text-transform:uppercase;letter-spacing:0.4px;margin-bottom:6px;border-bottom:1px solid #f1f5f9;padding-bottom:4px;">'
            . $this->e($title) . '</div>';

        if (empty($bars)) {
            $html .= '<div style="font-size:10px;color:#64748b;padding:8px 0;">No metric data available.</div></div>';
            return $html;
        }

        $html .= '<table width="100%" cellpadding="2" cellspacing="0" style="border-collapse:collapse;font-size:10px;">';
        foreach ($bars as $b) {
            $val   = max(0.0, (float) ($b['value'] ?? 0));
            $pct   = max(2, min(100, (int) round(($val / $max) * 100)));
            $color = (string) ($b['color'] ?? '#0284c7');
            $html .= '<tr>';
            $html .= '<td width="38%" style="color:#1e293b;white-space:nowrap;overflow:hidden;">' . $this->e((string) ($b['label'] ?? '')) . '</td>';
            $html .= '<td width="44%" valign="middle" style="padding:0 6px;">';
            $html .= '<div style="width:100%;background:#e2e8f0;height:7px;border-radius:3px;overflow:hidden;">';
            $html .= '<div style="width:' . $pct . '%;background:' . $this->e($color) . ';height:7px;"></div></div></td>';
            $html .= '<td width="18%" style="text-align:right;font-weight:bold;color:#0f172a;white-space:nowrap;">' . $this->e((string) ($b['display'] ?? '')) . '</td>';
            $html .= '</tr>';
        }
        $html .= '</table></div>';

        return $html;
    }

    /**
     * Compact inline percentage gauge for tables (ports saturation, storage, CPU, memory, SLA).
     */
    public function renderInlineGaugeHtml(float $pct, ?string $color = null, bool $invertThresholds = false): string
    {
        $clamped = max(0.0, min(100.0, $pct));
        if ($color === null) {
            if ($invertThresholds) {
                $color = $clamped >= 99.8 ? '#16a34a' : ($clamped >= 99.0 ? '#d97706' : '#dc2626');
            } else {
                $color = $clamped >= 90.0 ? '#dc2626' : ($clamped >= 80.0 ? '#d97706' : '#0284c7');
            }
        }
        $barW = max(2, (int) round($clamped));
        $txt  = number_format($pct, $invertThresholds ? 3 : 1) . '%';

        return '<div style="white-space:nowrap;font-weight:bold;color:' . $color . ';font-size:10px;">' . $txt . '</div>'
            . '<div style="width:100%;min-width:48px;background:#e2e8f0;height:5px;border-radius:2px;overflow:hidden;margin-top:2px;">'
            . '<div style="width:' . $barW . '%;background:' . $color . ';height:5px;"></div></div>';
    }

    private function e(string $val): string
    {
        return htmlspecialchars($val, ENT_QUOTES, 'UTF-8');
    }
}
