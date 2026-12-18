# Configuration & Frequency Templates

Open the UI in LibreNMS under **Plugins -> TrafficReporter** (`/plugin/TrafficReporter`).

## 1. Global Settings

* **LibreNMS Internal Base URL**: internal base URL used to fetch RRD PNG graphs (e.g. `http://127.0.0.1` or `https://nms.example.org`).
* **LibreNMS API Token**: API token stored encrypted in `config.json`.
* **Mail Delivery Mode**:
  * `Use LibreNMS Global Mail Settings` *(recommended)*: reuses LibreNMS global mail configuration.
  * `Localhost Relay`: sends via `127.0.0.1:25` or the `sendmail` binary.
  * `Custom External SMTP`: external SMTP server with STARTTLS/SSL and authentication.

## 2. Frequency Templates (1-Click Presets)

Apply a preset to a task while keeping recipients and pinned graphs:

| Template | Focus | Typical Content |
| :--- | :--- | :--- |
| **Daily Ops** | Daily operations (*green silence*) | Recent down devices, `<24h` reboots, active port errors, BGP/OSPF exceptions, hardware/UPS alerts |
| **Weekly Net/Sec** | Weekly network & security review | 7d SLA, port saturation & errors, routing exceptions, Wi-Fi/Apps, pinned WAN/firewall/WLC graphs |
| **Monthly SLA/Cap** | Monthly SLA & capacity planning | 30d SLA, CPU/RAM/Disk thresholds, full routing & UPS/PDU load summaries |
| **Quarterly Exec** | Executive quarterly review | Consolidated 90d / 365d SLA and long-term trends |

## 3. Pinned Graphs

* **Pinned Port Graphs**: search by hostname, `ifName`, or `ifAlias` (`port_bits`, `port_errors`, `port_upkts`, `port_nupkts`).
* **Pinned Device Graphs**: search a device and load graphs discovered from MariaDB. See [[Graph & Metric Reference|Graph-and-Metric-Reference]] for details.
