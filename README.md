# lnms-repport-plugin — Infrastructure & SLA Reporter for LibreNMS

Modular Infrastructure, SLA, Network, and Health Reporting Center plugin for **LibreNMS** (Plugin System v2) with an embedded HTML archive viewer.

## Requirements

- LibreNMS (Plugin System v2)
- PHP 8.2+ (`ext-curl`, `ext-json`, `ext-openssl`)

## Installation (Packagist)

Run as the `librenms` user:

```bash
sudo -H -u librenms /opt/librenms/lnms plugin:add skollrc/lnms-repport-plugin
sudo -H -u librenms /opt/librenms/lnms plugin:enable lnms-repport-plugin
```

## Updating

```bash
sudo -H -u librenms /opt/librenms/lnms plugin:add skollrc/lnms-repport-plugin
sudo -H -u librenms /opt/librenms/lnms view:clear
```

## Automated Cron Schedule

Create `/etc/cron.d/librenms-lnms-repport-plugin`:

```cron
* * * * * librenms /opt/librenms/lnms lnms-repport-plugin:run >> /opt/librenms/storage/app/lnms-repport-plugin/cron.log 2>&1
```

Manual CLI execution:

```bash
sudo -H -u librenms /opt/librenms/lnms lnms-repport-plugin:run --force
sudo -H -u librenms /opt/librenms/lnms lnms-repport-plugin:run --force --task=daily
sudo -H -u librenms /opt/librenms/lnms lnms-repport-plugin:run --force --archive-only
```

## Documentation

Full documentation is available in the [GitHub Wiki](https://github.com/skollrc/lnms-repport-plugin/wiki).
