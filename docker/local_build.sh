#!/usr/bin/env bash
set -Eeuo pipefail

db_password_override="${RADIUSDESK_DB_PASSWORD-}"
db_root_password_override="${RADIUSDESK_DB_ROOT_PASSWORD-}"
volume_override="${RADIUSDESK_VOLUME-}"
network_override="${RADIUSDESK_NETWORK-}"
source ./.env
[[ -z "$db_password_override" ]] || RADIUSDESK_DB_PASSWORD="$db_password_override"
[[ -z "$db_root_password_override" ]] || RADIUSDESK_DB_ROOT_PASSWORD="$db_root_password_override"
[[ -z "$volume_override" ]] || RADIUSDESK_VOLUME="$volume_override"
[[ -z "$network_override" ]] || RADIUSDESK_NETWORK="$network_override"
: "${RADIUSDESK_VOLUME:?Set RADIUSDESK_VOLUME in docker/.env}"
: "${RADIUSDESK_NETWORK:?Set RADIUSDESK_NETWORK in docker/.env}"
: "${RADIUSDESK_DB_PASSWORD:?Set RADIUSDESK_DB_PASSWORD in docker/.env or environment}"
: "${RADIUSDESK_DB_ROOT_PASSWORD:?Set RADIUSDESK_DB_ROOT_PASSWORD in docker/.env or environment}"
export RADIUSDESK_VOLUME RADIUSDESK_NETWORK RADIUSDESK_DB_PASSWORD RADIUSDESK_DB_ROOT_PASSWORD
export RADIUSDESK_OPTIONAL_FEATURES RADIUSDESK_ENABLE_SHARDING

docker network inspect "$RADIUSDESK_NETWORK" >/dev/null 2>&1 ||
    docker network create --attachable -d bridge "$RADIUSDESK_NETWORK"

install -d -m 0750 \
    "$RADIUSDESK_VOLUME" \
    "$RADIUSDESK_VOLUME/db_startup" \
    "$RADIUSDESK_VOLUME/db_conf" \
    "$RADIUSDESK_VOLUME/db_startup/migrations/required" \
    "$RADIUSDESK_VOLUME/db_startup/migrations/optional" \
    "$RADIUSDESK_VOLUME/db_startup/migrations/sharding"
install -m 0640 ../cake4/rd_cake/setup/db/rd.sql "$RADIUSDESK_VOLUME/db_startup/migrations/rd.sql"
install -m 0640 ../cake4/rd_cake/setup/db/8.*.sql "$RADIUSDESK_VOLUME/db_startup/migrations/required/"
install -m 0640 ../cake4/rd_cake/setup/db/optional/*.sql "$RADIUSDESK_VOLUME/db_startup/migrations/optional/"
install -m 0640 ../cake4/rd_cake/setup/db/mysql_sharding/*.sql "$RADIUSDESK_VOLUME/db_startup/migrations/sharding/"
install -m 0640 migrations.manifest "$RADIUSDESK_VOLUME/db_startup/migrations/manifest"
install -m 0750 startup.sh "$RADIUSDESK_VOLUME/db_startup/startup.sh"
install -m 0640 my_custom.cnf "$RADIUSDESK_VOLUME/db_conf/my_custom.cnf"

./compose.sh build radiusdesk
./compose.sh up -d --wait rdmariadb
./compose.sh stop radiusdesk
if ./compose.sh ps --status running --services | grep -qx radiusdesk; then
    echo "RadiusDesk application writers are still running; refusing schema migration" >&2
    exit 1
fi
./compose.sh rm -sf rdprepare
./compose.sh up --no-deps --force-recreate --exit-code-from rdprepare rdprepare
./compose.sh up -d --wait radiusdesk
echo "RadiusDesk deployment completed"
