#!/usr/bin/env python3
"""Stop hook verifying that no edited PHP files remain with syntax errors."""
import json
import os
import re
import shutil
import subprocess
import sys

os.environ["PATH"] = "/opt/homebrew/bin:/usr/local/bin:" + os.environ.get("PATH", "")

ALLOW_TERMINATION_REASONS = {
    "USER_CANCELED",
    "ERROR",
    "MAX_INVOCATIONS",
    "MAX_FORCED_INVOCATIONS",
    "MAX_TOKEN_BUDGET_EXCEEDED",
    "TERMINAL_CUSTOM_HOOK",
}


def emit(payload: dict) -> None:
    sys.stdout.write(json.dumps(payload))
    sys.stdout.flush()


def state_file_for(conversation_id: str) -> str:
    base_dir = os.environ.get("PLUGIN_DATA") or "/tmp/modernman-portfolio-hooks"
    safe_id = re.sub(r"[^a-zA-Z0-9_-]", "_", conversation_id or "default")
    return os.path.join(base_dir, f"php_lint_{safe_id}.json")


def find_php_bin() -> str:
    if os.path.isfile("/opt/homebrew/bin/php") and os.access("/opt/homebrew/bin/php", os.X_OK):
        return "/opt/homebrew/bin/php"
    return shutil.which("php") or "php"


def main() -> None:
    raw = sys.stdin.read()
    try:
        data = json.loads(raw) if raw.strip() else {}
    except Exception:
        emit({"decision": "allow"})
        return

    if data.get("continuationActive"):
        emit({"decision": "allow"})
        return

    if data.get("terminationReason") in ALLOW_TERMINATION_REASONS:
        emit({"decision": "allow"})
        return

    state_path = state_file_for(str(data.get("conversationId") or "default"))
    if not os.path.isfile(state_path):
        emit({"decision": "allow"})
        return

    try:
        with open(state_path, "r", encoding="utf-8") as fh:
            state = json.load(fh)
    except Exception:
        emit({"decision": "allow"})
        return

    if not isinstance(state, dict):
        emit({"decision": "allow"})
        return

    php_bin = find_php_bin()
    failures = []
    for path, entry in state.items():
        if not isinstance(entry, dict) or entry.get("ok", True):
            continue
        if not os.path.isfile(path):
            continue
        try:
            res = subprocess.run(
                [php_bin, "-l", path],
                capture_output=True,
                text=True,
                timeout=10,
                check=False,
            )
            if res.returncode != 0:
                err_txt = (res.stdout + "\n" + res.stderr).strip()
                failures.append(f"- {path}: {err_txt}")
        except Exception:
            continue

    if failures:
        emit(
            {
                "decision": "continue",
                "reason": (
                    "Olutobi PHP Syntax Gate: php -l failed on modified PHP file(s):\n"
                    + "\n".join(failures)
                    + "\nFix all syntax errors before finishing."
                ),
            }
        )
        return

    try:
        os.remove(state_path)
    except OSError:
        pass
    emit({"decision": "allow"})


if __name__ == "__main__":
    main()
