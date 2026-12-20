# LibreNMS Infrastructure, Critical Assets & SLA PDF Reporter (`lnms-repport-plugin`)

[![Security & Quality Scan](https://github.com/skollrc/lnms-repport-plugin/actions/workflows/security.yml/badge.svg)](https://github.com/skollrc/lnms-repport-plugin/actions/workflows/security.yml)

**Version 5.1** — Autonomous A4 PDF & visual HTML reporting plugin for **LibreNMS** (PHP 8.2–8.4).

## Key Features (v5.1)

- **Autonomous Multi-Page A4 PDF Engine (`dompdf/dompdf`)**: Pure PHP generation with zero external system binaries (`wkhtmltopdf` / Chromium not required).
- **Page 1 Executive Cockpit**:
  - 5-card KPI weather strip with snapshot-to-snapshot delta (`Δ`),
  - Priority Urgent Callout (Devices `DOWN`, UPS battery alarms, SAN/Hardware `CRIT` states, `<24h` reboots),
  - Vector **SVG Donut charts** (Electrical Power Draw breakdown in kW & Active Anomalies by domain),
  - Horizontal **bar rankings** (Top Electrical Consumers UPS/PDU & UPS Output Load %),
  - Hottest Network Uplinks & Wireless/Services summary strip.
- **Page 2 Critical Assets Focus (VIP Devices)**:
  - Dedicated task editor tile to highlight key devices (`Firewall`, `Core Switch/Router`, `Wireless Controller`, `Storage SAN/NAS`, `UPS/PDU`, `Server/Hypervisor`),
  - Automatic SQL KPI profiling (SLA 90d, CPU/RAM, BGP/OSPF peers, saturated ports, AP/client counts, SAN volumes, kW/runtime) + automatic RRD PNG graph selection (`device_panos_sessions`, `device_bits`, `device_processor`, `device_wireless_clients`, `device_storage`, `device_power`, etc.).
- **Anti-Gmail Clipping & Smart Delivery Modes**:
  - `pdf` *(default)*: Compact executive HTML summary in email body + full multi-page A4 PDF attached,
  - `pdf_html`: Full inline HTML report + A4 PDF attached,
  - `html`: Legacy inline HTML email only,
  - Optional automatic date suffix in email subjects (`— YYYY-MM-DD`) to prevent Gmail conversation folding/clipping.
- **Dual HTML + PDF Report Center**: Every archived snapshot stores both `.html` and `.pdf` with one-click **Open PDF**, **Download PDF**, and **Resend** (with PDF attachment).

## Installation & Upgrade

~~~bash
sudo -H -u librenms /opt/librenms/lnms plugin:add skollrc/lnms-repport-plugin
sudo -H -u librenms php /opt/librenms/artisan view:clear
sudo systemctl reload php8.4-fpm
~~~

### Scheduler (Cron)

~~~cron
* * * * * librenms /opt/librenms/lnms lnms-repport-plugin:run >> /dev/null 2>&1
~~~

## CLI Usage

~~~bash
# Run due scheduled tasks
sudo -H -u librenms /opt/librenms/lnms lnms-repport-plugin:run

# Force a specific task and archive HTML + PDF without sending email
sudo -H -u librenms /opt/librenms/lnms lnms-repport-plugin:run --task=daily --force --archive-only

# Force execution and email delivery of a specific task
sudo -H -u librenms /opt/librenms/lnms lnms-repport-plugin:run --task=daily --force
~~~

## Documentation

Full documentation is available in the [GitHub Wiki](https://github.com/skollrc/lnms-repport-plugin/wiki).

## Screenshots

### Web Interface — Task Editor & Report Center

| Task Editor & Critical Assets Focus (VIP Devices) | Report Center (Dual HTML + A4 PDF Archives) |
| :---: | :---: |
| ![Task Editor & Critical Assets Focus](docs/screenshots/01-web-task-editor-critical-assets.jpg) | ![Report Center & Cockpit Preview](docs/screenshots/02-web-report-center-preview.jpg) |

### Generated A4 PDF Report — Executive Cockpit & Critical Assets

| Page 1 — Executive Cockpit, SVG Donuts & Power Bars | Page 2 — Auto-Profiled Critical Assets & RRD Graphs |
| :---: | :---: |
| ![A4 PDF Page 1 Executive Cockpit](docs/screenshots/03-pdf-page1-executive-cockpit.jpg) | ![A4 PDF Page 2 Critical Assets Focus](docs/screenshots/04-pdf-page2-critical-assets-focus.jpg) |

## License

GPL-2.0-or-later — Developed by Robin Casset.
