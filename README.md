# LibreNMS Infrastructure & SLA Reporter (`TrafficReporter` v4.0)

Native LibreNMS plugin turning port-traffic emails into a modular **Infrastructure, SLA, Network & Health Reporting Center** with an embedded HTML archive viewer.

## Key Features (v4.0)

- **Report Center (HTML Archives & Viewer)**
  - Automatic standalone HTML snapshots (inline base64 graphs + `@media print` CSS for PDF export) stored per run with JSON KPI metadata.
  - Filterable history by frequency (`daily`, `weekly`, `monthly`, `quarterly`, `custom`) and by task.
  - Built-in iframe viewer, one-click **Print / PDF**, **Resend by email** (auto-converts inline images back to Outlook/Gmail-safe CID attachments), and automatic per-frequency retention.
  - Automatic **KPI Weather Banner + Delta** comparing current metrics against the previous archived run of the same task.
- **4 Frequency Templates (1-Click Presets)**
  - **Daily Ops**: exceptions-only alerts, recent down devices, `<24h` reboots, active port errors, BGP/OSPF exceptions ("green silence"), OOB hardware/UPS alerts.
  - **Weekly Net/Sec**: 7-day SLA, port saturation & errors, routing exceptions, wireless/apps summary, pinned WAN/firewall/Wi-Fi graphs.
  - **Monthly SLA/Cap**: 30-day SLA, capacity planning thresholds, full routing & power load/wattage summaries.
  - **Quarterly Executive**: 90-day / 365-day consolidated SLA and trend summary.
- **7 Modular Report Categories**
  1. **Availability & SLA** (`24h`, `7d`, `30d`, `90d` exact from `device_outages`, `365d`) with production scope filters.
  2. **Fleet Status & Reboots** separating *Recent Down* from *Long-Term / Stale Down* devices.
  3. **Interfaces**: active port error rates (`EPS`) and high-utilization saturation (`% of ifSpeed`).
  4. **Routing Health**: BGP sessions, OSPF / OSPFv3 instances & neighbours, VRF count (*Exceptions Only* or *Full Table*).
  5. **Wireless Controllers & Linux Applications** summary.
  6. **Compute, Storage, OOB Hardware & Optics**: CPU/RAM/Disk thresholds, `state` sensor alerts (iDRAC, CIMC, SAN, PSU), and SFP `dBm` optical alerts.
  7. **Power, UPS & PDU**: sensor alerts + top UPS load / power draw.
- **Dynamic Pinned Graphs**
  - Pin any **Port** (`port_bits`, `port_errors`, `port_upkts`, `port_nupkts`) or any **Device Graph** dynamically discovered from LibreNMS (`device_panos_sessions`, `device_wireless_clients`, `device_load`, `device_storage`, `device_temperature`, etc.).
- **Production Hygiene Filters**
  - Regex host exclusion (e.g. `-lab|test`), stale-down exclusion threshold (`> N days`), and optional domain suffix stripping for compact tables.
- **Mail Transport Modes**
  - Uses LibreNMS global mail config (with strict RFC 822 `From` parsing), local relay (`127.0.0.1:25` / `sendmail`), or custom SMTP.

## Installation / Upgrade

Run on your LibreNMS server (`root` or `sudo`):

~~~bash
curl -fsSL https://raw.githubusercontent.com/skollrc/lnms-repport-plugin/main/scripts/install.sh | sudo bash
~~~

Ensure permissions and enable the plugin:

~~~bash
sudo chown -R librenms:librenms /opt/librenms/app/Plugins/TrafficReporter /opt/librenms/storage/app/traffic-reporter
sudo su - librenms -s /bin/bash -c "php /opt/librenms/lnms plugin:enable TrafficReporter"
sudo su - librenms -s /bin/bash -c "php /opt/librenms/lnms view:clear"
~~~

## Automated Scheduling (Cron)

Create `/etc/cron.d/librenms-traffic-reporter`:

~~~cron
* * * * * librenms php /opt/librenms/app/Plugins/TrafficReporter/Console/run_scheduled.php >> /opt/librenms/storage/app/traffic-reporter/cron.log 2>&1
~~~

### CLI Options

~~~bash
# Run due tasks only (cron mode)
php /opt/librenms/app/Plugins/TrafficReporter/Console/run_scheduled.php

# Force execution of all tasks (or a specific task)
php /opt/librenms/app/Plugins/TrafficReporter/Console/run_scheduled.php --force
php /opt/librenms/app/Plugins/TrafficReporter/Console/run_scheduled.php --force --task=daily

# Generate and archive HTML snapshots in Report Center without sending email
php /opt/librenms/app/Plugins/TrafficReporter/Console/run_scheduled.php --force --archive-only
~~~

## Storage Layout

All configuration, tasks, logs, and archived snapshots live outside the plugin code directory (preserved across upgrades):

- `/opt/librenms/storage/app/traffic-reporter/config.json` (encrypted API token & SMTP credentials)
- `/opt/librenms/storage/app/traffic-reporter/tasks/*.json`
- `/opt/librenms/storage/app/traffic-reporter/archives/*.{html,json}`
- `/opt/librenms/storage/app/traffic-reporter/run.log`
