#!/usr/bin/env bash
set -Eeuo pipefail

readonly DB_HOST="${RADIUSDESK_DB_HOST:-127.0.0.1}"
readonly DB_PORT="${RADIUSDESK_DB_PORT:-3306}"
readonly DB_NAME="${RADIUSDESK_DB_NAME:-rd}"
readonly DB_ROOT_USER="${RADIUSDESK_DB_ROOT_USER:-root}"
readonly DB_ROOT_PASSWORD="${RADIUSDESK_DB_ROOT_PASSWORD:?RADIUSDESK_DB_ROOT_PASSWORD is required}"
readonly MIGRATION_DIR="${RADIUSDESK_MIGRATION_DIR:-/tmp/migrations}"
readonly MANIFEST="${MIGRATION_DIR}/manifest"
readonly BASE_SCHEMA="${MIGRATION_DIR}/rd.sql"
readonly LOCK_TIMEOUT="${RADIUSDESK_MIGRATION_LOCK_TIMEOUT:-60}"
readonly READY_ATTEMPTS="${RADIUSDESK_DB_READY_ATTEMPTS:-60}"
readonly READY_INTERVAL="${RADIUSDESK_DB_READY_INTERVAL_SECONDS:-2}"
readonly CONNECT_TIMEOUT="${RADIUSDESK_DB_CONNECT_TIMEOUT_SECONDS:-5}"
readonly OPTIONAL_FEATURES=",${RADIUSDESK_OPTIONAL_FEATURES:-},"
readonly ENABLE_SHARDING="${RADIUSDESK_ENABLE_SHARDING:-false}"
readonly EXPECTED_INPUT_SHA256="${RADIUSDESK_MIGRATION_INPUT_SHA256:?RADIUSDESK_MIGRATION_INPUT_SHA256 is required}"

mysql_defaults="$(mktemp -p /run radiusdesk-mysql.XXXXXX)"
lock_in='' lock_out='' lock_pid='' lock_sequence=0
cleanup() {
    if [[ -n "$lock_in" && -n "$lock_out" && -n "$lock_pid" ]] && kill -0 "$lock_pid" 2>/dev/null; then
        printf 'SELECT RELEASE_LOCK("radiusdesk_schema_migrations");\n' >&"$lock_in" 2>/dev/null || true
        read -r -t 5 -u "$lock_out" _ 2>/dev/null || true
    fi
    [[ -n "$lock_pid" ]] && kill "$lock_pid" 2>/dev/null || true
    rm -f "$mysql_defaults"
}
trap cleanup EXIT INT TERM

umask 077
cat >"$mysql_defaults" <<EOF
[client]
host=${DB_HOST}
port=${DB_PORT}
user=${DB_ROOT_USER}
password=${DB_ROOT_PASSWORD}
protocol=tcp
connect-timeout=${CONNECT_TIMEOUT}
EOF
mysql_cmd=(mariadb --defaults-extra-file="$mysql_defaults" --batch --skip-column-names --unbuffered --skip-reconnect --abort-source-on-error)

sql_escape() { local value=${1//\\/\\\\}; printf '%s' "${value//\'/\'\'}"; }
db_query() { "${mysql_cmd[@]}" "$DB_NAME" -e "$1"; }

wait_for_database() {
    for _ in $(seq 1 "$READY_ATTEMPTS"); do
        "${mysql_cmd[@]}" -e 'SELECT 1' >/dev/null 2>&1 && return 0
        sleep "$READY_INTERVAL"
    done
    echo "MariaDB did not become ready after $((READY_ATTEMPTS * READY_INTERVAL)) seconds" >&2
    return 1
}

acquire_lock() {
    coproc RD_MIGRATION_LOCK { "${mysql_cmd[@]}" "$DB_NAME"; }
    lock_pid=$RD_MIGRATION_LOCK_PID
    lock_out="${RD_MIGRATION_LOCK[0]}"
    lock_in="${RD_MIGRATION_LOCK[1]}"
    printf 'SELECT GET_LOCK("radiusdesk_schema_migrations", %s);\n' "$LOCK_TIMEOUT" >&"$lock_in"
    local acquired
    if ! read -r -t "$((LOCK_TIMEOUT + 5))" -u "$lock_out" acquired || [[ "$acquired" != 1 ]]; then
        echo "Could not acquire the RadiusDesk database migration lock" >&2
        return 1
    fi
}

assert_lock_owned() {
    local ownership
    [[ -n "$lock_pid" ]] && kill -0 "$lock_pid" 2>/dev/null || {
        echo "Migration lock session is no longer running" >&2
        return 1
    }
    printf 'SELECT IF(IS_USED_LOCK("radiusdesk_schema_migrations")=CONNECTION_ID(),"LOCK_OWNED","LOCK_LOST");\n' >&"$lock_in"
    if ! read -r -t 10 -u "$lock_out" ownership || [[ "$ownership" != LOCK_OWNED ]]; then
        echo "Migration advisory lock ownership was lost" >&2
        return 1
    fi
}

lock_execute() {
    local sql=$1 marker line
    assert_lock_owned
    lock_sequence=$((lock_sequence + 1))
    marker="RADIUSDESK_DONE_${lock_sequence}"
    printf '%s;\nSELECT "%s";\n' "$sql" "$marker" >&"$lock_in"
    while read -r -t 30 -u "$lock_out" line; do
        [[ "$line" == "$marker" ]] && return 0
    done
    echo "Lock-owning database session failed during migration mutation" >&2
    return 1
}

lock_execute_file() {
    local file=$1 marker line
    assert_lock_owned
    lock_sequence=$((lock_sequence + 1))
    marker="RADIUSDESK_DONE_${lock_sequence}"
    cat "$file" >&"$lock_in"
    printf '\nDELIMITER ;\nSELECT "%s";\n' "$marker" >&"$lock_in"
    while read -r -t 600 -u "$lock_out" line; do
        [[ "$line" == "$marker" ]] && return 0
    done
    echo "Lock-owning database session failed while applying $(basename "$file"); outcome is uncertain" >&2
    return 1
}

create_history_table() {
    lock_execute "CREATE TABLE IF NOT EXISTS schema_migrations (
      migration_name VARCHAR(255) PRIMARY KEY, checksum CHAR(64) NOT NULL,
      status VARCHAR(16) NOT NULL, started_at DATETIME(6) NOT NULL,
      applied_at DATETIME(6) NULL, error_message TEXT NULL,
      CONSTRAINT chk_schema_migrations_status CHECK (status IN ('APPLYING','APPLIED','FAILED'))
    ) ENGINE=InnoDB"
}

verify_base_schema() {
    local missing
    missing=$(db_query "SELECT GROUP_CONCAT(required.name ORDER BY required.name)
      FROM (SELECT 'dynamic_clients' name UNION ALL SELECT 'permanent_users' UNION ALL
            SELECT 'realm_pmks' UNION ALL SELECT 'realm_ssids' UNION ALL
            SELECT 'realm_vlans' UNION ALL SELECT 'radcheck') required
      LEFT JOIN information_schema.tables t
        ON t.table_schema='$(sql_escape "$DB_NAME")' AND t.table_name=required.name
      WHERE t.table_name IS NULL")
    [[ -z "$missing" || "$missing" == NULL ]] || {
        echo "Schema verification failed; missing tables: $missing" >&2
        return 1
    }
}

verify_latest_baseline() {
    verify_base_schema
    local missing
    missing=$(db_query "SELECT GROUP_CONCAT(CONCAT(required.table_name,'.',required.column_name))
      FROM (
        SELECT 'permanent_users' table_name,'ppsk' column_name
        UNION ALL SELECT 'permanent_users','realm_vlan_id'
        UNION ALL SELECT 'permanent_users','mac_address'
        UNION ALL SELECT 'hardwares','lan_2'
        UNION ALL SELECT 'nas','auth_port'
      ) required
      LEFT JOIN information_schema.columns c
        ON c.table_schema='$(sql_escape "$DB_NAME")'
       AND c.table_name=required.table_name AND c.column_name=required.column_name
      WHERE c.column_name IS NULL")
    [[ -z "$missing" || "$missing" == NULL ]] || {
        echo "Latest baseline verification failed; missing columns: $missing" >&2
        return 1
    }
}

history_insert_applying() {
    lock_execute "INSERT INTO schema_migrations
      (migration_name,checksum,status,started_at,applied_at,error_message)
      VALUES ('$(sql_escape "$1")','$(sql_escape "$2")','APPLYING',UTC_TIMESTAMP(6),NULL,NULL)"
}
history_mark_applied() {
    lock_execute "UPDATE schema_migrations SET status='APPLIED',applied_at=UTC_TIMESTAMP(6),error_message=NULL
      WHERE migration_name='$(sql_escape "$1")' AND status='APPLYING'"
}
history_mark_failed() {
    lock_execute "UPDATE schema_migrations SET status='FAILED',error_message='$(sql_escape "$2")'
      WHERE migration_name='$(sql_escape "$1")' AND status='APPLYING'"
}

record_base_included_migrations() {
    while IFS='|' read -r scope feature base_included relative_path verifier; do
        [[ -z "$scope" || "$scope" == \#* || "$base_included" != 1 ]] && continue
        local file="$MIGRATION_DIR/$relative_path" name="${scope}:$(basename "$relative_path")" checksum
        checksum=$(sha256sum "$file" | awk '{print $1}')
        lock_execute "INSERT INTO schema_migrations
          (migration_name,checksum,status,started_at,applied_at,error_message)
          VALUES ('$(sql_escape "$name")','$checksum','APPLIED',UTC_TIMESTAMP(6),UTC_TIMESTAMP(6),
                  'included in verified base schema')"
    done <"$MANIFEST"
}

initialize_fresh_database() {
    local checksum
    checksum=$(sha256sum "$BASE_SCHEMA" | awk '{print $1}')
    history_insert_applying 'base:rd.sql' "$checksum"
    if ! lock_execute_file "$BASE_SCHEMA"; then
        echo "Base import outcome is uncertain; the APPLYING ledger row requires manual recovery" >&2
        return 1
    fi
    if ! verify_base_schema; then
        history_mark_failed 'base:rd.sql' 'base verification failed; manual recovery required'
        return 1
    fi
    history_mark_applied 'base:rd.sql'
    record_base_included_migrations
}

baseline_legacy_database() {
    cat >&2 <<'EOF'
Existing RadiusDesk tables were found without schema_migrations history.
No schema changes were made. Back up the database, inventory its actual schema and
historical migrations, then reconcile and insert verified APPLIED ledger rows with
the exact shipped SHA-256 checksums. Do not rerun rd.sql: it contains DROP TABLE.
EOF
    return 1
}

validate_history() {
    local uncertain
    uncertain=$(db_query "SELECT GROUP_CONCAT(migration_name ORDER BY migration_name)
      FROM schema_migrations WHERE status IN ('APPLYING','FAILED')")
    if [[ -n "$uncertain" && "$uncertain" != NULL ]]; then
        echo "Failed or uncertain migration state: $uncertain" >&2
        echo "Inspect and repair/confirm it before restart; automatic replay is disabled." >&2
        return 1
    fi
    local base_expected base_recorded
    base_expected=$(sha256sum "$BASE_SCHEMA" | awk '{print $1}')
    base_recorded=$(db_query "SELECT checksum FROM schema_migrations WHERE migration_name='base:rd.sql' AND status='APPLIED'")
    if [[ -z "$base_recorded" || "$base_recorded" != "$base_expected" ]]; then
        echo "Missing or mismatched checksum for applied base:rd.sql" >&2
        return 1
    fi
    local history_name history_names
    declare -A manifest_names=([base:rd.sql]=1)
    while IFS='|' read -r scope feature base_included relative_path verifier; do
        [[ -z "$scope" || "$scope" == \#* ]] && continue
        manifest_names["${scope}:$(basename "$relative_path")"]=1
    done <"$MANIFEST"
    history_names=$(db_query "SELECT migration_name FROM schema_migrations ORDER BY migration_name")
    while IFS= read -r history_name; do
        [[ -z "$history_name" ]] && continue
        [[ -n "${manifest_names[$history_name]:-}" ]] || {
            echo "Unknown migration history entry: $history_name" >&2
            return 1
        }
    done <<<"$history_names"

    local selected_gap=0
    while IFS='|' read -r scope feature base_included relative_path verifier; do
        [[ -z "$scope" || "$scope" == \#* ]] && continue
        local file="$MIGRATION_DIR/$relative_path" name="${scope}:$(basename "$relative_path")"
        local expected recorded
        [[ -r "$file" ]] || { echo "Applied migration file is missing: $file" >&2; return 1; }
        expected=$(sha256sum "$file" | awk '{print $1}')
        recorded=$(db_query "SELECT checksum FROM schema_migrations
          WHERE migration_name='$(sql_escape "$name")' AND status='APPLIED'")
        if [[ -n "$recorded" && "$recorded" != "$expected" ]]; then
            echo "Checksum mismatch for applied migration $name" >&2
            return 1
        fi
        if selected "$scope" "$feature" && [[ "$base_included" != 1 ]]; then
            if [[ -z "$recorded" ]]; then
                selected_gap=1
            elif [[ "$selected_gap" == 1 ]]; then
                echo "Applied migration $name follows a missing selected migration; reconcile history manually" >&2
                return 1
            fi
        fi
        if [[ "$base_included" == 1 && -z "$recorded" ]]; then
            echo "Verified base-included migration is missing from history: $name" >&2
            return 1
        fi
    done <"$MANIFEST"
}

verify_migration() {
    case "$1" in
        base) verify_latest_baseline ;;
        client_id_columns)
            [[ $(db_query "SELECT COUNT(*) FROM information_schema.columns
              WHERE table_schema='$(sql_escape "$DB_NAME")' AND column_name='client_id'
                AND table_name IN ('aps','nodes','permanent_users')") == 3 ]]
            ;;
        sharding_columns)
            [[ $(db_query "SELECT COUNT(*) FROM information_schema.columns
              WHERE table_schema='$(sql_escape "$DB_NAME")' AND column_name='group_id'
                AND table_name IN ('radacct','radacct_history','user_stats')") == 3 ]]
            ;;
        sharding_triggers)
            [[ $(db_query "SELECT COUNT(*) FROM information_schema.triggers
              WHERE trigger_schema='$(sql_escape "$DB_NAME")'
                AND trigger_name IN ('manage_user_stats_after_insert','manage_user_stats_after_update')") == 2 ]]
            ;;
        radstats)
            [[ $(db_query "SELECT COUNT(*) FROM information_schema.tables
              WHERE table_schema='$(sql_escape "$DB_NAME")' AND table_name='radstats'") == 1 ]]
            ;;
        radacct_triggers)
            [[ $(db_query "SELECT COUNT(*) FROM information_schema.triggers
              WHERE trigger_schema='$(sql_escape "$DB_NAME")'
                AND trigger_name IN ('manage_user_stats_after_insert','manage_user_stats_after_update')") == 2 ]] &&
            [[ $(db_query "SELECT COUNT(DISTINCT index_name) FROM information_schema.statistics
              WHERE table_schema='$(sql_escape "$DB_NAME")' AND table_name='user_stats'
                AND index_name IN ('idx_radacct_id','idx_radacct_timestamp')") == 2 ]]
            ;;
        indexes_and_netstats)
            [[ $(db_query "SELECT COUNT(*) FROM information_schema.columns
              WHERE table_schema='$(sql_escape "$DB_NAME")' AND column_name='last_contact'
                AND table_name IN ('permanent_users','vouchers','devices')") == 3 ]] &&
            [[ $(db_query "SELECT COUNT(*) FROM information_schema.columns
              WHERE table_schema='$(sql_escape "$DB_NAME")' AND column_name='collect_network_stats'
                AND table_name IN ('ap_profile_exits','mesh_exits')") == 2 ]] &&
            [[ $(db_query "SELECT COUNT(DISTINCT CONCAT(table_name,':',index_name))
              FROM information_schema.statistics WHERE table_schema='$(sql_escape "$DB_NAME")'
                AND (table_name,index_name) IN (('permanent_users','idx_username'),('vouchers','idx_name'),('devices','idx_name'))") == 3 ]]
            ;;
        admin_state)
            [[ $(db_query "SELECT COUNT(*) FROM information_schema.columns
              WHERE table_schema='$(sql_escape "$DB_NAME")' AND column_name='admin_state'
                AND table_name IN ('aps','ap_profile_exits','nodes','mesh_exits','permanent_users')") == 5 ]]
            ;;
        wireguard)
            [[ $(db_query "SELECT COUNT(*) FROM information_schema.tables
              WHERE table_schema='$(sql_escape "$DB_NAME")'
                AND table_name IN ('wireguard_servers','wireguard_instances','wireguard_peers')") == 3 ]]
            ;;
        freeradius_stats)
            [[ $(db_query "SELECT COUNT(*) FROM information_schema.tables
              WHERE table_schema='$(sql_escape "$DB_NAME")'
                AND table_name IN ('freeradius_instances','freeradius_stats')") == 2 ]]
            ;;
        vpn_connections)
            [[ $(db_query "SELECT COUNT(*) FROM information_schema.tables
              WHERE table_schema='$(sql_escape "$DB_NAME")'
                AND table_name IN ('ap_vpn_connections','node_vpn_connections')") == 2 ]]
            ;;
        iperf_tests)
            [[ $(db_query "SELECT COUNT(*) FROM information_schema.tables
              WHERE table_schema='$(sql_escape "$DB_NAME")' AND table_name='iperf_tests'") == 1 ]]
            ;;
        permanent_user_mac)
            [[ $(db_query "SELECT COUNT(*) FROM information_schema.columns
              WHERE table_schema='$(sql_escape "$DB_NAME")' AND table_name='permanent_users'
                AND column_name='mac_address'") == 1 ]]
            ;;
        topup_enhancements)
            [[ $(db_query "SELECT COUNT(*) FROM information_schema.columns
              WHERE table_schema='$(sql_escape "$DB_NAME")' AND table_name='top_up_transactions'
                AND column_name IN ('applied_days','expired_gap_days')") == 2 ]]
            ;;
        import_failures)
            [[ $(db_query "SELECT COUNT(*) FROM information_schema.tables
              WHERE table_schema='$(sql_escape "$DB_NAME")' AND table_name='import_failures'") == 1 ]]
            ;;
        hardware_lans)
            [[ $(db_query "SELECT COUNT(*) FROM information_schema.columns
              WHERE table_schema='$(sql_escape "$DB_NAME")' AND table_name='hardwares'
                AND column_name IN ('lan_2','lan_3','lan_4','wan')") == 4 ]]
            ;;
        mdu_ppsk_lifecycle)
            [[ $(db_query "SELECT COUNT(*) FROM information_schema.tables
              WHERE table_schema='$(sql_escape "$DB_NAME")'
                AND table_name IN ('mdu_service_clients','mdu_occupancy_fences','mdu_credentials','mdu_ppsk_operations','mdu_revocation_operations','mdu_revocation_targets')") == 6 ]]
            ;;
        *) echo "Unknown migration verifier: $1" >&2; return 1 ;;
    esac
}

selected() {
    case "$1" in
        required) return 0 ;;
        optional) [[ "$OPTIONAL_FEATURES" == *",$2,"* ]] ;;
        sharding) [[ "$ENABLE_SHARDING" == true ]] ;;
        *) return 1 ;;
    esac
}

apply_pending_migrations() {
    while IFS='|' read -r scope feature base_included relative_path verifier; do
        [[ -z "$scope" || "$scope" == \#* || "$base_included" == 1 ]] && continue
        selected "$scope" "$feature" || continue
        local file="$MIGRATION_DIR/$relative_path" name="${scope}:$(basename "$relative_path")"
        local checksum recorded
        checksum=$(sha256sum "$file" | awk '{print $1}')
        recorded=$(db_query "SELECT status FROM schema_migrations
          WHERE migration_name='$(sql_escape "$name")'")
        if [[ "$recorded" == APPLIED ]]; then
            if verify_migration "$verifier"; then
                continue
            fi
            if [[ "$verifier" != indexes_and_netstats ]]; then
                echo "Applied migration $name no longer satisfies its verifier" >&2
                return 1
            fi
            # Reconcile only after successful database reads confirm
            # the known missing effects of the former base classification.
            local last_contact_count netstats_count index_count

            last_contact_count=$(db_query "SELECT COUNT(*) FROM information_schema.columns
              WHERE table_schema='$(sql_escape "$DB_NAME")'
                AND column_name='last_contact'
                AND table_name IN ('permanent_users','vouchers','devices')") || return 1

            netstats_count=$(db_query "SELECT COUNT(*) FROM information_schema.columns
              WHERE table_schema='$(sql_escape "$DB_NAME")'
                AND column_name='collect_network_stats'
                AND table_name IN ('ap_profile_exits','mesh_exits')") || return 1

            index_count=$(db_query "SELECT COUNT(DISTINCT CONCAT(table_name,':',index_name))
              FROM information_schema.statistics
              WHERE table_schema='$(sql_escape "$DB_NAME")'
                AND (table_name,index_name) IN
                (('permanent_users','idx_username'),('vouchers','idx_name'),('devices','idx_name'))") || return 1

            if [[ ! "$last_contact_count" =~ ^[0-2]$ ||
                  "$netstats_count" != 2 ||
                  "$index_count" != 3 ]]; then
                echo "Unexpected schema state for $name; manual reconciliation required" >&2
                return 1
            fi

            echo "Reconciling previously misclassified base migration $name after confirmed missing last_contact columns"
            lock_execute "UPDATE schema_migrations SET status='APPLYING',applied_at=NULL,
              error_message='reconciling verified missing effects from former base classification'
              WHERE migration_name='$(sql_escape "$name")' AND status='APPLIED'"
            recorded=APPLYING
        fi
        [[ -z "$recorded" || "$recorded" == APPLYING ]] || { echo "Unsafe migration state for $name: $recorded" >&2; return 1; }
        echo "Applying migration $name"
        [[ "$recorded" == APPLYING ]] || history_insert_applying "$name" "$checksum"
        if ! lock_execute_file "$file"; then
            echo "Migration $name remains APPLYING because SQL outcome or lock ownership is uncertain" >&2
            return 1
        fi
        if ! verify_migration "$verifier"; then
            history_mark_failed "$name" 'post-execution verification failed; manual recovery required'
            return 1
        fi
        history_mark_applied "$name"
    done <"$MANIFEST"
}

[[ -r "$MANIFEST" && -r "$BASE_SCHEMA" ]] || { echo "Migration manifest/base schema missing" >&2; exit 1; }
actual_input_sha256=$(cd "$MIGRATION_DIR" && find . -type f -print0 | sort -z | xargs -0 sha256sum | sha256sum | awk '{print $1}')
[[ "$actual_input_sha256" == "$EXPECTED_INPUT_SHA256" ]] || {
    echo "Migration input fingerprint mismatch; recreate rdprepare with current inputs" >&2
    exit 1
}
wait_for_database
acquire_lock
assert_lock_owned
history_was_present=$("${mysql_cmd[@]}" information_schema -e "SELECT COUNT(*) FROM tables
  WHERE table_schema='$(sql_escape "$DB_NAME")' AND table_name='schema_migrations'")
existing_tables=$("${mysql_cmd[@]}" information_schema -e "SELECT COUNT(*) FROM tables
  WHERE table_schema='$(sql_escape "$DB_NAME")' AND table_name <> 'schema_migrations'")
if [[ "$existing_tables" == 0 ]]; then
    mysql_tzinfo_to_sql /usr/share/zoneinfo | "${mysql_cmd[@]}" mysql
    create_history_table
    initialize_fresh_database
elif [[ "$history_was_present" == 0 ]]; then
    baseline_legacy_database
    exit 1
fi
verify_base_schema
validate_history
apply_pending_migrations
verify_latest_baseline
assert_lock_owned
echo "RadiusDesk database preparation completed successfully"
