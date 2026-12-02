# RdCore (Docker Setup)

This repository provides a Docker-based setup for:
- RadiusDesk UI/API (CakePHP 4 + ExtJS)
- FreeRADIUS 3.x
- MariaDB

## System Requirements
- Host OS: Ubuntu 24.04 (tested)
- Docker Engine + Docker Compose installed
- Port `80` available on your host

## First-Time Setup (Bootstrap DB + Start Containers)
```bash
git clone https://github.com/routerarchitects/rdcore.git
cd rdcore
git checkout cake4

cd docker
# Set a unique RADIUSDESK_DB_ROOT_PASSWORD and review the application-password limitation below.
sudo ./local_build.sh
```

Open the UI:
```text
http://<your-host-ip>/
```

## After Code Changes (Fast Dev Loop)

You do **not** need to re-run `local_build.sh` for normal changes.

Rebuild and recreate only the `radiusdesk` container:
```bash
cd docker
./compose.sh build radiusdesk
./compose.sh up -d --force-recreate radiusdesk
```

## Useful Commands
```bash
cd docker
./compose.sh ps
./compose.sh logs -f radiusdesk
./compose.sh logs -f rdmariadb
```

## Resetting The Database (Optional)

Only do this if you intentionally want a fresh DB.

1. Stop containers: `cd docker && ./compose.sh down`
2. Remove the Compose-managed `rd_data` named volume with
   `./compose.sh down --volumes`. Confirm the resolved name first with
   `docker volume ls` (normally `<compose-project>_rd_data`).
3. Run `cd docker && sudo ./local_build.sh` again

**Warning:** removing `rd_data` permanently destroys all RadiusDesk database
records, credentials, configuration and migration history. `RADIUSDESK_VOLUME`
contains bootstrap/configuration files; deleting it does not reset MariaDB data.

Database preparation state is stored in `rd.schema_migrations`, not in the
container filesystem. The one-shot `rdprepare` service holds a MariaDB advisory
lock, verifies checksums and records `APPLYING`, `APPLIED` or `FAILED`. The main
application is stopped during upgrades and starts only after preparation succeeds.

`rd.sql` is imported only for a verified empty database because it contains
destructive `DROP TABLE` statements. A populated database without a ledger is
never modified automatically: back it up, inventory the actual schema and applied
migrations, then add verified ledger rows with the exact shipped checksums. Failed
or abandoned `APPLYING` rows require manual schema verification and reconciliation;
never delete a production volume merely to clear a migration failure.

Required migrations follow `docker/migrations.manifest`. Set
`RADIUSDESK_OPTIONAL_FEATURES` to a comma-separated allowlist for optional features;
set `RADIUSDESK_ENABLE_SHARDING=true` only for an intentional ordered sharding
upgrade. Changing MariaDB environment variables does not rotate credentials in an
existing volume. PHP/FreeRADIUS still contain legacy database credential assumptions
outside this migration-recovery change; align deployed credentials with the current
image and complete a separate credential-refactoring/rotation review before production.

Use `docker/compose.sh` for supported Compose operations (`up`, `restart`,
`build`, `logs`, `ps`, `down` and recreation). It derives the fingerprint from
the staged migration inputs for every command, so routine operations remain
usable while a changed migration set forces a new `rdprepare` configuration.
Run `local_build.sh` whenever repository migration inputs change so the staged
read-only inputs and fingerprint are updated before application startup.

