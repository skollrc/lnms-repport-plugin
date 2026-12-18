# Report Center & Archives

The **Report Center** tab stores HTML snapshots for tasks with **Auto-archive in Report Center** enabled.

## Viewer Capabilities

* **Filters**: filter history by frequency (`daily`, `weekly`, `monthly`, `quarterly`, `custom`) and by task.
* **Embedded Viewer**: inspect full reports in an iframe with inline base64 graphs.
* **Print / PDF**: `@media print` stylesheet for clean PDF export.
* **Open Standalone**: open the raw snapshot in a new browser tab.
* **Resend by Email**: resend an archive to original or custom recipients (converts inline base64 images back to CID attachments for mail clients).

## KPI Deltas

Each snapshot writes a companion `.json` file with key KPIs (`devices_down`, `devices_warn`, `port_errors_count`, `bgp_down`, `ospf_zero_nbr`, `sla_global`). The next run of the same task automatically displays deltas against the previous archive.
