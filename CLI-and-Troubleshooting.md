# CLI, Cron & Troubleshooting

## Cron Schedule

Add `/etc/cron.d/librenms-traffic-reporter`:

~~~cron
* * * * * librenms php /opt/librenms/app/Plugins/TrafficReporter/Console/run_scheduled.php >> /opt/librenms/storage/app/traffic-reporter/cron.log 2>&1
~~~

## Manual CLI Execution

Always run as the `librenms` user:

~~~bash
# Run due tasks only (cron mode)
sudo su - librenms -s /bin/bash -c "php /opt/librenms/app/Plugins/TrafficReporter/Console/run_scheduled.php"

# Force all tasks (or a single task)
sudo su - librenms -s /bin/bash -c "php /opt/librenms/app/Plugins/TrafficReporter/Console/run_scheduled.php --force"
sudo su - librenms -s /bin/bash -c "php /opt/librenms/app/Plugins/TrafficReporter/Console/run_scheduled.php --force --task=daily"

# Archive snapshots in Report Center without sending email
sudo su - librenms -s /bin/bash -c "php /opt/librenms/app/Plugins/TrafficReporter/Console/run_scheduled.php --force --archive-only"
~~~

## Troubleshooting

* **Blank page or `ViewException` after upgrade**: clear compiled views and reload PHP-FPM:
  ~~~bash
  sudo su - librenms -s /bin/bash -c "php /opt/librenms/lnms view:clear"
  systemctl list-units --type=service --state=running --no-legend '*fpm*' | awk '{print $1}' | xargs -r systemctl reload
  ~~~
* **Logs**:
  * Plugin log: `/opt/librenms/storage/app/traffic-reporter/run.log`
  * LibreNMS log: `/opt/librenms/logs/librenms.log`
* **File ownership**:
  ~~~bash
  sudo chown -R librenms:librenms /opt/librenms/storage/app/traffic-reporter
  ~~~
