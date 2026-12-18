# LibreNMS Infrastructure & SLA Reporter (`TrafficReporter` v4)

**TrafficReporter** is a native LibreNMS plugin turning port-traffic reporting into a modular **Infrastructure, SLA, Network, and Health Reporting Center** with an embedded HTML archive viewer.

## Key Features

* **Report Center (HTML Archives)**: standalone snapshots (inline base64 RRD graphs + `@media print` CSS for PDF export), JSON KPI metadata, built-in iframe viewer, and one-click email resend.
* **KPI Banner + Delta**: automatic comparison of key metrics against the previous archived run of the same task.
* **4 Frequency Templates**: `Daily Ops`, `Weekly Net/Sec`, `Monthly SLA/Cap`, and `Quarterly Executive`.
* **7 Modular Bricks**: SLA/Availability, Fleet Status & Reboots, Physical/LAG Port Errors & Saturation, Routing (BGP/OSPF/OSPFv3/VRFs), Wi-Fi & Linux Apps, Compute/Storage/OOB Hardware/Optics, and Power/UPS/PDU.
* **Dynamic Pinned Graphs**: ports (`port_bits`, `port_errors`, etc.) and device graphs discovered dynamically from MariaDB (`device_panos_sessions`, `device_wireless_clients`, etc.).
* **Production Hygiene Filters**: regex host exclusion, stale-down threshold (`> N days`), and optional domain suffix stripping.

## Quick Links

* [[Installation & Upgrade|Installation]]
* [[Configuration & Templates|Configuration]]
* [[Graph & Metric Reference|Graph-and-Metric-Reference]]
