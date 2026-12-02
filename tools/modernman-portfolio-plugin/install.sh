#!/usr/bin/env bash
set -euo pipefail

export PATH="/opt/homebrew/bin:/usr/local/bin:$PATH"

SRC_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
DEST_DIR="${HOME}/.gemini/config/plugins/modernman-portfolio"
NODE_BIN="/opt/homebrew/bin/node"
if [[ ! -x "${NODE_BIN}" ]]; then
  NODE_BIN="$(command -v node)"
fi

if [[ ! -d "${SRC_DIR}/mcp-server/node_modules" ]]; then
  (cd "${SRC_DIR}/mcp-server" && /opt/homebrew/bin/npm install --no-audit --no-fund)
fi

if [[ ! -f "${SRC_DIR}/mcp-server/dist/dashboard.html" || "${SRC_DIR}/mcp-server/app-src/app.js" -nt "${SRC_DIR}/mcp-server/dist/dashboard.html" || "${SRC_DIR}/mcp-server/app-src/template.html" -nt "${SRC_DIR}/mcp-server/dist/dashboard.html" ]]; then
  (cd "${SRC_DIR}/mcp-server" && "${NODE_BIN}" build-ui.mjs)
fi

mkdir -p "${DEST_DIR}"
rsync -aL --delete --delete-excluded --exclude='mcp-server/node_modules/.bin' "${SRC_DIR}/" "${DEST_DIR}/"

chmod +x "${DEST_DIR}/hooks/"*.py "${DEST_DIR}/install.sh"
chmod +x "${DEST_DIR}/mcp-server/server.mjs"

if find "${DEST_DIR}" -type l | grep -q .; then
  echo "ERROR: Symlink detected inside ${DEST_DIR}" >&2
  exit 1
fi

echo "Installed modernman-portfolio plugin cleanly (zero symlinks) to ${DEST_DIR}"
