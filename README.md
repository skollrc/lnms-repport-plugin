# LibreNMS TrafficReporter & SLA Plugin (Composer Edition)

> **Version**: v3.0.0  
> **Target Platform**: LibreNMS v2 Plugin System (Laravel Package / Composer)  
> **Requirements**: PHP 8.1+ (8.2+ recommended), LibreNMS with v2 Plugin Manager  
> **License**: GPL-3.0-or-later

**TrafficReporter** (`traffic-reporter`) is a native Composer-packaged LibreNMS v2 plugin that provides:
1. **Scheduled Interface Traffic Email Reports** with high-DPI inline RRD graphs (`multipart/related` + `Content-ID`) compatible with Microsoft 365, classic Outlook, and standard webmail clients.
2. **Global IT, Device Type / OS, and Per-Device SLA Availability Analytics & Reporting** across **24h, 7d, 30d, 90d, and 365d** windows.
3. **Zero-Config LibreNMS Mail Integration**, reusing the email transport (`smtp`, `sendmail`, or `mail`) already declared in your LibreNMS settings.

---

## 1. Origin & Evolution (`v2.0.0` -> `v3.0.0`)

This project originated from an internal Simplified Chinese local script/plugin (`Librenms_Report_Plugin` / `TrafficReporter` v2.0.0) that relied on manual bash deployment (`install.sh`), raw `/opt/librenms_report/*.json` files, GET-based state mutations, unauthenticated plaintext SMTP, external Python scripts (`send_report.py`), and direct Linux `crontab` edits.

### What Was Rebuilt & Added in `v3.0.0`

- **Native Composer / Laravel Package Architecture (`lnms plugin:add`)**:
  - Refactored from a manually copied `app/Plugins` folder into a standard PSR-4 Laravel package (`src/`, `routes/web.php`, `resources/views/`) using `librenms/plugin-interfaces` and `PluginManagerInterface::publishHook()`.
  - Survives LibreNMS `./daily.sh` updates cleanly and works in containerized/Docker LibreNMS setups without external Python dependencies.
  - Replaced system `crontab` hacking and `send_report.py` with native **Laravel Console Commands** (`traffic-reporter:run`) wired directly into LibreNMS's built-in **Laravel Scheduler**.
  - Migrated configuration and task storage into Laravel's persistent storage directory (`storage/app/traffic-reporter/`) with atomic `0640` writes and **AES-256 encrypted secrets** (`Crypt::encryptString`) for API tokens and custom SMTP passwords.
- **Native LibreNMS Mail Transport Integration**:
  - By default, **TrafficReporter automatically uses the mail configuration already declared in LibreNMS** (`Global Settings -> Alerting -> Email Options`: `email_backend`, `email_from`, `email_user`, `email_smtp_host`, `email_smtp_port`, `email_smtp_secure`, `email_smtp_autotls`, `email_smtp_auth`, `email_smtp_username`, `email_smtp_password`, `email_sendmail_path`).
  - Also supports overriding delivery with a **Local MTA** (`127.0.0.1:25` or `/usr/sbin/sendmail`) or a **Custom SMTP Relay** (`None`, `STARTTLS`, `SSL/TLS` + Auth).
- **SLA & Availability Analytics (Global SI, By Type, By OS, Per Device)**:
  - Dedicated **SLA & Availability** dashboard tab + optional **embedded SLA executive summary table** inside scheduled email reports.
  - Combines LibreNMS's pre-computed `availability` table (**24h, 7d, 30d, 365d**) with an exact **90-day** availability calculation derived from `device_outages` (`going_down` / `up_again`), clamped accurately against each device's creation timestamp (`devices.inserted`) and excluding disabled/ignored devices.
- **100% English UI & Security Hardening**:
  - Full English localization across all views, logs, and CLI commands.
  - Proper `POST` routes protected by Laravel's `web`, `auth`, and `can:admin` middlewares + `@csrf` verification, plus `MenuEntryHook::authorize()` restricting visibility to global administrators.
  - Strict raster magic-byte validation (`PNG`/`JPEG`/`GIF`) so API HTML/SVG error responses are never attached as broken images, `text/plain` MIME fallback, and selectable **1-Column (`720px` Outlook-safe)** or **2-Column (`1240px`)** layouts.

---

## 2. Package Structure

```text
librenms-traffic-reporter/
├── composer.json
├── README.md
├── resources/
│   └── views/
│       ├── menu.blade.php
│       └── page.blade.php
├── routes/
│   └── web.php
└── src/
    ├── Console/
    │   └── RunScheduledReportsCommand.php
    ├── Hooks/
    │   └── MenuEntry.php
    ├── Http/
    │   └── Controllers/
    │       └── TrafficReporterController.php
    ├── Services/
    │   ├── AvailabilityService.php
    │   ├── ReportGeneratorService.php
    │   └── TaskStore.php
    └── TrafficReporterServiceProvider.php

##3. Installation from git clone (Local Composer Path Repository)

Because LibreNMS uses its own Composer plugin manager (lnms plugin:add), you should never run composer update manually inside /opt/librenms. Instead, register your cloned Git folder as a global Composer path repository for the librenms user and install it with lnms plugin:add.
Step 1 — Clone the Repository

Clone the repository onto your LibreNMS server in a directory readable by the librenms user (for example /opt/librenms-plugins/librenms-traffic-reporter):
Bash
```console

sudo mkdir -p /opt/librenms-plugins
sudo chown librenms:librenms /opt/librenms-plugins

sudo -u librenms git clone <YOUR_GIT_REPO_URL> /opt/librenms-plugins/librenms-traffic-reporter

```

Step 2 — Register the Path Repository & Install via lnms plugin:add

Run the following commands as the librenms service user:
Bash
```console

sudo -u librenms composer config --global repositories.traffic-reporter \
  '{"type": "path", "url": "/opt/librenms-plugins/librenms-traffic-reporter", "symlink": true}'

sudo -u librenms /opt/librenms/lnms plugin:add netops/librenms-traffic-reporter:@dev
sudo -u librenms /opt/librenms/lnms plugin:enable traffic-reporter
sudo -u librenms /opt/librenms/lnms route:clear
sudo -u librenms /opt/librenms/lnms view:clear
```

(Once published on Packagist.org, users will only need sudo -u librenms /opt/librenms/lnms plugin:add netops/librenms-traffic-reporter without the composer config step.)
Step 3 — Open the Plugin in LibreNMS

    Log in to the LibreNMS Web UI as an Admin.

    Confirm the plugin is active under Overview -> Plugins (or Gear Icon -> Plugin Admin).

    Open Plugins -> Traffic & SLA Reports (/plugins/traffic-reporter).

##4. Configuration & Mail Setup

    Mail Delivery (Zero Config by Default):

        Open the Global API & Mail Settings tab.

        By default, Mail Transport Mode is set to Use LibreNMS Declared Mail Settings. The plugin displays a live summary of the email_backend, email_from, and SMTP/Sendmail parameters currently configured in LibreNMS (Alerting -> Email Options) and uses them automatically for both manual test deliveries and scheduled background runs.

        If needed, switch the selector to Local MTA (127.0.0.1:25 or /usr/sbin/sendmail) or Custom SMTP Server.

    Graph API Token:

        Generate an API token in LibreNMS (Settings -> API -> API Settings).

        Paste the token into Global API & Mail Settings, verify the internal LibreNMS Base URL (e.g. http://127.0.0.1), and click Save Global Settings.

    Create Traffic & SLA Report Tasks:

        In Report Tasks, click New Report Task (e.g. wan_daily).

        Search and add interfaces, customize circuit/bandwidth labels, and reorder ports.

        Check Include SLA & Availability Summary in Email (and pick 30d, 90d, or 365d) if you want the global IT availability, Type/OS breakdown, and lowest-availability devices table embedded at the top of the email report.

        Enable the Automated Schedule (Daily, Weekly, Monthly, or custom 5-field Cron expression). LibreNMS's standard Laravel scheduler (artisan schedule:run, already active on every standard LibreNMS install) executes due reports automatically every minute and logs output to storage/app/traffic-reporter/run.log.

##5. CLI Commands, Upgrades & Backups

    Run all due scheduled tasks manually:
```console

    sudo -u librenms php /opt/librenms/artisan traffic-reporter:run

    Force-send a specific task immediately from CLI:
    Bash

    sudo -u librenms php /opt/librenms/artisan traffic-reporter:run --task=wan_daily --force
```
    Update after git pull:
    With "symlink": true, code edits in /opt/librenms-plugins/librenms-traffic-reporter apply immediately; clear cached views/routes after pulling:

```console



    cd /opt/librenms-plugins/librenms-traffic-reporter
    sudo -u librenms git pull
    sudo -u librenms /opt/librenms/lnms route:clear
    sudo -u librenms /opt/librenms/lnms view:clear
```


    Backup configuration & tasks:
```console

    sudo tar -czvf traffic-reporter-backup.tar.gz /opt/librenms/storage/app/traffic-reporter/
```

    Uninstall:
```console

    sudo -u librenms /opt/librenms/lnms plugin:remove netops/librenms-traffic-reporter
```

