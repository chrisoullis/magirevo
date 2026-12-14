# The Sunday Table release checkpoint — 13 December 2026

## 0. Baseline complete

Reviewed PRODUCTION_READINESS.md and HEAD 7c84372. The initial expanded Git inventory had 40 modifications, 72 deletions (70 migration moves and two prior document deletions) and 307 untracked files. Preserve the existing schema, initializer, custom migrator, 78 archived files (all checksums matched), generated reference, analytics, editorial, newsletter, password reset and cooking changes. Keep local SQL sessions outside releases. No branch or index changes.

PostgreSQL 16 runs on a private Unix socket only, port 55467. Verified the_sunday_table_test and system databases only, no application data, dedicated non-superuser sunday_ci without database creation rights. Use an isolated source copy without application .env, credentials or uploads, array mail and live newsletter disabled. PHPUnit cache excluded. No tests or dependency changes in stage 0. Only this checkpoint added. No approval pending.

- [x] 0 Inventory and isolation
- [ ] 1 Patch locks and audit again (next)
- [ ] 2 Cooking history and community
- [ ] 3 Publishing and privacy
- [ ] 4 Database rehearsal and full suite
- [ ] 5 Release manifest
- [ ] 6 Configuration and operations
- [ ] 7 Final tests and independent decisions
