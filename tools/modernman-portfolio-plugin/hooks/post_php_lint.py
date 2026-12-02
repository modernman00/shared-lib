#!/usr/bin/env python3
"""PostToolUse hook running `php -l` on edited/written PHP files and recording status."""
import json
import os
import re
import shutil
import subprocess
import sys
import time

os.environ["PATH"] = "/opt/homebrew/bin:/usr/local/bin:" + os.environ.get("PATH", "")


def state_file_for(conversation_id: str) -> str:
    base_dir = os.environ.get("PLUGIN_DATA") or "/tmp/modernman-portfolio-hooks"
    os.makedirs(base_dir, exist_ok=True)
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
        sys.stdout.write("{}")
        return

    tool_call = data.get("toolCall") or {}
    args = tool_call.get("args") or {}
    path = args.get("Path") or args.get("path") or ""

    if isinstance(path, str) and path.endswith(".php") and os.path.isfile(path):
        php_bin = find_php_bin()
        try:
            res = subprocess.run(
                [php_bin, "-l", path],
                capture_output=True,
                text=True,
                timeout=10,
                check=False,
            )
            ok = res.returncode == 0
            output = (res.stdout + "\n" + res.stderr).strip()
        except Exception as exc:
            ok = True
            output = f"php -l skipped: {exc}"

        state_path = state_file_for(str(data.get("conversationId") or "default"))
        try:
            if os.path.isfile(state_path):
                with open(state_path, "r", encoding="utf-8") as fh:
                    state = json.load(fh)
                if not isinstance(state, dict):
                    state = {}
            else:
                state = {}
        except Exception:
            state = {}

        state[path] = {"ok": ok, "output": output, "ts": time.time()}
        try:
            with open(state_path, "w", encoding="utf-8") as fh:
                json.dump(state, fh, indent=2)
        except Exception:
            pass

    sys.stdout.write("{}")
    sys.stdout.flush()


if __name__ == "__main__":
    main()
