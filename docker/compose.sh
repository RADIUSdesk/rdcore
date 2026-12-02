#!/usr/bin/env bash
set -Eeuo pipefail

script_dir="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
cd "$script_dir"

db_password_override="${RADIUSDESK_DB_PASSWORD-}"
db_root_password_override="${RADIUSDESK_DB_ROOT_PASSWORD-}"
volume_override="${RADIUSDESK_VOLUME-}"
network_override="${RADIUSDESK_NETWORK-}"
set -a
source ./.env
set +a
[[ -z "$db_password_override" ]] || RADIUSDESK_DB_PASSWORD="$db_password_override"
[[ -z "$db_root_password_override" ]] || RADIUSDESK_DB_ROOT_PASSWORD="$db_root_password_override"
[[ -z "$volume_override" ]] || RADIUSDESK_VOLUME="$volume_override"
[[ -z "$network_override" ]] || RADIUSDESK_NETWORK="$network_override"

migration_dir="${RADIUSDESK_VOLUME}/db_startup/migrations"
if [[ -d "$migration_dir" ]]; then
    RADIUSDESK_MIGRATION_INPUT_SHA256=$(
        cd "$migration_dir"
        find . -type f -print0 | sort -z | xargs -0 sha256sum | sha256sum | awk '{print $1}'
    )
else
    RADIUSDESK_MIGRATION_INPUT_SHA256=uninitialized
fi
export RADIUSDESK_VOLUME RADIUSDESK_NETWORK RADIUSDESK_DB_PASSWORD
export RADIUSDESK_DB_ROOT_PASSWORD RADIUSDESK_MIGRATION_INPUT_SHA256
exec docker compose "$@"
