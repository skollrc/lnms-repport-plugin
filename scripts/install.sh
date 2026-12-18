#!/usr/bin/env bash
# ==============================================================================
# LibreNMS TrafficReporter & SLA Plugin (v3.0.0) - Automated Composer Installer
# Repository: https://github.com/skollrc/lnms-repport-plugin
#
# Usage:
#   sudo ./scripts/install.sh              # Install from current cloned folder (or GitHub fallback)
#   sudo ./scripts/install.sh --github     # Force install directly from GitHub VCS
#   sudo ./scripts/install.sh --dev        # Track dev-main branch instead of tagged release
#   sudo ./scripts/install.sh --clean-legacy # Archive old v2.x local plugin & cron entries
#   sudo ./scripts/install.sh --uninstall  # Remove plugin cleanly via lnms plugin:remove
# ==============================================================================

set -euo pipefail

PACKAGE_NAME="skollrc/lnms-repport-plugin"
PLUGIN_NAME="traffic-reporter"
REPO_ALIAS="lnms-repport-plugin"
GITHUB_URL="https://github.com/skollrc/lnms-repport-plugin.git"

LIBRENMS_DIR="${LIBRENMS_DIR:-/opt/librenms}"
LIBRENMS_USER="${LIBRENMS_USER:-librenms}"
LNMS_BIN="${LIBRENMS_DIR}/lnms"
STORAGE_DIR="${LIBRENMS_DIR}/storage/app/traffic-reporter"

MODE="auto"       # auto | github | uninstall
VERSION_SPEC=""   # empty (latest tag, fallback dev-main) or :dev-main
CLEAN_LEGACY=0

for arg in "$@"; do
    case "${arg}" in
        --github)
            MODE="github"
            ;;
        --dev)
            VERSION_SPEC=":dev-main"
            ;;
        --clean-legacy)
            CLEAN_LEGACY=1
            ;;
        --uninstall|--remove)
            MODE="uninstall"
            ;;
        -h|--help)
            sed -n '2,13p' "$0"
            exit 0
            ;;
        *)
            echo "[ERROR] Unknown argument: ${arg}"
            exit 1
            ;;
    esac
done

if [[ "${EUID}" -ne 0 ]]; then
    echo "[ERROR] Please run this script as root or with sudo."
    exit 1
fi

if [[ ! -x "${LNMS_BIN}" ]]; then
    echo "[ERROR] LibreNMS CLI not found or not executable at ${LNMS_BIN}."
    exit 1
fi

if ! id "${LIBRENMS_USER}" >/dev/null 2>&1; then
    echo "[ERROR] System user '${LIBRENMS_USER}' does not exist."
    exit 1
fi

# Detect LibreNMS's bundled composer wrapper first, then system composer binaries
if [[ -f "${LIBRENMS_DIR}/scripts/composer_wrapper.php" ]]; then
    COMPOSER_CMD="php ${LIBRENMS_DIR}/scripts/composer_wrapper.php"
elif [[ -f "${LIBRENMS_DIR}/composer.phar" ]]; then
    COMPOSER_CMD="php ${LIBRENMS_DIR}/composer.phar"
elif command -v composer >/dev/null 2>&1; then
    COMPOSER_CMD="$(command -v composer)"
elif [[ -x "/usr/local/bin/composer" ]]; then
    COMPOSER_CMD="/usr/local/bin/composer"
else
    echo "[ERROR] Composer not found (checked ${LIBRENMS_DIR}/scripts/composer_wrapper.php and system PATH)."
    exit 1
fi

run_as_lnms() {
    su - "${LIBRENMS_USER}" -s /bin/bash -c "$*"
}

# ------------------------------------------------------------------------------
# Uninstall mode
# ------------------------------------------------------------------------------
if [[ "${MODE}" == "uninstall" ]]; then
    echo "=== Uninstalling ${PACKAGE_NAME} ==="
    run_as_lnms "cd ${LIBRENMS_DIR} && ${LNMS_BIN} plugin:disable ${PLUGIN_NAME} || true"
    run_as_lnms "cd ${LIBRENMS_DIR} && ${LNMS_BIN} plugin:remove ${PACKAGE_NAME} || true"
    run_as_lnms "${COMPOSER_CMD} config --global --unset repositories.${REPO_ALIAS} || true"
    run_as_lnms "cd ${LIBRENMS_DIR} && ${LNMS_BIN} route:clear && ${LNMS_BIN} view:clear"
    echo "=== Plugin removed. Existing report data was kept in: ${STORAGE_DIR} ==="
    exit 0
fi

echo "=== Installing LibreNMS TrafficReporter & SLA Plugin (v3.0.0) ==="
echo "  -> Using Composer command: ${COMPOSER_CMD}"

# ------------------------------------------------------------------------------
# 1. Optional legacy v2.x cleanup check
# ------------------------------------------------------------------------------
LEGACY_PLUGIN_DIR="${LIBRENMS_DIR}/app/Plugins/TrafficReporter"
TIMESTAMP="$(date +%Y%m%d_%H%M%S)"

if [[ -d "${LEGACY_PLUGIN_DIR}" ]]; then
    if [[ "${CLEAN_LEGACY}" -eq 1 ]]; then
        mv "${LEGACY_PLUGIN_DIR}" "/tmp/TrafficReporter_legacy_${TIMESTAMP}"
        echo "[1/4] Moved legacy local plugin folder to /tmp/TrafficReporter_legacy_${TIMESTAMP}"
    else
        echo "[WARN] Legacy local plugin detected at ${LEGACY_PLUGIN_DIR}."
        echo "       Re-run with '--clean-legacy' to archive it automatically and avoid conflicts."
        exit 1
    fi
else
    echo "[1/4] No conflicting legacy local plugin found."
fi

if [[ "${CLEAN_LEGACY}" -eq 1 ]]; then
    if crontab -u "${LIBRENMS_USER}" -l 2>/dev/null | grep -q "# LIBRENMS_TASK:"; then
        crontab -u "${LIBRENMS_USER}" -l > "/tmp/lnms_crontab_backup_${TIMESTAMP}"
        crontab -u "${LIBRENMS_USER}" -l | grep -v "# LIBRENMS_TASK:" | crontab -u "${LIBRENMS_USER}" -
        echo "  -> Removed legacy '# LIBRENMS_TASK:' crontab entries (backup: /tmp/lnms_crontab_backup_${TIMESTAMP})."
    fi
fi

# ------------------------------------------------------------------------------
# 2. Register Composer repository (Local Path or GitHub VCS)
# ------------------------------------------------------------------------------
SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
LOCAL_REPO_DIR="$(cd "${SCRIPT_DIR}/.." && pwd)"

if [[ "${MODE}" == "auto" && -f "${LOCAL_REPO_DIR}/composer.json" ]] && grep -q "\"${PACKAGE_NAME}\"" "${LOCAL_REPO_DIR}/composer.json"; then
    echo "[2/4] Using local cloned repository: ${LOCAL_REPO_DIR}"
    if ! run_as_lnms "test -r '${LOCAL_REPO_DIR}/composer.json'"; then
        TARGET_COPY="/opt/librenms-plugins/${REPO_ALIAS}"
        echo "  -> '${LOCAL_REPO_DIR}' is not readable by '${LIBRENMS_USER}' (e.g. inside /root)."
        echo "  -> Syncing repository copy to ${TARGET_COPY} owned by ${LIBRENMS_USER}..."
        mkdir -p "/opt/librenms-plugins"
        rm -rf "${TARGET_COPY}"
        cp -a "${LOCAL_REPO_DIR}" "${TARGET_COPY}"
        chown -R "${LIBRENMS_USER}:${LIBRENMS_USER}" "/opt/librenms-plugins"
        LOCAL_REPO_DIR="${TARGET_COPY}"
    fi

    REPO_JSON="{\"type\":\"path\",\"url\":\"${LOCAL_REPO_DIR}\",\"options\":{\"symlink\":true}}"
    run_as_lnms "${COMPOSER_CMD} config --global repositories.${REPO_ALIAS} '${REPO_JSON}'"
    INSTALL_TARGET="${PACKAGE_NAME}${VERSION_SPEC:-:@dev}"
else
    echo "[2/4] Registering GitHub VCS repository: ${GITHUB_URL}"
    run_as_lnms "${COMPOSER_CMD} config --global repositories.${REPO_ALIAS} vcs ${GITHUB_URL}"
    INSTALL_TARGET="${PACKAGE_NAME}${VERSION_SPEC}"
fi

# ------------------------------------------------------------------------------
# 3. Prepare persistent storage & install via lnms plugin:add
# ------------------------------------------------------------------------------
echo "[3/4] Installing Composer package (${INSTALL_TARGET}) via lnms plugin:add..."
mkdir -p "${STORAGE_DIR}/tasks"
chown -R "${LIBRENMS_USER}:${LIBRENMS_USER}" "${STORAGE_DIR}"
chmod 0750 "${STORAGE_DIR}" "${STORAGE_DIR}/tasks"

if ! run_as_lnms "cd ${LIBRENMS_DIR} && ${LNMS_BIN} plugin:add '${INSTALL_TARGET}'"; then
    if [[ -z "${VERSION_SPEC}" ]]; then
        echo "  -> Retrying with '${PACKAGE_NAME}:dev-main'..."
        run_as_lnms "cd ${LIBRENMS_DIR} && ${LNMS_BIN} plugin:add '${PACKAGE_NAME}:dev-main'"
    else
        exit 1
    fi
fi

# ------------------------------------------------------------------------------
# 4. Enable plugin & clear Laravel caches
# ------------------------------------------------------------------------------
echo "[4/4] Enabling '${PLUGIN_NAME}' and refreshing LibreNMS caches..."
run_as_lnms "cd ${LIBRENMS_DIR} && ${LNMS_BIN} plugin:enable ${PLUGIN_NAME}"
run_as_lnms "cd ${LIBRENMS_DIR} && ${LNMS_BIN} config:clear"
run_as_lnms "cd ${LIBRENMS_DIR} && ${LNMS_BIN} route:clear"
run_as_lnms "cd ${LIBRENMS_DIR} && ${LNMS_BIN} view:clear"

echo ""
echo "=== TrafficReporter & SLA Plugin v3.0.0 installed and enabled! ==="
echo "  - Web UI : LibreNMS -> Plugins -> Traffic & SLA Reports (/plugins/traffic-reporter)"
echo "  - Storage: ${STORAGE_DIR}"
echo "  - CLI    : sudo -u ${LIBRENMS_USER} php ${LIBRENMS_DIR}/artisan traffic-reporter:run --help"
