#!/usr/bin/env bash
# ==============================================================================
# 🛡️  DAVID & RED TEAM PRE-FLIGHT QUALITY & GOVERNANCE GATE — modernman00/shared-lib
# ==============================================================================
# Deterministic local gate enforcing:
#   0. Standard 18 Zero-Symlink Invariant Fail-Fast Guard
#   1. PHP Syntax Check (php -l) across modified/untracked or full PHP codebase
#   2. David's PHPStan Level 8 Static Analysis (phpstan.neon)
#   3. Semgrep Security & Vulnerability Scan (hard fail on findings)
#   4. Engineering Must-Haves Scanner + composer.json validation
#   5. Automated PHPUnit Test Suite
#
# Exit Code: 0 = PASS (Ready to commit/tag), 1 = BLOCKED (Must fix errors)
# ==============================================================================

set -uo pipefail

export PATH="/opt/homebrew/bin:/usr/local/bin:$PATH"

RED='\033[0;31m'
GREEN='\033[0;32m'
YELLOW='\033[1;33m'
BLUE='\033[0;34m'
CYAN='\033[0;36m'
BOLD='\033[1m'
NC='\033[0m'

ROOT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$ROOT_DIR"

# ------------------------------------------------------------------------------
# ⚡ CPU Priority Throttling & Global Cross-Chat Mutex Queue
# ------------------------------------------------------------------------------
renice -n 10 $$ >/dev/null 2>&1 || true

LOCK_DIR="/tmp/portfolio_gate_mutex.lock"
LOCK_ACQUIRED=0
WAIT_ANNOUNCED=0
WAIT_START=$(date +%s)

cleanup_gate_lock() {
    if [ "$LOCK_ACQUIRED" -eq 1 ] && [ -f "$LOCK_DIR/pid" ]; then
        if [ "$(cat "$LOCK_DIR/pid" 2>/dev/null)" = "$$" ]; then
            rm -rf "$LOCK_DIR" 2>/dev/null || true
        fi
    fi
}
trap cleanup_gate_lock EXIT INT TERM

while true; do
    if mkdir "$LOCK_DIR" 2>/dev/null; then
        echo "$$" > "$LOCK_DIR/pid"
        echo "shared-lib:preflight" > "$LOCK_DIR/owner"
        date +%s > "$LOCK_DIR/timestamp"
        LOCK_ACQUIRED=1
        if [ "$WAIT_ANNOUNCED" -eq 1 ]; then
            echo -e "${GREEN}⚡ [GLOBAL QUEUE] Slot acquired after $(( $(date +%s) - WAIT_START ))s. Proceeding with pre-flight...${NC}"
        fi
        break
    fi

    HOLDER_PID="$(cat "$LOCK_DIR/pid" 2>/dev/null || echo "")"
    HOLDER_OWNER="$(cat "$LOCK_DIR/owner" 2>/dev/null || echo "another workspace")"
    LOCK_TS="$(cat "$LOCK_DIR/timestamp" 2>/dev/null || echo "0")"
    NOW_TS=$(date +%s)

    if [ -n "$HOLDER_PID" ] && ! kill -0 "$HOLDER_PID" 2>/dev/null; then
        rm -rf "$LOCK_DIR" 2>/dev/null || true
        continue
    elif [ -z "$HOLDER_PID" ] && [ "$LOCK_TS" -gt 0 ] && [ $(( NOW_TS - LOCK_TS )) -gt 60 ]; then
        rm -rf "$LOCK_DIR" 2>/dev/null || true
        continue
    elif [ "$LOCK_TS" -gt 0 ] && [ $(( NOW_TS - LOCK_TS )) -gt 1200 ]; then
        rm -rf "$LOCK_DIR" 2>/dev/null || true
        continue
    fi

    if [ "$WAIT_ANNOUNCED" -eq 0 ]; then
        echo -e "${YELLOW}⏳ [GLOBAL QUEUE] Another gate is active in ${HOLDER_OWNER} (PID ${HOLDER_PID:-unknown}). Queuing to keep your Mac fast...${NC}"
        WAIT_ANNOUNCED=1
    fi
    sleep 1
done

echo -e "${BOLD}${BLUE}================================================================${NC}"
echo -e "${BOLD}${BLUE}  🛡️  SHARED-LIB PRE-FLIGHT GOVERNANCE GATE                    ${NC}"
echo -e "${BOLD}${BLUE}================================================================${NC}"
echo -e "Started at: $(date)"
echo -e "Workspace : $ROOT_DIR"
echo ""

FAILURES=0

# ------------------------------------------------------------------------------
# 0. Standard 18 Zero-Symlink Invariant Fail-Fast Guard
# ------------------------------------------------------------------------------
SYMLINKS_FOUND=$(find src helpers bin vendor/modernman00 -type l 2>/dev/null || true)
if [ -n "$SYMLINKS_FOUND" ]; then
    echo -e "${RED}❌ FATAL GOVERNANCE BREACH: Standard 18 Zero-Symlink Invariant Violated!${NC}"
    echo "$SYMLINKS_FOUND"
    exit 1
fi

# ------------------------------------------------------------------------------
# 1. PHP Syntax Check (php -l) — Smart Incremental Git-Diff + Untracked Scan
# ------------------------------------------------------------------------------
echo -e "${BOLD}${CYAN}[GATE 1/5] Checking PHP Syntax (php -l)...${NC}"
SYNTAX_ERRORS=0
LINT_COUNT=0

if [ "${FULL_LINT:-0}" != "1" ] && git rev-parse --is-inside-work-tree >/dev/null 2>&1; then
    while IFS= read -r file; do
        [ -z "$file" ] && continue
        [ ! -f "$file" ] && continue
        LINT_COUNT=$((LINT_COUNT + 1))
        if ! php -l "$file" > /dev/null 2>&1; then
            echo -e "${RED}  ❌ Syntax Error in: $file${NC}"
            php -l "$file"
            SYNTAX_ERRORS=$((SYNTAX_ERRORS + 1))
        fi
    done < <({ git diff --name-only HEAD 2>/dev/null; git diff --name-only --cached 2>/dev/null; git ls-files --others --exclude-standard 2>/dev/null; } | grep -E '\.php$' | sort -u)
else
    while IFS= read -r file; do
        [ ! -f "$file" ] && continue
        LINT_COUNT=$((LINT_COUNT + 1))
        if ! php -l "$file" > /dev/null 2>&1; then
            echo -e "${RED}  ❌ Syntax Error in: $file${NC}"
            php -l "$file"
            SYNTAX_ERRORS=$((SYNTAX_ERRORS + 1))
        fi
    done < <(find src helpers bin scripts tests -name "*.php" -type f 2>/dev/null)
fi

if [ "$SYNTAX_ERRORS" -eq 0 ]; then
    echo -e "${GREEN}  ✅ Gate 1 Passed: All PHP files have valid syntax (${LINT_COUNT} files checked; set FULL_LINT=1 for full scan).${NC}"
else
    echo -e "${RED}  ❌ Gate 1 Failed: $SYNTAX_ERRORS syntax errors found.${NC}"
    FAILURES=$((FAILURES + 1))
fi
echo ""

# ------------------------------------------------------------------------------
# 2. David's PHPStan Level 8 Static Analysis Gate
# ------------------------------------------------------------------------------
echo -e "${BOLD}${CYAN}[GATE 2/5] Running PHPStan Level 8 Analysis...${NC}"
if [ -x "vendor/bin/phpstan" ]; then
    if vendor/bin/phpstan analyse --memory-limit=1G --no-progress; then
        echo -e "${GREEN}  ✅ Gate 2 Passed: Zero new PHPStan Level 8 errors.${NC}"
    else
        echo -e "${RED}  ❌ Gate 2 Failed: PHPStan Level 8 reported errors.${NC}"
        FAILURES=$((FAILURES + 1))
    fi
else
    echo -e "${YELLOW}  ⚠️  PHPStan binary not found at vendor/bin/phpstan.${NC}"
fi
echo ""

# ------------------------------------------------------------------------------
# 3. Semgrep Security & Vulnerability Scan (Hard Fail on Findings)
# ------------------------------------------------------------------------------
echo -e "${BOLD}${CYAN}[GATE 3/5] Running Semgrep Security Scan...${NC}"
if command -v semgrep >/dev/null 2>&1; then
    SEMGREP_CFG="--config=auto"
    if [ -f ".semgrep.yml" ]; then
        SEMGREP_CFG="--config=.semgrep.yml"
    fi
    if semgrep scan $SEMGREP_CFG --error --quiet src/ helpers/ bin/ 2>/dev/null; then
        echo -e "${GREEN}  ✅ Gate 3 Passed: Semgrep reported zero security violations.${NC}"
    else
        echo -e "${RED}  ❌ Gate 3 Failed: Semgrep identified security violations.${NC}"
        FAILURES=$((FAILURES + 1))
    fi
else
    echo -e "${YELLOW}  ⚠️  Semgrep not installed in environment (Skipping).${NC}"
fi
echo ""

# ------------------------------------------------------------------------------
# 4. Engineering Must-Haves & Composer Package Validation
# ------------------------------------------------------------------------------
echo -e "${BOLD}${CYAN}[GATE 4/5] Verifying Engineering Must-Haves & Composer Manifest...${NC}"
GATE4_PASSED=1
if [ -f "scripts/verify_engineering_must_haves.php" ]; then
    php scripts/verify_engineering_must_haves.php || GATE4_PASSED=0
fi
if [ -f "scripts/verify_security_invariants.php" ]; then
    php scripts/verify_security_invariants.php || GATE4_PASSED=0
fi
if command -v composer >/dev/null 2>&1 && [ -f "composer.json" ]; then
    composer validate --no-check-publish --quiet || GATE4_PASSED=0
fi

if [ "$GATE4_PASSED" -eq 1 ]; then
    echo -e "${GREEN}  ✅ Gate 4 Passed: 0 Must-Have violations & composer.json valid.${NC}"
else
    echo -e "${RED}  ❌ Gate 4 Failed: Must-Have violations or invalid composer.json.${NC}"
    FAILURES=$((FAILURES + 1))
fi
echo ""

# ------------------------------------------------------------------------------
# 5. Automated PHPUnit Test Suite
# ------------------------------------------------------------------------------
echo -e "${BOLD}${CYAN}[GATE 5/5] Running PHPUnit Test Suite...${NC}"
if [ -x "vendor/bin/phpunit" ]; then
    if php -d memory_limit=1G vendor/bin/phpunit; then
        echo -e "${GREEN}  ✅ Gate 5 Passed: All PHPUnit tests succeeded.${NC}"
    else
        echo -e "${RED}  ❌ Gate 5 Failed: PHPUnit reported test failures.${NC}"
        FAILURES=$((FAILURES + 1))
    fi
else
    echo -e "${YELLOW}  ⚠️  PHPUnit binary not found at vendor/bin/phpunit.${NC}"
fi
echo ""

# ------------------------------------------------------------------------------
# Final Verdict & Commit Gate Stamp
# ------------------------------------------------------------------------------
echo -e "${BOLD}${BLUE}================================================================${NC}"
if [ "$FAILURES" -eq 0 ]; then
    if git rev-parse --is-inside-work-tree >/dev/null 2>&1 && [ -z "$(git status --porcelain 2>/dev/null)" ]; then
        git rev-parse HEAD > .git/.last_verified_commit 2>/dev/null || true
    fi
    echo -e "${BOLD}${GREEN}  🏆 ALL PRE-FLIGHT GATES CLEARED! READY FOR SIGN-OFF & RELEASE. ${NC}"
    echo -e "${BOLD}${BLUE}================================================================${NC}"
    exit 0
else
    echo -e "${BOLD}${RED}  🚫 PRE-FLIGHT BLOCKED ($FAILURES gates failed). DO NOT COMMIT.  ${NC}"
    echo -e "${BOLD}${BLUE}================================================================${NC}"
    exit 1
fi
