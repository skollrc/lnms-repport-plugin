# Installation & Upgrade

## One-Command Install / Upgrade

Run on your LibreNMS server (`root` or `sudo`):

~~~bash
curl -fsSL https://raw.githubusercontent.com/skollrc/lnms-repport-plugin/main/scripts/install.sh | sudo bash
~~~

## Permissions & Plugin Activation

~~~bash
sudo chown -R librenms:librenms /opt/librenms/app/Plugins/TrafficReporter /opt/librenms/storage/app/traffic-reporter
sudo su - librenms -s /bin/bash -c "php /opt/librenms/lnms plugin:enable TrafficReporter"
sudo su - librenms -s /bin/bash -c "php /opt/librenms/lnms view:clear"
~~~

If PHP-FPM is running, reload it to flush OPcache (handled automatically by `install.sh` from `v4.0.1` onward):

~~~bash
systemctl list-units --type=service --state=running --no-legend '*fpm*' | awk '{print $1}' | xargs -r systemctl reload
~~~

## Persistent Storage Layout

All runtime state is stored outside the plugin code directory and survives upgrades:

| Path | Purpose |
| :--- | :--- |
| `/opt/librenms/storage/app/traffic-reporter/config.json` | Global settings (encrypted API token & SMTP credentials) |
| `/opt/librenms/storage/app/traffic-reporter/tasks/*.json` | Scheduled task definitions |
| `/opt/librenms/storage/app/traffic-reporter/archives/*.{html,json}` | Archived HTML snapshots & KPI metadata |
| `/opt/librenms/storage/app/traffic-reporter/run.log` | Execution log |
