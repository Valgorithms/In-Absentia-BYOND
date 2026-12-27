/**
 * In Absentia Discord Activity Collapsible Command Drawer (`public/ia_panel.js`).
 *
 * Strictly CSP-safe:
 * - Zero inline scripts, zero inline event attributes, zero raw HTML injection, zero dynamic code eval.
 * - Mounts cleanly beside the 15x15 WebGL2 viewport (`#live` / `#stage`) in `civ13-core`.
 * - Talks exclusively to the authenticated Activity proxy (`/api/ia/*` or `/api/hotel/ia/*`),
 *   never holding or seeing any Gateway secret or JWT in browser storage.
 */

const TABS = [
  { id: 'contracts', label: 'Contracts' },
  { id: 'craft', label: 'Craft' },
  { id: 'research', label: 'Research' },
  { id: 'civic', label: 'Civic' },
  { id: 'legacy', label: 'Legacy' },
];

const CONTRIBUTION_MODES = ['OWNER_ONLY', 'OPEN', 'APPROVAL_REQUIRED', 'INVITE_ONLY'];

const DEFAULT_TRIAL_OPTIONS = {
  temperature: ['low', 'medium', 'high', 'white_hot', 'straw', 'violet'],
  technique: ['cast', 'single_forge', 'fold_weld', 'forge_and_draw', 'cold_hammer'],
  quench_medium: ['air', 'water', 'oil', 'brine'],
  flux_ratio: ['none', 'light', 'balanced', 'heavy'],
};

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
 * Never authoritative — snaps back to server truth on every poll.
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
    this.pollTimer = null;
    this.etaTimer = null;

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
      researchJournal: [],
      openContracts: [],
      knowledgeCatalog: [],
      zones: [],
      selectedZoneId: '',
      zoneChalice: null,
      zoneMana: null,
      zoneStockpile: [],
      zoneTreasury: null,
      nextRaid: null,
      offices: [],
      elections: [],
      policies: [],
    };

    this.craftDraft = {
      contributionMode: 'OWNER_ONLY',
      quantity: 1,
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
    });

    this.zoneSelect = el('select', { 'aria-label': 'Active zone' });
    this.zoneSelect.addEventListener('change', () => {
      this.state.selectedZoneId = this.zoneSelect.value;
      this.refreshZone();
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

    this.bannerEl = el('div', { className: 'ia-banner', role: 'status', hidden: true });
    this.bodyEl = el('div', { className: 'ia-body' });
    this.footLeft = el('span', { textContent: 'Server authoritative' });
    this.footRight = el('span', { textContent: 'Idle' });
    const foot = el('div', { className: 'ia-foot' }, [this.footLeft, this.footRight]);

    this.drawer.append(head, contextBar, tabBar, this.bannerEl, this.bodyEl, foot);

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
      this.refreshAll();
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
    }
    this.pollTimer = setInterval(() => {
      if (this.open && !this.loading) this.refreshAll({ silent: true });
    }, 15000);
    this.etaTimer = setInterval(() => {
      if (this.open && (this.activeTab === 'contracts' || this.activeTab === 'civic')) {
        this.tickCosmeticTimers();
      }
    }, 1000);
  }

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

      const [accRes, spRes, libRes, charsRes, knowRes, zonesRes, openRes] = await Promise.all([
        this.api('/account'),
        this.api('/account/skillpoints'),
        this.api('/account/knowledge-library'),
        this.api('/characters'),
        this.api('/knowledge'),
        this.api('/world/zones'),
        this.api('/contracts?contribution_mode=OPEN&status=ACTIVE'),
      ]);

      if (accRes.ok) this.state.account = accRes.data?.account ?? accRes.data;
      if (spRes.ok) this.state.skillpoints = spRes.data;
      if (libRes.ok) this.state.knowledgeLibrary = Array.isArray(libRes.data?.entries) ? libRes.data.entries : (Array.isArray(libRes.data) ? libRes.data : []);

      const chars = Array.isArray(charsRes.data?.characters) ? charsRes.data.characters : (Array.isArray(charsRes.data) ? charsRes.data : []);
      this.state.characters = chars;
      if (!chars.some(c => c.id === this.state.selectedCharId)) {
        const alive = chars.find(c => String(c.status ?? 'alive').toLowerCase() === 'alive');
        this.state.selectedCharId = alive?.id ?? chars[0]?.id ?? '';
      }

      this.state.knowledgeCatalog = Array.isArray(knowRes.data?.knowledge)
        ? knowRes.data.knowledge
        : (Array.isArray(knowRes.data?.entries) ? knowRes.data.entries : (Array.isArray(knowRes.data) ? knowRes.data : []));

      const zones = Array.isArray(zonesRes.data?.zones) ? zonesRes.data.zones : (Array.isArray(zonesRes.data) ? zonesRes.data : []);
      this.state.zones = zones;
      if (!zones.some(z => z.id === this.state.selectedZoneId)) {
        const activeChar = this.activeCharacter();
        this.state.selectedZoneId = activeChar?.zone_id || zones[0]?.id || 'ironhaven';
      }

      this.state.openContracts = Array.isArray(openRes.data?.contracts) ? openRes.data.contracts : (Array.isArray(openRes.data) ? openRes.data : []);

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
      const [statsRes, expRes, knowRes, invRes, rmRes, ctrRes, walRes, jrnRes] = await Promise.all([
        this.api(`/characters/${encodeURIComponent(charId)}/stats`),
        this.api(`/characters/${encodeURIComponent(charId)}/expertise`),
        this.api(`/characters/${encodeURIComponent(charId)}/knowledge`),
        this.api(`/characters/${encodeURIComponent(charId)}/inventory`),
        this.api(`/characters/${encodeURIComponent(charId)}/inventory?type=research_material`),
        this.api(`/characters/${encodeURIComponent(charId)}/contracts`),
        this.api(`/characters/${encodeURIComponent(charId)}/wallet`),
        this.api(`/characters/${encodeURIComponent(charId)}/research-journal`),
      ]);
      if (statsRes.ok) this.state.charStats = statsRes.data;
      if (expRes.ok) this.state.charExpertise = expRes.data?.expertise ?? expRes.data ?? {};
      if (knowRes.ok) {
        const list = Array.isArray(knowRes.data?.knowledge) ? knowRes.data.knowledge : (Array.isArray(knowRes.data?.entries) ? knowRes.data.entries : (Array.isArray(knowRes.data) ? knowRes.data : []));
        this.state.charKnowledge = new Set(list.map(k => (typeof k === 'string' ? k : k.id || k.knowledge_id)).filter(Boolean));
      }
      if (invRes.ok) this.state.charInventory = Array.isArray(invRes.data?.items) ? invRes.data.items : (Array.isArray(invRes.data) ? invRes.data : []);
      if (rmRes.ok) this.state.charResearchMaterials = Array.isArray(rmRes.data?.items) ? rmRes.data.items : (Array.isArray(rmRes.data) ? rmRes.data : []);
      if (ctrRes.ok) this.state.charContracts = Array.isArray(ctrRes.data?.contracts) ? ctrRes.data.contracts : (Array.isArray(ctrRes.data) ? ctrRes.data : []);
      if (walRes.ok) this.state.charWallet = walRes.data;
      if (jrnRes.ok) this.state.researchJournal = Array.isArray(jrnRes.data?.trials) ? jrnRes.data.trials : (Array.isArray(jrnRes.data?.entries) ? jrnRes.data.entries : (Array.isArray(jrnRes.data) ? jrnRes.data : []));
    }

    await this.refreshZone({ skipRender: true });
    this.snapshotAt = Date.now();
    if (!skipRender) this.render();
  }

  async refreshZone({ skipRender = false } = {}) {
    const zoneId = this.state.selectedZoneId || 'ironhaven';
    const [chaliceRes, manaRes, stockRes, treasRes, raidRes, offRes, elecRes, polRes] = await Promise.all([
      this.api(`/world/zones/${encodeURIComponent(zoneId)}/chalice`),
      this.api(`/world/zones/${encodeURIComponent(zoneId)}/mana`),
      this.api(`/world/zones/${encodeURIComponent(zoneId)}/stockpile`),
      this.api(`/world/zones/${encodeURIComponent(zoneId)}/treasury`),
      this.api('/world/raids/next'),
      this.api('/governance/offices'),
      this.api('/governance/elections'),
      this.api('/governance/policies'),
    ]);
    if (chaliceRes.ok) this.state.zoneChalice = chaliceRes.data;
    if (manaRes.ok) this.state.zoneMana = manaRes.data;
    if (stockRes.ok) this.state.zoneStockpile = Array.isArray(stockRes.data?.stockpile) ? stockRes.data.stockpile : (Array.isArray(stockRes.data?.items) ? stockRes.data.items : (Array.isArray(stockRes.data) ? stockRes.data : []));
    if (treasRes.ok) this.state.zoneTreasury = treasRes.data;
    if (raidRes.ok) this.state.nextRaid = raidRes.data && Object.hasOwn(raidRes.data, 'raid') ? raidRes.data.raid : raidRes.data;
    if (offRes.ok) this.state.offices = Array.isArray(offRes.data?.offices) ? offRes.data.offices : (Array.isArray(offRes.data) ? offRes.data : []);
    if (elecRes.ok) this.state.elections = Array.isArray(elecRes.data?.elections) ? elecRes.data.elections : (Array.isArray(elecRes.data) ? elecRes.data : []);
    if (polRes.ok) this.state.policies = Array.isArray(polRes.data?.policies) ? polRes.data.policies : (Array.isArray(polRes.data) ? polRes.data : []);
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
        ? zones.map(z => el('option', { value: z.id, textContent: z.name || z.id }))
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
      pills.push(el('span', { className: 'ia-pill', textContent: `${this.state.skillpoints.banked ?? 0} SP banked` }));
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
    else if (this.activeTab === 'legacy') this.renderLegacyTab();
  }

  // --- Tab 1: Contracts ----------------------------------------------------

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

    this.bodyEl.append(mineSection, openSection);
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
      && contract.contributors.some(x => x.character_id === charId && String(x.status).toUpperCase() !== 'WITHDRAWN');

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

  // --- Tab 2: Craft --------------------------------------------------------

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

      const declareBtn = el('button', { type: 'button', textContent: 'Declare Contract', disabled: !this.state.selectedCharId });
      declareBtn.addEventListener('click', () => this.declareContract({
        character_id: this.state.selectedCharId,
        type: v.contract_type || 'CRAFT',
        knowledge_variant: v.id,
        quantity: this.craftDraft.quantity,
        contribution_mode: this.craftDraft.contributionMode,
        location: { zone_id: this.state.selectedZoneId || 'ironhaven' },
      }, `Declared contract for ${v.display_name || v.name || v.id}.`));

      card.append(el('div', { className: 'ia-btn-row' }, [declareBtn]));
      section.append(card);
    }

    this.bodyEl.append(section);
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

  // --- Tab 3: Research -----------------------------------------------------

  renderResearchTab() {
    const charId = this.state.selectedCharId;

    // 1. Deconstruction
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

    // 2. Experimental Trials + Research Journal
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

    // Research Journal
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

    // 3. Knowledge Completion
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

    this.bodyEl.append(deconSection, expSection, journalSection, completionSection);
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

  // --- Tab 4: Civic --------------------------------------------------------

  renderCivicTab() {
    const chalice = this.state.zoneChalice ?? {};
    const mana = this.state.zoneMana ?? {};
    const charge = Number(chalice.mana_charge ?? chalice.charge ?? 0);
    const capacity = Number(chalice.mana_capacity ?? chalice.capacity ?? 100);
    const pct = capacity > 0 ? Math.min(100, Math.round((charge / capacity) * 100)) : 0;
    const tone = pct < 25 ? 'bad' : pct < 55 ? 'warn' : 'sage';
    const stability = Number(chalice.resurrection_stability ?? (capacity > 0 ? charge / capacity : 0));
    const miasmaRaw = Number(chalice.miasma_pressure ?? mana.chalice?.miasma_pressure ?? mana.miasma_pressure ?? 0);
    const miasma = miasmaRaw > 0 && miasmaRaw <= 1 ? miasmaRaw * 100 : miasmaRaw;

    const refillBtn = el('button', { type: 'button', textContent: 'Refill Chalice', disabled: !this.state.selectedCharId });
    refillBtn.addEventListener('click', () => this.refillChalice());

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
        el('div', { className: 'ia-btn-row' }, [refillBtn]),
      ]),
    ]);

    // Raid countdown
    const raid = this.state.nextRaid;
    const raidTime = raid?.scheduled_at || raid?.next_raid_at || null;
    const raidLabel = raidTime
      ? `In ${formatDuration(Math.max(0, (Date.parse(raidTime) - Date.now()) / 1000))}`
      : 'No Demonspawn Raid scheduled';
    const raidSection = el('section', { className: 'ia-section' }, [
      el('div', { className: 'ia-section-head' }, [el('h3', { textContent: 'Demonspawn Raid Watch' })]),
      el('div', { className: `ia-card${raidTime ? ' is-warn' : ''}` }, [
        el('div', { className: 'ia-card-top' }, [
          el('div', { className: 'ia-card-title', 'data-ia-raid-at': raidTime || '', textContent: raidLabel }),
          el('span', { className: 'ia-pill', textContent: raid?.status || 'CALM' }),
        ]),
        el('div', { className: 'ia-card-meta', textContent: raid?.zone_id ? `Target zone: ${raid.zone_id}` : 'Keep the Chalice charged and perimeter walls repaired.' }),
      ]),
    ]);

    // Treasury & Elections
    const treas = this.state.zoneTreasury ?? {};
    const taxPct = (Number(treas.tax_rate ?? 0.05) * 100).toFixed(1);
    const govSection = el('section', { className: 'ia-section' }, [
      el('div', { className: 'ia-section-head' }, [el('h3', { textContent: 'Civic Treasury & Elections' })]),
      el('div', { className: 'ia-card' }, [
        el('dl', { className: 'ia-kv' }, [
          el('dt', { textContent: 'Treasury Balance' }),
          el('dd', { textContent: `${Number(treas.treasury_wu ?? treas.balance_wu ?? 0).toFixed(1)} WU` }),
          el('dt', { textContent: 'Civic Tax Rate' }),
          el('dd', { textContent: `${taxPct}%` }),
          el('dt', { textContent: 'Active Offices' }),
          el('dd', { textContent: String(this.state.offices.length) }),
        ]),
      ]),
    ]);

    if (!this.state.elections.length) {
      govSection.append(el('div', { className: 'ia-empty', textContent: 'No active governance ballots.' }));
    } else {
      for (const election of this.state.elections) {
        const candidates = Array.isArray(election.candidates) ? election.candidates : [];
        const voteBtns = el('div', { className: 'ia-btn-row' });
        for (const cand of candidates) {
          const candId = typeof cand === 'string' ? cand : (cand.character_id || cand.id);
          const candName = typeof cand === 'string' ? cand : (cand.name || candId);
          const btn = el('button', { type: 'button', className: 'plain', textContent: `Vote: ${candName}`, disabled: !this.state.selectedCharId });
          btn.addEventListener('click', () => this.castVote(election.id, candId, candName));
          voteBtns.append(btn);
        }
        govSection.append(el('article', { className: 'ia-card' }, [
          el('div', { className: 'ia-card-top' }, [
            el('div', { className: 'ia-card-title', textContent: election.office_title || election.title || `Election ${election.id}` }),
            el('span', { className: 'ia-pill', textContent: election.status || 'OPEN' }),
          ]),
          voteBtns,
        ]));
      }
    }

    this.bodyEl.append(chaliceSection, raidSection, govSection);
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

  // --- Tab 5: Legacy -------------------------------------------------------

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

    this.bodyEl.append(bankSection, libSection, retireSection);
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
