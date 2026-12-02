import { McpServer } from '@modelcontextprotocol/sdk/server/mcp.js';
import { StdioServerTransport } from '@modelcontextprotocol/sdk/server/stdio.js';
import { execFileSync } from 'node:child_process';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { z } from 'zod';

const __dirname = path.dirname(fileURLToPath(import.meta.url));
const SITES_ROOT = '/Users/waleolaogun/Sites';
const PHP_BIN = fs.existsSync('/opt/homebrew/bin/php') ? '/opt/homebrew/bin/php' : 'php';
const GIT_BIN = fs.existsSync('/opt/homebrew/bin/git')
  ? '/opt/homebrew/bin/git'
  : fs.existsSync('/usr/bin/git')
  ? '/usr/bin/git'
  : 'git';

const PORTFOLIO_REPOS = [
  'shared-lib',
  'shared-js-lib',
  'partyplatform',
  'familyPlatform',
  'idecideapp',
  'iaccountapp',
  'scoretenant',
  'execmindapp',
  'loaneasyfinance',
  'bcp',
];

const REPO_ALLOWLIST = new Set(PORTFOLIO_REPOS);
const APP_URI = 'ui://portfolio/dashboard.html';

function resolveSafeRepo(appName) {
  if (typeof appName !== 'string' || !REPO_ALLOWLIST.has(appName)) {
    throw new Error(`Invalid repository "${appName}". Must be one of: ${PORTFOLIO_REPOS.join(', ')}`);
  }
  const repoPath = path.join(SITES_ROOT, appName);
  if (!fs.existsSync(repoPath)) {
    throw new Error(`Repository directory not found: ${repoPath}`);
  }
  return repoPath;
}

function runGit(repoPath, args, timeout = 5000) {
  try {
    return execFileSync(GIT_BIN, ['-C', repoPath, ...args], {
      encoding: 'utf8',
      timeout,
      stdio: ['ignore', 'pipe', 'pipe'],
    }).trim();
  } catch {
    return '';
  }
}

function readJsonSafe(filePath) {
  try {
    return JSON.parse(fs.readFileSync(filePath, 'utf8'));
  } catch {
    return null;
  }
}

function extractSharedLibVersion(repoPath, repoName) {
  const composerLock = readJsonSafe(path.join(repoPath, 'composer.lock'));
  if (composerLock && Array.isArray(composerLock.packages)) {
    const pkg = composerLock.packages.find((p) => p?.name === 'modernman00/shared-lib');
    if (pkg?.version) return String(pkg.version);
  }
  const composerJson = readJsonSafe(path.join(repoPath, 'composer.json'));
  if (composerJson?.require?.['modernman00/shared-lib']) {
    return String(composerJson.require['modernman00/shared-lib']);
  }
  if (repoName === 'shared-lib') {
    const tag = runGit(repoPath, ['describe', '--tags', '--abbrev=0']);
    if (tag) return tag;
    const sha = runGit(repoPath, ['rev-parse', '--short', 'HEAD']);
    return sha ? `head:${sha}` : 'local';
  }
  return null;
}

function checkSingleFlight() {
  try {
    const out = execFileSync('pgrep', ['-fl', 'autonomous_gate\\.sh|preflight\\.sh|playwright|chrome-headless-shell'], {
      encoding: 'utf8',
      timeout: 3000,
      stdio: ['ignore', 'pipe', 'ignore'],
    }).trim();
    const lines = out ? out.split('\n').filter(Boolean) : [];
    return { busy: lines.length > 0, count: lines.length };
  } catch {
    return { busy: false, count: 0 };
  }
}

function readPluginCounts() {
  const cfgPath = path.join(os.homedir(), '.gemini', 'config', 'config.json');
  const cfg = readJsonSafe(cfgPath);
  const plugins = cfg?.plugins && typeof cfg.plugins === 'object' ? Object.values(cfg.plugins) : [];
  let enabledCount = 0;
  let disabledCount = 0;
  for (const entry of plugins) {
    if (entry && entry.enabled === false) {
      disabledCount += 1;
    } else {
      enabledCount += 1;
    }
  }
  return { enabledCount, disabledCount };
}

function scanPortfolio(filter = 'all') {
  const rawRepos = PORTFOLIO_REPOS.map((name) => {
    const repoPath = path.join(SITES_ROOT, name);
    const exists = fs.existsSync(repoPath);
    if (!exists) {
      return {
        name,
        exists: false,
        branch: '',
        dirtyCount: 0,
        sharedLibVersion: null,
        hasDrift: false,
        hasAutonomousGate: false,
        hasPreflight: false,
        hasRsyncFilter: false,
      };
    }

    const branch = runGit(repoPath, ['rev-parse', '--abbrev-ref', 'HEAD']);
    const statusOut = runGit(repoPath, ['status', '--porcelain']);
    const dirtyCount = statusOut ? statusOut.split('\n').filter(Boolean).length : 0;
    const sharedLibVersion = extractSharedLibVersion(repoPath, name);

    return {
      name,
      exists: true,
      branch: branch || 'unknown',
      dirtyCount,
      sharedLibVersion,
      hasDrift: false,
      hasAutonomousGate: fs.existsSync(path.join(repoPath, 'scripts', 'autonomous_gate.sh')),
      hasPreflight: fs.existsSync(path.join(repoPath, 'scripts', 'preflight.sh')),
      hasRsyncFilter: fs.existsSync(path.join(repoPath, '.rsync-filter')),
    };
  });

  // Compute baseline shared-lib version (most common concrete version across consuming apps, or shared-lib tag)
  const versionFreq = new Map();
  for (const r of rawRepos) {
    if (r.name !== 'shared-lib' && r.sharedLibVersion && !r.sharedLibVersion.startsWith('dev-')) {
      versionFreq.set(r.sharedLibVersion, (versionFreq.get(r.sharedLibVersion) || 0) + 1);
    }
  }
  let baselineSharedLib = '';
  let bestCount = 0;
  for (const [ver, count] of versionFreq.entries()) {
    if (count > bestCount) {
      bestCount = count;
      baselineSharedLib = ver;
    }
  }
  if (!baselineSharedLib) {
    const sl = rawRepos.find((r) => r.name === 'shared-lib');
    baselineSharedLib = sl?.sharedLibVersion || '';
  }

  let dirtyRepos = 0;
  let driftRepos = 0;
  let presentRepos = 0;
  for (const r of rawRepos) {
    if (r.exists) presentRepos += 1;
    if (r.dirtyCount > 0) dirtyRepos += 1;
    if (baselineSharedLib && r.sharedLibVersion && r.name !== 'shared-lib' && r.sharedLibVersion !== baselineSharedLib) {
      r.hasDrift = true;
      driftRepos += 1;
    }
  }

  return {
    scannedAt: new Date().toISOString(),
    filter,
    summary: {
      totalRepos: PORTFOLIO_REPOS.length,
      presentRepos,
      dirtyRepos,
      driftRepos,
      baselineSharedLib,
    },
    singleFlight: checkSingleFlight(),
    plugins: readPluginCounts(),
    repos: rawRepos,
  };
}

function lintAppPhp(appName) {
  const repoPath = resolveSafeRepo(appName);
  const statusOut = runGit(repoPath, ['status', '--porcelain']);
  const candidates = new Set();
  if (statusOut) {
    for (const line of statusOut.split('\n')) {
      if (!line.trim()) continue;
      let rel = line.slice(3).trim();
      if (rel.includes(' -> ')) {
        rel = rel.split(' -> ').pop().trim();
      }
      rel = rel.replace(/^"(.*)"$/, '$1');
      if (rel.endsWith('.php')) {
        candidates.add(rel);
      }
    }
  }

  const list = Array.from(candidates).slice(0, 50);
  if (list.length === 0) {
    return {
      appName,
      ok: true,
      summary: 'No modified or untracked PHP files to lint in working tree.',
      files: [],
    };
  }

  const files = [];
  let failCount = 0;
  for (const rel of list) {
    const abs = path.join(repoPath, rel);
    if (!fs.existsSync(abs)) continue;
    try {
      execFileSync(PHP_BIN, ['-l', abs], {
        encoding: 'utf8',
        timeout: 8000,
        stdio: ['ignore', 'pipe', 'pipe'],
      });
      files.push({ file: rel, ok: true, error: '' });
    } catch (err) {
      failCount += 1;
      const msg = `${err.stdout || ''} ${err.stderr || err.message || ''}`.trim();
      files.push({ file: rel, ok: false, error: msg });
    }
  }

  return {
    appName,
    ok: failCount === 0,
    summary:
      failCount === 0
        ? `All ${files.length} modified PHP file(s) passed php -l.`
        : `${failCount} of ${files.length} PHP file(s) failed php -l.`,
    files,
  };
}

function inspectAppDetails(appName) {
  const repoPath = resolveSafeRepo(appName);
  const branch = runGit(repoPath, ['rev-parse', '--abbrev-ref', 'HEAD']);
  const logOut = runGit(repoPath, ['log', '-n', '5', '--oneline']);
  const statusOut = runGit(repoPath, ['status', '--short']);
  const composerJson = readJsonSafe(path.join(repoPath, 'composer.json'));
  const packageJson = readJsonSafe(path.join(repoPath, 'package.json'));

  const scriptsDir = path.join(repoPath, 'scripts');
  const scripts = fs.existsSync(scriptsDir)
    ? fs.readdirSync(scriptsDir).slice(0, 20)
    : [];

  return {
    appName,
    path: repoPath,
    branch: branch || 'unknown',
    commits: logOut ? logOut.split('\n').filter(Boolean) : [],
    statusLines: statusOut ? statusOut.split('\n').filter(Boolean).slice(0, 40) : [],
    composerName: composerJson?.name || null,
    sharedLibConstraint: composerJson?.require?.['modernman00/shared-lib'] || null,
    packageName: packageJson?.name || null,
    scripts,
  };
}

const server = new McpServer({
  name: 'modernman-portfolio',
  version: '1.0.0',
});

server.registerResource(
  'Portfolio Control Dashboard',
  APP_URI,
  {
    description: 'Interactive ModernMan 8-app portfolio health and gate control dashboard.',
    mimeType: 'text/html;profile=mcp-app',
    _meta: {
      ui: {
        prefersBorder: false,
      },
    },
  },
  async () => {
    const htmlPath = process.env.PORTFOLIO_APP_HTML || path.join(__dirname, 'dist', 'dashboard.html');
    const html = fs.readFileSync(htmlPath, 'utf8');
    return {
      contents: [
        {
          uri: APP_URI,
          mimeType: 'text/html;profile=mcp-app',
          text: html,
        },
      ],
    };
  }
);

server.registerTool(
  'open_portfolio_dashboard',
  {
    title: 'Portfolio Control',
    description: 'Open the interactive Portfolio Control dashboard scanning all 8 ModernMan apps, shared-lib, and shared-js-lib.',
    inputSchema: {
      filter: z.enum(['all', 'dirty', 'drift']).optional().describe('Optional initial filter view'),
    },
    _meta: {
      ui: {
        resourceUri: APP_URI,
      },
      'com.google.antigravity/ui': {
        entrypoints: [
          { type: 'aux_pane', title: 'Portfolio Control' },
          { type: 'global', title: 'Portfolio Control' },
        ],
      },
    },
  },
  async (args = {}) => {
    const filter = args?.filter || 'all';
    const scan = scanPortfolio(filter);
    const text = `Portfolio Control scanned ${scan.summary.presentRepos}/${scan.summary.totalRepos} repositories: ${scan.summary.dirtyRepos} dirty, ${scan.summary.driftRepos} with shared-lib drift (baseline ${scan.summary.baselineSharedLib || 'n/a'}). Single-flight guard: ${scan.singleFlight.busy ? 'ACTIVE' : 'Clear'}.`;
    return {
      content: [{ type: 'text', text }],
      structuredContent: scan,
    };
  }
);

server.registerTool(
  'scan_portfolio_status',
  {
    title: 'Scan Portfolio Status',
    description: 'Refresh git status, shared-lib version parity, single-flight guard, and plugin counts across all 10 portfolio repositories.',
    inputSchema: {},
    _meta: {
      ui: {
        visibility: ['model', 'app'],
      },
    },
  },
  async () => {
    const scan = scanPortfolio('all');
    const text = `Scanned ${scan.summary.presentRepos}/${scan.summary.totalRepos} repos (${scan.summary.dirtyRepos} dirty, ${scan.summary.driftRepos} drift).`;
    return {
      content: [{ type: 'text', text }],
      structuredContent: scan,
    };
  }
);

server.registerTool(
  'lint_app_php',
  {
    title: 'Lint App PHP Files',
    description: 'Run php -l across modified/untracked PHP files in one of the 10 allowlisted portfolio repositories.',
    inputSchema: {
      appName: z.string().describe('Exact repository directory name under /Users/waleolaogun/Sites'),
    },
    _meta: {
      ui: {
        visibility: ['model', 'app'],
      },
    },
  },
  async ({ appName }) => {
    const res = lintAppPhp(appName);
    return {
      content: [{ type: 'text', text: `${res.appName}: ${res.summary}` }],
      structuredContent: res,
    };
  }
);

server.registerTool(
  'inspect_app_details',
  {
    title: 'Inspect App Details',
    description: 'Inspect recent git commits, working tree changes, Composer/npm versions, and available scripts for an allowlisted repository.',
    inputSchema: {
      appName: z.string().describe('Exact repository directory name under /Users/waleolaogun/Sites'),
    },
    _meta: {
      ui: {
        visibility: ['model', 'app'],
      },
    },
  },
  async ({ appName }) => {
    const details = inspectAppDetails(appName);
    return {
      content: [
        {
          type: 'text',
          text: `${details.appName} (${details.branch}): ${details.statusLines.length} status entries, ${details.commits.length} recent commits.`,
        },
      ],
      structuredContent: details,
    };
  }
);

const transport = new StdioServerTransport();
await server.connect(transport);
