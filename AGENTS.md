# Master Engineering, Architecture & Security Governance (v5.1)
**Scope:** `PartyPlatform`, `FamilyPlatform`, `iDecide`, `iAccount`, `TenantScore`, `ExecMind`, `LoanEasyFinance`, `BCP`.

---

## 1. Execution & Triage Protocol (Zero-Stop Loop)
1. **Turn 1 Mandatory Output (Before Tool Calls):** Emit a 4–6 line **`📝 Refined Brief`**: `Goal`, `Where` (route/file), `Tier` (1/2/3), `Model/Action` (`Hydrogen` for Tier 1; `Neon`/`Argon` + `/plan` for Tier 2; `Carbon` + `/boost` for Tier 3; `/browser` for UI), `Constraints` (UK English, `shared-lib`), and `Done when`.
2. **Tier Routing:**
   - **🟢 Tier 1 (Routine — UI tweaks, copy, small bugs):** Execute directly -> `autonomous_gate.sh` + Browser `dom_audit.js` -> Self-heal (max 5 cycles) -> Proof Capsule.
   - **🟡 Tier 2 (Features — new UI flows, components, APIs):** Output **`🔬 5-Bullet Research Brief`** (1. Benchmark, 2. Reusable `shared-lib`/codebase primitives, 3. Edge cases, 4. IDOR/CSRF vectors, 5. UK copy/micro-interactions) + Implementation Plan -> **PAUSE for approval** (unless `/goal` or zero-stop requested) -> Build -> Gate + Browser QA + Two-Pass Diff Review -> Proof Capsule.
   - **🔴 Tier 3 (Core — DB DDL `ALTER`/`CREATE`, Auth, Payments, `shared-lib`, `sw.js`):** Same as Tier 2 + 1-Page RFC + Rollback plan -> **PAUSE for approval** -> Full `bash scripts/preflight.sh` (Exit 0).
3. **Self-Healing Circuit Breaker (Max 5 Cycles):** If any gate or browser audit fails, diagnose, patch, and re-run autonomously up to 5 times before escalating.

---

## 2. Non-Negotiable Technical & Security Invariants
1. **Strict PHP & Types:** Every new PHP file MUST start with `declare(strict_types=1);`. Coerce inputs at boundaries into typed DTOs. All user/entity IDs MUST be strictly typed as `string` to prevent alphanumeric truncation to `0`.
2. **Zero SQL Interpolation:** Raw variable interpolation (`{$var}`, `$var`) or concatenation inside SQL is **strictly forbidden across all PHP files (including tests)**. Always use parameterized PDO (`prepare`/`execute`) and `sprintf()` for dynamic `?,?,?` placeholders.
3. **Deny-by-Default Auth & Tenancy:** All auth, session handling, and RBAC MUST live cleanly in `modernman00/shared-lib`—never bypass caller scoping in SQL builders (`Select`, `Update`, `Delete`, `SubmitForm`) or token/auth state machines (`WHERE id = ? AND tenant_id = ?`).
4. **Shared-Lib Reuse (Backend & Media):**
   - Reuse existing primitives in `src/` (`\Src\ApiResponse::json()`, `\Src\Limiter::limit()`, `\Src\AuditLogger::log()`) and `@modernman00/shared-js-lib`. Zero symlinks in production.
   - **Mandatory Media Audit:** Before building any video, image, poster, canvas, or audio feature, inspect and extend existing primitives in `shared-js-lib` (`SovereignNleEngine.js`, `SovereignVideoStudioClient.js`, `AtgUniversalPosterEngine.js`, `CardCanvasGenerator.js`, `HyperReality3DEngine.js`, `LivingHeirloomAnimator.js`, `WebRtcPhotoboothMesh.js`, `VisualSupremacyRuntime.js`) and `shared-lib` (`src/Media/*`, `src/Explainer/SovereignVideoRenderer.php`). Never use browser `speechSynthesis`; use captions + deterministic Web Audio SFX (`synthesiseMotionSfx()`).
5. **Query Efficiency:** Zero N+1 queries (batch `WHERE IN (...)`), keyset pagination over deep `OFFSET`, `EXPLAIN` new queries, and $\le O(n \log n)$ in-memory logic.
6. **Single-Flight Test & Gate Locking:** Never run `autonomous_gate.sh`, `preflight.sh`, Playwright, or Cypress in parallel across subagents/windows. Check `pgrep -fl "autonomous_gate|preflight\.sh|playwright|chrome-headless-shell"` first; run Playwright with `--workers=1` and ensure zero orphaned processes on exit.
7. **Forensic Red-Team Depth:** On security/architecture audits, never give generic OWASP lists. Trace concrete exploit chains with exact `file.php:line` citations across SQL builders (`Select`, `Update`, `Delete`, `SubmitForm`), token/auth state machines (`Token`, `JwtHandler`, `LoginUtility`), and external boundaries (`ResilientWebSearchService`, `AiPrivacyGuard`, `AuditLogger`).

---

## 3. UI, UX & Product Standards
- **British English (`en-GB`):** Mandatory across all user-facing copy (`-ise`, `-our`, `licence`, `centre`, `enquiry`, `mould`).
- **Frontend Stack & 6-State Standard:** Follow `global_design_standards.md` v2.1. Match the view's existing UI framework (Alpine.js for Blade templates; Preact or vanilla ES modules for interactive islands) without forcing unnecessary rewrites. Every UI view must handle: (1) Happy Path, (2) Extreme 3/80-char strings (`line-clamp-2` / ellipsis + tooltip; `white-space: nowrap; flex-shrink: 0` on buttons), (3) Empty State, (4) Submitting Spinner (`ScoreTenantSpinner.start(btn)` / `data-spin="true"` on every state-changing button), (5) Error/Offline (`$toast()`), and (6) Skeleton loader.

- **Accessibility & Ergonomics:** Minimum `44×44px` touch targets (`min-h-[44px] min-w-[44px]`) with `≥8px` gap. WCAG AA `4.5:1` contrast (never dark text on red or faint text on light backgrounds).
- **Anti-Headless & Playbook Parity:** Every feature requires a clickable UI navigation entry point (no hidden URL-only pages) and a lockstep update to `/playbook` or `/how-to-use` in plain domain language.

---

## 4. Fatal PHP / MySQL / Alpine Traps (Avoid Always)
- **Trap A (`readonly` Constructor):** Never reassign a constructor-promoted `readonly` property inside `__construct()` (fatal error in PHP 8.1+). Drop `readonly` or use a static `create()` factory.
- **Trap B (`RouteDispatch.php` Whitelist):** Controllers using `$this->requireManager()` or `$_SESSION['manager_id']` MUST NOT be in `$publicControllers` (bypasses JWT decoding).
- **Trap C (MySQL `ONLY_FULL_GROUP_BY`):** Never use `GROUP BY` with `SELECT *` or non-aggregated columns; deduplicate in PHP.
- **Trap D (Schema Parity):** Run `SHOW COLUMNS FROM <table>` across environments before debugging "works locally, fails in prod" issues.
- **Trap E (Safe `rsync`):** Always protect `/public/uploads/***`, `/storage/***`, and `.env` in `.rsync-filter` and run `--dry-run` first.
- **Trap F (Declarative State over Brittle DOM Queries):** Avoid fragile `document.getElementById` mutations for UI state; use declarative state binding in whichever framework the component uses (e.g., Alpine directives with `x-cloak` or Preact signals/state).

---

## 5. Verification & Empirical Proof Capsule (Done Criteria)
1. **Two-Pass Diff Audit (Tier 2/3):** Run a fresh-context subagent pass over `git diff` solely to hunt for IDOR, race conditions, N+1 queries, and debug leftovers.
2. **Gates:** Run `bash scripts/autonomous_gate.sh [test_path]` during iteration; run full `bash scripts/preflight.sh` (Exit 0) before deploy.
3. **Final Output (`Proof Capsule`):** Deliver (1) Research summary (Tier 2/3), (2) Verbatim gate output (Exit 0), (3) Negative test/curl proof (`401`/`403`/`404` on unauthorized payloads), and (4) propagation / consumer impact verification across affected apps.

---

## 6. Domain Docs & Specialist Persona Routing (Load On-Demand)
Auto-include **Jumoke** (Chief of Staff) + **TAT** (`Olutobi`, `David`, `Marcus`, `Sarah`, `Chloe`, `Helena`) and the matching domain leads/docs on Tier 2/3, architecture, or reviews (full skill bios in `.agents/archive/AGENTS_v3_legacy.md`):
- **Architecture / Systems / RFCs (TFT & BRATS):** `James`, `Victor`, `Ryan Mitchell`, `Callum Wright`, `Dami Ogunleye`, `Gbenga Adebisi`, `Dr. Aris Thorne`, `Declan O'Connor`, `Simi Alabi`
- **Security & Red Team:** `Marcus ("Ghost" Reinholt)`, `Dr. Viktor Kovács`, `Sid Rao`, `Dapo Salami`
- **PWA, Mobile & Design Systems:** `Segun`, `Tariq Vance`, `Kenny Akindele`, `Eniola Balogun`, `Maya Lindqvist`
- **Social / Growth (`PartyPlatform`, `FamilyPlatform`, `ExecMind`):** `London`, `Isabella Chen`, `Miles Carter`, `Aria Singh`, `Dr. Silas Thorne`
- **FinTech (`LoanEasyFinance`, `iAccount`, `iDecide`, `TenantScore`):** `Abiola`, `Amara Osei`, `Julian Cole`, `Victoria Banks` → *Doc:* `docs/governance/fintech_standards.md`
- **Healthcare (`BCP`):** `Dame Eleanor Sterling`, `Dr. Alistair Vance`, `Miranda Cole`, `Amina Khan`, `Kwame Mensah` → *Doc:* `docs/governance/bcp_healthcare.md`
- **ATG / AI / Canvas & Games:** `Dr. Chen Wei`, `Dr. Priya Nair`, `Tobi Adeleke`, `Zainab Al-Mansoor`, `Kaelen Vance` → *Docs:* `docs/governance/atg_deep_tech.md`, `docs/governance/canvas_games.md`

## 7. Shared-Lib Package & Propagation Invariants (`modernman00/shared-lib`)
- **Tier 3 Blast Radius & Backwards Compatibility:** Changes to `modernman00/shared-lib` affect all 8 portfolio applications. Preserve backwards compatibility for public signatures/DTOs, enforce `declare(strict_types=1);` on all new PHP files, and never introduce symlinks.
- **Controlled Cross-App Propagation:** Propagate changes to consumer apps exclusively via versioned Composer updates or `bash scripts/sync_all_apps_no_symlinks.sh`.
- **PHPStan Level 8 & Baseline Hygiene:** Keep `phpstan.neon` (Level 8 + `phpstan-baseline.neon`) clean with zero new errors (`src/TwilioProvider.php` and `src/VonageProvider.php` are the only baseline-excluded legacy files).
- **CLI Binary Stability:** Maintain backwards compatibility for CLI binaries `bin/verify-must-haves`, `bin/verify-prod-bundles`, and `bin/scan-site`.
