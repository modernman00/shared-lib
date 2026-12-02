import {
  App,
  applyDocumentTheme,
  applyHostStyleVariables,
} from '@modelcontextprotocol/ext-apps';

const root = document.getElementById('app-root');

const state = {
  data: null,
  loading: true,
  refreshing: false,
  error: '',
  filter: 'all',
  search: '',
  canMessage: false,
  lintResults: {},
  lintBusy: {},
  detailsResults: {},
  detailsBusy: {},
  askBusy: {},
};

const app = new App({ name: 'Portfolio Control', version: '1.0.0' }, {});

function esc(value) {
  return String(value ?? '')
    .replace(/&/g, '&amp;')
    .replace(/</g, '&lt;')
    .replace(/>/g, '&gt;')
    .replace(/"/g, '&quot;')
    .replace(/'/g, '&#39;');
}

function applyTheme(ctx) {
  if (!ctx) return;
  if (ctx.theme) applyDocumentTheme(ctx.theme);
  if (ctx.styles?.variables) applyHostStyleVariables(ctx.styles.variables);
}

app.ontoolinput = ({ arguments: args }) => {
  if (args && typeof args.filter === 'string') {
    state.filter = args.filter;
  }
  state.loading = !state.data;
  render();
};

app.ontoolresult = (result) => {
  state.loading = false;
  state.refreshing = false;
  if (result?.isError) {
    state.error = result?.content?.[0]?.text || 'Failed to load portfolio status.';
  } else if (result?.structuredContent) {
    state.error = '';
    state.data = result.structuredContent;
    if (typeof state.data.filter === 'string') {
      state.filter = state.data.filter;
    }
  }
  render();
};

app.ontoolcancelled = () => {
  state.loading = false;
  state.refreshing = false;
  render();
};

app.onhostcontextchanged = (ctx) => {
  applyTheme(ctx);
};

async function refreshScan() {
  state.refreshing = true;
  state.error = '';
  render();
  try {
    const res = await app.callServerTool({
      name: 'scan_portfolio_status',
      arguments: {},
    });
    if (res?.isError) {
      state.error = res?.content?.[0]?.text || 'Refresh scan failed.';
    } else if (res?.structuredContent) {
      state.data = res.structuredContent;
    }
  } catch (err) {
    state.error = err?.message || 'Unable to refresh portfolio status.';
  } finally {
    state.refreshing = false;
    render();
  }
}

async function runLint(appName) {
  state.lintBusy[appName] = true;
  render();
  try {
    const res = await app.callServerTool({
      name: 'lint_app_php',
      arguments: { appName },
    });
    state.lintResults[appName] = res?.structuredContent || {
      ok: !res?.isError,
      summary: res?.content?.[0]?.text || 'Lint finished.',
      files: [],
    };
  } catch (err) {
    state.lintResults[appName] = {
      ok: false,
      summary: err?.message || 'Lint request failed.',
      files: [],
    };
  } finally {
    state.lintBusy[appName] = false;
    render();
  }
}

async function toggleDetails(appName) {
  if (state.detailsResults[appName]) {
    delete state.detailsResults[appName];
    render();
    return;
  }
  state.detailsBusy[appName] = true;
  render();
  try {
    const res = await app.callServerTool({
      name: 'inspect_app_details',
      arguments: { appName },
    });
    state.detailsResults[appName] = res?.structuredContent || {
      error: res?.content?.[0]?.text || 'Could not inspect repository.',
    };
  } catch (err) {
    state.detailsResults[appName] = {
      error: err?.message || 'Failed to inspect repository.',
    };
  } finally {
    state.detailsBusy[appName] = false;
    render();
  }
}

async function askAgent(repo) {
  if (!state.canMessage) return;
  state.askBusy[repo.name] = true;
  render();
  try {
    const prompt = `Inspect ${repo.name} (${repo.branch || 'unknown branch'}, ${repo.dirtyCount} modified files, shared-lib: ${repo.sharedLibVersion || 'n/a'}). Run a quick health and gate check using the portfolio skills.`;
    await app.sendMessage({
      role: 'user',
      content: [{ type: 'text', text: prompt }],
    });
  } catch (err) {
    state.error = err?.message || 'Unable to send message to conversation.';
  } finally {
    state.askBusy[repo.name] = false;
    render();
  }
}

function getFilteredRepos() {
  const repos = state.data?.repos || [];
  const q = state.search.trim().toLowerCase();
  return repos.filter((r) => {
    if (state.filter === 'dirty' && r.dirtyCount === 0) return false;
    if (state.filter === 'drift' && !r.hasDrift) return false;
    if (q) {
      const hay = `${r.name} ${r.branch || ''} ${r.sharedLibVersion || ''}`.toLowerCase();
      if (!hay.includes(q)) return false;
    }
    return true;
  });
}

function render() {
  if (state.loading && !state.data) {
    root.innerHTML = `<div class="empty-state"><span class="spinner" aria-hidden="true"></span> Scanning all 10 ModernMan repositories…</div>`;
    return;
  }

  const summary = state.data?.summary || {};
  const repos = getFilteredRepos();
  const singleFlight = state.data?.singleFlight || {};
  const plugins = state.data?.plugins || {};

  const errorHtml = state.error
    ? `<div class="banner banner-error" role="alert">${esc(state.error)}</div>`
    : '';

  const cardsHtml =
    repos.length === 0
      ? `<div class="empty-state">No repositories match the active filter. Try switching to <strong>All</strong> or clearing your search.</div>`
      : `<section class="repo-grid" aria-label="Portfolio repositories">
          ${repos
            .map((repo) => {
              const lint = state.lintResults[repo.name];
              const details = state.detailsResults[repo.name];
              const lintSpin = state.lintBusy[repo.name];
              const detSpin = state.detailsBusy[repo.name];
              const askSpin = state.askBusy[repo.name];

              const statusBadge = !repo.exists
                ? `<span class="badge badge-err">Missing</span>`
                : repo.dirtyCount > 0
                ? `<span class="badge badge-warn">${repo.dirtyCount} Dirty</span>`
                : `<span class="badge badge-ok">Clean</span>`;

              const driftBadge = repo.sharedLibVersion
                ? repo.hasDrift
                  ? `<span class="badge badge-warn" title="Differs from shared-lib baseline">shared-lib ${esc(repo.sharedLibVersion)} (Drift)</span>`
                  : `<span class="badge badge-info">shared-lib ${esc(repo.sharedLibVersion)}</span>`
                : '';

              const gates = [
                repo.hasAutonomousGate ? '<span class="badge badge-ok">autonomous_gate</span>' : '',
                repo.hasPreflight ? '<span class="badge badge-ok">preflight</span>' : '',
                repo.hasRsyncFilter ? '<span class="badge badge-info">.rsync-filter</span>' : '',
              ]
                .filter(Boolean)
                .join('');

              const lintPanel = lint
                ? `<div class="panel">
                    <strong>PHP Syntax Check:</strong>
                    <span class="badge ${lint.ok ? 'badge-ok' : 'badge-err'}">${lint.ok ? 'Passed' : 'Errors'}</span>
                    <div>${esc(lint.summary)}</div>
                    ${
                      Array.isArray(lint.files) && lint.files.length
                        ? `<pre>${esc(lint.files.map((f) => `${f.ok ? 'OK  ' : 'FAIL'} ${f.file}${f.error ? ' — ' + f.error : ''}`).join('\n'))}</pre>`
                        : ''
                    }
                  </div>`
                : '';

              const detailsPanel = details
                ? `<div class="panel">
                    ${
                      details.error
                        ? `<div class="badge badge-err">${esc(details.error)}</div>`
                        : `<div><strong>Path:</strong> ${esc(details.path)}</div>
                           <div><strong>Recent Commits:</strong></div>
                           <pre>${esc((details.commits || []).join('\n') || 'No git commits found.')}</pre>
                           <div><strong>Working Tree:</strong></div>
                           <pre>${esc((details.statusLines || []).join('\n') || 'Clean working tree.')}</pre>`
                    }
                  </div>`
                : '';

              return `<article class="repo-card">
                <div class="repo-top">
                  <h2 class="repo-name" title="${esc(repo.name)}">${esc(repo.name)}</h2>
                  ${statusBadge}
                </div>
                <div class="repo-meta">
                  ${repo.branch ? `<span class="badge" title="${esc(repo.branch)}">${esc(repo.branch)}</span>` : ''}
                  ${driftBadge}
                  ${gates}
                </div>
                <div class="actions">
                  <button type="button" class="btn" data-action="lint" data-app="${esc(repo.name)}" ${lintSpin || !repo.exists ? 'disabled' : ''}>
                    ${lintSpin ? '<span class="spinner" aria-hidden="true"></span>' : ''} Lint PHP
                  </button>
                  <button type="button" class="btn" data-action="details" data-app="${esc(repo.name)}" ${detSpin || !repo.exists ? 'disabled' : ''}>
                    ${detSpin ? '<span class="spinner" aria-hidden="true"></span>' : ''} ${details ? 'Hide Details' : 'Details'}
                  </button>
                  ${
                    state.canMessage
                      ? `<button type="button" class="btn btn-primary" data-action="ask" data-app="${esc(repo.name)}" ${askSpin || !repo.exists ? 'disabled' : ''}>
                          ${askSpin ? '<span class="spinner" aria-hidden="true"></span>' : ''} Ask Agent
                        </button>`
                      : ''
                  }
                </div>
                ${lintPanel}
                ${detailsPanel}
              </article>`;
            })
            .join('')}
        </section>`;

  root.innerHTML = `
    <header class="header">
      <div class="title-group">
        <h1>ModernMan Portfolio Control</h1>
        <p>Live cross-app governance, shared-lib parity, PHP syntax, and single-flight status.</p>
      </div>
      <button type="button" class="btn btn-primary" id="btn-refresh" ${state.refreshing ? 'disabled' : ''}>
        ${state.refreshing ? '<span class="spinner" aria-hidden="true"></span>' : ''} Refresh Scan
      </button>
    </header>

    ${errorHtml}

    <section class="kpi-grid" aria-label="Portfolio summary">
      <div class="kpi-card">
        <div class="kpi-label">Repositories</div>
        <div class="kpi-value">${esc(summary.presentRepos ?? 0)} / ${esc(summary.totalRepos ?? 10)}</div>
        <div class="kpi-sub">8 apps + 2 shared libs</div>
      </div>
      <div class="kpi-card">
        <div class="kpi-label">Dirty Repos</div>
        <div class="kpi-value">${esc(summary.dirtyRepos ?? 0)}</div>
        <div class="kpi-sub">Uncommitted changes</div>
      </div>
      <div class="kpi-card">
        <div class="kpi-label">shared-lib Drift</div>
        <div class="kpi-value">${esc(summary.driftRepos ?? 0)}</div>
        <div class="kpi-sub">Baseline: ${esc(summary.baselineSharedLib || 'n/a')}</div>
      </div>
      <div class="kpi-card">
        <div class="kpi-label">Single-Flight Guard</div>
        <div class="kpi-value">${singleFlight.busy ? 'Active' : 'Clear'}</div>
        <div class="kpi-sub">${singleFlight.busy ? `${singleFlight.count} process(es) active` : 'Safe to run gates'}</div>
      </div>
      <div class="kpi-card">
        <div class="kpi-label">Plugins Active</div>
        <div class="kpi-value">${esc(plugins.enabledCount ?? 0)}</div>
        <div class="kpi-sub">${esc(plugins.disabledCount ?? 0)} disabled</div>
      </div>
    </section>

    <section class="toolbar" aria-label="Filters">
      <input
        id="search-input"
        class="search-box"
        type="search"
        placeholder="Filter by app, branch, or shared-lib version…"
        value="${esc(state.search)}"
        aria-label="Filter repositories"
      />
      <div class="filter-group">
        <button type="button" class="pill ${state.filter === 'all' ? 'active' : ''}" data-filter="all">All</button>
        <button type="button" class="pill ${state.filter === 'dirty' ? 'active' : ''}" data-filter="dirty">Dirty Only</button>
        <button type="button" class="pill ${state.filter === 'drift' ? 'active' : ''}" data-filter="drift">Drift Only</button>
      </div>
    </section>

    ${cardsHtml}
  `;

  bindEvents();
}

function bindEvents() {
  const refreshBtn = document.getElementById('btn-refresh');
  if (refreshBtn) {
    refreshBtn.addEventListener('click', refreshScan);
  }

  const searchInput = document.getElementById('search-input');
  if (searchInput) {
    searchInput.addEventListener('input', (e) => {
      state.search = e.target.value;
      const pos = e.target.selectionStart;
      render();
      const next = document.getElementById('search-input');
      if (next) {
        next.focus();
        if (typeof pos === 'number') next.setSelectionRange(pos, pos);
      }
    });
  }

  root.querySelectorAll('[data-filter]').forEach((btn) => {
    btn.addEventListener('click', () => {
      state.filter = btn.getAttribute('data-filter') || 'all';
      render();
    });
  });

  root.querySelectorAll('[data-action]').forEach((btn) => {
    btn.addEventListener('click', () => {
      const action = btn.getAttribute('data-action');
      const appName = btn.getAttribute('data-app');
      if (!appName) return;
      if (action === 'lint') runLint(appName);
      if (action === 'details') toggleDetails(appName);
      if (action === 'ask') {
        const repo = (state.data?.repos || []).find((r) => r.name === appName);
        if (repo) askAgent(repo);
      }
    });
  });
}

(async () => {
  render();
  try {
    await app.connect();
    const ctx = app.getHostContext();
    applyTheme(ctx);
    state.canMessage = Boolean(app.getHostCapabilities()?.message);
  } catch (err) {
    state.error = err?.message || 'Host handshake failed.';
  }
  render();
})();
