# PostgreSQL reference and migration readiness

[Table directory](database/README.md) · [Relationships](database/relationships.md) · [Functions](database/functions.md) · [Triggers](database/triggers.md) · [Indexes](database/indexes.md)

## Refreshing the reference

Use an isolated PostgreSQL installation containing the full migration history for the current checkout. Confirm the configured connection and run `php artisan migrate:status` first. The command refuses to generate pages when any migration file is pending. The database user needs catalog access and permission to read the migration ledger. The generator reads migration names for this preflight and gathers metadata in a repeatable-read, read-only transaction. It exports no table rows.

```sh
php artisan schema:reference
php artisan schema:reference --table=recipes
php artisan schema:reference --check
```

The first command regenerates Markdown under `documentation/database`. The second updates only one table page. Use the full command after changing relationships or other shared objects. The last command exits unsuccessfully for missing, changed or obsolete table pages and changed or missing aggregate pages. It never writes the reference. Review obsolete files separately after a rename. The generator never removes them.

For CI, provision a clean, fully migrated PostgreSQL instance and run the check before tests create additional objects. Keep the PostgreSQL major version and extension versions consistent. The generator normalizes the two PostgreSQL renderings of literal varchar array casts in checks and partial indexes. Other equivalent expressions may still render differently after a restore. Review the diff before accepting new output. SQL definitions, defaults and comments are visible in generated files, so keep secrets out of schema metadata.

The reference covers public tables with lowercase snake_case names. Diagrams collapse multiple links to the same target into a single arrow. The list below each diagram retains individual foreign keys. PostgreSQL supplies exact constraints and index definitions. Trigger mode appears alongside each trigger. Extension-owned functions and internal triggers are excluded. Application relationships without a database foreign key are outside the diagrams.

## Phase 4 migration archive

The active directory contains the [initializer](../database/migrations/2026_12_13_200000_initialize_schema_reference_data.php) and is the destination for future migrations. All 78 historical PHP files moved byte-for-byte to [database/migration-history](../database/migration-history). Ship that directory and its [manifest](../database/migration-history/SHA256SUMS) with every release. Keep it outside formatting and automated refactoring passes. It preserves the three existing function fixes and the eight December migrations that were untracked during review.

Use ordinary `php artisan migrate:status` and `php artisan migrate` without path overrides. [BaselineMigrator](../app/Support/BaselineMigrator.php) extends Laravel's path discovery for the selected connection. It compares recorded migration names against the manifest on each call.

| Recorded history | Default migration discovery |
|---|---|
| New database | Laravel loads the SQL baseline, then discovers active files. |
| First 60 archived migrations | Verify archive names and checksums, then run the remaining 18 files and the initializer. |
| All 78 archived migrations | Discover only active migrations and other registered package paths. Historical records remain in the database. |
| Gap in the archived sequence or unrelated ledger with no baseline entries | Stop for investigation. Compare the database and release history before proceeding. |

For a read-only historical listing on a fully upgraded database, run `php artisan migrate:status --path=database/migration-history`. Explicit path arguments bypass normal discovery. The initializer refuses to run with missing historical entries. To verify the archive independently, run `(cd database/migration-history && sha256sum --check SHA256SUMS)`. Do not remove the archive or its manifest while older installations, the reference generator or historical tests depend on it.

The isolated rehearsal covered a fresh database and upgrades from 60 and 78. All three produced the same 117 reference pages. The local application and test databases each reported 19 pending migrations with read-only connections. Neither was upgraded. Preserve the archive in the release commit along with the active files, SQL, provider registration and tests. Verify the release artifact on a clean checkout before deploying externally.

## Phase 3 installation and deployment

The [PostgreSQL baseline](../database/schema/pgsql-schema.sql) contains the schema and migration ledger through `2026_12_13_180536_create_cooking_record_photos_table`. It includes no application rows. The [next migration](../database/migrations/2026_12_13_200000_initialize_schema_reference_data.php) runs automatically. On an empty installation it initializes roles and grants, the free plan, the monitor setting, the variation audit start time and the configured analytics retention boundary. Laravel runs this migration in a PostgreSQL transaction, so it can be retried after a failure. It skips initialization when any of the checked reference or user tables already contains data. Partially populated installations require separate review.

- **New installation or disposable test database** — Use an empty, dedicated database and a role with schema creation privileges. Install a patched PostgreSQL client supporting `\restrict` and `\unrestrict` on the Artisan host. Check `psql --version` and ensure the PHP CLI can launch it. Configure the Laravel PostgreSQL connection to the same database, host, port and role that psql will use. Preinstall `pg_trgm` and `unaccent` in `public` or permit the role to install them. Run `php artisan migrate`, then `php artisan schema:reference --check`. Use the usual seeders when starter content is wanted.
- **Existing installation** — Verify the backup, actual target and migration status before deployment. An empty or missing migration ledger on a populated database is a stop condition. Laravel uses the ledger to select the installation path. With history present, deploy with the existing incremental process. Never import the baseline over an existing installation. The local databases originally at 60 now have 19 pending files.
- **Future releases** — Add ordinary timestamped migrations after the initializer. Update the Markdown reference on a fully migrated isolated database and run the drift check. Keep the SQL baseline pinned at migration 78. A new dump taken after the initializer would record it as applied without its data, skipping mandatory initialization on new installations.
- **Failure handling** — The baseline sets psql to stop on errors and commits the schema and ledger together. Laravel prepares the migration repository separately. Check the target and ledger after a failed deployment. If only initialization failed, correct the cause and retry the incremental migration before serving requests.

### Reproducing the pinned baseline

Use a private empty PostgreSQL database with no extra schemas, and the verified migration archive. Confirm the connection and directory contents first. The explicit absent schema path bypasses Laravel's automatic baseline load for this rehearsal. The following commands assume an absolute path in `WORK` to a private work directory. Keep generated candidates outside the application until reviewed.

```sh
php artisan migrate --path=database/migration-history --schema-path="$WORK/absent.sql"
php artisan schema:dump --database=pgsql --path="$WORK/raw.sql"
php scripts/prepare-pgsql-baseline.php "$WORK/raw.sql" > "$WORK/candidate.sql"
```

The [preparation script](../scripts/prepare-pgsql-baseline.php) checks the expected ledger and function count, wraps the SQL in a transaction, enables error stopping, uses compatible function replacement for surviving functions, and omits extension comments that require extension ownership. Review the trusted dump manually too. PostgreSQL generates random psql restriction tokens. Compare restored objects rather than relying solely on file hashes. Do not load the raw dump as the application baseline.

### Phase 3 verification

A fresh installation, a simulated 60-to-79 upgrade and an installation with the three previously conflicting functions and both extensions matched all 117 reference pages. The fresh installation had 141 permissions, four roles and 186 grants matching the historical role-to-permission pairs. Repeating migration found nothing pending. Development seeders created six recipes and 760 ingredients. An independent 78-to-79 upgrade preserved the digest of all non-ledger rows. Injecting an error immediately before commit in a temporary SQL stream left zero public tables. The targeted test run passed 11 tests with 40 assertions. These checks used private PostgreSQL 16.15 clusters. External deployments and production data remain unverified.

## Historical migration validation on 2026-12-13

The reference was built with PostgreSQL 16.15 and the [listed extensions](database/extensions.md). The project documents PostgreSQL 14 or newer. Only 16.15 was exercised here. Use compatible PostgreSQL client tools and ensure the deployment role can use pg_trgm and unaccent. The search migration can skip unavailable extensions, which would produce a different reference.

| Verification | Result |
|---|---|
| Clean installation on a private socket with no TCP listener | 78 migrations completed |
| Simulated upgrade | Applied the first 60 files, created the three conflicting functions and applied the remaining 18 |
| Schema comparison | Both paths produced identical schema-only PostgreSQL output after excluding random client restriction tokens |
| Documentation comparison | All 117 pages matched across both paths |
| Full custom-format archive restored into an empty database | All table rows and sequence values matched |
| Second archive and restore | Rows and sequence values matched again. The schema text stabilized after PostgreSQL rewrote array casts in some checks on the first restore |

The clean installation had 111 public tables including the migration ledger, 198 foreign keys, 318 indexes, 22 application functions and 50 non-internal triggers. The aggregate SHA-256 of the sorted migration file checksum manifest was `39cfc8b44e175b3ca326391653a5b035376502de01e4c7ce18dc01554877c9ee`. Reproduce it from the repository root with `sed 's|  |  database/migrations/|' database/migration-history/SHA256SUMS | sha256sum` in a shell with bytewise filename ordering.

### Function recreation

The local log recorded SQLSTATE 42723 for `recipe_step_group_translation_guard()`. Both existing local databases had that function, `cooking_sessions_identity_guard()` and `prevent_meal_plan_share_snapshot_mutation()` despite their migrations being pending. The working tree already uses compatible `CREATE OR REPLACE FUNCTION` definitions in the three migrations. The upgrade rehearsal installed the final versions of those functions before replaying the pending migrations. It tested duplicate signatures, not arbitrary incompatible definitions or pre-existing triggers. The final meal-plan sharing function must retain the later source-detachment change.

### Release checks still required

- Local application and test databases were last observed at 60 applied migrations, ending at `2026_11_07_151000_index_private_snapshots_on_insert`. The original 18 pending files remain untouched. Phase 3 adds one more incremental migration. Six additional schemas were detected in the test database. Keep test-only schemas out of any future release baseline.
- Include the three existing function changes and eight untracked December migrations in release review. Verify their supporting application changes are present too. A clean checkout of the current commit alone cannot reproduce this reference.
- GitHub returned no configured environments or recorded deployments for this repository. No staging, production or other developer database connections were available. Obtain the actual migration ledger and PostgreSQL versions from each maintained installation. Compare migration names and definitions, since batch counts alone cannot reveal drift.
- Exercise the upgrade on a protected copy of representative data. This rehearsal used migration-created records only. Review business guards, permission grants, plan defaults, revision settings and analytics initialization. Preserve tests that replay historical migrations or load individual files until their replacements are validated.
- Continue deploying ordinary incremental migrations. All historical files remain available in the archive alongside the non-pruned baseline.

## Backup and recovery rehearsal

Use an approved encrypted backup location outside the repository. Confirm host, port, database, role and server version before starting. The examples use libpq service names configured separately. The restore destination must be a newly provisioned empty database on an isolated server with required roles and extensions available.

```sh
umask 077
pg_dump --format=custom --file="$ARCHIVE" --dbname="service=source"
sha256sum "$ARCHIVE" > "$ARCHIVE.sha256"
sha256sum --check "$ARCHIVE.sha256"
pg_restore --list "$ARCHIVE"
pg_restore --exit-on-error --single-transaction --dbname="service=isolated_restore" "$ARCHIVE"
```

Choose a new archive path for each run. Retain the checksum separately. Cluster roles and tablespaces require separate provisioning. Compare ordered row digests per table, sequence state, migration ledger, object definitions, extension versions, grants, trigger modes and application behavior. Compare against a consistent source snapshot if live writes continue. Keep the original database intact during verification. The rehearsal covered isolated migration data only. Actual environment backups and recovery sign-off remain deployment tasks.
