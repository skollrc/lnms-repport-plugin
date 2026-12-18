#!/usr/bin/env bash
# ==============================================================================
# LibreNMS TrafficReporter Plugin - Installer (branch: main)
# Repository: https://github.com/skollrc/lnms-repport-plugin.git
#
# Usage:
#   sudo ./scripts/install.sh                 # Clone/sync 'main' and install
#   sudo ./scripts/install.sh --clean-legacy  # Also archive old v2.x & cron lines
#   sudo ./scripts/install.sh --local         # Use local repo folder instead of main
#   sudo ./scripts/install.sh --uninstall     # Disable/remove plugin files
# ==============================================================================

set -euo pipefail

BRANCH="main"
REPO_URL="https://github.com/skollrc/lnms-repport-plugin.git"
LIBRENMS_DIR="${LIBRENMS_DIR:-/opt/librenms}"
LIBRENMS_USER="${LIBRENMS_USER:-librenms}"
DEST_DIR="${LIBRENMS_DIR}/app/Plugins/TrafficReporter"
STORAGE_DIR="${LIBRENMS_DIR}/storage/app/traffic-reporter"
CACHE_REPO_DIR="/opt/librenms-plugins/lnms-repport-plugin"

MODE="main"
CLEAN_LEGACY=0

for arg in "$@"; do
    case "${arg}" in
        --local)
            MODE="local"
            ;;
        --clean-legacy)
            CLEAN_LEGACY=1
            ;;
        --uninstall|--remove)
            MODE="uninstall"
            ;;
        -h|--help)
            sed -n '2,11p' "$0"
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

if [[ ! -d "${LIBRENMS_DIR}" ]]; then
    echo "[ERROR] LibreNMS directory not found at ${LIBRENMS_DIR}."
    exit 1
fi

run_as_lnms() {
    su - "${LIBRENMS_USER}" -s /bin/bash -c "$*"
}

TIMESTAMP="$(date +%Y%m%d_%H%M%S)"

if [[ "${MODE}" == "uninstall" ]]; then
    echo "=== Uninstalling TrafficReporter ==="
    run_as_lnms "php ${LIBRENMS_DIR}/lnms plugin:disable traffic-reporter || true"
    rm -rf "${DEST_DIR}"
    run_as_lnms "php ${LIBRENMS_DIR}/lnms config:clear && php ${LIBRENMS_DIR}/lnms route:clear && php ${LIBRENMS_DIR}/lnms view:clear"
    echo "=== Removed ${DEST_DIR}. Data kept in ${STORAGE_DIR} ==="
    exit 0
fi

echo "=== Installing TrafficReporter from branch '${BRANCH}' ==="

# 1. Optional legacy cleanup
if [[ -d "${DEST_DIR}" && "${CLEAN_LEGACY}" -eq 1 ]]; then
    mv "${DEST_DIR}" "/tmp/TrafficReporter_legacy_${TIMESTAMP}"
    echo "[1/4] Archived previous plugin folder to /tmp/TrafficReporter_legacy_${TIMESTAMP}"
else
    echo "[1/4] Checking legacy state..."
fi

if [[ "${CLEAN_LEGACY}" -eq 1 ]] && crontab -u "${LIBRENMS_USER}" -l 2>/dev/null | grep -q "# LIBRENMS_TASK:"; then
    crontab -u "${LIBRENMS_USER}" -l > "/tmp/lnms_crontab_backup_${TIMESTAMP}"
    crontab -u "${LIBRENMS_USER}" -l | grep -v "# LIBRENMS_TASK:" | crontab -u "${LIBRENMS_USER}" -
    echo "  -> Removed legacy '# LIBRENMS_TASK:' crontab entries."
fi

# 2. Obtain source tree (main branch by default)
SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]:-}")" && pwd)"
LOCAL_SRC_DIR="$(cd "${SCRIPT_DIR}/.." && pwd)"

if [[ "${MODE}" == "local" ]]; then
    echo "[2/4] Using local directory: ${LOCAL_SRC_DIR}"
    SRC_ROOT="${LOCAL_SRC_DIR}"
else
    echo "[2/4] Syncing '${BRANCH}' from ${REPO_URL}..."
    mkdir -p "$(dirname "${CACHE_REPO_DIR}")"
    if [[ -d "${CACHE_REPO_DIR}/.git" ]]; then
        git -C "${CACHE_REPO_DIR}" fetch origin "${BRANCH}"
        git -C "${CACHE_REPO_DIR}" checkout -B "${BRANCH}" "origin/${BRANCH}"
        git -C "${CACHE_REPO_DIR}" reset --hard "origin/${BRANCH}"
    else
        rm -rf "${CACHE_REPO_DIR}"
        git clone --branch "${BRANCH}" --single-branch "${REPO_URL}" "${CACHE_REPO_DIR}"
    fi
    SRC_ROOT="${CACHE_REPO_DIR}"
fi

PLUGIN_SRC="${SRC_ROOT}/app/Plugins/TrafficReporter"
if [[ ! -d "${PLUGIN_SRC}" ]]; then
    echo "[ERROR] Missing ${PLUGIN_SRC} in source repository."
    exit 1
fi

# 3. Deploy plugin and storage
echo "[3/4] Deploying to ${DEST_DIR}..."
mkdir -p "${DEST_DIR}" "${STORAGE_DIR}/tasks"
cp -a "${PLUGIN_SRC}/." "${DEST_DIR}/"
if [[ -f "${DEST_DIR}/Console/run_scheduled.php" ]]; then
    chmod +x "${DEST_DIR}/Console/run_scheduled.php"
fi

chown -R "${LIBRENMS_USER}:${LIBRENMS_USER}" "${DEST_DIR}" "${STORAGE_DIR}"
chmod 0750 "${STORAGE_DIR}" "${STORAGE_DIR}/tasks"

# 4. Refresh LibreNMS caches
echo "[4/4] Clearing LibreNMS caches..."
run_as_lnms "php ${LIBRENMS_DIR}/lnms config:clear && php ${LIBRENMS_DIR}/lnms route:clear && php ${LIBRENMS_DIR}/lnms view:clear"

echo "=== Done (commit: $(git -C "${SRC_ROOT}" rev-parse --short HEAD 2>/dev/null || echo 'local')) ==="

# Reload PHP-FPM if present to flush OPcache
if command -v systemctl >/dev/null 2>&1; then
    systemctl list-units --type=service --state=running --no-legend '*fpm*' 2>/dev/null | awk '{print $1}' | xargs -r systemctl reload || true
fi
