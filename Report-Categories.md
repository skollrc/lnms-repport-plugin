# Report Categories & Production Filters

## Production Hygiene Filters

Configured per task under **General, Layout & Scope Filters**:

* **Exclude Host Regex**: case-insensitive regex to skip lab/test devices (e.g. `-lab|pa-440|test`).
* **Stale Down (d)**: days after which a down device is classified as *Long-term / Stale Down* and excluded from SLA calculations and active alerts (e.g. `30`).
* **Strip Domain Suffix**: trims a DNS suffix in tables for compact layouts (e.g. `.example.org`).

## Modular Report Bricks

1. **Availability & SLA**: `24h`, `7d`, `30d`, `90d` (from `device_outages`), and `365d` breakdowns by type/OS plus worst-performing devices.
2. **Fleet Status & Reboots**: inventory by type separating healthy devices, `<24h` reboots, recent down, and stale down.
3. **Interfaces (Errors & Saturation)**:
   * **Active Port Errors**: ports with active In/Out error rates (`EPS`).
   * **High-Utilization Interfaces**: operational (`up`) physical and LAG interfaces (`ethernetCsmacd`, `ieee8023adLag`, etc.) above threshold (loopbacks, SVIs, and `>120%` SNMP spikes excluded).
4. **Routing Health**: BGP peers (established, down/idle, `<24h` flaps), OSPFv2/OSPFv3 instances, and VRF counts (*Exceptions Only* or *Full Table*).
5. **Wireless Controllers & Linux Applications**: wireless controller summaries and active Linux application counts.
6. **Compute, Storage, OOB Hardware & Optics**:
   * CPU, RAM (excluding `Cached` / `Buffers`), and Storage (`<=100%` sanity check).
   * Hardware state alerts via `state_translations` (`Warning`/`Critical` only).
   * SFP `dBm` threshold breaches (`-40 dBm` unlit/unused lanes ignored).
7. **Power, UPS & PDU**: true state/limit alerts plus deduplicated top load (`%`) and power draw (`W`) per device.
