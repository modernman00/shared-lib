---
name: sovereign-deploy-rsync
description: Controlled deployment and cross-app propagation runbook covering .rsync-filter protection, mandatory --dry-run assertions, MySQL SHOW COLUMNS parity, zero symlinks, and preflight.sh verification.
---

# Sovereign Deployment & Cross-App Sync Runbook

Use this skill when deploying an app, syncing `shared-lib` / `shared-js-lib` across the 8 apps, or diagnosing "works locally, fails in production" bugs.

## 1. Pre-Flight Schema Parity (Trap D)

Before editing PHP code for environment discrepancies, verify MySQL schema parity between local and production:

```sql
SHOW COLUMNS FROM <table>;
```

Confirm column types, `NULL` constraints, and `DEFAULT` values match before touching application logic.

## 2. Zero Symlinks & Package Propagation

- **Never** create symlinks in production or inside `vendor/` / `node_modules/`.
- Use `bash /Users/waleolaogun/Sites/shared-lib/scripts/sync_all_apps_no_symlinks.sh` (or Composer / npm versioned updates) to propagate shared changes across `PartyPlatform`, `FamilyPlatform`, `iDecide`, `iAccount`, `TenantScore`, `ExecMind`, `LoanEasyFinance`, and `BCP`.

## 3. Controlled Deletion (`rsync --delete-excluded`, Trap E)

1. Verify `.rsync-filter` protects persistent runtime directories:
   - `/public/uploads/***`
   - `/storage/***`
   - `.env`
2. Always run a `--dry-run` assertion **first** and inspect every line marked `deleting`:
   ```bash
   rsync -av --dry-run --delete-excluded --filter='merge .rsync-filter' ./ user@host:/path/
   ```
3. Only execute live `rsync` after `--dry-run` confirms zero persistent assets or uploads are targeted for deletion.

## 4. Release Verification Gate

Run `bash scripts/preflight.sh` (single-flight — never concurrently with another gate or Playwright run) and confirm Exit Code `0` before marking any release complete.
