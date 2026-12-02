---
name: portfolio-tat-review
description: Technical Approval Team (TAT), BRATS, 4-Lens Review Matrix, and Zero-Surface-Answer principal-level security forensics for Tier 2 and Tier 3 tasks across the 8 ModernMan applications and shared-lib.
---

# Portfolio TAT & Principal Code Forensics

Use this skill whenever a task requires a **TAT Board Review**, **BRATS**, **4-Lens Review**, or **Red-Team / Security Audit** across `shared-lib` or the 8 portfolio applications.

## 1. Zero-Surface-Answer Invariant (Turn 1 Mandatory)

Never stop at surface middleware or emit generic OWASP checklists. Before writing findings, inspect the concrete underlying implementations in `shared-lib` and the target app:

- **SQL query & identifier builders:** `Select`, `Update`, `Delete`, `SubmitForm` — check for second-order SQL identifier injection, unquoted dynamic columns, or string interpolation.
- **State-machine & token verifiers:** `Token`, `JwtHandler`, `LoginUtility` — check for pre-2FA session elevation, cross-app issuer confusion, challenge replay, and numeric cast truncation of `string` IDs.
- **External network, AI & RAG boundaries:** `ResilientWebSearchService`, `AiPrivacyGuard`, `AuditLogger` — check for TOCTOU DNS-rebinding SSRF, prompt/markdown exfiltration, and cache/cost circuit-breaker bypasses.

Every finding must cite an exact `file:line` exploit chain and a concrete neutralisation proof (returning `401`, `403`, or `404`).

## 2. David's 4 Structural Gates (Gatewatcher)

1. **Static Analysis (PHPStan L8):** Zero mixed/untyped IDs; all user and entity IDs strictly typed as `string`.
2. **Fallback Queues & Resilience:** External AI/search calls degrade cleanly to deterministic zero-cost fallbacks.
3. **Timeouts & Concurrency:** Bounded HTTP/subprocess timeouts and single-flight execution (`autonomous_gate.sh` / `preflight.sh` / Playwright).
4. **Defensive Typing & Traps:** Check for PHP 8.1+ `readonly` constructor reassignment traps, `RouteDispatch.php` whitelist vs session dependencies, and MySQL `ONLY_FULL_GROUP_BY`.

## 3. 4-Lens Review Matrix & TAT Consensus

1. **Security & Red-Team Lens:** Threat vector + exact PoC returning `401`/`403`/`404`.
2. **Systems & Architecture Lens:** Blast radius, Big-O bounds, schema parity, and defensive trap compliance.
3. **Product & Usability Lens:** `>= 44x44px` tap targets, WCAG AA 4.5:1 contrast, British English (`en-GB`), button spinners, and 6-State UI compliance.
4. **Commercial & Compliance Lens:** Clickable navigation discoverability (no URL-only phantom pages) and `/playbook` or `/how-to-use` parity.

Document votes from **Sarah (CPO)**, **Chloe (CMO)**, **Marcus (SecOps)**, **Helena (Board Rep)**, and **David (Gatewatcher)**. Only apply **Olutobi's Final Executive Sign-Off** when consensus is unanimous and all 4 structural gates pass.
