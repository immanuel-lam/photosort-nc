#!/usr/bin/env bash
#
# Deploy the PhotoSort app to a Nextcloud Docker container.
#
#   1. ensures vendor/ is populated (runs fetch-binaries.sh once)
#   2. rsyncs the app to a temp dir on the Docker host (optionally over SSH)
#   3. docker cp's it into custom_apps and fixes ownership
#   4. enables the app (which runs DB migrations)
#
# Configure with environment variables:
#
#   SERVER=user@dockerhost     # SSH target that can run `docker`.
#                              # Leave as "localhost" (default) to run docker locally.
#   CONTAINER=nextcloud-app-1  # Nextcloud container name (default: nextcloud-app-1)
#
set -euo pipefail

SERVER="${SERVER:-localhost}"
CONTAINER="${CONTAINER:-nextcloud-app-1}"
APP_ID="photosort"
HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
REMOTE_TMP="/tmp/${APP_ID}-deploy"
CONTAINER_PATH="/var/www/html/custom_apps/${APP_ID}"

if [ ! -d "$HERE/vendor/PIL" ] || [ ! -d "$HERE/vendor/hachoir" ]; then
    echo "==> vendor/ not populated; running fetch-binaries.sh"
    bash "$HERE/fetch-binaries.sh"
fi

run_remote() {
    if [ "$SERVER" = "localhost" ]; then bash -s; else ssh "$SERVER" bash -s; fi
}

if [ "$SERVER" = "localhost" ]; then
    echo "==> Staging app in ${REMOTE_TMP}"
    rsync -a --delete \
        --exclude '.git' --exclude '*.md' --exclude 'deploy.sh' \
        --exclude '__pycache__' --exclude '*.pyc' \
        "$HERE/" "${REMOTE_TMP}/"
else
    echo "==> Syncing app to ${SERVER}:${REMOTE_TMP}"
    rsync -az --delete \
        --exclude '.git' --exclude '*.md' --exclude 'deploy.sh' \
        --exclude '__pycache__' --exclude '*.pyc' \
        "$HERE/" "${SERVER}:${REMOTE_TMP}/"
fi

echo "==> Installing into container ${CONTAINER}"
run_remote <<EOF
set -e
docker exec "${CONTAINER}" rm -rf "${CONTAINER_PATH}"
docker cp "${REMOTE_TMP}" "${CONTAINER}:${CONTAINER_PATH}"
docker exec "${CONTAINER}" chown -R www-data:www-data "${CONTAINER_PATH}"
docker exec -u www-data "${CONTAINER}" php occ app:enable "${APP_ID}"
docker exec -u www-data "${CONTAINER}" php occ app:list | grep -A100 Enabled | grep "${APP_ID}" || true
rm -rf "${REMOTE_TMP}"
EOF

echo
echo "==> Deployed. Open Nextcloud and look for the 'PhotoSort' tab in the top bar."
