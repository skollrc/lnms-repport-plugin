# lnms-repport-plugin — Infrastructure & SLA Reporter for LibreNMS

[![Security & Quality Scan](https://github.com/skollrc/lnms-repport-plugin/actions/workflows/security.yml/badge.svg)](https://github.com/skollrc/lnms-repport-plugin/actions/workflows/security.yml)

Modular Infrastructure, SLA, Network, and Health Reporting Center plugin for **LibreNMS** (Plugin System v2) with an embedded HTML archive viewer.

## Installation (Packagist)

```bash
sudo -H -u librenms /opt/librenms/lnms plugin:add skollrc/lnms-repport-plugin
sudo -H -u librenms /opt/librenms/lnms plugin:enable lnms-repport-plugin
```

## Automated Cron Schedule

Add `/etc/cron.d/librenms-lnms-repport-plugin`:

```cron
* * * * * librenms /opt/librenms/lnms lnms-repport-plugin:run >> /opt/librenms/storage/app/lnms-repport-plugin/cron.log 2>&1
```

## Documentation

Full documentation is available in the [GitHub Wiki](https://github.com/skollrc/lnms-repport-plugin/wiki).
