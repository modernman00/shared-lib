#!/usr/bin/env python3
"""PreToolUse guard enforcing Single-Flight, Controlled Deletion, and Safety rules."""
import json
import os
import re
import subprocess
import sys

os.environ["PATH"] = "/opt/homebrew/bin:/usr/local/bin:" + os.environ.get("PATH", "")

SINGLE_FLIGHT_TARGET_RE = re.compile(
    r"(?:autonomous_gate\.sh|preflight\.sh|\bplaywright\b|\bcypress\b)"
)
READONLY_INSPECT_RE = re.compile(
    r"^\s*(?:pgrep|pkill|ps|grep|rg|ls|cat|head|tail|echo|which|test)\b"
)
RSYNC_BIN_RE = re.compile(r"\brsync\b")
RSYNC_DELETE_RE = re.compile(r"--delete(?:-[a-z-]+)?")
RSYNC_DRYRUN_RE = re.compile(r"(?:--dry-run|(?:^|\s)-[a-zA-Z]*n[a-zA-Z]*(?:\s|$))")
CATASTROPHIC_PATTERNS = [
    re.compile(r"rm\s+-[a-zA-Z]*r[a-zA-Z]*f[a-zA-Z]*\s+/(?:\s|$)"),
    re.compile(r"rm\s+-[a-zA-Z]*r[a-zA-Z]*f[a-zA-Z]*\s+~(?:\s|$)"),
    re.compile(r"\bDROP\s+DATABASE\b", re.IGNORECASE),
    re.compile(r"git\s+push\s+.*(?:--force|-f)\b.*\b(?:main|master)\b"),
]


def emit(payload: dict) -> None:
    sys.stdout.write(json.dumps(payload))
    sys.stdout.flush()


def has_active_single_flight_process() -> bool:
    """Return True if another gate or headless browser test runner is active."""
    pattern = r"autonomous_gate\.sh|preflight\.sh|playwright|chrome-headless-shell"
    try:
        res = subprocess.run(
            ["pgrep", "-fl", pattern],
            capture_output=True,
            text=True,
            timeout=5,
            check=False,
        )
    except Exception:
        return False

    if res.returncode != 0 or not res.stdout.strip():
        return False

    my_pid = os.getpid()
    parent_pid = os.getppid()
    for line in res.stdout.splitlines():
        line = line.strip()
        if not line:
            continue
        parts = line.split(None, 1)
        try:
            pid = int(parts[0])
        except ValueError:
            continue
        if pid in (my_pid, parent_pid):
            continue
        cmd_desc = parts[1] if len(parts) > 1 else ""
        if "pre_tool_guard.py" in cmd_desc or "pgrep -fl" in cmd_desc:
            continue
        return True
    return False


def main() -> None:
    raw = sys.stdin.read()
    try:
        data = json.loads(raw) if raw.strip() else {}
    except Exception:
        emit({"decision": "allow"})
        return

    tool_call = data.get("toolCall") or {}
    args = tool_call.get("args") or {}
    cmd = args.get("CommandLine") or args.get("commandLine") or ""
    if not isinstance(cmd, str) or not cmd.strip():
        emit({"decision": "allow"})
        return

    # 1. Single-Flight Guard (Invariant #13)
    if SINGLE_FLIGHT_TARGET_RE.search(cmd) and not READONLY_INSPECT_RE.match(cmd):
        if has_active_single_flight_process():
            emit(
                {
                    "decision": "deny",
                    "reason": (
                        "Single-Flight Guard (Invariant #13): An active gate or headless "
                        "browser test process is already running on this 8 GB Mac. Wait for "
                        "it to finish or terminate stale processes first."
                    ),
                }
            )
            return

    # 2. Controlled Deletion Guard (Trap E)
    if RSYNC_BIN_RE.search(cmd) and RSYNC_DELETE_RE.search(cmd) and not RSYNC_DRYRUN_RE.search(cmd):
        emit(
            {
                "decision": "ask",
                "reason": (
                    "Controlled Deletion Guard (Trap E): rsync with --delete requires a "
                    "--dry-run assertion and .rsync-filter verification first. Approve only "
                    "if dry-run has already passed."
                ),
            }
        )
        return

    # 3. Catastrophic Guard
    for pat in CATASTROPHIC_PATTERNS:
        if pat.search(cmd):
            emit(
                {
                    "decision": "force_ask",
                    "reason": (
                        "Olutobi Safety Guard: Potentially destructive command detected. "
                        "Explicit confirmation required."
                    ),
                }
            )
            return

    emit({"decision": "allow"})


if __name__ == "__main__":
    main()
