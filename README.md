# LibreNMS TrafficReporter & SLA Plugin (Composer Edition)

> **Repository**: [skollrc/lnms-repport-plugin](https://github.com/skollrc/lnms-repport-plugin)  
> **Version**: v3.0.0  
> **Target Platform**: LibreNMS v2 Plugin System (Laravel Package / Composer)  
> **Requirements**: PHP 8.1+ (8.2+ recommended), LibreNMS with v2 Plugin Manager  
> **License**: GPL-3.0-or-later

**TrafficReporter** (`traffic-reporter`) is a native Composer-packaged LibreNMS v2 plugin that provides:
1. **Scheduled Interface Traffic Email Reports** with high-DPI inline RRD graphs (`multipart/related` + `Content-ID`) designed for compatibility with Microsoft 365, classic Outlook, and standard webmail clients.
2. **Global IT, Device Type / OS, and Per-Device SLA Availability Analytics & Reporting** across **24h, 7d, 30d, 90d, and 365d** windows.
3. **Zero-Config LibreNMS Mail Integration**, automatically reusing the email transport (`smtp`, `sendmail`, or `mail`) already declared in your LibreNMS configuration.

---

## 1. Origin & Evolution (`v2.0.0` -> `v3.0.0`)

This repository starts from an internal Simplified Chinese local plugin (`Librenms_Report_Plugin` / `TrafficReporter` v2.0.0) that originally relied on manual bash deployment (`install.sh`), raw `/opt/librenms_report/*.json` files, GET-based state mutations, unauthenticated plaintext SMTP, external Python scripts (`send_report.py`), and direct Linux `crontab` edits.

### What Was Rebuilt & Added in `v3.0.0`

- **Native Composer / Laravel Package Architecture (`lnms plugin:add`)**:
  - Refactored from a manually copied `app/Plugins` folder into a standard PSR-4 Laravel package (`src/`, `routes/web.php`, `resources/views/`) using `librenms/plugin-interfaces` and `PluginManagerInterface::publishHook()`.
  - Survives standard LibreNMS `./daily.sh` updates and works in containerized/Docker LibreNMS setups without external Python dependencies.
  - Replaced system `crontab` edits and `send_report.py` with a native **Laravel Console Command** (`traffic-reporter:run`) wired directly into LibreNMS's built-in **Laravel Scheduler**.
  - Migrated configuration and task storage into Laravel's persistent storage directory (`storage/app/traffic-reporter/`) with atomic `0640` writes and **AES-256 encrypted secrets** (`Crypt::encryptString`) for API tokens and custom SMTP passwords.
- **Native LibreNMS Mail Transport Integration**:
  - By default, **TrafficReporter uses the mail configuration already declared in LibreNMS** (`Global Settings -> Alerting -> Email Options`: `email_backend`, `email_from`, `email_user`, `email_smtp_host`, `email_smtp_port`, `email_smtp_secure`, `email_smtp_autotls`, `email_smtp_auth`, `email_smtp_username`, `email_smtp_password`, `email_sendmail_path`).
  - Also supports overriding delivery with a **Local MTA** (`127.0.0.1:25` or `/usr/sbin/sendmail`) or a **Custom SMTP Relay** (`None`, `STARTTLS`, `SSL/TLS` + Auth).
- **SLA & Availability Analytics (Global IT, By Type, By OS, Per Device)**:
  - Dedicated **SLA & Availability** dashboard tab + optional **embedded SLA executive summary table** inside scheduled email reports.
  - Combines LibreNMS's pre-computed `availability` table (**24h, 7d, 30d, 365d**) with a rolling **90-day** availability calculation derived from `device_outages` (`going_down` / `up_again`), clamped against each device's creation timestamp (`devices.inserted`) and excluding disabled/ignored devices.
- **100% English UI & Security Hardening**:
  - Full English localization across all views, logs, and CLI commands.
  - Dedicated `POST` routes protected by Laravel's `web`, `auth`, and `can:admin` middlewares + `@csrf` verification, plus `MenuEntryHook::authorize()` restricting visibility to global administrators.
  - Strict raster magic-byte validation (`PNG`/`JPEG`/`GIF`) so API HTML/SVG error responses are not attached as broken images, `text/plain` MIME fallback, and selectable **1-Column (`720px` Outlook-friendly)** or **2-Column (`1240px`)** layouts.

---

## 2. Package Structure

```text
lnms-repport-plugin/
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
```

---

## 3. Installation from `git clone`

Because LibreNMS uses its own Composer plugin manager (`lnms plugin:add`), avoid running `composer update` manually inside `/opt/librenms`. Instead, clone the repository onto the server, register it as a global Composer path repository for the `librenms` user, and install it via `lnms plugin:add`.

> **Clean Upgrade Notice**: If you previously tested an older local version of `TrafficReporter`, remove `/opt/librenms/app/Plugins/TrafficReporter` and any `# LIBRENMS_TASK:` lines in `crontab -u librenms -e` before installing this Composer package.

### Step 1 — Clone the Repository
Clone `[https://github.com/skollrc/lnms-repport-plugin.git](https://github.com/skollrc/lnms-repport-plugin.git)` into a directory readable by the `librenms` user (for example `/opt/librenms-plugins/lnms-repport-plugin`):

```bash
sudo mkdir -p /opt/librenms-plugins
sudo chown librenms:librenms /opt/librenms-plugins

sudo -u librenms git clone https://github.com/skollrc/lnms-repport-plugin.git /opt/librenms-plugins/lnms-repport-plugin
```

### Step 2 — Register the Path Repository & Install via `lnms plugin:add`
Run the following commands as the `librenms` service user:

```bash
sudo -u librenms composer config --global repositories.traffic-reporter \
  '{"type": "path", "url": "/opt/librenms-plugins/lnms-repport-plugin", "symlink": true}'

sudo -u librenms /opt/librenms/lnms plugin:add netops/librenms-traffic-reporter:@dev
sudo -u librenms /opt/librenms/lnms plugin:enable traffic-reporter
sudo -u librenms /opt/librenms/lnms route:clear
sudo -u librenms /opt/librenms/lnms view:clear
```

*(Alternative direct VCS registration without local path symlink: `sudo -u librenms composer config --global repositories.traffic-reporter vcs [https://github.com/skollrc/lnms-repport-plugin.git](https://github.com/skollrc/lnms-repport-plugin.git)` followed by `lnms plugin:add netops/librenms-traffic-reporter:dev-main`.)*

### Step 3 — Open the Plugin in LibreNMS
1. Log in to the LibreNMS Web UI as an **Admin**.
2. Verify the plugin is enabled under **Overview -> Plugins** (or **Gear Icon -> Plugin Admin**).
3. Open **Plugins -> Traffic & SLA Reports** (`/plugins/traffic-reporter`).

---

## 4. Configuration & Mail Setup

1. **Mail Delivery (Uses LibreNMS Mail Settings by Default)**:
   - Open the **Global API & Mail Settings** tab.
   - By default, **Mail Transport Mode** is set to **`Use LibreNMS Declared Mail Settings`**. The plugin reads the live `email_backend`, `email_from`, and SMTP/Sendmail parameters configured in LibreNMS (`Alerting -> Email Options`) and uses them automatically for both manual test sends and scheduled background reports.
   - If you prefer a separate relay, switch the selector to **Local MTA** (`127.0.0.1:25` or `/usr/sbin/sendmail`) or **Custom SMTP Server**.
2. **Graph API Token**:
   - Generate an API token in LibreNMS (**Settings -> API -> API Settings**).
   - Paste the token into **Global API & Mail Settings**, verify the internal **LibreNMS Base URL** (typically `[http://127.0.0.1](http://127.0.0.1)`), and click **Save Global Settings**.
3. **Create Traffic & SLA Report Tasks**:
   - In **Report Tasks**, click **New Report Task** (e.g. `wan_daily`).
   - Search and add interfaces, customize circuit/bandwidth labels, and reorder ports.
   - Check **Include SLA & Availability Summary in Email** (and pick `24h`, `7d`, `30d`, `90d`, or `365d`) to include global IT availability, Type/OS breakdown, and lowest-SLA devices at the top of the email report.
   - Enable the **Automated Schedule** (Daily, Weekly, Monthly, or custom 5-field Cron expression). LibreNMS's standard Laravel scheduler (`artisan schedule:run`) runs due tasks automatically and writes logs to `storage/app/traffic-reporter/run.log`.

---

## 5. CLI Commands, Updates & Backups

- **Evaluate and run due scheduled tasks**:
  ```bash
  sudo -u librenms php /opt/librenms/artisan traffic-reporter:run
  ```
- **Force-send a specific task immediately from CLI**:
  ```bash
  sudo -u librenms php /opt/librenms/artisan traffic-reporter:run --task=wan_daily --force
  ```
- **Update from GitHub (`git pull`)**:
  With `"symlink": true` on `/opt/librenms-plugins/lnms-repport-plugin`, pulling updates applies immediately after clearing cached routes and views:
  ```bash
  cd /opt/librenms-plugins/lnms-repport-plugin
  sudo -u librenms git pull
  sudo -u librenms /opt/librenms/lnms route:clear
  sudo -u librenms /opt/librenms/lnms view:clear
  ```
- **Backup configuration & tasks**:
  ```bash
  sudo tar -czvf traffic-reporter-backup.tar.gz /opt/librenms/storage/app/traffic-reporter/
  ```
- **Uninstall**:
  ```bash
  sudo -u librenms /opt/librenms/lnms plugin:remove netops/librenms-traffic-reporter
  ```
