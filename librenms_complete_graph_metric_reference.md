# LibreNMS Complete Graph & Metric Reference

> **Purpose:** LibreNMS exposes over 1,700 graph definitions across ~25 internal engines, backed by MariaDB/MySQL relational tables and RRDtool time-series files. Because official documentation only lists high-level API endpoints without enumerating valid `graph_type` keys or mapping them to underlying database tables and RRD filenames, this reference provides a complete, vendor-neutral, anonymized dictionary of LibreNMS metrics and graph identifiers.

---

## Table of Contents

1. [How LibreNMS Resolves Graphs & Metrics](#1-how-librenms-resolves-graphs--metrics)
2. [Core SQL Metric Tables](#2-core-sql-metric-tables)
3. [RRD File Naming Conventions](#3-rrd-file-naming-conventions)
4. [Global, Billing & Infrastructure Graph Keys](#4-global-billing--infrastructure-graph-keys)
5. [Port / Interface Graph Keys (`port_*`)](#5-port--interface-graph-keys-port_)
6. [Routing & Switching Graph Keys (`bgp_*`, `cefswitching_*`)](#6-routing--switching-graph-keys-bgp_-cefswitching_)
7. [Device-Level Graph Keys (`device_*`)](#7-device-level-graph-keys-device_)
   - [7.1 Core System, Polling & Availability](#71-core-system-polling--availability)
   - [7.2 Network Stack (`netstat_*` & `ipsystemstats_*`)](#72-network-stack-netstat_--ipsystemstats_)
   - [7.3 Host Resources & UCD-SNMP (`hr_*`, `ucd_*`, `diskio_*`)](#73-host-resources--ucd-snmp-hr_-ucd_-diskio_)
   - [7.4 Environmental & Health Sensors (`device_<sensor_class>`)](#74-environmental--health-sensors-device_sensor_class)
   - [7.5 Wireless Controllers & Radios (`device_wireless_*` & `accesspoints_*`)](#75-wireless-controllers--radios-device_wireless_--accesspoints_)
   - [7.6 Firewalls, VPN & Security Appliances](#76-firewalls-vpn--security-appliances)
   - [7.7 Load Balancers, Proxies & WAN Optimization](#77-load-balancers-proxies--wan-optimization)
   - [7.8 Cisco IP SLA, QFP, OTV & VPDN](#78-cisco-ip-sla-qfp-otv--vpdn)
   - [7.9 Point-to-Point Radios, Broadband & Storage Arrays](#79-point-to-point-radios-broadband--storage-arrays)
8. [Sub-Entity Graph Keys (`sensor_*`, `processor_*`, `toner_*`, etc.)](#8-sub-entity-graph-keys-sensor_-processor_-toner_-etc)
9. [Application Agent & SNMP Extend Graph Keys (`application_*`)](#9-application-agent--snmp-extend-graph-keys-application_)
10. [Real-World Device Type & OS Capability Matrix](#10-real-world-device-type--os-capability-matrix)

---

## 1. How LibreNMS Resolves Graphs & Metrics

LibreNMS determines whether a metric or graph exists for a given host by combining five internal layers:

| Layer | Location / Table | Role |
| :--- | :--- | :--- |
| **Graph Engine Scripts** | `includes/html/graphs/<category>/<subtype>.inc.php` | Defines how RRD files are queried and rendered into PNG/SVG charts. The canonical graph key is `<category>_<subtype>`. |
| **OS Detection YAML** | `resources/definitions/os_detection/<os>.yaml` | Declares default `over:` summary graphs for an OS (e.g., `device_bits`, `device_processor`, `device_mempool`). |
| **Poller Graph Registry** | SQL table `device_graphs` | Stores short graph names discovered during polling (e.g., `ping_perf`, `ucd_cpu`, `panos_sessions`). **Note:** When calling the REST API `/api/v0/devices/{hostname}/{type}`, prefix short names from `device_graphs` with `device_` (e.g., `device_panos_sessions`). |
| **Entity & Sensor Tables** | SQL tables (`ports`, `sensors`, `processors`, `mempools`, `storage`, `bgpPeers`, `wireless_sensors`, `applications`, etc.) | Stores current state, thresholds, and metadata for each discovered sub-component. |
| **RRD Time-Series Store** | `<rrd_dir>/<hostname>/*.rrd` | Ground-truth on-disk time-series files updated every polling cycle (default: 300s). |

---

## 2. Core SQL Metric Tables

| Table Name | Primary Key / Foreign Key | Metric / State Stored |
| :--- | :--- | :--- |
| `devices` | `device_id` | Host status (`status`, `status_reason`), `type`, `os`, `uptime`, `last_polled`, `last_polled_timetaken`. |
| `device_graphs` | `device_id` | List of active device-level graph short names enabled for each host. |
| `device_outages` | `id` (`device_id`) | Historical outage intervals (`going_down`, `up_again`) used for SLA/availability calculations. |
| `ports` | `port_id` (`device_id`) | Interface counters and rates: `ifSpeed`, `ifOperStatus`, `ifInOctets_rate`, `ifOutOctets_rate`, `ifInErrors_rate`, `ifOutErrors_rate`, `ifInUcastPkts_rate`, `ifOutUcastPkts_rate`. |
| `processors` | `processor_id` (`device_id`) | Per-CPU / core utilization percentage (`processor_usage`). |
| `mempools` | `mempool_id` (`device_id`) | Memory pool totals, used/free bytes, and utilization percentage (`mempool_perc`). |
| `storage` | `storage_id` (`device_id`) | Filesystem / volume capacity, used bytes, and percentage (`storage_perc`). |
| `ucd_diskio` | `diskio_id` (`device_id`) | Block device read/write bytes and IOPS counters. |
| `sensors` | `sensor_id` (`device_id`) | Hardware health sensors categorized by `sensor_class` (`temperature`, `voltage`, `current`, `power`, `power_consumed`, `load`, `charge`, `runtime`, `fanspeed`, `dbm`, `humidity`, `frequency`, `count`, `percent`, `state`), current value (`sensor_current`), and alert thresholds. |
| `wireless_sensors` | `sensor_id` (`device_id`) | Wireless controller and radio metrics categorized by `sensor_class` (`clients`, `ap-count`, `snr`, `rssi`, `utilization`, `channel`, `power`, etc.). |
| `bgpPeers` | `bgpPeer_id` (`device_id`) | BGP session state (`bgpPeerState`, `bgpPeerAdminStatus`), remote AS (`bgpPeerRemoteAs`, `astext`), uptime (`bgpPeerFsmEstablishedTime`), update counters, and last error. |
| `bgpPeers_cbgp` | `device_id`, `bgpPeerIdentifier` | Per-address-family (`afi`.`safi`, e.g., `ipv4.unicast`, `ipv4.vpn`, `ipv6.unicast`) accepted/advertised prefix counts. |
| `ospf_instances` / `ospf_nbrs` | `device_id` | OSPFv2 router ID, administrative state, ABR/ASBR flags, and active neighbor states. |
| `ospfv3_instances` / `ospfv3_nbrs` | `device_id` | OSPFv3 instance status and IPv6 neighbor adjacencies. |
| `isis_adjacencies` | `id` (`device_id`) | IS-IS routing neighbor states. |
| `vrfs` | `vrf_id` (`device_id`) | Configured VRF instances and Route Distinguishers. |
| `cef_switching` | `cef_switching_id` (`device_id`) | Cisco Express Forwarding (CEF) punt/drop/switching path counters. |
| `qos` | `qos_id` (`device_id`, `port_id`) | QoS policy/class-map counters (e.g., Cisco CBQoS, RouterOS queues). |
| `printer_supplies` / `toner` | `supply_id` (`device_id`) | Printer toner, drum, and consumable remaining percentages. |
| `applications` | `app_id` (`device_id`) | Discovered host applications monitored via Unix-agent or SNMP `extend` (`apache`, `mysql`, `freeradius`, `fail2ban`, `zfs`, etc.). |
| `services` | `service_id` (`device_id`) | Nagios-compatible active service check states and performance data. |
| `slas` | `sla_id` (`device_id`) | IP SLA probe definitions (RTT, jitter, MOS, packet loss). |
| `customoids` | `customoid_id` (`device_id`) | User-defined custom SNMP OID gauges/counters. |
| `munin_plugins` | `mplug_id` (`device_id`) | Munin node plugins imported via Unix-agent. |
| `entPhysical` / `hrDevice` | `device_id` | Hardware inventory (chassis, modules, PSUs, transceivers, host devices). |
| `vlans` / `stp` / `ports_fdb` / `links` | `device_id` / `local_device_id` | Layer 2 topology: VLANs, Spanning Tree instances, MAC FDB table, and LLDP/CDP neighbor links (`links.local_device_id`). |

---

## 3. RRD File Naming Conventions

Inside `<rrd_dir>/<hostname>/`, RRDtool files follow standardized naming patterns:

| RRD Filename Pattern | Description |
| :--- | :--- |
| `icmp-perf.rrd` | ICMP ping latency and packet loss (`device_ping_perf`). |
| `uptime.rrd` | System uptime counter (`device_uptime`). |
| `availability-<window>.rrd` | Rolling availability percentages for `86400` (1d), `604800` (7d), `2592000` (30d), `31536000` (1y). |
| `poller-perf.rrd` / `poller-perf-<module>.rrd` | Total and per-module SNMP/agent polling duration in seconds. |
| `port-id<port_id>.rrd` | Standard interface traffic, unicast/non-unicast packets, errors, and discards. |
| `port-id<port_id>-poe.rrd` / `port-id<port_id>-cie.rrd` | Per-port Power over Ethernet (PoE) consumption and Cisco interface extended error counters. |
| `port-<ifIndex>-cbqos-<policy>-<object>.rrd` | Cisco Class-Based QoS (CBQoS) pre/post policy traffic and drops. |
| `processor-<type>-<index>.rrd` | Per-processor / CPU core utilization. |
| `mempool-<type>-<index>.rrd` | Memory pool used/free/total bytes. |
| `storage-<type>-<mount>.rrd` | Filesystem / storage pool used and total bytes. |
| `ucd_cpu.rrd`, `ucd_load.rrd`, `ucd_ss*.rrd` | Net-SNMP / UCD-SNMP CPU states, load averages, context switches, interrupts, and swap I/O. |
| `ucd_diskio-<disk>.rrd` | Block device read/write bytes and operations. |
| `sensor-<class>-<mib>-<index>.rrd` | Hardware health sensor readings (`temperature`, `power`, `voltage`, `current`, `dbm`, `state`, `load`, `runtime`, `charge`, etc.). |
| `wireless-sensor-<class>-<driver>-<index>.rrd` | Wireless sensor readings (`clients`, `ap-count`, `snr`, `rssi`, `utilization`, etc.). |
| `bgp-<peer_ip>.rrd` | BGP peer update counters (in/out). |
| `cbgp-<peer_ip>.<afi>.<safi>.rrd` | BGP per-address-family accepted, advertised, and suppressed prefix counts. |
| `ospf-statistics.rrd` / `ospfv3-statistics.rrd` | OSPF protocol packet and LSA statistics. |
| `cefswitching-<entPhysicalIndex>-<path>.rrd` | Cisco CEF switching path statistics. |
| `netstats-<proto>.rrd` / `ipSystemStats-<af>.rrd` | Protocol stack counters (`ip`, `ip_forward`, `icmp`, `tcp`, `udp`, `snmp`, `ipv4`, `ipv6`). |
| `toner-<index>.rrd` | Printer toner/supply remaining level. |
| `app-<app_type>-<app_id>[-<metric>].rrd` | Application-specific time series collected via SNMP extend or agent. |
| `services-<service_id>.rrd` | Nagios plugin check execution time and perfdata metrics. |

---

## 4. Global, Billing & Infrastructure Graph Keys

| Key | Description |
| :--- | :--- |
| `global_bits` | Aggregate traffic (bits/s) across all monitored interfaces globally. |
| `global_poller_perf` | Global poller duration across the entire LibreNMS instance. |
| `global_poller_modules_perf` | Breakdown of global polling time by poller module. |
| `global_processor_stack` | Stacked CPU utilization view across devices. |
| `location_bits` | Aggregate interface traffic grouped by geographical/site location. |
| `customer_bits` | Aggregate interface traffic for ports tagged as customer interfaces (`port_descr_type = cust`). |
| `bill_bits` | Bandwidth billing / 95th percentile / quota traffic chart for a configured bill. |

---

## 5. Port / Interface Graph Keys (`port_*`)

> **API Endpoint:** `GET /api/v0/devices/{hostname}/ports/{ifName}/{port_subtype}` (where `{port_subtype}` omits the `port_` prefix, e.g., `port_bits` $\rightarrow$ `bits`, or full key `port_bits` in internal graph URLs `graph.php?type=port_bits&id={port_id}`).

| Key | Description |
| :--- | :--- |
| `port_bits` | Inbound and outbound interface bandwidth in bits per second (bps). |
| `port_upkts` | Inbound and outbound unicast packets per second (pps). |
| `port_nupkts` | Inbound and outbound non-unicast (broadcast + multicast) packets per second. |
| `port_pktsize` | Average packet size traversing the interface. |
| `port_percent` | Interface bandwidth utilization as a percentage of `ifSpeed`. |
| `port_errors` | Inbound and outbound interface errors and discards per second (EPS). |
| `port_etherlike` | Detailed IEEE 802.3 EtherLike-MIB error counters (FCS, alignment, collisions, giants). |
| `port_cie` | Cisco Interface Extension (CIE) error and queue drop statistics. |
| `port_poe` | Per-port Power over Ethernet (PoE) power draw in Watts. |
| `port_pagp_bits` | Traffic breakdown across Cisco PAgP / EtherChannel member ports. |
| `port_mac_acc_total` | Cisco MAC accounting aggregate traffic on the interface. |
| `port_adsl_speed` | ADSL line sync downstream/upstream data rate. |
| `port_adsl_attainable` | ADSL maximum attainable downstream/upstream rate. |
| `port_adsl_attenuation` | ADSL line attenuation in dB. |
| `port_adsl_snr` | ADSL Signal-to-Noise Ratio (SNR) margin in dB. |
| `port_adsl_power` | ADSL aggregate transmit output power in dBm. |
| `port_vdsl_speed` | VDSL2 line sync downstream/upstream speed. |
| `port_vdsl_attainable` | VDSL2 maximum attainable line rate. |
| `port_vdsl_power` | VDSL2 transmit power level. |
| `port_qos_cisco_cbqos_traffic` | Cisco CBQoS post-policy traffic rate per class-map. |
| `port_qos_cisco_cbqos_prebits` | Cisco CBQoS pre-policy traffic rate (bits/s). |
| `port_qos_cisco_cbqos_postbits` | Cisco CBQoS post-policy traffic rate (bits/s). |
| `port_qos_cisco_cbqos_prepkts` | Cisco CBQoS pre-policy packet rate (pps). |
| `port_qos_cisco_cbqos_qosdrops` | Cisco CBQoS discarded bits/bytes due to policing or shaping. |
| `port_qos_cisco_cbqos_droppkts` | Cisco CBQoS dropped packets per second. |
| `port_qos_cisco_cbqos_bufferdrops` | Cisco CBQoS buffer starvation packet drops. |
| `port_qos_cisco_cbqos_generic` | Generic Cisco CBQoS counter graph. |
| `port_qos_routeros_tree_traffic` | MikroTik RouterOS queue tree traffic rate. |
| `port_qos_routeros_tree_drop` | MikroTik RouterOS queue tree dropped packets. |

---

## 6. Routing & Switching Graph Keys (`bgp_*`, `cefswitching_*`)

| Key | Description |
| :--- | :--- |
| `bgp_updates` | Inbound and outbound BGP UPDATE messages per second for a specific BGP peer. |
| `bgp_prefixes` | Generic BGP accepted/advertised prefix count chart. |
| `bgp_prefixes_ipv4unicast` | BGP IPv4 Unicast (`afi=ipv4`, `safi=unicast`) received, accepted, and advertised prefixes. |
| `bgp_prefixes_ipv4multicast` | BGP IPv4 Multicast prefix counts. |
| `bgp_prefixes_ipv4vpn` | BGP VPNv4 / MPLS L3VPN (`afi=ipv4`, `safi=vpn`) prefix counts. |
| `bgp_prefixes_ipv6unicast` | BGP IPv6 Unicast (`afi=ipv6`, `safi=unicast`) prefix counts. |
| `bgp_prefixes_ipv6multicast` | BGP IPv6 Multicast prefix counts. |
| `bgp_prefixes_ipv6vpn` | BGP VPNv6 (`afi=ipv6`, `safi=vpn`) prefix counts. |
| `cefswitching_graph` | Cisco Express Forwarding (CEF) hardware/software switching punts and drops. |
| `macaccounting_bits` | Per-MAC-address traffic rate (bits/s) via Cisco MAC Accounting. |
| `macaccounting_pkts` | Per-MAC-address packet rate (pps) via Cisco MAC Accounting. |

---

## 7. Device-Level Graph Keys (`device_*`)

> **API Endpoint:** `GET /api/v0/devices/{hostname}/{graph_key}` (e.g., `/api/v0/devices/core-router-01/device_processor`).

### 7.1 Core System, Polling & Availability

| Key | Description |
| :--- | :--- |
| `device_bits` | Aggregate traffic (bits/s) summed across the device's physical/routed ports. |
| `device_processor` | Aggregate / multi-core CPU utilization percentage across all entries in `processors`. |
| `device_mempool` | Memory utilization across all discovered memory pools in `mempools`. |
| `device_storage` | Filesystem / disk capacity usage (%) across all volumes in `storage`. |
| `device_uptime` | System uptime duration over time (highlights reboots). |
| `device_availability` | Historical host availability percentage over rolling windows. |
| `device_ping_perf` | ICMP echo Round-Trip Time (min/avg/max latency) and packet loss. |
| `device_poller_perf` | Total time (seconds) taken by LibreNMS to poll the device. |
| `device_poller_modules_perf` | Stacked breakdown of polling duration per discovery/poller module. |
| `device_agent` | Unix-agent TCP execution time in milliseconds. |
| `device_fdb_count` | Total number of learned MAC addresses in the device's Forwarding Database (FDB). |
| `device_smokeping_in_all` / `device_smokeping_in_all_avg` | Inbound Smokeping multi-probe latency and jitter distribution. |
| `device_smokeping_out_all` / `device_smokeping_out_all_avg` | Outbound Smokeping latency and jitter distribution. |
| `device_ntp_offset` | NTP clock offset in milliseconds per configured NTP peer. |
| `device_ntp_delay` | NTP peer round-trip delay. |
| `device_ntp_dispersion` | NTP peer clock dispersion / jitter. |
| `device_ntp_stratum` | NTP stratum level over time. |

### 7.2 Network Stack (`netstat_*` & `ipsystemstats_*`)

| Key | Description |
| :--- | :--- |
| `device_netstat_ip` | IPv4 stack input/output datagrams, forwards, and discards (IP-MIB). |
| `device_netstat_ip_forward` | IP forwarding rate (packets routed per second). |
| `device_netstat_ip_frag` | IPv4 packet fragmentation and reassembly counters. |
| `device_netstat_icmp` | Total ICMP messages sent, received, and errored. |
| `device_netstat_icmp_info` | Breakdown of ICMP message types (Echo, Time Exceeded, Unreachable). |
| `device_netstat_tcp` | TCP active/passive opens, established resets, and segment rates. |
| `device_netstat_udp` | UDP datagrams sent, received, and no-port errors. |
| `device_netstat_snmp` | SNMP requests, responses, and traps processed by the device's SNMP agent. |
| `device_netstat_snmp_pkt` | SNMP PDU packet type breakdown (`Get`, `GetNext`, `GetBulk`, `Set`). |
| `device_ipSystemStats` | Combined IPv4/IPv6 RFC 4293 system traffic statistics. |
| `device_ipsystemstats_ipv4` | RFC 4293 IPv4 forwarding, unicast, multicast, and discard rates. |
| `device_ipsystemstats_ipv4_frag` | RFC 4293 IPv4 fragmentation statistics. |
| `device_ipsystemstats_ipv6` | RFC 4293 IPv6 forwarding, unicast, multicast, and discard rates. |
| `device_ipsystemstats_ipv6_frag` | RFC 4293 IPv6 fragmentation statistics. |

### 7.3 Host Resources & UCD-SNMP (`hr_*`, `ucd_*`, `diskio_*`)

| Key | Description |
| :--- | :--- |
| `device_hr_processes` | Total number of running OS processes (`HOST-RESOURCES-MIB::hrSystemProcesses`). |
| `device_hr_users` | Number of active user sessions logged into the host (`hrSystemNumUsers`). |
| `device_ucd_cpu` | Detailed CPU breakdown: User, System, Nice, Idle, Wait, Kernel, Interrupt (`UCD-SNMP-MIB`). |
| `device_ucd_cpu_steal` | Hypervisor CPU steal time percentage experienced by a virtual machine. |
| `device_ucd_load` | Unix 1-minute, 5-minute, and 15-minute system load averages. |
| `device_ucd_io` | Block I/O raw blocks sent to and received from storage devices. |
| `device_ucd_io_wait` | Percentage of CPU time spent waiting on storage I/O. |
| `device_ucd_swap_io` | Memory pages swapped in and out per second. |
| `device_ucd_contexts` | OS kernel CPU context switches per second. |
| `device_ucd_interrupts` | Hardware/software interrupts per second. |
| `device_diskio` / `device_diskio_bits` | Aggregate disk throughput (bits/bytes read & written per second across all disks). |
| `device_diskio_ops` | Aggregate disk I/O operations per second (read/write IOPS). |

### 7.4 Environmental & Health Sensors (`device_<sensor_class>`)

> These graphs automatically render whenever at least one row exists in `sensors` for that `sensor_class` on the device.

| Key | Sensor Class | Unit | Description |
| :--- | :--- | :--- | :--- |
| `device_temperature` | `temperature` | °C | Chassis, CPU, intake/exhaust, battery, or optical transceiver temperatures. |
| `device_power` | `power` | Watts (W) | Real-time electrical power draw (PDUs, UPS, server PSUs, iDRAC/CIMC, PoE switches). |
| `device_power_consumed` | `power_consumed` | kWh | Cumulative electrical energy consumed (smart PDUs and energy meters). |
| `device_power_factor` | `power_factor` | Ratio (-1..1) | AC electrical power factor efficiency. |
| `device_voltage` | `voltage` | Volts (V) | AC input/output phase voltage, DC rail voltage, battery bus, or SFP supply voltage. |
| `device_current` | `current` | Amperes (A) | AC phase/bank current (PDU/UPS), PSU current, or optical laser bias current (mA). |
| `device_frequency` | `frequency` | Hertz (Hz) | AC input/output mains frequency on UPS and power distribution systems. |
| `device_load` | `load` | % | UPS output load percentage or specialized dataplane load percentage. |
| `device_charge` | `charge` | % | UPS battery remaining charge percentage. |
| `device_runtime` | `runtime` | Minutes | Estimated UPS battery runtime remaining at current load. |
| `device_fanspeed` | `fanspeed` | RPM | Cooling fan rotational speed. |
| `device_humidity` | `humidity` | % RH | Ambient relative humidity from environmental probes. |
| `device_pressure` | `pressure` | kPa / hPa | Atmospheric or fluid/cooling pressure sensor readings. |
| `device_waterflow` | `waterflow` | L/min | Liquid/chilled-water cooling flow rate. |
| `device_cooling` | `cooling` | W / BTU | In-row or CRAC HVAC cooling capacity output. |
| `device_eer` | `eer` | Ratio | HVAC Energy Efficiency Ratio. |
| `device_airflow` / `device_snr` | `airflow` / `snr` | CFM / dB | Chassis airflow rate or general Signal-to-Noise Ratio sensor. |
| `device_dbm` | `dbm` | dBm | Optical transceiver (SFP/SFP+/QSFP) Tx and Rx optical power levels. |
| `device_signal` / `device_tv_signal` | `signal` | dBm / dBµV | RF / cellular / broadcast signal strength. |
| `device_signal_loss` | `signal_loss` | dB | Optical or RF path attenuation / insertion loss. |
| `device_ber` | `ber` | Ratio | Optical / coherent link Bit Error Rate. |
| `device_chromatic_dispersion` | `chromatic_dispersion` | ps/nm | Coherent DWDM optical chromatic dispersion. |
| `device_quality_factor` | `quality_factor` | dB / Q | Coherent optical Q-factor margin. |
| `device_bitrate` | `bitrate` | bps | Sensor-reported link or stream bit rate. |
| `device_delay` | `delay` | Seconds / ms | Sensor-reported propagation or sync delay. |
| `device_percent` | `percent` | % | Generic percentage gauges (fan duty cycle, battery health, pool utilization). |
| `device_count` | `count` | Integer | Generic numeric count sensors (active sessions, stack members, hardware faults, licenses). |
| `device_state` | `state` | Discrete enum | Discrete hardware/service state sensors (PSU status, RAID disk health, HA sync, stack ring, Panorama connection). |
| `device_toner` | *(printer_supplies)* | % | All printer toner, drum, fuser, and waste cartridge levels on the device. |

### 7.5 Wireless Controllers & Radios (`device_wireless_*` & `accesspoints_*`)

| Key | Description |
| :--- | :--- |
| `device_wireless_clients` | Total associated Wi-Fi clients across the Wireless LAN Controller (WLC) or access point (per SSID/radio). |
| `device_wireless_ap-count` | Number of active/joined Access Points managed by a WLC. |
| `device_wireless_utilization` | RF channel airtime utilization (%). |
| `device_wireless_channel` | Operating RF channel number. |
| `device_wireless_frequency` | Operating radio center frequency (MHz / GHz). |
| `device_wireless_power` | Radio transmit (Tx) power (dBm / mW). |
| `device_wireless_noise-floor` | Ambient RF noise floor (dBm). |
| `device_wireless_rssi` | Received Signal Strength Indicator (dBm). |
| `device_wireless_snr` | Wireless RF Signal-to-Noise Ratio (dB). |
| `device_wireless_sinr` | LTE / 5G Signal-to-Interference-plus-Noise Ratio (dB). |
| `device_wireless_rsrp` | LTE / 5G Reference Signal Received Power (dBm). |
| `device_wireless_rsrq` | LTE / 5G Reference Signal Received Quality (dB). |
| `device_wireless_ssr` | Signal Strength Ratio. |
| `device_wireless_ccq` | Client Connection Quality (%) on wireless point-to-point/multipoint radios. |
| `device_wireless_quality` | Link quality index. |
| `device_wireless_capacity` | Estimated wireless link capacity (Mbps). |
| `device_wireless_rate` | Negotiated wireless Tx/Rx physical data rate (Mbps). |
| `device_wireless_distance` | Calculated outdoor wireless link distance (meters/km). |
| `device_wireless_errors` | Wireless frame/FCS/retry error counts. |
| `device_wireless_error-rate` | Wireless packet/frame error rate per second. |
| `device_wireless_error-ratio` | Ratio (%) of errored wireless frames to total frames. |
| `device_wireless_mse` | Mean Square Error modulation quality metric. |
| `device_wireless_cell` | Cellular serving cell identifier metric. |
| `device_arubacontroller_numaps` | ArubaOS WLC active access point count. |
| `device_arubacontroller_numclients` | ArubaOS WLC connected wireless client count. |
| `device_xirrus_stations` | Xirrus array associated client station count. |
| `device_sensor-count-zyxelwlc-sessionNum` | Zyxel WLC active wireless session count. |
| `accesspoints_numasoclients` | Per-AP associated client count (for individually tracked APs). |
| `accesspoints_radioutil` | Per-AP radio channel utilization (%). |
| `accesspoints_interference` | Per-AP co-channel RF interference level. |
| `accesspoints_channel` | Per-AP radio channel assignment. |
| `accesspoints_txpow` | Per-AP transmit power. |
| `accesspoints_nummonclients` / `accesspoints_nummonbssid` | Per-AP monitored nearby clients and BSSIDs. |

### 7.6 Firewalls, VPN & Security Appliances

| Key | Vendor / OS | Description |
| :--- | :--- | :--- |
| `device_panos_sessions` | Palo Alto (`panos`) | Total active firewall sessions in the dataplane session table. |
| `device_panos_sessions_tcp` | Palo Alto (`panos`) | Active TCP firewall sessions. |
| `device_panos_sessions_udp` | Palo Alto (`panos`) | Active UDP firewall sessions. |
| `device_panos_sessions_icmp` | Palo Alto (`panos`) | Active ICMP firewall sessions. |
| `device_panos_sessions_ssl` | Palo Alto (`panos`) | Active SSL/TLS decrypted or proxied sessions. |
| `device_panos_sessions_sslutil` | Palo Alto (`panos`) | SSL decryption session capacity utilization (%). |
| `device_panos_activetunnels` | Palo Alto (`panos`) | Active IPsec / GlobalProtect / SSL VPN tunnels. |
| `device_panos_panFlowPolicyDeny` | Palo Alto (`panos`) | Packets/flows denied by security policy rules. |
| `device_panos_panFlowPolicyNat` | Palo Alto (`panos`) | Flows translated by NAT policies. |
| `device_panos_panFlowScanDrop` | Palo Alto (`panos`) | Packets dropped by Zone Protection reconnaissance/port-scan detection. |
| `device_panos_panFlowMeterVsysThrottle` | Palo Alto (`panos`) | Sessions throttled by virtual system (vsys) metering. |
| `device_panos_panFlowDos*` | Palo Alto (`panos`) | DoS & Zone Protection counters (`BlkHwEntries`, `BlkNumEntries`, `BlkSwEntries`, `DropIpBlocked`, `PbpDrop`, `RedIcmp`, `RedIcmp6`, `RedIp`, `RedTcp`, `RedUdp`, `RuleDeny`, `RuleDrop`, `SyncookieNotTcpSyn`, `SyncookieNotTcpSynAck`, `ZoneRedAct`, `ZoneRedMax`). |
| `device_fortigate_sessions` | Fortinet (`fortigate`) | Active FortiGate firewall concurrent sessions. |
| `device_fortigate_cpu` | Fortinet (`fortigate`) | FortiGate CPU utilization breakdown. |
| `device_fortios_lograte` | Fortinet (`fortigate`) | FortiOS log generation rate (logs/s). |
| `device_gaia_connections` | Check Point (`gaia`) | Active Check Point Firewall-1 concurrent connections. |
| `device_gaia_firewall_packets` | Check Point (`gaia`) | Accepted, dropped, and rejected packets per second. |
| `device_gaia_firewall_lograte` / `device_gaia_logserver_lograte` | Check Point (`gaia`) | Check Point firewall and SmartCenter log rate. |
| `device_secureplatform_sessions` | Check Point (`splat`) | Legacy SecurePlatform concurrent connections. |
| `device_junos_jsrx_spu_sessions` | Juniper SRX (`junos`) | Services Processing Unit (SPU) active flow sessions on Junos SRX. |
| `device_screenos_sessions` | Juniper (`screenos`) | Legacy NetScreen allocated firewall sessions. |
| `device_cras_sessions` | Cisco ASA / FTD | Cisco Remote Access VPN Sessions (AnyConnect / SSL / IPsec WebVPN). |
| `device_cipsec_flow_tunnels` | Cisco IOS / ASA | Active Cisco IPsec Phase-2 VPN tunnels. |
| `device_cipsec_flow_bits` / `device_cipsec_flow_pkts` / `device_cipsec_flow_stats` | Cisco IOS / ASA | Aggregate encrypted/decrypted throughput, packets, and drops across IPsec tunnels. |
| `ipsectunnel_bits` / `ipsectunnel_pkts` | Generic / Cisco IPsec | Per-tunnel IPsec VPN bandwidth and packet rate. |
| `device_pf_states` | OpenBSD / pfSense / OPNsense | Packet Filter (`pf`) state table entries. |
| `device_pf_searches` / `inserts` / `removals` | Packet Filter (`pf`) | State table lookup, insertion, and removal rates per second. |
| `device_pf_matches` / `drops` / `badoffset` / `fragmented` / `short` / `normalized` / `memdropped` | Packet Filter (`pf`) | Packet Filter rule match and anomaly drop counters. |
| `device_asyncos_conns` | Cisco ESA/WSA (`asyncos`) | Active appliance connections on Cisco AsyncOS security gateways. |
| `device_barracuda_firewall_sessions` | Barracuda | Active Barracuda firewall sessions. |
| `device_zywall_sessions` | Zyxel (`zywall`) | Active ZyWALL / USG concurrent sessions. |
| `device_pulse_users` | Ivanti / Pulse Secure | Concurrent connected SSL VPN users. |
| `device_arbos_flows` | Arbor (`arbos`) | DDoS mitigation tracked traffic flows. |

### 7.7 Load Balancers, Proxies & WAN Optimization

| Key | Vendor / OS | Description |
| :--- | :--- | :--- |
| `device_bigip_system_client_concurrent_connections` / `connection_rate` | F5 BIG-IP (`f5`) | Client-side concurrent connections and new connections/s. |
| `device_bigip_system_server_concurrent_connections` / `connection_rate` | F5 BIG-IP (`f5`) | Server-side concurrent connections and connection rate. |
| `device_bigip_system_tps` | F5 BIG-IP (`f5`) | SSL/TLS transactions per second (TPS). |
| `device_bigip_apm_sessions` | F5 BIG-IP (`f5`) | Active F5 Access Policy Manager (APM) sessions. |
| `device_bigip_ltm_*` / `device_bigip_gtm_*` | F5 BIG-IP (`f5`) | LTM Virtual Server, Pool Member, Bandwidth Controller, and GTM DNS request/drop metrics. |
| `device_netscaler_tcp_conn` / `bits` / `pkts` | Citrix ADC (`netscaler`) | NetScaler global TCP connections, throughput, and packet rates. |
| `netscalervsvr_bits` / `conns` / `pkts` / `reqs` / `hitmiss` | Citrix ADC (`netscaler`) | Per-Virtual-Server throughput, active connections, requests/s, and cache hits/misses. |
| `device_acos_slb_*` | A10 Networks (`acos`) | A10 Thunder SLB Virtual Server, Virtual Port, and Pool Member bytes and concurrent connections. |
| `vserver_bits` / `vserver_conns` / `vserver_pkts` | Cisco ACE | Load balancer virtual server traffic and connections. |
| `rserver_curr` / `rserver_total` / `rserver_failed` | Cisco ACE | Real server current, total, and failed connections. |
| `device_sgos_client_connections*` / `server_connections*` / `average_requests` | Symantec / BlueCoat (`sgos`) | ProxySG client/server active & idle HTTP connections and request rate. |
| `device_riverbed_connections` / `optimization` / `passthrough` / `datastore` | Riverbed SteelHead | WAN optimization active connections, LAN/WAN data reduction, passthrough traffic, and SDR datastore hits. |
| `device_waas_cwotfostatsactiveoptconn` | Cisco WAAS | Active TCP WAN-optimized connections. |
| `device_ib_dns_performance` / `device_ib_dns_request_return_codes` / `device_ib_dns_dyn_updates` | Infoblox (`ib`) | Infoblox DNS query latency, NXDOMAIN/SERVFAIL/NOERROR return codes, and dynamic DNS updates. |
| `device_ib_dhcp_messages` | Infoblox (`ib`) | Infoblox DHCP DISCOVER/OFFER/REQUEST/ACK message rates. |
| `device_nfsen_flows` / `packets` / `traffic` / `flowtypes` | NfSen NetFlow | NetFlow / IPFIX collector flows, packets, and traffic volume. |

### 7.8 Cisco IP SLA, QFP, OTV & VPDN

| Key | Description |
| :--- | :--- |
| `device_sla` / `device_sla_IcmpEcho` / `device_sla_IcmpTimeStamp` / `device_sla_icmpAppl` | IP SLA ICMP echo round-trip latency (ms). |
| `device_sla_jitter` / `device_sla_jitter-latency` | IP SLA UDP jitter one-way/round-trip latency and positive/negative jitter. |
| `device_sla_jitter-loss` / `loss-percent` / `lost` | IP SLA packet loss count and loss percentage. |
| `device_sla_jitter-mos` / `device_sla_jitter-icpif` | VoIP Mean Opinion Score (MOS 1.0–5.0) and Calculated Planning Impairment Factor (ICPIF). |
| `device_sla_icmpjitter_*` | ICMP-based jitter, inter-arrival jitter (`iajitter`), latency, lost, and out-of-sequence packets. |
| `device_qfp` / `qfp_util` / `qfp_relativeutil` | Cisco ASR/ISR/Catalyst Quantum Flow Processor (QFP) dataplane load (%). |
| `qfp_throughput` / `qfp_packets` / `qfp_avgpktsize` | Cisco QFP forwarding throughput (bps), packet rate (pps), and average packet size. |
| `qfp_memory` | Cisco QFP dataplane DRAM/IRAM memory utilization. |
| `device_cisco-otv-vlan` / `device_cisco-otv-mac` | Cisco Overlay Transport Virtualization (OTV) extended VLANs and MAC entries. |
| `device_vpdn_tunnels_l2tp` / `device_vpdn_sessions_l2tp` | Cisco L2TP VPDN active tunnels and subscriber sessions. |

### 7.9 Point-to-Point Radios, Broadband & Storage Arrays

| Key | Vendor / Domain | Description |
| :--- | :--- | :--- |
| `device_purestorage_bandwidth` | Pure Storage (`purestorage`) | FlashArray read/write throughput (MB/s). |
| `device_purestorage_iops` | Pure Storage (`purestorage`) | FlashArray read/write IOPS. |
| `device_purestorage_latency` | Pure Storage (`purestorage`) | FlashArray read/write latency (µs/ms). |
| `device_routeros_leases` / `pppoe_sessions` | MikroTik (`routeros`) | Active DHCP server leases and PPPoE subscriber sessions. |
| `device_qos_routeros_simple_*` / `tree_*` | MikroTik (`routeros`) | RouterOS Simple Queue and Queue Tree traffic and drops. |
| `device_rutos_2xx_mobileDataUsage` | Teltonika (`rutos`) | Cellular LTE/5G mobile data usage (RX/TX bytes). |
| `device_ubnt_airfiber_*` | Ubiquiti airFiber | PtP microwave link capacity, distance, RF octets/packets, frequency, temperature, and Tx/Rx power. |
| `device_cambium_epmp_*` | Cambium ePMP | Frame utilization, RF SNR/RSSI, GPS sync, modulation mode, registered SMs, and traffic. |
| `device_canopy_generic_*` | Cambium Canopy | Radio dBm, jitter, CRC errors, PtP SNR, and registered subscriber count. |
| `device_siklu_rfinterface*` | Siklu EtherHaul | Millimeter-wave radio interface octets and packet rates. |
| `device_sub10_sub10Radio*` | Sub10 Systems | Millimeter-wave link data rate, link loss, Tx/Rx power, AF error rate, and vector error. |
| `device_topvision_cmtotal` / `cmreg` / `cmoffline` | Cable CMTS (`topvision`) | DOCSIS cable modems total, registered, and offline. |

---

## 8. Sub-Entity Graph Keys (`sensor_*`, `processor_*`, `toner_*`, etc.)

When rendering a single hardware component rather than an entire device summary (via `graph.php?type=<key>&id=<entity_id>`):

| Key | Entity ID Column | Description |
| :--- | :--- | :--- |
| `processor_usage` | `processors.processor_id` | Utilization (%) of a single CPU core or routing engine processor. |
| `sensor_runtime` / `sensor_power_consumed` / `sensor_state` / `device_sensor` | `sensors.sensor_id` | Time series for a single health sensor (Note: generic single-sensor graphs also resolve dynamically via `sensor_<sensor_class>` or `multisensor_graph`). |
| `wireless_<sensor_class>` | `wireless_sensors.sensor_id` | Time series for an individual wireless sensor (`wireless_clients`, `wireless_ap-count`, `wireless_snr`, `wireless_utilization`, etc.). |
| `diskio_bits` / `diskio_ops` | `ucd_diskio.diskio_id` | Throughput (bps) and IOPS for a single block device (e.g., `sda`, `nvme0n1`). |
| `toner_usage` | `printer_supplies.supply_id` | Remaining level (%) of an individual printer toner or drum cartridge. |
| `service_graph` | `services.service_id` | Nagios service check performance data metric graph. |
| `customoid_generic` | `customoids.customoid_id` | Time-series graph for a user-defined custom SNMP OID. |
| `munin_graph` | `munin_plugins.mplug_id` | Time-series graph for an imported Munin agent plugin. |

---

## 9. Application Agent & SNMP Extend Graph Keys (`application_*`)

LibreNMS supports **1,300+ application graphs** when hosts expose application telemetry via `snmpd` `extend` scripts or `check_mk` / LibreNMS Unix-agent (`graph.php?type=application_<app>_<metric>&id=<app_id>`).

| Application Prefix | Key Metrics Available (`application_<prefix>_*`) |
| :--- | :--- |
| `apache` | `bits`, `hits`, `cpu`, `scoreboard` (worker states: waiting, reading, sending, keepalive). |
| `nginx` | `connections` (active, reading, writing, waiting), `req` (requests/s). |
| `php-fpm` | `stats`, `overview_combined`, `overview_slow_requests`, `overview_max_children_reached`, `v1_active_processes`, `v1_idle_processes`, `v1_listen_queue`. |
| `mysql` | `connections`, `command_counters` (SELECT/INSERT/UPDATE/DELETE), `network_traffic`, `slow_queries`, `innodb_buffer_pool`, `innodb_io`, `innodb_row_operations`, `innodb_transactions`, `query_cache`, `table_locks`, `temporary_objects`. |
| `postgres` | `backends` (connections), `cr` (commits/rollbacks), `hr` (buffer cache hit ratio), `index`, `rows`, `sequential`. |
| `redis` | `clients`, `commands`, `connections`, `memory`, `fragmentation`, `keyspace`, `net`, `objects`, `sync`, `usage`. |
| `memcached` | `bits`, `commands`, `data`, `hitmiss`, `items`, `threads`, `uptime`. |
| `opensearch` | Cluster shards (`c_act_shards`, `c_unass_shards`), JVM memory (`mem_all`), indexing/search latency & throughput (`ti_*`, `ts_*`, `tq*`), segment/translog sizes. |
| `bind` / `powerdns` / `powerdns-recursor` / `powerdns-dnsdist` / `unbound` / `tinydns` | DNS queries/s, cache hits/misses, recursion latency, DNSSEC, upstream/downstream drops, return codes, TCP/UDP sockets. |
| `dhcp-stats` | DHCP active/max/percent utilization across `pools` and `networks`, lease message `stats`. |
| `freeradius` | `access` (Accept/Reject/Challenge), `auth`, `acct`, `proxy_access`, `proxy_auth`, `proxy_acct`, internal `queue`. |
| `postfix` / `mailcow-postfix` / `exim-stats` / `mailscanner` | Queue size (`qstats`, `queue`, `frozen`), `messages` delivered/bounced/deferred, `rejects`, spam/virus counts, `bytes`. |
| `chronyd` / `ntp-server` | Clock `offset`/`time`, `stratum`, `frequency` skew, root delay/dispersion, NTP packets/s. |
| `certificate` | TLS certificate `remaining_days` before expiration and `age`. |
| `os-updates` | Pending OS security and package updates (`packages`). |
| `fail2ban` | Total `banned` IPs and per-jail ban counts (`jail`). |
| `systemd` | Systemd unit states (`active`, `load`, `sub`, `all`). |
| `docker` | Container `cpu_usage`, `mem_used`, `mem_perc`, `pids`, `size_rw`, `size_root_fs`, `totals`. |
| `hv-monitor` / `oslv_monitor` | Hypervisor VM & OS container (cgroups/jails) CPU, RSS/memory, disk bytes/IOPS, network bytes/drops, snapshots. |
| `zfs` | ARC size & hit efficiency (`arc_size`, `arc_efficiency`, `arc_cache_hits`), L2ARC stats (`l2_*`), Zpool capacity, fragmentation, I/O bandwidth, operations, and queue wait times (`pool_*`). |
| `ceph` | OSD latency/apply/commit (`osd_performance`), pool usage (`pool_df`), throughput (`pool_io`), `pool_iops`, `pool_objects`. |
| `mdadm` | Linux software RAID array `size`, `disc_count`, `degraded` status, `sync_completed`, `sync_speed`. |
| `smart` | Disk S.M.A.R.T. health: `temp`, `maxtemp`, `ssd` wear/life remaining, `big5` critical attributes (IDs `5`, `187`, `188`, `197`, `198`), power-on `runtime`. |
| `drbd` | Replicated block storage `disk_bits`, `network_bits`, `queue`, `unsynced` data. |
| `nfs-server` / `nfs_client` / `fbsd-nfs-*` | NFS v2/v3/v4 RPC operations, read/write I/O throughput, read-ahead & reply cache hit rates. |
| `ups-nut` / `ups-apcups` / `pwrstatd` | Host-attached UPS `charge` (%), `load` (%), `remaining` runtime (min), battery & input `voltage`, `wattage`. |
| `wireguard` / `strongswan` | VPN tunnel `traffic` (bits in/out), `packets`, handshake `time` / `rekeys` / active `children`. |
| `suricata` / `suricata_v2` / `sagan` | IDS/IPS packet rate, throughput, `pkt_drop` / `drop_percent`, `alert` rate, TCP stream/memcap pressure, and per-protocol (`tls`, `http`, `dns`, `smb`, `ssh`, `quic`) flows and parser errors. |
| `asterisk` / `freeswitch` / `opensips` / `voip-monitor` | Active VoIP `calls`, `channels`, SIP/IAX2 peers, call setup peaks, CPU/memory usage. |
| `squid` / `privoxy` | Web proxy HTTP requests/s, bandwidth, cache byte/request hit ratios, HTTP response status codes (`2xx`/`3xx`/`4xx`/`5xx`). |
| `borgbackup` / `backupninja` | Backup repository deduplicated/total size, chunk counts, lock state, and `time_since_last_modified`. |
| `nextcloud` / `seafile` | Active users, storage quota/consumption, libraries, enabled apps. |
| `nvidia` | GPU utilization (`sm`), framebuffer VRAM (`fb`, `mem`), power (`pwr`), temperature (`temp`), encoder/decoder (`enc`/`dec`), PCIe throughput, ECC errors. |
| `linux_softnet_stat` / `ss` / `portactivity` | Kernel network backlog/drops (`packet_dropped`, `time_squeeze`), socket states (`ss_tcp`, `ss_udp`, `ss_inet6`), per-service TCP/UDP connection activity. |
| `rrdcached` / `syslog_ng` / `logsize` / `puppet-agent` / `supervisord` | RRD queue length & journal flushes, syslog processed/dropped/queued messages, log directory sizes, Puppet run duration/changes, Supervisor process states. |

---

## 10. Real-World Device Type & OS Capability Matrix

When building automated reporting or dashboards, never assume every device supports every `device_*` graph. Below is a reference matrix of what standard enterprise OS families expose via SNMP (and optional agents):

| Device Type | OS Identifier (`devices.os`) | Typical Hardware Examples | Recommended Device Graphs | Health Sensors (`sensors.sensor_class`) | Populated SQL Subsystems |
| :--- | :--- | :--- | :--- | :--- | :--- |
| **`firewall`** | `panos` | Palo Alto PA-Series | `device_panos_sessions`, `device_panos_sessions_ssl`, `device_panos_activetunnels`, `device_panos_panFlowPolicyDeny`, `device_processor`, `device_mempool` | `temperature`, `load`, `state` (HA / Panorama), `count`, `fanspeed` | `ports`, `processors`, `mempools`, `storage`, `entPhysical` |
| **`network`** | `iosxe` / `ios` | Cisco Catalyst / ISR / ASR | `device_bits`, `device_processor`, `device_mempool`, `device_temperature`, `device_dbm`, `device_power`, `bgp_updates`, `bgp_prefixes_*`, `port_qos_cisco_cbqos_*`, `device_qfp` | `state` (Stack/PSU/Fan/Redundancy), `temperature`, `dbm` (SFP DOM), `power` (PoE/PSU), `voltage`, `current`, `count`, `fanspeed` | `ports`, `processors`, `mempools`, `storage`, `bgpPeers`, `ospf_instances`, `ospfv3_instances`, `vrfs`, `cef_switching`, `qos`, `vlans`, `stp`, `links`, `ports_fdb` |
| **`network`** | `junos` | Juniper EX / QFX / MX / SRX | `device_bits`, `device_processor`, `device_mempool`, `device_temperature`, `device_dbm`, `bgp_updates`, `bgp_prefixes_*` | `state` (Alarms / Virtual Chassis / FRU), `temperature`, `dbm`, `current` | `ports`, `processors`, `mempools`, `storage`, `bgpPeers`, `ospf_instances`, `vlans`, `links`, `ports_fdb` |
| **`network`** | `dnos` / `powerconnect` | Dell Networking N-Series / Force10 / MXL | `device_bits`, `device_processor`, `device_mempool`, `device_temperature`, `device_dbm` | `state` (VLT / PSU / Fan), `temperature`, `dbm`, `voltage`, `current` | `ports`, `processors`, `mempools`, `vlans`, `links`, `ports_fdb` |
| **`wireless`** | `ciscowlc` / `arubaos` | Enterprise Wireless LAN Controllers | `device_wireless_clients`, `device_wireless_ap-count`, `device_bits`, `device_processor`, `device_mempool` | `state` (HA Redundancy / Fan), `temperature` + `wireless_sensors` (`clients`, `ap-count`) | `ports`, `processors`, `mempools`, `wireless_sensors`, `vlans`, `links` |
| **`power`** | `generex-ups` / `eatonupsm2` / `rfc1628` | Online / Line-Interactive UPS Systems | `device_load`, `device_runtime`, `device_charge`, `device_power`, `device_voltage`, `device_temperature`, `device_frequency` | `charge`, `runtime`, `load`, `power`, `voltage`, `current`, `frequency`, `temperature`, `state` (Battery / Output source) | `ports`, `sensors` |
| **`power`** | `apc` | Switched / Metered Rack PDUs | `device_power`, `device_power_consumed`, `device_current`, `device_voltage` | `power`, `power_consumed` (kWh), `current` (per phase/bank), `voltage`, `state` (Phase load alarm) | `ports`, `sensors` |
| **`server`** | `linux` | Bare-metal & Virtual Linux Servers | `device_ucd_cpu` (or `device_processor`), `device_ucd_load`, `device_mempool`, `device_storage`, `device_ucd_io`, `device_diskio_ops`, `device_hr_processes`, plus `application_*` | *(Optional IPMI/lm-sensors)* | `ports`, `processors`, `mempools`, `storage`, `ucd_diskio`, `hrDevice`, `applications`, `services` |
| **`server`** | `windows` | Windows Server (SNMP Service) | `device_processor`, `device_mempool`, `device_storage`, `device_hr_processes`, `device_hr_users` | *(None via native Windows SNMP)* | `ports`, `processors`, `mempools`, `storage`, `hrDevice` |
| **`management`** | `drac` / `cimc` / `ilo` | Out-of-Band BMC (Dell iDRAC, Cisco CIMC, HPE iLO) | `device_power`, `device_temperature`, `device_fanspeed`, `device_current`, `device_voltage` | `state` (Physical Disks, Virtual RAID, PSUs, RAM, CPU, Fans), `power`, `temperature`, `voltage`, `current`, `fanspeed`, `percent` | `ports`, `sensors` |
| **`management`** | `avocent-mp` | Serial Console Servers / KVM | `device_bits`, `device_ping_perf`, `device_uptime`, `device_netstat_tcp` | *(Minimal / None)* | `ports` |
| **`storage`** | `equallogic` | iSCSI SAN Arrays (Full SNMP MIB) | `device_storage`, `device_bits`, `device_temperature`, `device_fanspeed` | `state` (Disk/Member/PSU health), `fanspeed`, `temperature` | `ports`, `storage`, `sensors` |
| **`storage`** | `dell-compellent` | Enterprise SAN Controllers (Sensor MIB) | `device_temperature`, `device_fanspeed`, `device_voltage`, `device_ping_perf` | `state` (Controllers, Enclosures, Disks, Volumes, Cache), `temperature`, `fanspeed`, `voltage`, `count` | `ports`, `sensors` |
| **`storage`** | `dell-powervault` | Entry SAN Arrays (Minimal SNMP Agent) | `device_availability`, `device_ping_perf`, `device_uptime` | *(None exposed over standard SNMP)* | *(Core device polling only)* |
| **`voice`** | `ucos` | Unified Communications Appliances | `device_processor`, `device_mempool`, `device_storage`, `device_hr_processes` | *(None)* | `ports`, `processors`, `mempools`, `storage`, `hrDevice` |
| **`printer`** | `toshiba-tec` / `jetdirect` | Network Multifunction Printers | `device_toner`, `device_ucd_load` / `device_processor`, `device_storage` | `state` (Printer error / Device status), `count` | `ports`, `printer_supplies` (`toner`), `storage`, `hrDevice` |

---

## Appendix: Discovery Tip for Custom Plugins & Scripts

To programmatically verify whether a specific graph can be rendered for a given `device_id` without generating broken images:

1. **Device-specific graphs (`device_<short_name>`):** Query `SELECT graph FROM device_graphs WHERE device_id = ?`. Prefix returned values with `device_` unless already prefixed.
2. **Resource summary graphs:**
   - `device_bits`: Check `SELECT 1 FROM ports WHERE device_id = ? AND deleted = 0 AND disabled = 0 LIMIT 1`.
   - `device_processor`: Check `SELECT 1 FROM processors WHERE device_id = ? LIMIT 1`.
   - `device_mempool`: Check `SELECT 1 FROM mempools WHERE device_id = ? LIMIT 1`.
   - `device_storage`: Check `SELECT 1 FROM storage WHERE device_id = ? LIMIT 1`.
   - `device_toner`: Check `SELECT 1 FROM printer_supplies WHERE device_id = ? LIMIT 1`.
3. **Health & Wireless class graphs:**
   - `device_<sensor_class>`: Check `SELECT DISTINCT sensor_class FROM sensors WHERE device_id = ? AND sensor_deleted = 0`.
   - `device_wireless_<sensor_class>`: Check `SELECT DISTINCT sensor_class FROM wireless_sensors WHERE device_id = ? AND sensor_deleted = 0`.
4. **Application graphs:** Query `SELECT app_id, app_type FROM applications WHERE device_id = ?`.