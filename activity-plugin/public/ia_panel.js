/**
 * In Absentia Discord Activity Collapsible 7-Tab Command Drawer (`public/ia_panel.js`).
 *
 * Strictly CSP-safe:
 * - Zero inline scripts, zero inline event attributes, zero raw HTML parsing, zero dynamic code evaluation.
 * - Mounts cleanly beside the 15x15 WebGL2 viewport (`#live` / `#stage`) in `civ13-core`.
 * - Talks exclusively to the authenticated Activity proxy (`/api/ia/*` or `/api/hotel/ia/*`),
 *   including the live SSE stream (`/api/ia/stream` or `/api/hotel/ia/stream`), never holding
 *   or seeing any Gateway secret or JWT in browser storage.
 */

const TABS = [
  { id: 'contracts', label: 'Contracts' },
  { id: 'craft', label: 'Craft' },
  { id: 'research', label: 'Research' },
  { id: 'civic', label: 'Civic' },
  { id: 'market', label: 'Market' },
  { id: 'governance', label: 'Govern' },
  { id: 'legacy', label: 'Legacy' },
];

const CONTRIBUTION_MODES = ['OWNER_ONLY', 'OPEN', 'APPROVAL_REQUIRED', 'INVITE_ONLY'];

const DEFAULT_TRIAL_OPTIONS = {
  temperature: ['low', 'medium', 'high', 'white_hot', 'straw', 'violet'],
  technique: ['cast', 'single_forge', 'fold_weld', 'forge_and_draw', 'cold_hammer'],
  quench_medium: ['air', 'water', 'oil', 'brine'],
  flux_ratio: ['none', 'light', 'balanced', 'heavy'],
};

const POLICY_TYPES = [
  { id: 'set_tax_rate', label: 'Set Tax Rate (0–25%)' },
  { id: 'building_priority', label: 'Building Priority' },
  { id: 'building_designation', label: 'Building Designation' },
  { id: 'trade_regulation', label: 'Trade Regulation' },
];

const SSE_EVENT_TYPES = [
  'message',
  'contract.started',
  'contract.progress',
  'contract.paused',
  'contract.resumed',
  'contract.completed',
  'contract.failed',
  'contract.cancelled',
  'contract.research_material_drop',
  'raid.warning',
  'raid.started',
  'raid.resolved',
  'zone.update',
  'character.stamina',
  'governance.election_started',
  'governance.policy_enacted',
  'market.trade',
  'world.event',
];

// ---------------------------------------------------------------------------
// Pure deterministic client-side helpers (also unit-tested in Node 24)
// ---------------------------------------------------------------------------

/**
 * Formats a duration in seconds as a concise human string (e.g. `1h 12m`, `4m 15s`, `0s`).
 */
export function formatDuration(seconds) {
  if (!Number.isFinite(seconds) || seconds <= 0) return '0s';
  const total = Math.ceil(seconds);
  const d = Math.floor(total / 86400);
  const h = Math.floor((total % 86400) / 3600);
  const m = Math.floor((total % 3600) / 60);
  const s = total % 60;
  if (d > 0) return `${d}d ${h}h`;
  if (h > 0) return `${h}h ${m}m`;
  if (m > 0) return `${m}m ${s}s`;
  return `${s}s`;
}

/**
 * Computes a cosmetic client-side effort & ETA projection from the last server snapshot.
 * Never authoritative — snaps back to server truth on every poll or SSE event.
 */
export function projectContractEta(contract, nowMs = Date.now(), snapshotMs = nowMs) {
  const effort = contract?.effort ?? {};
  const required = Number(effort.required ?? contract?.effort_required ?? 0);
  const baseInvested = Number(effort.invested ?? contract?.effort_invested ?? 0);
  const drainRate = Number(effort.drain_rate ?? contract?.drain_rate ?? 0);
  const status = String(contract?.status ?? 'PENDING').toUpperCase();

  const contributors = Array.isArray(contract?.contributors) ? contract.contributors : [];
  const activeContributors = contributors.filter(c => String(c?.status ?? '').toUpperCase() === 'ACTIVE');
  const combinedEfficiency = activeContributors.length > 0
    ? activeContributors.reduce((sum, c) => sum + Math.max(0, Number(c.current_efficiency ?? 1)), 0)
    : (status === 'ACTIVE' ? 1 : 0);

  const effortPerSecond = status === 'ACTIVE' && drainRate > 0 ? drainRate * combinedEfficiency : 0;
  const elapsedSec = Math.max(0, (nowMs - snapshotMs) / 1000);
  const projectedInvested = required > 0
    ? Math.min(required, baseInvested + effortPerSecond * elapsedSec)
    : baseInvested + effortPerSecond * elapsedSec;

  const remaining = Math.max(0, required - projectedInvested);
  const etaSeconds = status === 'ACTIVE' && effortPerSecond > 0
    ? remaining / effortPerSecond
    : null;
  const pct = required > 0 ? Math.min(100, Math.max(0, (projectedInvested / required) * 100)) : 0;

  return {
    status,
    required,
    projectedInvested,
    remaining,
    percent: Number(pct.toFixed(1)),
    effortPerSecond: Number(effortPerSecond.toFixed(3)),
    etaSeconds,
    etaLabel: status === 'ACTIVE'
      ? (etaSeconds !== null ? `~${formatDuration(etaSeconds)} (est.)` : 'Calculating...')
      : (status === 'PAUSED' ? `Paused (${contract?.pause?.reason ?? contract?.pause_reason ?? 'HOLD'})` : status),
  };
}

/**
 * Estimates crafting failure risk warning from character expertise and recipe difficulty.
 */
export function estimateFailureRisk(expertiseLevel, difficulty) {
  const exp = Number(expertiseLevel ?? 0);
  const diff = Number(difficulty ?? 0);
  if (!Number.isFinite(diff) || diff <= 0) {
    return { riskPercent: 0, severity: 'low', warning: null };
  }
  if (exp >= diff) {
    return { riskPercent: 0, severity: 'low', warning: null };
  }
  const gapRatio = (diff - exp) / diff;
  const riskPercent = Math.min(85, Math.max(5, Math.round(gapRatio * 65)));
  const severity = riskPercent >= 40 ? 'high' : 'medium';
  return {
    riskPercent,
    severity,
    warning: `Expertise ${exp.toFixed(1)} vs difficulty ${diff} — est. ${riskPercent}% failure risk.`,
  };
}

/**
 * Cross-checks required materials against combined character inventory and zone stockpile.
 */
export function checkMaterialAvailability(requiredMaterials = {}, inventoryItems = [], stockpileItems = []) {
  const counts = new Map();
  const addItems = list => {
    if (!Array.isArray(list)) return;
    for (const item of list) {
      if (!item || item.reserved_by || item.reserved) continue;
      const key = item.item_subtype || item.item_type || item.item_id || item.id;
      if (!key) continue;
      const qty = Number(item.quantity ?? 1);
      if (Number.isFinite(qty) && qty > 0) {
        counts.set(key, (counts.get(key) ?? 0) + qty);
      }
    }
  };
  addItems(inventoryItems);
  addItems(stockpileItems);

  const entries = Object.entries(requiredMaterials ?? {}).map(([itemId, needRaw]) => {
    const need = Number(needRaw ?? 0);
    const have = counts.get(itemId) ?? 0;
    return { itemId, need, have, ok: have >= need };
  });

  return {
    allAvailable: entries.every(e => e.ok),
    entries,
  };
}

/**
 * Formats an incoming SSE event into a concise, safe ticker record.
 */
export function parseSseEventPayload(eventName, rawData) {
  let payload = null;
  if (typeof rawData === 'string' && rawData.trim()) {
    try {
      payload = JSON.parse(rawData);
    } catch {
      payload = { summary: rawData.trim() };
    }
  } else if (rawData && typeof rawData === 'object') {
    payload = rawData;
  }

  const event = String(payload?.event || eventName || 'world.event');
  const topic = String(payload?.topic || 'world');
  const inner = payload?.payload && typeof payload.payload === 'object' ? payload.payload : payload;
  const summary = inner?.summary
    || inner?.detail
    || inner?.message
    || (inner?.knowledge_variant ? `${event}: ${inner.knowledge_variant}` : null)
    || (inner?.rune_id ? `${event}: ${inner.rune_id}` : null)
    || (inner?.zone_id ? `${event} (${inner.zone_id})` : event);

  return {
    event,
    topic,
    summary: String(summary).slice(0, 160),
    timestamp: payload?.timestamp || new Date().toISOString(),
  };
}

/**
 * Evaluates rune artificing mana allocation against an item's safe mana capacity.
 */
export function evaluateRuneInstability(allocation, capacity = 100) {
  const alloc = Number(allocation ?? 0);
  const cap = Number(capacity ?? 100);
  if (!Number.isFinite(alloc) || alloc <= 0 || !Number.isFinite(cap) || cap <= 0) {
    return { overAllocated: false, riskLabel: 'Stable' };
  }
  const ratio = alloc / cap;
  if (ratio > 1) {
    return { overAllocated: true, riskLabel: `Over-infused (${Math.round(ratio * 100)}% cap) — rupture risk!` };
  }
  if (ratio >= 0.8) {
    return { overAllocated: false, riskLabel: `High load (${Math.round(ratio * 100)}% cap)` };
  }
  return { overAllocated: false, riskLabel: `Stable (${Math.round(ratio * 100)}% cap)` };
}

// ---------------------------------------------------------------------------
// DOM helpers (strictly textContent + addEventListener, zero raw HTML parsing)
// ---------------------------------------------------------------------------

function el(tag, attrs = {}, children = []) {
  const node = document.createElement(tag);
  for (const [key, value] of Object.entries(attrs)) {
    if (value === undefined || value === null || value === false) continue;
    if (key === 'className') node.className = value;
    else if (key === 'textContent') node.textContent = String(value);
    else if (key === 'value' && ('value' in node)) node.value = String(value);
    else if (key === 'checked' && ('checked' in node)) node.checked = Boolean(value);
    else if (key === 'disabled' && ('disabled' in node)) node.disabled = Boolean(value);
    else if (key === 'hidden') node.hidden = Boolean(value);
    else node.setAttribute(key, String(value));
  }
  for (const child of children) {
    if (child !== undefined && child !== null && child !== false) {
      node.append(typeof child === 'string' ? document.createTextNode(child) : child);
    }
  }
  return node;
}

function progressBar(percent, tone = '') {
  const clamped = Math.min(100, Math.max(0, Number(percent) || 0));
  const fill = el('div', { className: `ia-progress-fill${tone ? ` is-${tone}` : ''}` });
  fill.style.width = `${clamped}%`;
  return el('div', { className: 'ia-progress-track', role: 'progressbar', 'aria-valuenow': Math.round(clamped), 'aria-valuemin': 0, 'aria-valuemax': 100 }, [fill]);
}

function normalizeCollection(raw, ...keys) {
  if (Array.isArray(raw)) return raw;
  if (raw && typeof raw === 'object') {
    for (const k of keys) {
      if (Array.isArray(raw[k])) return raw[k];
      if (raw[k] && typeof raw[k] === 'object' && !Array.isArray(raw[k])) {
        return Object.entries(raw[k]).map(([id, val]) => (typeof val === 'object' && val !== null ? { id, ...val } : { id, value: val }));
      }
    }
  }
  return [];
}

// ---------------------------------------------------------------------------
// Drawer controller
// ---------------------------------------------------------------------------

class IaPanelController {
  constructor({ standalone = false, preferredApiBase = null } = {}) {
    this.standalone = standalone;
    this.apiBase = preferredApiBase;
    this.open = standalone;
    this.activeTab = 'contracts';
    this.loading = false;
    this.snapshotAt = Date.now();
    this.banner = null;
    this.pendingCancelId = null;
    this.retireConfirmed = false;
    this.feedExpanded = false;
    this.pollTimer = null;
    this.etaTimer = null;
    this.sseSource = null;
    this.sseState = 'idle'; // idle | connecting | live | error
    this.sseTopicKey = '';
    this.sseRefreshTimer = null;

    this.state = {
      configured: true,
      account: null,
      skillpoints: null,
      knowledgeLibrary: [],
      characters: [],
      selectedCharId: '',
      charStats: null,
      charExpertise: {},
      charKnowledge: new Set(),
      charInventory: [],
      charResearchMaterials: [],
      charContracts: [],
      charWallet: null,
      charDiscoveries: { variant_discoveries: [], research_discoveries: [] },
      researchJournal: [],
      openContracts: [],
      knowledgeCatalog: [],
      runesCatalog: [],
      consumablesCatalog: [],
      zones: [],
      regions: [],
      selectedZoneId: '',
      zoneChalice: null,
      zoneMana: null,
      zoneStockpile: [],
      zoneTreasury: null,
      nextRaid: null,
      raids: [],
      marketListings: [],
      marketHistory: [],
      economyStats: null,
      offices: [],
      elections: [],
      policies: [],
      auditEvents: [],
      liveFeed: [],
    };

    this.craftDraft = {
      contributionMode: 'OWNER_ONLY',
      quantity: 1,
      artificeItemId: '',
      artificeRuneId: 'rune_sharpness',
      artificeMana: 35,
      teachKnowledgeId: 'iron_sword:cast',
      teachApprenticeId: '',
      consumeId: 'hearth_bread',
    };

    this.researchDraft = {
      deconstructItem: 'iron_sword:cast',
      expContractId: '',
      expTarget: 'iron_sword:folded',
      temperature: 'white_hot',
      technique: 'fold_weld',
      quench_medium: 'oil',
      flux_ratio: 'balanced',
    };

    this.marketDraft = {
      itemId: '',
      priceWu: 50,
      quantity: 1,
      transferToId: '',
      transferAmount: 10,
      transferReason: 'trade',
    };

    this.govDraft = {
      policyType: 'set_tax_rate',
      taxRatePercent: 5,
      policyValue: 'advanced_forge',
    };
  }

  mount() {
    this.drawer = el('aside', {
      id: 'ia-drawer',
      className: this.open ? '' : 'is-collapsed',
      'aria-label': 'In Absentia Command Drawer',
    });

    this.headSub = el('span', { className: 'ia-head-sub', textContent: 'Connecting to In Absentia ledger...' });
    this.refreshBtn = el('button', { type: 'button', className: 'plain', textContent: 'Refresh' });
    this.refreshBtn.addEventListener('click', () => this.refreshAll());

    const headActions = [this.refreshBtn];
    if (!this.standalone) {
      this.closeBtn = el('button', { type: 'button', className: 'plain', textContent: 'Hide', 'aria-label': 'Collapse In Absentia drawer' });
      this.closeBtn.addEventListener('click', () => this.setOpen(false));
      headActions.push(this.closeBtn);
    }

    const head = el('div', { className: 'ia-head' }, [
      el('div', { className: 'ia-head-title' }, [
        el('h2', { textContent: 'In Absentia' }),
        this.headSub,
      ]),
      el('div', { className: 'ia-head-actions' }, headActions),
    ]);

    this.charSelect = el('select', { 'aria-label': 'Active character' });
    this.charSelect.addEventListener('change', () => {
      this.state.selectedCharId = this.charSelect.value;
      this.retireConfirmed = false;
      this.refreshCharacterAndWorld();
      this.syncEventStream();
    });

    this.zoneSelect = el('select', { 'aria-label': 'Active zone' });
    this.zoneSelect.addEventListener('change', () => {
      this.state.selectedZoneId = this.zoneSelect.value;
      this.refreshZone();
      this.syncEventStream();
    });

    this.contextPills = el('div', { className: 'ia-pill-row' });
    const contextBar = el('div', { className: 'ia-context' }, [
      el('div', { className: 'ia-context-row' }, [this.charSelect, this.zoneSelect]),
      this.contextPills,
    ]);

    this.tabButtons = new Map();
    const tabBar = el('div', { className: 'ia-tabs', role: 'tablist', 'aria-label': 'In Absentia sections' });
    for (const tab of TABS) {
      const btn = el('button', {
        type: 'button',
        role: 'tab',
        'data-ia-tab': tab.id,
        'aria-selected': String(this.activeTab === tab.id),
        textContent: tab.label,
      });
      btn.addEventListener('click', () => this.selectTab(tab.id));
      this.tabButtons.set(tab.id, btn);
      tabBar.append(btn);
    }

    // Live SSE Event Ticker
    this.tickerDot = el('span', { className: 'ia-ticker-dot', 'aria-hidden': 'true' });
    this.tickerText = el('span', { className: 'ia-ticker-text', textContent: 'Event stream idle' });
    this.tickerToggle = el('button', { type: 'button', className: 'plain ia-ticker-toggle', textContent: 'Feed (0)', 'aria-expanded': 'false' });
    this.tickerToggle.addEventListener('click', () => {
      this.feedExpanded = !this.feedExpanded;
      this.tickerToggle.setAttribute('aria-expanded', String(this.feedExpanded));
      this.feedLogEl.hidden = !this.feedExpanded;
      this.renderFeedLog();
    });
    const tickerBar = el('div', { className: 'ia-ticker', role: 'region', 'aria-label': 'Live world events' }, [
      this.tickerDot,
      this.tickerText,
      this.tickerToggle,
    ]);
    this.feedLogEl = el('div', { className: 'ia-feed-log', hidden: true });

    this.bannerEl = el('div', { className: 'ia-banner', role: 'status', hidden: true });
    this.bodyEl = el('div', { className: 'ia-body' });
    this.footLeft = el('span', { textContent: 'Server authoritative' });
    this.footRight = el('span', { textContent: 'Idle' });
    const foot = el('div', { className: 'ia-foot' }, [this.footLeft, this.footRight]);

    this.drawer.append(head, contextBar, tabBar, tickerBar, this.feedLogEl, this.bannerEl, this.bodyEl, foot);

    if (this.standalone) {
      const root = document.getElementById('ia-standalone-root') || document.body;
      root.append(this.drawer);
    } else {
      const live = document.getElementById('live');
      if (live) live.append(this.drawer);
      else document.body.append(this.drawer);

      const nav = document.querySelector('header nav');
      if (nav) {
        this.navToggle = el('button', {
          type: 'button',
          id: 'ia-nav-toggle',
          'aria-pressed': String(this.open),
          'aria-controls': 'ia-drawer',
          textContent: 'Ledger',
        });
        this.navToggle.addEventListener('click', () => this.setOpen(!this.open));
        nav.append(this.navToggle);
      }

      const stage = document.getElementById('stage');
      if (stage) {
        this.stageToggle = el('button', {
          type: 'button',
          id: 'ia-drawer-launch',
          'aria-expanded': String(this.open),
          'aria-controls': 'ia-drawer',
          textContent: 'IA Ledger',
        });
        this.stageToggle.addEventListener('click', () => this.setOpen(!this.open));
        stage.append(this.stageToggle);
      }
    }

    this.render();
    this.bootstrap();
  }

  setOpen(nextOpen) {
    this.open = Boolean(nextOpen);
    this.drawer.classList.toggle('is-collapsed', !this.open);
    if (this.navToggle) this.navToggle.setAttribute('aria-pressed', String(this.open));
    if (this.stageToggle) this.stageToggle.setAttribute('aria-expanded', String(this.open));
    if (this.open) {
      this.refreshAll().then(() => this.syncEventStream());
    } else {
      this.closeEventStream();
    }
  }

  selectTab(tabId) {
    if (!TABS.some(t => t.id === tabId)) return;
    this.activeTab = tabId;
    for (const [id, btn] of this.tabButtons.entries()) {
      btn.setAttribute('aria-selected', String(id === tabId));
    }
    this.renderBody();
  }

  setBanner(message, tone = 'info') {
    this.banner = message ? { message, tone } : null;
    if (!this.banner) {
      this.bannerEl.hidden = true;
      this.bannerEl.textContent = '';
      this.bannerEl.className = 'ia-banner';
      return;
    }
    this.bannerEl.hidden = false;
    this.bannerEl.textContent = this.banner.message;
    this.bannerEl.className = `ia-banner${tone === 'error' ? ' is-error' : tone === 'ok' ? ' is-ok' : ''}`;
  }

  async resolveApiBase() {
    if (this.apiBase) return this.apiBase;
    for (const candidate of ['/api/ia', '/api/hotel/ia']) {
      try {
        const res = await fetch(`${candidate}/status`, { headers: { Accept: 'application/json' } });
        if (res.status !== 404) {
          this.apiBase = candidate;
          return candidate;
        }
      } catch {
        // Try next candidate
      }
    }
    this.apiBase = '/api/ia';
    return this.apiBase;
  }

  async api(subPath, { method = 'GET', body = null } = {}) {
    const base = await this.resolveApiBase();
    const opts = {
      method,
      headers: { Accept: 'application/json' },
    };
    if (body !== null) {
      opts.headers['Content-Type'] = 'application/json';
      opts.body = JSON.stringify(body);
    }
    const res = await fetch(`${base}${subPath}`, opts);
    const json = await res.json().catch(() => ({}));
    if (res.status === 401 && json.login) {
      window.dispatchEvent(new CustomEvent('civ13-signin', { detail: json }));
    }
    return { ok: res.ok, status: res.status, data: json };
  }

  async bootstrap() {
    await this.resolveApiBase();
    if (this.open) {
      await this.refreshAll();
      this.syncEventStream();
    }
    this.pollTimer = setInterval(() => {
      if (this.open && !this.loading) this.refreshAll({ silent: true });
    }, 20000);
    this.etaTimer = setInterval(() => {
      if (this.open && (this.activeTab === 'contracts' || this.activeTab === 'civic')) {
        this.tickCosmeticTimers();
      }
    }, 1000);
    window.addEventListener('beforeunload', () => this.closeEventStream());
  }

  // --- Live SSE Event Stream ----------------------------------------------

  closeEventStream() {
    if (this.sseSource) {
      this.sseSource.close();
      this.sseSource = null;
    }
    this.sseTopicKey = '';
    this.sseState = 'idle';
    this.updateTickerUi();
  }

  async syncEventStream() {
    if (!this.open || !this.state.configured || typeof EventSource !== 'function') {
      this.closeEventStream();
      return;
    }
    const topics = ['world'];
    if (this.state.selectedZoneId) topics.push(`zone:${this.state.selectedZoneId}`);
    if (this.state.selectedCharId) topics.push(`character:${this.state.selectedCharId}`);
    const topicKey = topics.join(',');
    if (this.sseSource && this.sseTopicKey === topicKey) return;

    this.closeEventStream();
    this.sseTopicKey = topicKey;
    this.sseState = 'connecting';
    this.updateTickerUi();

    const base = await this.resolveApiBase();
    const url = `${base}/stream?topics=${encodeURIComponent(topicKey)}`;
    const es = new EventSource(url);
    this.sseSource = es;

    es.addEventListener('open', () => {
      if (this.sseSource !== es) return;
      this.sseState = 'live';
      this.updateTickerUi();
    });
    es.addEventListener('error', () => {
      if (this.sseSource !== es) return;
      this.sseState = 'warn';
      this.updateTickerUi();
    });

    const onEvent = eventName => evt => {
      if (this.sseSource !== es) return;
      this.sseState = 'live';
      const parsed = parseSseEventPayload(eventName, evt.data);
      this.state.liveFeed.unshift(parsed);
      if (this.state.liveFeed.length > 25) this.state.liveFeed.length = 25;
      this.updateTickerUi();
      if (this.feedExpanded) this.renderFeedLog();

      if (!this.sseRefreshTimer) {
        this.sseRefreshTimer = setTimeout(() => {
          this.sseRefreshTimer = null;
          if (this.open && !this.loading) this.refreshAll({ silent: true });
        }, 1200);
      }
    };

    for (const evtName of SSE_EVENT_TYPES) {
      es.addEventListener(evtName, onEvent(evtName));
    }
  }

  updateTickerUi() {
    if (!this.tickerDot || !this.tickerText || !this.tickerToggle) return;
    this.tickerDot.className = `ia-ticker-dot${this.sseState === 'live' ? ' is-live' : this.sseState === 'warn' ? ' is-warn' : ''}`;
    const latest = this.state.liveFeed[0];
    if (latest) {
      this.tickerText.textContent = `${latest.summary}`;
    } else if (this.sseState === 'live') {
      this.tickerText.textContent = 'Live event stream connected';
    } else if (this.sseState === 'connecting') {
      this.tickerText.textContent = 'Connecting to live event stream...';
    } else if (this.sseState === 'warn') {
      this.tickerText.textContent = 'Event stream reconnecting...';
    } else {
      this.tickerText.textContent = 'Event stream idle';
    }
    this.tickerToggle.textContent = `Feed (${this.state.liveFeed.length})`;
  }

  renderFeedLog() {
    if (!this.feedLogEl) return;
    if (!this.state.liveFeed.length) {
      this.feedLogEl.replaceChildren(el('div', { className: 'ia-card-meta', textContent: 'No live events received yet.' }));
      return;
    }
    this.feedLogEl.replaceChildren(...this.state.liveFeed.map(item => el('div', { className: 'ia-feed-row' }, [
      el('div', {}, [
        el('div', { className: 'ia-feed-topic', textContent: item.event }),
        el('div', { textContent: item.summary }),
      ]),
      el('span', { className: 'ia-feed-time', textContent: item.timestamp ? new Date(item.timestamp).toLocaleTimeString() : '' }),
    ])));
  }

  // --- Data Loading --------------------------------------------------------

  async refreshAll({ silent = false } = {}) {
    if (this.loading) return;
    this.loading = true;
    this.refreshBtn.disabled = true;
    if (!silent) this.footRight.textContent = 'Syncing...';

    try {
      const statusRes = await this.api('/status');
      if (statusRes.status === 401 || statusRes.status === 403) {
        this.setBanner(statusRes.data?.message || 'Sign in with Discord to load your In Absentia ledger.', 'error');
        this.headSub.textContent = 'Signed out';
        return;
      }
      if (!statusRes.data?.configured) {
        this.state.configured = false;
        this.setBanner('In Absentia gateway is not configured on this host.', 'error');
        this.headSub.textContent = 'Gateway offline';
        return;
      }
      this.state.configured = true;

      const [
        accRes, spRes, libRes, charsRes, knowRes, zonesRes, openRes,
        runesRes, consRes, regionsRes, listRes, histRes, ecoRes, auditRes,
      ] = await Promise.all([
        this.api('/account'),
        this.api('/account/skillpoints'),
        this.api('/account/knowledge-library'),
        this.api('/characters'),
        this.api('/knowledge'),
        this.api('/world/zones'),
        this.api('/contracts?contribution_mode=OPEN&status=ACTIVE'),
        this.api('/gamedata/runes'),
        this.api('/gamedata/consumables'),
        this.api('/world/regions'),
        this.api('/market/listings'),
        this.api('/market/history'),
        this.api('/economy/stats'),
        this.api('/audit/events?limit=15'),
      ]);

      if (accRes.ok) this.state.account = accRes.data?.account ?? accRes.data;
      if (spRes.ok) this.state.skillpoints = spRes.data;
      if (libRes.ok) this.state.knowledgeLibrary = normalizeCollection(libRes.data, 'entries');

      const chars = normalizeCollection(charsRes.data, 'characters');
      this.state.characters = chars;
      if (!chars.some(c => c.id === this.state.selectedCharId)) {
        const alive = chars.find(c => String(c.status ?? 'alive').toLowerCase() === 'alive');
        this.state.selectedCharId = alive?.id ?? chars[0]?.id ?? '';
      }

      this.state.knowledgeCatalog = normalizeCollection(knowRes.data, 'knowledge', 'entries');
      this.state.runesCatalog = normalizeCollection(runesRes.data?.data ?? runesRes.data, 'runes');
      this.state.consumablesCatalog = normalizeCollection(consRes.data?.data ?? consRes.data, 'consumables');

      const zones = normalizeCollection(zonesRes.data, 'zones');
      this.state.zones = zones;
      if (!zones.some(z => z.id === this.state.selectedZoneId)) {
        const activeChar = this.activeCharacter();
        this.state.selectedZoneId = activeChar?.zone_id || zones[0]?.id || 'ironhaven';
      }

      this.state.regions = normalizeCollection(regionsRes.data, 'regions', 'data');
      this.state.openContracts = normalizeCollection(openRes.data, 'contracts');
      this.state.marketListings = normalizeCollection(listRes.data, 'listings');
      this.state.marketHistory = normalizeCollection(histRes.data, 'history');
      if (ecoRes.ok) this.state.economyStats = ecoRes.data;
      if (auditRes.ok) this.state.auditEvents = normalizeCollection(auditRes.data, 'events');

      await this.refreshCharacterAndWorld({ skipRender: true });
      this.snapshotAt = Date.now();
      this.headSub.textContent = this.state.account?.byond_ckey
        ? `Linked: ${this.state.account.byond_ckey}`
        : `Discord ID ${statusRes.data.discord_id}`;
      this.footRight.textContent = `Synced ${new Date(this.snapshotAt).toLocaleTimeString()}`;
      if (!silent) this.setBanner(null);
    } catch {
      this.setBanner('Could not reach the In Absentia gateway.', 'error');
      this.footRight.textContent = 'Sync failed';
    } finally {
      this.loading = false;
      this.refreshBtn.disabled = false;
      this.render();
    }
  }

  async refreshCharacterAndWorld({ skipRender = false } = {}) {
    const charId = this.state.selectedCharId;
    if (charId) {
      const [statsRes, expRes, knowRes, invRes, rmRes, ctrRes, walRes, jrnRes, discRes] = await Promise.all([
        this.api(`/characters/${encodeURIComponent(charId)}/stats`),
        this.api(`/characters/${encodeURIComponent(charId)}/expertise`),
        this.api(`/characters/${encodeURIComponent(charId)}/knowledge`),
        this.api(`/characters/${encodeURIComponent(charId)}/inventory`),
        this.api(`/characters/${encodeURIComponent(charId)}/inventory?type=research_material`),
        this.api(`/characters/${encodeURIComponent(charId)}/contracts`),
        this.api(`/characters/${encodeURIComponent(charId)}/wallet`),
        this.api(`/characters/${encodeURIComponent(charId)}/research-journal`),
        this.api(`/characters/${encodeURIComponent(charId)}/discoveries`),
      ]);
      if (statsRes.ok) this.state.charStats = statsRes.data;
      if (expRes.ok) this.state.charExpertise = expRes.data?.expertise ?? expRes.data ?? {};
      if (knowRes.ok) {
        const list = normalizeCollection(knowRes.data, 'knowledge', 'entries');
        this.state.charKnowledge = new Set(list.map(k => (typeof k === 'string' ? k : k.id || k.knowledge_id)).filter(Boolean));
      }
      if (invRes.ok) this.state.charInventory = normalizeCollection(invRes.data, 'items');
      if (rmRes.ok) this.state.charResearchMaterials = normalizeCollection(rmRes.data, 'items');
      if (ctrRes.ok) this.state.charContracts = normalizeCollection(ctrRes.data, 'contracts');
      if (walRes.ok) this.state.charWallet = walRes.data;
      if (jrnRes.ok) this.state.researchJournal = normalizeCollection(jrnRes.data, 'trials', 'entries');
      if (discRes.ok) {
        this.state.charDiscoveries = {
          variant_discoveries: Array.isArray(discRes.data?.variant_discoveries) ? discRes.data.variant_discoveries : [],
          research_discoveries: Array.isArray(discRes.data?.research_discoveries) ? discRes.data.research_discoveries : [],
        };
      }
    }

    await this.refreshZone({ skipRender: true });
    this.snapshotAt = Date.now();
    if (!skipRender) this.render();
  }

  async refreshZone({ skipRender = false } = {}) {
    const zoneId = this.state.selectedZoneId || 'ironhaven';
    const [chaliceRes, manaRes, stockRes, treasRes, raidRes, raidsRes, offRes, elecRes, polRes] = await Promise.all([
      this.api(`/world/zones/${encodeURIComponent(zoneId)}/chalice`),
      this.api(`/world/zones/${encodeURIComponent(zoneId)}/mana`),
      this.api(`/world/zones/${encodeURIComponent(zoneId)}/stockpile`),
      this.api(`/world/zones/${encodeURIComponent(zoneId)}/treasury`),
      this.api(`/world/raids/next?zone_id=${encodeURIComponent(zoneId)}`),
      this.api(`/world/raids?zone_id=${encodeURIComponent(zoneId)}`),
      this.api(`/governance/offices?zone_id=${encodeURIComponent(zoneId)}`),
      this.api(`/governance/elections?zone_id=${encodeURIComponent(zoneId)}`),
      this.api(`/governance/policies?zone_id=${encodeURIComponent(zoneId)}`),
    ]);
    if (chaliceRes.ok) this.state.zoneChalice = chaliceRes.data;
    if (manaRes.ok) this.state.zoneMana = manaRes.data;
    if (stockRes.ok) this.state.zoneStockpile = normalizeCollection(stockRes.data, 'stockpile', 'items');
    if (treasRes.ok) this.state.zoneTreasury = treasRes.data;
    if (raidRes.ok) this.state.nextRaid = raidRes.data && Object.hasOwn(raidRes.data, 'raid') ? raidRes.data.raid : raidRes.data;
    if (raidsRes.ok) this.state.raids = normalizeCollection(raidsRes.data, 'raids');
    if (offRes.ok) this.state.offices = normalizeCollection(offRes.data, 'offices');
    if (elecRes.ok) this.state.elections = normalizeCollection(elecRes.data, 'elections');
    if (polRes.ok) this.state.policies = normalizeCollection(polRes.data, 'policies');
    if (!skipRender) this.render();
  }

  activeCharacter() {
    return this.state.characters.find(c => c.id === this.state.selectedCharId) ?? null;
  }

  tickCosmeticTimers() {
    const now = Date.now();
    for (const node of this.bodyEl.querySelectorAll('[data-ia-contract-id]')) {
      const id = node.getAttribute('data-ia-contract-id');
      const contract = this.state.charContracts.find(c => c.id === id) || this.state.openContracts.find(c => c.id === id);
      if (!contract) continue;
      const proj = projectContractEta(contract, now, this.snapshotAt);
      const fill = node.querySelector('.ia-progress-fill');
      if (fill) fill.style.width = `${proj.percent}%`;
      const effortText = node.querySelector('[data-ia-effort-text]');
      if (effortText) effortText.textContent = `${proj.projectedInvested.toFixed(1)} / ${proj.required.toFixed(0)} effort (${proj.percent}%)`;
      const etaText = node.querySelector('[data-ia-eta-text]');
      if (etaText) etaText.textContent = proj.etaLabel;
    }

    const raidNode = this.bodyEl.querySelector('[data-ia-raid-at]');
    if (raidNode) {
      const atMs = Date.parse(raidNode.getAttribute('data-ia-raid-at') || '');
      if (Number.isFinite(atMs)) {
        const secs = Math.max(0, (atMs - now) / 1000);
        raidNode.textContent = secs > 0 ? `In ${formatDuration(secs)}` : 'Raid imminent / active!';
      }
    }
  }

  render() {
    this.renderContext();
    this.updateTickerUi();
    this.renderBody();
  }

  renderContext() {
    const chars = this.state.characters;
    this.charSelect.replaceChildren(
      ...(chars.length
        ? chars.map(c => el('option', { value: c.id, textContent: `${c.name} (${c.species || 'human'})` }))
        : [el('option', { value: '', textContent: 'No characters' })]),
    );
    this.charSelect.value = this.state.selectedCharId;

    const zones = this.state.zones;
    this.zoneSelect.replaceChildren(
      ...(zones.length
        ? zones.map(z => el('option', { value: z.id, textContent: z.name || z.slug || z.id }))
        : [el('option', { value: 'ironhaven', textContent: 'Ironhaven' })]),
    );
    this.zoneSelect.value = this.state.selectedZoneId || 'ironhaven';

    const char = this.activeCharacter();
    const pills = [];
    if (char) {
      const curStam = Number(this.state.charStats?.current_stamina ?? char.current_stamina ?? 0);
      const maxStam = Number(this.state.charStats?.max_stamina ?? char.max_stamina ?? 100);
      const stamTone = maxStam > 0 && curStam / maxStam < 0.25 ? 'is-bad' : (maxStam > 0 && curStam / maxStam < 0.5 ? 'is-warn' : 'is-good');
      pills.push(el('span', { className: `ia-pill ${stamTone}`, textContent: `Stamina ${curStam.toFixed(0)}/${maxStam.toFixed(0)}` }));
    }
    const wu = Number(this.state.charWallet?.balance_wu ?? this.state.charWallet?.wallet_wu ?? char?.wallet_wu ?? 0);
    pills.push(el('span', { className: 'ia-pill', textContent: `${wu.toFixed(1)} WU` }));
    if (this.state.skillpoints) {
      pills.push(el('span', { className: 'ia-pill', textContent: `${this.state.skillpoints.banked ?? 0} SP` }));
    }
    if (this.state.zoneChalice) {
      const charge = Number(this.state.zoneChalice.mana_charge ?? this.state.zoneChalice.charge ?? 0);
      const cap = Number(this.state.zoneChalice.mana_capacity ?? this.state.zoneChalice.capacity ?? 100);
      const pct = cap > 0 ? Math.round((charge / cap) * 100) : 0;
      const tone = pct < 25 ? 'is-bad' : pct < 55 ? 'is-warn' : 'is-good';
      pills.push(el('span', { className: `ia-pill ${tone}`, textContent: `Chalice ${pct}%` }));
    }
    this.contextPills.replaceChildren(...pills);
  }

  renderBody() {
    this.bodyEl.replaceChildren();
    if (this.activeTab === 'contracts') this.renderContractsTab();
    else if (this.activeTab === 'craft') this.renderCraftTab();
    else if (this.activeTab === 'research') this.renderResearchTab();
    else if (this.activeTab === 'civic') this.renderCivicTab();
    else if (this.activeTab === 'market') this.renderMarketTab();
    else if (this.activeTab === 'governance') this.renderGovernanceTab();
    else if (this.activeTab === 'legacy') this.renderLegacyTab();
  }

  // --- Tab 1: Contracts + Consumables -------------------------------------

  renderContractsTab() {
    const mineSection = el('section', { className: 'ia-section' }, [
      el('div', { className: 'ia-section-head' }, [
        el('h3', { textContent: 'Active & Paused Contracts' }),
        el('span', { className: 'ia-card-meta', textContent: `${this.state.charContracts.length} total` }),
      ]),
    ]);

    if (!this.state.charContracts.length) {
      mineSection.append(el('div', { className: 'ia-empty', textContent: 'No active contracts. Declare one in Craft, Research, or Civic.' }));
    } else {
      for (const c of this.state.charContracts) {
        mineSection.append(this.buildContractCard(c, { isMine: true }));
      }
    }

    // Consumable buff bar (Phase 2 food & apothecary)
    const consumables = this.state.consumablesCatalog.length
      ? this.state.consumablesCatalog
      : [
        { id: 'hearth_bread', name: 'Hearth Bread' },
        { id: 'spiced_stew', name: 'Spiced Stew' },
        { id: 'vigor_tonic', name: 'Vigor Tonic' },
        { id: 'mana_draught', name: 'Mana Draught' },
        { id: 'ward_salve', name: 'Ward Salve' },
      ];
    const consSelect = el('select', { 'aria-label': 'Consumable item' }, consumables.map(c => el('option', {
      value: c.id,
      textContent: c.name ? `${c.name} (${c.id})` : c.id,
    })));
    consSelect.value = consumables.some(c => c.id === this.craftDraft.consumeId) ? this.craftDraft.consumeId : consumables[0].id;
    this.craftDraft.consumeId = consSelect.value;
    consSelect.addEventListener('change', () => { this.craftDraft.consumeId = consSelect.value; });

    const consumeBtn = el('button', { type: 'button', className: 'plain', textContent: 'Consume Buff', disabled: !this.state.selectedCharId });
    consumeBtn.addEventListener('click', () => this.consumeItem(this.craftDraft.consumeId));

    const buffSection = el('section', { className: 'ia-section' }, [
      el('div', { className: 'ia-section-head' }, [el('h3', { textContent: 'Provisions & Tonics' })]),
      el('div', { className: 'ia-card' }, [
        el('div', { className: 'ia-form-row' }, [el('label', { textContent: 'Provision' }), consSelect]),
        el('div', { className: 'ia-btn-row' }, [consumeBtn]),
      ]),
    ]);

    const openSection = el('section', { className: 'ia-section' }, [
      el('div', { className: 'ia-section-head' }, [
        el('h3', { textContent: 'Open Cooperative Contracts' }),
        el('span', { className: 'ia-card-meta', textContent: `${this.state.openContracts.length} open` }),
      ]),
    ]);

    if (!this.state.openContracts.length) {
      openSection.append(el('div', { className: 'ia-empty', textContent: 'No open cooperative contracts in this zone right now.' }));
    } else {
      for (const c of this.state.openContracts) {
        openSection.append(this.buildContractCard(c, { isMine: false }));
      }
    }

    this.bodyEl.append(mineSection, buffSection, openSection);
  }

  async consumeItem(consumableId) {
    const charId = this.state.selectedCharId;
    if (!charId || !consumableId) return;
    const res = await this.api(`/characters/${encodeURIComponent(charId)}/consume`, {
      method: 'POST',
      body: { consumable_id: consumableId },
    });
    if (!res.ok) {
      this.setBanner(res.data?.detail || res.data?.message || res.data?.error || 'Could not consume provision.', 'error');
      return;
    }
    this.setBanner(`Applied ${consumableId} buff.`, 'ok');
    await this.refreshCharacterAndWorld();
  }

  buildContractCard(contract, { isMine }) {
    const proj = projectContractEta(contract, Date.now(), this.snapshotAt);
    const tone = proj.status === 'ACTIVE' ? 'good' : (proj.status === 'PAUSED' ? 'warn' : '');
    const card = el('article', {
      className: `ia-card${tone ? ` is-${tone}` : ''}`,
      'data-ia-contract-id': contract.id,
    });

    const title = contract.knowledge_variant || contract.target_knowledge || contract.type || 'Contract';
    const badge = el('span', { className: `ia-pill${tone ? ` is-${tone}` : ''}`, textContent: proj.status });
    card.append(el('div', { className: 'ia-card-top' }, [
      el('div', {}, [
        el('div', { className: 'ia-card-title', textContent: title }),
        el('div', { className: 'ia-card-meta', textContent: `${contract.type || 'CONTRACT'} · ${contract.contribution_mode || 'OWNER_ONLY'} · ${contract.commitment_category || 'LABOR'}` }),
      ]),
      badge,
    ]));

    card.append(el('div', { className: 'ia-progress-wrap' }, [
      progressBar(proj.percent, proj.status === 'ACTIVE' ? 'sage' : 'warn'),
      el('div', { className: 'ia-progress-labels' }, [
        el('span', { 'data-ia-effort-text': '1', textContent: `${proj.projectedInvested.toFixed(1)} / ${proj.required.toFixed(0)} effort (${proj.percent}%)` }),
        el('span', { 'data-ia-eta-text': '1', textContent: proj.etaLabel }),
      ]),
    ]));

    const actions = el('div', { className: 'ia-btn-row' });
    const charId = this.state.selectedCharId;
    const isOwner = charId && contract.owner_id === charId;
    const isContributor = charId && Array.isArray(contract.contributors)
      && contract.contributors.some(x => (x.character_id || x.char_id) === charId && String(x.status).toUpperCase() !== 'WITHDRAWN');

    if (isMine && (isOwner || !contract.owner_id)) {
      if (proj.status === 'ACTIVE') {
        const pauseBtn = el('button', { type: 'button', className: 'plain', textContent: 'Pause' });
        pauseBtn.addEventListener('click', () => this.mutateContract(contract.id, 'PATCH', { action: 'pause', character_id: charId }, 'Contract paused.'));
        actions.append(pauseBtn);
      } else if (proj.status === 'PAUSED') {
        const resumeBtn = el('button', { type: 'button', textContent: 'Resume' });
        resumeBtn.addEventListener('click', () => this.mutateContract(contract.id, 'PATCH', { action: 'resume', character_id: charId }, 'Contract resumed.'));
        actions.append(resumeBtn);
      }

      if (proj.status === 'ACTIVE' || proj.status === 'PAUSED' || proj.status === 'PENDING') {
        if (this.pendingCancelId === contract.id) {
          const confirmBtn = el('button', { type: 'button', className: 'ia-danger', textContent: 'Confirm Cancel' });
          confirmBtn.addEventListener('click', () => {
            this.pendingCancelId = null;
            this.mutateContract(contract.id, 'DELETE', null, 'Contract cancelled.');
          });
          const abortBtn = el('button', { type: 'button', className: 'plain', textContent: 'Keep' });
          abortBtn.addEventListener('click', () => { this.pendingCancelId = null; this.renderBody(); });
          actions.append(confirmBtn, abortBtn);
        } else {
          const cancelBtn = el('button', { type: 'button', className: 'ia-danger', textContent: 'Cancel' });
          cancelBtn.addEventListener('click', () => { this.pendingCancelId = contract.id; this.renderBody(); });
          actions.append(cancelBtn);
        }
      }
    }

    if (!isOwner && String(contract.contribution_mode ?? '').toUpperCase() === 'OPEN') {
      if (isContributor) {
        const wdBtn = el('button', { type: 'button', className: 'plain', textContent: 'Withdraw' });
        wdBtn.addEventListener('click', () => this.mutateContract(`${contract.id}/contribute?character_id=${encodeURIComponent(charId)}`, 'DELETE', null, 'Withdrew from cooperative contract.'));
        actions.append(wdBtn);
      } else {
        const joinBtn = el('button', { type: 'button', textContent: 'Join / Contribute' });
        joinBtn.addEventListener('click', () => this.mutateContract(`${contract.id}/contribute`, 'POST', { character_id: charId }, 'Joined cooperative contract!'));
        actions.append(joinBtn);
      }
    }

    if (actions.childElementCount > 0) card.append(actions);
    return card;
  }

  async mutateContract(pathSuffix, method, body, successMsg) {
    const res = await this.api(`/contracts/${pathSuffix}`, { method, body });
    if (!res.ok) {
      this.setBanner(res.data?.detail || res.data?.message || res.data?.error || 'Contract action failed.', 'error');
      return;
    }
    this.setBanner(successMsg, 'ok');
    await this.refreshAll({ silent: true });
  }

  // --- Tab 2: Craft + Rune Artificing + Formal Teaching --------------------

  flattenKnownVariants() {
    const out = [];
    for (const entry of this.state.knowledgeCatalog) {
      if (Array.isArray(entry.variants)) {
        for (const v of entry.variants) {
          if (v && v.id && v.id !== '???') {
            out.push({
              ...v,
              discipline: v.discipline || entry.discipline || 'smithing',
              known: v.known !== undefined ? Boolean(v.known) : this.state.charKnowledge.has(v.id),
            });
          }
        }
      } else if (entry && entry.id) {
        out.push({
          ...entry,
          known: entry.known !== undefined ? Boolean(entry.known) : this.state.charKnowledge.has(entry.id),
        });
      }
    }
    return out;
  }

  renderCraftTab() {
    const charId = this.state.selectedCharId;
    const variants = this.flattenKnownVariants().filter(v => v.known);

    const modeSelect = el('select', { 'aria-label': 'Contribution mode' }, CONTRIBUTION_MODES.map(m => el('option', { value: m, textContent: m })));
    modeSelect.value = this.craftDraft.contributionMode;
    modeSelect.addEventListener('change', () => { this.craftDraft.contributionMode = modeSelect.value; });

    const qtyInput = el('input', { type: 'number', min: 1, max: 20, value: this.craftDraft.quantity, 'aria-label': 'Craft quantity' });
    qtyInput.addEventListener('change', () => {
      const n = Number(qtyInput.value);
      this.craftDraft.quantity = Number.isInteger(n) && n >= 1 && n <= 20 ? n : 1;
    });

    const controls = el('div', { className: 'ia-card' }, [
      el('div', { className: 'ia-form-grid' }, [
        el('div', { className: 'ia-form-row' }, [el('label', { textContent: 'Co-op Mode' }), modeSelect]),
        el('div', { className: 'ia-form-row' }, [el('label', { textContent: 'Quantity' }), qtyInput]),
      ]),
    ]);

    const section = el('section', { className: 'ia-section' }, [
      el('div', { className: 'ia-section-head' }, [
        el('h3', { textContent: 'Known Craft Variants' }),
        el('span', { className: 'ia-card-meta', textContent: `${variants.length} known` }),
      ]),
      controls,
    ]);

    if (!variants.length) {
      section.append(el('div', { className: 'ia-empty', textContent: 'No known crafting variants loaded for this character yet.' }));
    }

    for (const v of variants) {
      const mats = checkMaterialAvailability(v.materials ?? {}, this.state.charInventory, this.state.zoneStockpile);
      const exp = Number(this.state.charExpertise?.[v.discipline] ?? 0);
      const risk = estimateFailureRisk(exp, v.difficulty ?? 0);

      const card = el('article', { className: `ia-card${risk.warning ? ' is-warn' : ''}` });
      card.append(el('div', { className: 'ia-card-top' }, [
        el('div', {}, [
          el('div', { className: 'ia-card-title', textContent: v.display_name || v.name || v.id }),
          el('div', { className: 'ia-card-meta', textContent: `${v.id} · ${v.discipline} · Effort ${v.base_effort ?? v.effort_base ?? '?'}` }),
        ]),
        el('span', { className: 'ia-pill', textContent: `Ceiling: ${v.quality_ceiling || 'COMMON'}` }),
      ]));

      if (mats.entries.length) {
        card.append(el('div', { className: 'ia-mat-list' }, mats.entries.map(m => el('span', {
          className: `ia-mat-tag ${m.ok ? 'is-ok' : 'is-missing'}`,
          textContent: `${m.itemId}: ${m.have}/${m.need}`,
        }))));
      }

      if (risk.warning) {
        card.append(el('div', { className: `ia-pill ${risk.severity === 'high' ? 'is-bad' : 'is-warn'}`, textContent: risk.warning }));
      }

      const declareBtn = el('button', { type: 'button', textContent: 'Declare Contract', disabled: !charId });
      declareBtn.addEventListener('click', () => this.declareContract({
        character_id: charId,
        type: v.contract_type || 'CRAFT',
        knowledge_variant: v.id,
        quantity: this.craftDraft.quantity,
        contribution_mode: this.craftDraft.contributionMode,
        location: { zone_id: this.state.selectedZoneId || 'ironhaven' },
      }, `Declared contract for ${v.display_name || v.name || v.id}.`));

      card.append(el('div', { className: 'ia-btn-row' }, [declareBtn]));
      section.append(card);
    }

    // Rune Artificing (Phase 6)
    const runes = this.state.runesCatalog.length
      ? this.state.runesCatalog
      : [
        { id: 'rune_sharpness', name: 'Rune of Sharpness', mana_cost: 35 },
        { id: 'rune_durability', name: 'Rune of Durability', mana_cost: 30 },
        { id: 'rune_warding', name: 'Rune of Warding', mana_cost: 45 },
        { id: 'rune_haste', name: 'Rune of Haste', mana_cost: 40 },
        { id: 'rune_channeling', name: 'Rune of Channeling', mana_cost: 50 },
        { id: 'rune_light', name: 'Rune of Light', mana_cost: 20 },
      ];
    const items = this.state.charInventory.filter(i => !i.reserved_by);
    const itemSelect = el('select', { 'aria-label': 'Target item for rune' }, items.length
      ? items.map(i => el('option', { value: i.id || i.item_type, textContent: `${i.item_type}${i.quality ? ` [${i.quality}]` : ''} (${String(i.id || '').slice(0, 8)})` }))
      : [el('option', { value: '', textContent: 'No unreserved inventory items' })]);
    if (items.length && !items.some(i => (i.id || i.item_type) === this.craftDraft.artificeItemId)) {
      this.craftDraft.artificeItemId = items[0].id || items[0].item_type;
    }
    itemSelect.value = this.craftDraft.artificeItemId;
    itemSelect.addEventListener('change', () => { this.craftDraft.artificeItemId = itemSelect.value; });

    const runeSelect = el('select', { 'aria-label': 'Rune to bind' }, runes.map(r => el('option', {
      value: r.id,
      textContent: `${r.name || r.id} (${r.mana_cost ?? 30} mana)`,
    })));
    runeSelect.value = runes.some(r => r.id === this.craftDraft.artificeRuneId) ? this.craftDraft.artificeRuneId : runes[0].id;
    this.craftDraft.artificeRuneId = runeSelect.value;
    runeSelect.addEventListener('change', () => { this.craftDraft.artificeRuneId = runeSelect.value; });

    const manaInput = el('input', { type: 'number', min: 1, max: 500, value: this.craftDraft.artificeMana, 'aria-label': 'Mana allocation' });
    const stabilityPill = el('span', { className: 'ia-pill', textContent: evaluateRuneInstability(this.craftDraft.artificeMana, 100).riskLabel });
    manaInput.addEventListener('change', () => {
      const val = Number(manaInput.value);
      this.craftDraft.artificeMana = Number.isFinite(val) && val > 0 ? val : 35;
      const evalRes = evaluateRuneInstability(this.craftDraft.artificeMana, 100);
      stabilityPill.textContent = evalRes.riskLabel;
      stabilityPill.className = `ia-pill${evalRes.overAllocated ? ' is-bad' : ''}`;
    });

    const bindBtn = el('button', { type: 'button', textContent: 'Bind Rune', disabled: !charId || !this.craftDraft.artificeItemId });
    bindBtn.addEventListener('click', () => this.startArtificeContract());

    const artificeSection = el('section', { className: 'ia-section' }, [
      el('div', { className: 'ia-section-head' }, [
        el('h3', { textContent: 'Rune Artificing' }),
        stabilityPill,
      ]),
      el('div', { className: 'ia-card' }, [
        el('div', { className: 'ia-form-grid' }, [
          el('div', { className: 'ia-form-row' }, [el('label', { textContent: 'Item' }), itemSelect]),
          el('div', { className: 'ia-form-row' }, [el('label', { textContent: 'Rune' }), runeSelect]),
          el('div', { className: 'ia-form-row' }, [el('label', { textContent: 'Mana Alloc' }), manaInput]),
        ]),
        el('div', { className: 'ia-btn-row' }, [bindBtn]),
      ]),
    ]);

    // Formal Teaching (Phase 3)
    const teachOptions = variants.length ? variants : [{ id: 'iron_sword:cast', display_name: 'Cast Iron Blade' }];
    const teachKnowSelect = el('select', { 'aria-label': 'Knowledge to teach' }, teachOptions.map(v => el('option', {
      value: v.id,
      textContent: `${v.display_name || v.name || v.id} (${v.id})`,
    })));
    teachKnowSelect.value = teachOptions.some(v => v.id === this.craftDraft.teachKnowledgeId) ? this.craftDraft.teachKnowledgeId : teachOptions[0].id;
    this.craftDraft.teachKnowledgeId = teachKnowSelect.value;
    teachKnowSelect.addEventListener('change', () => { this.craftDraft.teachKnowledgeId = teachKnowSelect.value; });

    const apprenticeInput = el('input', { type: 'text', value: this.craftDraft.teachApprenticeId, placeholder: 'Apprentice character UUID', 'aria-label': 'Apprentice character ID' });
    apprenticeInput.addEventListener('input', () => { this.craftDraft.teachApprenticeId = apprenticeInput.value.trim(); });

    const teachBtn = el('button', { type: 'button', className: 'plain', textContent: 'Start Teaching Contract', disabled: !charId });
    teachBtn.addEventListener('click', () => this.startTeachingContract());

    const teachSection = el('section', { className: 'ia-section' }, [
      el('div', { className: 'ia-section-head' }, [el('h3', { textContent: 'Formal Teaching' })]),
      el('div', { className: 'ia-card' }, [
        el('div', { className: 'ia-form-grid' }, [
          el('div', { className: 'ia-form-row' }, [el('label', { textContent: 'Knowledge' }), teachKnowSelect]),
          el('div', { className: 'ia-form-row' }, [el('label', { textContent: 'Apprentice' }), apprenticeInput]),
        ]),
        el('div', { className: 'ia-btn-row' }, [teachBtn]),
      ]),
    ]);

    this.bodyEl.append(section, artificeSection, teachSection);
  }

  async startArtificeContract() {
    const charId = this.state.selectedCharId;
    if (!charId || !this.craftDraft.artificeItemId) return;
    const res = await this.api('/contracts/artifice', {
      method: 'POST',
      body: {
        character_id: charId,
        item_id: this.craftDraft.artificeItemId,
        rune_id: this.craftDraft.artificeRuneId,
        mana_allocation: this.craftDraft.artificeMana,
        location: { zone_id: this.state.selectedZoneId || 'ironhaven' },
      },
    });
    if (!res.ok) {
      this.setBanner(res.data?.detail || res.data?.message || res.data?.error || 'Could not start Rune Artificing contract.', 'error');
      return;
    }
    this.setBanner(`Started Rune Artificing (${this.craftDraft.artificeRuneId}).`, 'ok');
    this.selectTab('contracts');
    await this.refreshAll({ silent: true });
  }

  async startTeachingContract() {
    const charId = this.state.selectedCharId;
    if (!charId || !this.craftDraft.teachApprenticeId) {
      this.setBanner('Enter an apprentice character ID to start a Teaching contract.', 'error');
      return;
    }
    const res = await this.api('/contracts/teach', {
      method: 'POST',
      body: {
        character_id: charId,
        apprentice_character_id: this.craftDraft.teachApprenticeId,
        knowledge_id: this.craftDraft.teachKnowledgeId,
        location: { zone_id: this.state.selectedZoneId || 'ironhaven' },
      },
    });
    if (!res.ok) {
      this.setBanner(res.data?.detail || res.data?.message || res.data?.error || 'Could not start Teaching contract.', 'error');
      return;
    }
    this.setBanner(`Started Teaching contract for ${this.craftDraft.teachKnowledgeId}.`, 'ok');
    this.selectTab('contracts');
    await this.refreshAll({ silent: true });
  }

  async declareContract(payload, okMessage) {
    const res = await this.api('/contracts', { method: 'POST', body: payload });
    if (!res.ok) {
      this.setBanner(res.data?.detail || res.data?.message || res.data?.error || 'Could not declare contract.', 'error');
      return;
    }
    this.setBanner(okMessage, 'ok');
    this.selectTab('contracts');
    await this.refreshAll({ silent: true });
  }

  // --- Tab 3: Research + Discoveries --------------------------------------

  renderResearchTab() {
    const charId = this.state.selectedCharId;

    const deconSelect = el('select', { 'aria-label': 'Item to deconstruct' }, [
      el('option', { value: 'iron_sword:cast', textContent: 'Cast Iron Blade (iron_sword:cast)' }),
      el('option', { value: 'iron_sword:tempered', textContent: 'Tempered Iron Blade (iron_sword:tempered)' }),
      el('option', { value: 'iron_sword:folded', textContent: 'Folded Iron Blade (iron_sword:folded)' }),
      el('option', { value: 'iron_ingot:smelt', textContent: 'Iron Ingot (iron_ingot:smelt)' }),
    ]);
    deconSelect.value = this.researchDraft.deconstructItem;
    deconSelect.addEventListener('change', () => { this.researchDraft.deconstructItem = deconSelect.value; });

    const deconBtn = el('button', { type: 'button', textContent: 'Start Deconstruction', disabled: !charId });
    deconBtn.addEventListener('click', () => this.declareContract({
      character_id: charId,
      type: 'DECONSTRUCTION_RESEARCH',
      knowledge_variant: this.researchDraft.deconstructItem,
      target_knowledge: this.researchDraft.deconstructItem,
      contribution_mode: 'OWNER_ONLY',
      location: { zone_id: this.state.selectedZoneId || 'ironhaven' },
    }, `Started deconstruction of ${this.researchDraft.deconstructItem}.`));

    const deconSection = el('section', { className: 'ia-section' }, [
      el('div', { className: 'ia-section-head' }, [el('h3', { textContent: 'Deconstruction Analysis' })]),
      el('div', { className: 'ia-card' }, [
        el('div', { className: 'ia-form-row' }, [el('label', { textContent: 'Specimen' }), deconSelect]),
        el('div', { className: 'ia-btn-row' }, [deconBtn]),
      ]),
    ]);

    const expContracts = this.state.charContracts.filter(c => String(c.type ?? '').toUpperCase() === 'EXPERIMENTAL_RESEARCH' && ['ACTIVE', 'PAUSED'].includes(String(c.status ?? '').toUpperCase()));
    if (!expContracts.some(c => c.id === this.researchDraft.expContractId)) {
      this.researchDraft.expContractId = expContracts[0]?.id ?? '';
    }

    const expContractSelect = el('select', { 'aria-label': 'Experimental contract' }, expContracts.length
      ? expContracts.map(c => el('option', { value: c.id, textContent: `${c.target_knowledge || c.knowledge_variant || c.id} (${c.status})` }))
      : [el('option', { value: '', textContent: 'No active experimental contract' })]);
    expContractSelect.value = this.researchDraft.expContractId;
    expContractSelect.addEventListener('change', () => { this.researchDraft.expContractId = expContractSelect.value; });

    const makeSelect = (field, label, options) => {
      const s = el('select', { 'aria-label': label }, options.map(o => el('option', { value: o, textContent: o })));
      s.value = this.researchDraft[field];
      s.addEventListener('change', () => { this.researchDraft[field] = s.value; });
      return el('div', { className: 'ia-form-row' }, [el('label', { textContent: label }), s]);
    };

    const submitTrialBtn = el('button', { type: 'button', textContent: 'Submit Experimental Trial', disabled: !charId || !this.researchDraft.expContractId });
    submitTrialBtn.addEventListener('click', () => this.submitExperimentalTrial());

    const startExpBtn = el('button', { type: 'button', className: 'plain', textContent: 'Open New Lab Contract', disabled: !charId });
    startExpBtn.addEventListener('click', () => this.declareContract({
      character_id: charId,
      type: 'EXPERIMENTAL_RESEARCH',
      target_knowledge: this.researchDraft.expTarget,
      contribution_mode: 'OWNER_ONLY',
      location: { zone_id: this.state.selectedZoneId || 'ironhaven' },
    }, `Opened Experimental Research for ${this.researchDraft.expTarget}.`));

    const expSection = el('section', { className: 'ia-section' }, [
      el('div', { className: 'ia-section-head' }, [el('h3', { textContent: 'Experimental Trials' })]),
      el('div', { className: 'ia-card' }, [
        el('div', { className: 'ia-form-grid' }, [
          el('div', { className: 'ia-form-row' }, [el('label', { textContent: 'Lab Contract' }), expContractSelect]),
          makeSelect('temperature', 'Temperature', DEFAULT_TRIAL_OPTIONS.temperature),
          makeSelect('technique', 'Technique', DEFAULT_TRIAL_OPTIONS.technique),
          makeSelect('quench_medium', 'Quench', DEFAULT_TRIAL_OPTIONS.quench_medium),
          makeSelect('flux_ratio', 'Flux Ratio', DEFAULT_TRIAL_OPTIONS.flux_ratio),
        ]),
        el('div', { className: 'ia-btn-row' }, [submitTrialBtn, startExpBtn]),
      ]),
    ]);

    const journalSection = el('section', { className: 'ia-section' }, [
      el('div', { className: 'ia-section-head' }, [
        el('h3', { textContent: 'Research Journal' }),
        el('span', { className: 'ia-card-meta', textContent: `${this.state.researchJournal.length} trials` }),
      ]),
    ]);
    if (!this.state.researchJournal.length) {
      journalSection.append(el('div', { className: 'ia-empty', textContent: 'No experimental trials logged yet.' }));
    } else {
      for (const trial of this.state.researchJournal.slice(0, 8)) {
        const obs = Array.isArray(trial.observations) ? trial.observations : (trial.observation ? [trial.observation] : []);
        const produced = Array.isArray(trial.research_materials_produced) ? trial.research_materials_produced : [];
        journalSection.append(el('article', { className: 'ia-card' }, [
          el('div', { className: 'ia-card-top' }, [
            el('div', { className: 'ia-card-title', textContent: trial.target_knowledge || trial.knowledge_id || `Trial ${String(trial.trial_id || trial.id || '').slice(0, 8)}` }),
            el('span', { className: 'ia-card-meta', textContent: trial.created_at ? new Date(trial.created_at).toLocaleTimeString() : '' }),
          ]),
          obs.length ? el('ul', { className: 'ia-journal-obs' }, obs.map(line => el('li', { textContent: String(line) }))) : null,
          produced.length
            ? el('div', { className: 'ia-mat-list' }, produced.map(p => el('span', { className: 'ia-mat-tag is-ok', textContent: `+${p.quantity ?? 1} ${p.material || p.research_material_id}` })))
            : null,
        ]));
      }
    }

    const variantDiscs = this.state.charDiscoveries?.variant_discoveries ?? [];
    const discSection = el('section', { className: 'ia-section' }, [
      el('div', { className: 'ia-section-head' }, [
        el('h3', { textContent: 'Variant Discoveries' }),
        el('span', { className: 'ia-card-meta', textContent: `${variantDiscs.length} discovered` }),
      ]),
      variantDiscs.length
        ? el('div', { className: 'ia-mat-list' }, variantDiscs.map(d => el('span', {
          className: 'ia-mat-tag is-ok',
          textContent: `${d.variant_id || d.id} (${d.discovered_via || 'FOUND'})`,
        })))
        : el('div', { className: 'ia-empty', textContent: 'Discover hidden variants through crafting, encounters, and experimental clues.' }),
    ]);

    const unlearned = this.flattenKnownVariants().filter(v => !v.known);
    const completionSection = el('section', { className: 'ia-section' }, [
      el('div', { className: 'ia-section-head' }, [
        el('h3', { textContent: 'Knowledge Completion' }),
        el('span', { className: 'ia-card-meta', textContent: `${unlearned.length} discoverable` }),
      ]),
    ]);
    if (!unlearned.length) {
      completionSection.append(el('div', { className: 'ia-empty', textContent: 'All discovered variants in this catalog are already known!' }));
    } else {
      for (const v of unlearned) {
        const reqRaw = v.completion_requirements?.research_materials ?? v.research_materials_needed ?? {};
        const reqMap = {};
        for (const [k, val] of Object.entries(reqRaw)) {
          reqMap[k] = typeof val === 'object' && val !== null ? Number(val.need ?? 0) : Number(val ?? 0);
        }
        const avail = checkMaterialAvailability(reqMap, this.state.charResearchMaterials, this.state.charInventory);
        const btn = el('button', { type: 'button', textContent: 'Complete Knowledge', disabled: !charId });
        btn.addEventListener('click', () => this.declareContract({
          character_id: charId,
          type: 'KNOWLEDGE_COMPLETION',
          target_knowledge: v.id,
          knowledge_variant: v.id,
          contribution_mode: 'OWNER_ONLY',
          location: { zone_id: this.state.selectedZoneId || 'ironhaven' },
        }, `Started Knowledge Completion for ${v.display_name || v.name || v.id}.`));

        completionSection.append(el('article', { className: 'ia-card' }, [
          el('div', { className: 'ia-card-top' }, [
            el('div', { className: 'ia-card-title', textContent: v.display_name || v.name || v.id }),
            el('span', { className: 'ia-pill', textContent: `Ceiling: ${v.quality_ceiling || 'FINE'}` }),
          ]),
          avail.entries.length
            ? el('div', { className: 'ia-mat-list' }, avail.entries.map(m => el('span', { className: `ia-mat-tag ${m.ok ? 'is-ok' : 'is-missing'}`, textContent: `${m.itemId}: ${m.have}/${m.need}` })))
            : null,
          el('div', { className: 'ia-btn-row' }, [btn]),
        ]));
      }
    }

    this.bodyEl.append(deconSection, expSection, journalSection, discSection, completionSection);
  }

  async submitExperimentalTrial() {
    const contractId = this.researchDraft.expContractId;
    if (!contractId) return;
    const res = await this.api(`/contracts/${encodeURIComponent(contractId)}/trial`, {
      method: 'POST',
      body: {
        character_id: this.state.selectedCharId,
        parameters: {
          temperature: this.researchDraft.temperature,
          technique: this.researchDraft.technique,
          quench_medium: this.researchDraft.quench_medium,
          flux_ratio: this.researchDraft.flux_ratio,
        },
      },
    });
    if (!res.ok) {
      this.setBanner(res.data?.detail || res.data?.message || res.data?.error || 'Trial submission failed.', 'error');
      return;
    }
    const producedCount = Array.isArray(res.data?.research_materials_produced) ? res.data.research_materials_produced.length : 0;
    this.setBanner(`Trial recorded in Research Journal (${producedCount} discovery drop${producedCount === 1 ? '' : 's'}).`, 'ok');
    await this.refreshCharacterAndWorld();
  }

  // --- Tab 4: Civic (Chalice + Raids/Prep/Walls + Multi-Region Travel) -----

  renderCivicTab() {
    const charId = this.state.selectedCharId;
    const chalice = this.state.zoneChalice ?? {};
    const mana = this.state.zoneMana ?? {};
    const charge = Number(chalice.mana_charge ?? chalice.charge ?? 0);
    const capacity = Number(chalice.mana_capacity ?? chalice.capacity ?? 100);
    const pct = capacity > 0 ? Math.min(100, Math.round((charge / capacity) * 100)) : 0;
    const tone = pct < 25 ? 'bad' : pct < 55 ? 'warn' : 'sage';
    const stability = Number(chalice.resurrection_stability ?? (capacity > 0 ? charge / capacity : 0));
    const miasmaRaw = Number(chalice.miasma_pressure ?? mana.chalice?.miasma_pressure ?? mana.miasma_pressure ?? 0);
    const miasma = miasmaRaw > 0 && miasmaRaw <= 1 ? miasmaRaw * 100 : miasmaRaw;

    const refillBtn = el('button', { type: 'button', textContent: 'Refill Chalice', disabled: !charId });
    refillBtn.addEventListener('click', () => this.refillChalice());

    const wallBtn = el('button', { type: 'button', className: 'plain', textContent: 'Repair Stone Wall', disabled: !charId });
    wallBtn.addEventListener('click', () => this.declareContract({
      character_id: charId,
      type: 'REPAIR',
      knowledge_variant: 'stone_wall_repair:basic',
      contribution_mode: 'OPEN',
      location: { zone_id: this.state.selectedZoneId || 'ironhaven' },
    }, 'Started Stone Wall Repair contract!'));

    const chaliceSection = el('section', { className: 'ia-section' }, [
      el('div', { className: 'ia-section-head' }, [
        el('h3', { textContent: 'Town Hall Chalice & Miasma' }),
        el('span', { className: `ia-pill is-${tone === 'sage' ? 'good' : tone}`, textContent: `${pct}% Charged` }),
      ]),
      el('div', { className: `ia-card is-${tone === 'sage' ? 'good' : tone}` }, [
        progressBar(pct, tone),
        el('dl', { className: 'ia-kv' }, [
          el('dt', { textContent: 'Chalice Mana' }),
          el('dd', { textContent: `${charge.toFixed(1)} / ${capacity.toFixed(0)}` }),
          el('dt', { textContent: 'Resurrection Stability' }),
          el('dd', { textContent: `${Math.round(stability * 100)}%` }),
          el('dt', { textContent: 'Miasma Pressure' }),
          el('dd', { textContent: `${miasma.toFixed(1)}%` }),
          el('dt', { textContent: 'Ambient Mana Pool' }),
          el('dd', { textContent: `${Number(mana.mana_level ?? 0).toFixed(0)} / ${Number(mana.mana_capacity ?? 1000).toFixed(0)}` }),
        ]),
        el('div', { className: 'ia-btn-row' }, [refillBtn, wallBtn]),
      ]),
    ]);

    // Raid countdown + Threat & Recent Raids
    const raid = this.state.nextRaid;
    const raidTime = raid?.scheduled_at || raid?.next_raid_at || null;
    const raidLabel = raidTime
      ? `In ${formatDuration(Math.max(0, (Date.parse(raidTime) - Date.now()) / 1000))}`
      : 'No Demonspawn Raid scheduled';
    const raidSection = el('section', { className: 'ia-section' }, [
      el('div', { className: 'ia-section-head' }, [
        el('h3', { textContent: 'Demonspawn Raid Watch' }),
        el('span', { className: 'ia-card-meta', textContent: `${this.state.raids.length} logged` }),
      ]),
      el('div', { className: `ia-card${raidTime ? ' is-warn' : ''}` }, [
        el('div', { className: 'ia-card-top' }, [
          el('div', { className: 'ia-card-title', 'data-ia-raid-at': raidTime || '', textContent: raidLabel }),
          el('span', { className: `ia-pill${raid?.status === 'active' ? ' is-bad' : ' is-warn'}`, textContent: raid?.status || 'CALM' }),
        ]),
        el('dl', { className: 'ia-kv' }, [
          el('dt', { textContent: 'Threat Rating' }),
          el('dd', { textContent: raid?.threat_level !== undefined ? `${Number(raid.threat_level).toFixed(2)}x` : 'Baseline' }),
          el('dt', { textContent: 'Target Zone' }),
          el('dd', { textContent: raid?.zone_id || this.state.selectedZoneId || 'ironhaven' }),
        ]),
        el('div', { className: 'ia-card-meta', textContent: 'Keep the Chalice charged and perimeter walls repaired before Demonspawn waves strike.' }),
      ]),
    ]);

    // Multi-Region Travel & Miasma Reclamation (Phase 5)
    const regions = this.state.regions.length
      ? this.state.regions
      : [
        { id: 'ironhaven', name: 'Ironhaven Core', status: 'reclaimed', miasma_baseline: 0.12 },
        { id: 'ashen_frontier', name: 'Ashen Frontier', status: 'frontier', miasma_baseline: 0.65 },
        { id: 'mithril_deep', name: 'Mithril Deep', status: 'miasma_locked', miasma_baseline: 0.85 },
      ];
    const regionSection = el('section', { className: 'ia-section' }, [
      el('div', { className: 'ia-section-head' }, [
        el('h3', { textContent: 'Regions & Miasma Reclamation' }),
        el('span', { className: 'ia-card-meta', textContent: `${regions.length} shards` }),
      ]),
    ]);
    for (const reg of regions) {
      const regId = reg.slug || reg.id;
      const mBase = Number(reg.miasma_baseline ?? reg.ambient_miasma ?? 0);
      const mPct = mBase > 0 && mBase <= 1 ? (mBase * 100).toFixed(0) : mBase.toFixed(0);
      const reclaimBtn = el('button', { type: 'button', className: 'plain', textContent: 'Reclaim Territory', disabled: !charId });
      reclaimBtn.addEventListener('click', () => this.reclaimRegion(regId));

      const travelBtn = el('button', { type: 'button', textContent: 'Travel Here', disabled: !charId });
      travelBtn.addEventListener('click', () => this.transferToRegion(regId));

      regionSection.append(el('article', { className: 'ia-card' }, [
        el('div', { className: 'ia-card-top' }, [
          el('div', {}, [
            el('div', { className: 'ia-card-title', textContent: reg.name || regId }),
            el('div', { className: 'ia-card-meta', textContent: `Region: ${regId} · Baseline Miasma ${mPct}%` }),
          ]),
          el('span', { className: 'ia-pill', textContent: reg.status || 'OPEN' }),
        ]),
        el('div', { className: 'ia-btn-row' }, [travelBtn, reclaimBtn]),
      ]));
    }

    this.bodyEl.append(chaliceSection, raidSection, regionSection);
  }

  async refillChalice() {
    const existing = this.state.openContracts.find(
      c => String(c.type ?? '').toUpperCase() === 'CHANNEL_CHALICE' || c.knowledge_variant === 'chalice_refill:channel',
    );
    if (existing) {
      await this.mutateContract(`${existing.id}/contribute`, 'POST', { character_id: this.state.selectedCharId }, 'Joined Town Hall Chalice refill!');
      return;
    }
    await this.declareContract({
      character_id: this.state.selectedCharId,
      type: 'CHANNEL_CHALICE',
      knowledge_variant: 'chalice_refill:channel',
      contribution_mode: 'OPEN',
      location: { zone_id: this.state.selectedZoneId || 'ironhaven' },
    }, 'Started Town Hall Chalice refill contract!');
  }

  async reclaimRegion(targetRegion) {
    const charId = this.state.selectedCharId;
    if (!charId) return;
    const res = await this.api('/contracts/reclaim', {
      method: 'POST',
      body: {
        character_id: charId,
        zone_id: this.state.selectedZoneId || 'ironhaven',
        target_region: targetRegion,
      },
    });
    if (!res.ok) {
      this.setBanner(res.data?.detail || res.data?.message || res.data?.error || 'Could not start reclamation contract.', 'error');
      return;
    }
    this.setBanner(`Started Miasma Reclamation for ${targetRegion}!`, 'ok');
    this.selectTab('contracts');
    await this.refreshAll({ silent: true });
  }

  async transferToRegion(targetRegion) {
    const charId = this.state.selectedCharId;
    if (!charId) return;
    const res = await this.api(`/characters/${encodeURIComponent(charId)}/transfer`, {
      method: 'POST',
      body: { target_region: targetRegion },
    });
    if (!res.ok) {
      this.setBanner(res.data?.detail || res.data?.message || res.data?.error || 'Region transfer failed.', 'error');
      return;
    }
    this.setBanner(`Initiated regional transfer to ${targetRegion}.`, 'ok');
    await this.refreshAll({ silent: true });
  }

  // --- Tab 5: Market (WU Listings, Buy, List, Direct Transfer, History) ----

  renderMarketTab() {
    const charId = this.state.selectedCharId;
    const char = this.activeCharacter();
    const wu = Number(this.state.charWallet?.balance_wu ?? this.state.charWallet?.wallet_wu ?? char?.wallet_wu ?? 0);
    const eco = this.state.economyStats ?? {};

    const summarySection = el('section', { className: 'ia-section' }, [
      el('div', { className: 'ia-section-head' }, [el('h3', { textContent: 'Work Unit (WU) Economy' })]),
      el('div', { className: 'ia-card' }, [
        el('dl', { className: 'ia-kv' }, [
          el('dt', { textContent: 'Character Wallet' }),
          el('dd', { textContent: `${wu.toFixed(2)} WU` }),
          el('dt', { textContent: 'Total WU Supply' }),
          el('dd', { textContent: `${Number(eco.total_wu_supply ?? eco.total_supply_wu ?? 0).toFixed(1)} WU` }),
          el('dt', { textContent: 'Active Market Listings' }),
          el('dd', { textContent: String(this.state.marketListings.length) }),
        ]),
      ]),
    ]);

    // Active listings
    const listingsSection = el('section', { className: 'ia-section' }, [
      el('div', { className: 'ia-section-head' }, [
        el('h3', { textContent: 'Active Listings' }),
        el('span', { className: 'ia-card-meta', textContent: `${this.state.marketListings.length} open` }),
      ]),
    ]);
    if (!this.state.marketListings.length) {
      listingsSection.append(el('div', { className: 'ia-empty', textContent: 'No active market listings right now.' }));
    } else {
      for (const l of this.state.marketListings) {
        const isOwn = charId && l.seller_id === charId;
        const buyBtn = el('button', { type: 'button', textContent: isOwn ? 'Your Listing' : `Buy (${Number(l.price_wu ?? 0).toFixed(1)} WU)`, disabled: !charId || isOwn });
        if (!isOwn) {
          buyBtn.addEventListener('click', () => this.buyListing(l.id, l.item_type || l.item_id));
        }
        listingsSection.append(el('article', { className: 'ia-card' }, [
          el('div', { className: 'ia-card-top' }, [
            el('div', {}, [
              el('div', { className: 'ia-card-title', textContent: `${l.item_type || l.item_id} x${l.quantity ?? 1}` }),
              el('div', { className: 'ia-card-meta', textContent: `${l.quality || 'COMMON'} · Seller ${String(l.seller_id || '').slice(0, 8)}` }),
            ]),
            el('span', { className: 'ia-pill', textContent: `${Number(l.price_wu ?? 0).toFixed(1)} WU` }),
          ]),
          el('div', { className: 'ia-btn-row' }, [buyBtn]),
        ]));
      }
    }

    // List an item for sale
    const sellable = this.state.charInventory.filter(i => !i.reserved_by);
    const sellSelect = el('select', { 'aria-label': 'Item to list' }, sellable.length
      ? sellable.map(i => el('option', { value: i.id, textContent: `${i.item_type} x${i.quantity ?? 1} (${i.quality || 'COMMON'})` }))
      : [el('option', { value: '', textContent: 'No unreserved items in inventory' })]);
    if (sellable.length && !sellable.some(i => i.id === this.marketDraft.itemId)) {
      this.marketDraft.itemId = sellable[0].id;
    }
    sellSelect.value = this.marketDraft.itemId;
    sellSelect.addEventListener('change', () => { this.marketDraft.itemId = sellSelect.value; });

    const priceInput = el('input', { type: 'number', min: 0.1, step: '0.5', value: this.marketDraft.priceWu, 'aria-label': 'Price in WU' });
    priceInput.addEventListener('change', () => { this.marketDraft.priceWu = Math.max(0.1, Number(priceInput.value) || 1); });

    const qtyInput = el('input', { type: 'number', min: 1, max: 100, value: this.marketDraft.quantity, 'aria-label': 'Listing quantity' });
    qtyInput.addEventListener('change', () => { this.marketDraft.quantity = Math.max(1, Math.floor(Number(qtyInput.value) || 1)); });

    const listBtn = el('button', { type: 'button', textContent: 'List Item', disabled: !charId || !this.marketDraft.itemId });
    listBtn.addEventListener('click', () => this.createListing());

    const listSection = el('section', { className: 'ia-section' }, [
      el('div', { className: 'ia-section-head' }, [el('h3', { textContent: 'List Item for Sale' })]),
      el('div', { className: 'ia-card' }, [
        el('div', { className: 'ia-form-grid' }, [
          el('div', { className: 'ia-form-row' }, [el('label', { textContent: 'Item' }), sellSelect]),
          el('div', { className: 'ia-form-row' }, [el('label', { textContent: 'Price (WU)' }), priceInput]),
          el('div', { className: 'ia-form-row' }, [el('label', { textContent: 'Quantity' }), qtyInput]),
        ]),
        el('div', { className: 'ia-btn-row' }, [listBtn]),
      ]),
    ]);

    // Direct WU transfer
    const toInput = el('input', { type: 'text', value: this.marketDraft.transferToId, placeholder: 'Recipient character UUID', 'aria-label': 'Recipient character ID' });
    toInput.addEventListener('input', () => { this.marketDraft.transferToId = toInput.value.trim(); });

    const amtInput = el('input', { type: 'number', min: 0.1, step: '0.5', value: this.marketDraft.transferAmount, 'aria-label': 'Transfer amount WU' });
    amtInput.addEventListener('change', () => { this.marketDraft.transferAmount = Math.max(0.1, Number(amtInput.value) || 1); });

    const reasonInput = el('input', { type: 'text', value: this.marketDraft.transferReason, maxlength: 80, 'aria-label': 'Transfer memo' });
    reasonInput.addEventListener('input', () => { this.marketDraft.transferReason = reasonInput.value; });

    const sendBtn = el('button', { type: 'button', className: 'plain', textContent: 'Transfer WU', disabled: !charId });
    sendBtn.addEventListener('click', () => this.transferWu());

    const transferSection = el('section', { className: 'ia-section' }, [
      el('div', { className: 'ia-section-head' }, [el('h3', { textContent: 'Direct WU Transfer' })]),
      el('div', { className: 'ia-card' }, [
        el('div', { className: 'ia-form-grid' }, [
          el('div', { className: 'ia-form-row' }, [el('label', { textContent: 'Recipient' }), toInput]),
          el('div', { className: 'ia-form-row' }, [el('label', { textContent: 'Amount (WU)' }), amtInput]),
          el('div', { className: 'ia-form-row' }, [el('label', { textContent: 'Reason' }), reasonInput]),
        ]),
        el('div', { className: 'ia-btn-row' }, [sendBtn]),
      ]),
    ]);

    // Market History
    const histSection = el('section', { className: 'ia-section' }, [
      el('div', { className: 'ia-section-head' }, [
        el('h3', { textContent: 'Recent Market Trades' }),
        el('span', { className: 'ia-card-meta', textContent: `${this.state.marketHistory.length} trades` }),
      ]),
    ]);
    if (!this.state.marketHistory.length) {
      histSection.append(el('div', { className: 'ia-empty', textContent: 'No completed market trades recorded yet.' }));
    } else {
      for (const h of this.state.marketHistory.slice(0, 6)) {
        histSection.append(el('div', { className: 'ia-card' }, [
          el('div', { className: 'ia-card-top' }, [
            el('div', { className: 'ia-card-title', textContent: `${h.item_type || h.reason || 'Trade'}` }),
            el('span', { className: 'ia-pill', textContent: `${Number(h.price_wu ?? h.amount ?? 0).toFixed(1)} WU` }),
          ]),
        ]));
      }
    }

    this.bodyEl.append(summarySection, listingsSection, listSection, transferSection, histSection);
  }

  async buyListing(listingId, label) {
    const res = await this.api('/market/buy', {
      method: 'POST',
      body: { character_id: this.state.selectedCharId, listing_id: listingId },
    });
    if (!res.ok) {
      this.setBanner(res.data?.detail || res.data?.message || res.data?.error || 'Purchase failed.', 'error');
      return;
    }
    this.setBanner(`Purchased ${label}!`, 'ok');
    await this.refreshAll({ silent: true });
  }

  async createListing() {
    const res = await this.api('/market/listings', {
      method: 'POST',
      body: {
        character_id: this.state.selectedCharId,
        item_id: this.marketDraft.itemId,
        price_wu: this.marketDraft.priceWu,
        quantity: this.marketDraft.quantity,
      },
    });
    if (!res.ok) {
      this.setBanner(res.data?.detail || res.data?.message || res.data?.error || 'Could not create listing.', 'error');
      return;
    }
    this.setBanner('Item listed on the WU Market.', 'ok');
    await this.refreshAll({ silent: true });
  }

  async transferWu() {
    if (!this.marketDraft.transferToId) {
      this.setBanner('Enter a recipient character ID.', 'error');
      return;
    }
    const res = await this.api('/transfers', {
      method: 'POST',
      body: {
        from_character_id: this.state.selectedCharId,
        to_character_id: this.marketDraft.transferToId,
        amount_wu: this.marketDraft.transferAmount,
        reason: this.marketDraft.transferReason || 'direct_transfer',
      },
    });
    if (!res.ok) {
      this.setBanner(res.data?.detail || res.data?.message || res.data?.error || 'WU transfer failed.', 'error');
      return;
    }
    this.setBanner(`Transferred ${this.marketDraft.transferAmount} WU.`, 'ok');
    await this.refreshAll({ silent: true });
  }

  // --- Tab 6: Governance (Offices, Treasury, Elections, Policies) ----------

  renderGovernanceTab() {
    const charId = this.state.selectedCharId;
    const treas = this.state.zoneTreasury ?? {};
    const taxPct = (Number(treas.tax_rate ?? 0.05) * 100).toFixed(1);

    const treasSection = el('section', { className: 'ia-section' }, [
      el('div', { className: 'ia-section-head' }, [el('h3', { textContent: 'Civic Treasury' })]),
      el('div', { className: 'ia-card' }, [
        el('dl', { className: 'ia-kv' }, [
          el('dt', { textContent: 'Treasury Balance' }),
          el('dd', { textContent: `${Number(treas.treasury_wu ?? treas.balance_wu ?? 0).toFixed(1)} WU` }),
          el('dt', { textContent: 'Civic Tax Rate' }),
          el('dd', { textContent: `${taxPct}%` }),
          el('dt', { textContent: 'Offices Tracked' }),
          el('dd', { textContent: String(this.state.offices.length) }),
        ]),
      ]),
    ]);

    const officesSection = el('section', { className: 'ia-section' }, [
      el('div', { className: 'ia-section-head' }, [el('h3', { textContent: 'Civic Offices' })]),
    ]);
    if (!this.state.offices.length) {
      officesSection.append(el('div', { className: 'ia-empty', textContent: 'No civic offices registered in this zone.' }));
    } else {
      for (const office of this.state.offices) {
        officesSection.append(el('div', { className: 'ia-card' }, [
          el('div', { className: 'ia-card-top' }, [
            el('div', { className: 'ia-card-title', textContent: office.title || office.id }),
            el('span', { className: 'ia-pill', textContent: office.holder_name || (office.holder_id ? `Holder ${String(office.holder_id).slice(0, 8)}` : 'Vacant') }),
          ]),
        ]));
      }
    }

    const elecSection = el('section', { className: 'ia-section' }, [
      el('div', { className: 'ia-section-head' }, [el('h3', { textContent: 'Active Elections' })]),
    ]);
    if (!this.state.elections.length) {
      elecSection.append(el('div', { className: 'ia-empty', textContent: 'No active governance ballots.' }));
    } else {
      for (const election of this.state.elections) {
        const candidates = Array.isArray(election.candidates) ? election.candidates : [];
        const voteBtns = el('div', { className: 'ia-btn-row' });
        for (const cand of candidates) {
          const candId = typeof cand === 'string' ? cand : (cand.character_id || cand.id);
          const candName = typeof cand === 'string' ? cand : (cand.name || candId);
          const btn = el('button', { type: 'button', className: 'plain', textContent: `Vote: ${candName}`, disabled: !charId });
          btn.addEventListener('click', () => this.castVote(election.id, candId, candName));
          voteBtns.append(btn);
        }
        elecSection.append(el('article', { className: 'ia-card' }, [
          el('div', { className: 'ia-card-top' }, [
            el('div', { className: 'ia-card-title', textContent: election.office_title || election.title || `Election ${String(election.id).slice(0, 8)}` }),
            el('span', { className: 'ia-pill', textContent: election.status || 'OPEN' }),
          ]),
          voteBtns.childElementCount ? voteBtns : el('div', { className: 'ia-card-meta', textContent: 'Nominations open.' }),
        ]));
      }
    }

    // Propose policy (bounded 0-25% tax check)
    const polSelect = el('select', { 'aria-label': 'Policy type' }, POLICY_TYPES.map(p => el('option', { value: p.id, textContent: p.label })));
    polSelect.value = this.govDraft.policyType;
    polSelect.addEventListener('change', () => {
      this.govDraft.policyType = polSelect.value;
      this.renderBody();
    });

    const valueRow = this.govDraft.policyType === 'set_tax_rate'
      ? (() => {
        const rateInput = el('input', { type: 'number', min: 0, max: 25, step: '0.5', value: this.govDraft.taxRatePercent, 'aria-label': 'Tax rate percent' });
        rateInput.addEventListener('change', () => {
          const v = Number(rateInput.value);
          this.govDraft.taxRatePercent = Number.isFinite(v) ? Math.min(25, Math.max(0, v)) : 5;
        });
        return el('div', { className: 'ia-form-row' }, [el('label', { textContent: 'Tax % (0-25)' }), rateInput]);
      })()
      : (() => {
        const valInput = el('input', { type: 'text', value: this.govDraft.policyValue, 'aria-label': 'Policy target' });
        valInput.addEventListener('input', () => { this.govDraft.policyValue = valInput.value; });
        return el('div', { className: 'ia-form-row' }, [el('label', { textContent: 'Target' }), valInput]);
      })();

    const proposeBtn = el('button', { type: 'button', textContent: 'Enact / Propose Policy', disabled: !charId });
    proposeBtn.addEventListener('click', () => this.proposePolicy());

    const polSection = el('section', { className: 'ia-section' }, [
      el('div', { className: 'ia-section-head' }, [
        el('h3', { textContent: 'Policies' }),
        el('span', { className: 'ia-card-meta', textContent: `${this.state.policies.length} active` }),
      ]),
      el('div', { className: 'ia-card' }, [
        el('div', { className: 'ia-form-grid' }, [
          el('div', { className: 'ia-form-row' }, [el('label', { textContent: 'Policy' }), polSelect]),
          valueRow,
        ]),
        el('div', { className: 'ia-btn-row' }, [proposeBtn]),
      ]),
    ]);

    for (const p of this.state.policies.slice(0, 6)) {
      polSection.append(el('div', { className: 'ia-card' }, [
        el('div', { className: 'ia-card-top' }, [
          el('div', { className: 'ia-card-title', textContent: p.policy_type || p.title || 'Policy' }),
          el('span', { className: 'ia-pill', textContent: p.status || 'ENACTED' }),
        ]),
      ]));
    }

    this.bodyEl.append(treasSection, officesSection, elecSection, polSection);
  }

  async castVote(electionId, candidateId, candidateName) {
    const res = await this.api(`/governance/elections/${encodeURIComponent(electionId)}/vote`, {
      method: 'POST',
      body: { character_id: this.state.selectedCharId, candidate_id: candidateId },
    });
    if (!res.ok) {
      this.setBanner(res.data?.detail || res.data?.message || res.data?.error || 'Ballot rejected.', 'error');
      return;
    }
    this.setBanner(`Voted for ${candidateName}.`, 'ok');
    await this.refreshZone();
  }

  async proposePolicy() {
    const payload = this.govDraft.policyType === 'set_tax_rate'
      ? { tax_rate: Number((this.govDraft.taxRatePercent / 100).toFixed(4)) }
      : { target: this.govDraft.policyValue };
    const res = await this.api('/governance/policies', {
      method: 'POST',
      body: {
        character_id: this.state.selectedCharId,
        zone_id: this.state.selectedZoneId || 'ironhaven',
        policy_type: this.govDraft.policyType,
        payload,
      },
    });
    if (!res.ok) {
      this.setBanner(res.data?.detail || res.data?.message || res.data?.error || 'Policy rejected.', 'error');
      return;
    }
    this.setBanner(`Policy ${this.govDraft.policyType} submitted.`, 'ok');
    await this.refreshZone();
  }

  // --- Tab 7: Legacy (Skillpoints, Knowledge Library, Audit, Retirement) ---

  renderLegacyTab() {
    const sp = this.state.skillpoints ?? {};
    const bankSection = el('section', { className: 'ia-section' }, [
      el('div', { className: 'ia-section-head' }, [el('h3', { textContent: 'Skillpoints Bank' })]),
      el('div', { className: 'ia-card' }, [
        el('dl', { className: 'ia-kv' }, [
          el('dt', { textContent: 'Banked Skillpoints' }),
          el('dd', { textContent: String(sp.banked ?? 0) }),
          el('dt', { textContent: 'Invested in Living Characters' }),
          el('dd', { textContent: String(sp.invested ?? 0) }),
          el('dt', { textContent: 'Lifetime Earned' }),
          el('dd', { textContent: String(sp.lifetime_earned ?? 0) }),
          el('dt', { textContent: 'Living Characters' }),
          el('dd', { textContent: String(sp.living_characters ?? this.state.characters.length) }),
          el('dt', { textContent: 'Minimum Per New Character' }),
          el('dd', { textContent: String(sp.minimum_per_character ?? 5) }),
        ]),
      ]),
    ]);

    const libSection = el('section', { className: 'ia-section' }, [
      el('div', { className: 'ia-section-head' }, [
        el('h3', { textContent: 'Account Knowledge Library' }),
        el('span', { className: 'ia-card-meta', textContent: `${this.state.knowledgeLibrary.length} unlocked` }),
      ]),
    ]);
    if (!this.state.knowledgeLibrary.length) {
      libSection.append(el('div', { className: 'ia-empty', textContent: 'No permanently unlocked Knowledge variants yet.' }));
    } else {
      for (const entry of this.state.knowledgeLibrary) {
        const id = typeof entry === 'string' ? entry : (entry.id || entry.knowledge_id);
        libSection.append(el('div', { className: 'ia-card' }, [
          el('div', { className: 'ia-card-top' }, [
            el('div', { className: 'ia-card-title', textContent: id }),
            el('span', { className: 'ia-pill', textContent: `${entry.skillpoint_cost ?? 1} SP · Tier ${entry.tier ?? 1}` }),
          ]),
          entry.discipline ? el('div', { className: 'ia-card-meta', textContent: `Discipline: ${entry.discipline}` }) : null,
        ]));
      }
    }

    const auditSection = el('section', { className: 'ia-section' }, [
      el('div', { className: 'ia-section-head' }, [
        el('h3', { textContent: 'Recent Account Audit Trail' }),
        el('span', { className: 'ia-card-meta', textContent: `${this.state.auditEvents.length} entries` }),
      ]),
    ]);
    if (!this.state.auditEvents.length) {
      auditSection.append(el('div', { className: 'ia-empty', textContent: 'No audit events recorded yet.' }));
    } else {
      for (const evt of this.state.auditEvents.slice(0, 6)) {
        auditSection.append(el('div', { className: 'ia-card' }, [
          el('div', { className: 'ia-card-top' }, [
            el('div', { className: 'ia-card-title', textContent: evt.event_type || evt.action || 'Event' }),
            el('span', { className: 'ia-card-meta', textContent: evt.created_at ? new Date(evt.created_at).toLocaleTimeString() : '' }),
          ]),
          evt.entity_id ? el('div', { className: 'ia-card-meta', textContent: `Entity: ${evt.entity_id}` }) : null,
        ]));
      }
    }

    const activeChar = this.activeCharacter();
    const retireCheck = el('input', { type: 'checkbox', checked: this.retireConfirmed });
    const retireBtn = el('button', {
      type: 'button',
      className: 'ia-danger',
      textContent: activeChar ? `Retire ${activeChar.name}` : 'Retire Character',
      disabled: !activeChar || !this.retireConfirmed,
    });
    retireCheck.addEventListener('change', () => {
      this.retireConfirmed = retireCheck.checked;
      retireBtn.disabled = !activeChar || !this.retireConfirmed;
    });
    retireBtn.addEventListener('click', () => this.retireActiveCharacter());

    const retireSection = el('section', { className: 'ia-section' }, [
      el('div', { className: 'ia-section-head' }, [el('h3', { textContent: 'Voluntary Retirement' })]),
      el('div', { className: 'ia-card is-bad' }, [
        el('p', { className: 'ia-card-meta', textContent: 'Retiring permanently concludes this character\'s mortal life, refunds pre-loaded Skillpoints, and converts earned progression into banked Skillpoints for future generations.' }),
        el('label', { className: 'ia-checkbox-row' }, [
          retireCheck,
          el('span', { textContent: 'I understand retirement is permanent and cannot be undone.' }),
        ]),
        el('div', { className: 'ia-btn-row' }, [retireBtn]),
      ]),
    ]);

    this.bodyEl.append(bankSection, libSection, auditSection, retireSection);
  }

  async retireActiveCharacter() {
    const char = this.activeCharacter();
    if (!char || !this.retireConfirmed) return;
    const res = await this.api(`/characters/${encodeURIComponent(char.id)}`, { method: 'DELETE' });
    if (!res.ok) {
      this.setBanner(res.data?.detail || res.data?.message || res.data?.error || 'Could not retire character.', 'error');
      return;
    }
    this.retireConfirmed = false;
    this.setBanner(`${char.name} has retired gracefully into the Guild annals.`, 'ok');
    await this.refreshAll({ silent: true });
  }
}

// Browser auto-bootstrap (skipped cleanly when imported in Node tests)
if (typeof document !== 'undefined' && typeof window !== 'undefined') {
  const scriptEl = document.querySelector('script[src$="/ia_panel.js"]');
  const standalone = scriptEl?.dataset?.standalone === '1';
  const preferredApiBase = scriptEl?.dataset?.iaApiBase || null;
  const boot = () => {
    const ctrl = new IaPanelController({ standalone, preferredApiBase });
    ctrl.mount();
  };
  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', boot, { once: true });
  } else {
    boot();
  }
}
