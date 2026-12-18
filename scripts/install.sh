#!/usr/bin/env bash
set -euo pipefail

LIBRENMS_DIR="${LIBRENMS_DIR:-/opt/librenms}"
LIBRENMS_USER="${LIBRENMS_USER:-librenms}"
SRC_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)/app/Plugins/TrafficReporter"
DEST_DIR="${LIBRENMS_DIR}/app/Plugins/TrafficReporter"
STORAGE_DIR="${LIBRENMS_DIR}/storage/app/traffic-reporter"

if [[ "${EUID}" -ne 0 ]]; then
    echo "[ERROR] Run as root or with sudo."
    exit 1
fi

mkdir -p "${DEST_DIR}" "${STORAGE_DIR}/tasks"
cp -a "${SRC_DIR}/." "${DEST_DIR}/"
chmod +x "${DEST_DIR}/Console/run_scheduled.php"

chown -R "${LIBRENMS_USER}:${LIBRENMS_USER}" "${DEST_DIR}" "${STORAGE_DIR}"
chmod 0750 "${STORAGE_DIR}" "${STORAGE_DIR}/tasks"

su - "${LIBRENMS_USER}" -s /bin/bash -c "php ${LIBRENMS_DIR}/artisan config:clear && php ${LIBRENMS_DIR}/artisan route:clear && php ${LIBRENMS_DIR}/artisan view:clear"
echo "TrafficReporter deployed to ${DEST_DIR}."
