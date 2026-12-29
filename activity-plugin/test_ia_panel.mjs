/**
 * Standalone Node 24 built-in test suite for `activity-plugin/` (`ia_panel.mjs`,
 * `public/ia_panel.js`, `public/ia_panel.css`, `public/index.html`, `hotel/index.html`,
 * and `discord-activity.example.json`).
 *
 * Covers Phase 1-6 + Waves A-D:
 * - Fail-closed gateway config & auth (Discord Proxy Ed25519 + Browser OAuth2 PKCE)
 * - Strict route allowlist (blocking `/auth/*`, `/internal/*`, `/world/raids/trigger`,
 *   `/governance/elections/{id}/close`, and traversal)
 * - Live SSE proxy (`/api/ia/stream` & `/api/hotel/ia/stream`) with secret scrubbing & disconnect abort
 * - All Wave A-D endpoints (Standing Orders, Equipment, Armory, Bounties, Nominations,
 *   Commissions, Ruins/Excavate, Anomalies, Transmogrify, Soul Echoes, Heirlooms,
 *   Great Works, Procedural Frontier Rings, Chronicle JSON & Markdown)
 * - Secret-redaction pass-through (`???` / `redacted_secret_count`) & zero client-side secret spoilers
 * - Integration with unmodified `core/tools/discord_activity/server.mjs` `createApp()`
 * - Strict CSP compliance audit across all static files
 *
 * Run with:
 *   node --test activity-plugin/test_ia_panel.mjs
 */
import assert from 'node:assert/strict';
import { generateKeyPairSync, sign } from 'node:crypto';
import { mkdir, mkdtemp, readdir, readFile, rm, writeFile } from 'node:fs/promises';
import http from 'node:http';
import os from 'node:os';
import path from 'node:path';
import { after, before, beforeEach, test } from 'node:test';
import { fileURLToPath } from 'node:url';
import { checkConfig, createApp } from '../core/tools/discord_activity/server.mjs';
import {
  createIaActivityApp,
  Hotel as IaPanelHotel,
  IaGatewayProxy,
  matchAllowedRoute,
  mountIaPanel,
  validateGatewayConfig,
} from './ia_panel.mjs';
import {
  checkMaterialAvailability,
  estimateFailureRisk,
  evaluateRuneInstability,
  formatDurabilityPercent,
  formatDuration,
  parseSseEventPayload,
  projectContractEta,
  summarizeRedactedSecrets,
} from './public/ia_panel.js';

const HERE = path.dirname(fileURLToPath(import.meta.url));
const APP = '1111111111111111111';
const SERVER = '3333333333333333333';
const OTHER_SERVER = '4444444444444444444';
const ADA = '2222222222222222222';
const TOM = '2222222222222222223';
const GATEWAY_SECRET = 'ia-loopback-test-secret-0123456789';

const keys = generateKeyPairSync('ed25519');
const wrongKeys = generateKeyPairSync('ed25519');
const PUBLIC = keys.publicKey.export({ format: 'der', type: 'spki' }).subarray(-32).toString('hex');

const mockDecodeDmi = () => ({
  width: 2,
  height: 2,
  sheet: { width: 2, height: 2 },
  findState: () => null,
  frameIndex: () => -1,
  frame: () => new Uint8Array(16),
});

function signedHeaders(overrides = {}, privKey = keys.privateKey) {
  const now = Math.floor(Date.now() / 1000);
  const who = {
    application_id: APP,
    user_id: ADA,
    guild_id: SERVER,
    created_at: now,
    expires_at: now + 3600,
    ...overrides,
  };
  const bytes = Buffer.from(JSON.stringify(who));
  return {
    'X-Signature-Ed25519': sign(null, bytes, privKey).toString('base64'),
    'X-Signature-Timestamp': String(who.created_at),
    'X-Discord-Proxy-Payload': bytes.toString('base64'),
  };
}

function pretendDiscord({ code = 'good', token = 'discord-access-token', user = ADA, guilds = [SERVER] } = {}) {
  return {
    authorizeUrl({ redirectUri, state, challenge }) {
      const q = new URLSearchParams({ client_id: APP, redirect_uri: redirectUri, state, code_challenge: challenge });
      return `https://discord.test/oauth2/authorize?${q}`;
    },
    async exchange(params) { return params.code === code ? token : null; },
    async user(access) { return access === token ? user : null; },
    async guilds(access) { return access === token ? guilds : null; },
  };
}

const cookieValue = (res, name) => res.headers.getSetCookie().map(c => c.split(';')[0]).find(c => c.startsWith(`${name}=`)) ?? null;

async function listenServer(server) {
  await new Promise(resolve => server.listen(0, '127.0.0.1', resolve));
  return `http://127.0.0.1:${server.address().port}`;
}

async function closeApp(app) {
  app.server.closeAllConnections();
  await new Promise(resolve => app.server.close(resolve));
}

// ---------------------------------------------------------------------------
// Mock ReactPHP Gateway HTTP + SSE server
// ---------------------------------------------------------------------------

let gatewayServer;
let gatewayUrl;
let gatewayRequests = [];
let sseUpstreamClosedCount = 0;
let activeSseStreams = new Set();
let tokenCounter = 0;
let expireNextBearer = false;
let tempRoot;

before(async () => {
  tempRoot = await mkdtemp(path.join(os.tmpdir(), 'ia-activity-plugin-'));
  await mkdir(path.join(tempRoot, 'ironhaven'), { recursive: true });
  await writeFile(path.join(tempRoot, 'discordplay-token.txt'), `${'a'.repeat(48)}\n`);

  gatewayServer = http.createServer(async (req, res) => {
    const url = new URL(req.url, 'http://127.0.0.1');

    if (req.method === 'GET' && url.pathname === '/api/v1/events/stream') {
      gatewayRequests.push({
        method: req.method,
        pathname: url.pathname,
        search: url.search,
        headers: { ...req.headers },
        body: null,
      });
      const authHeader = String(req.headers.authorization ?? '');
      if (!authHeader.startsWith('Bearer gw-jwt-')) {
        res.writeHead(401, { 'Content-Type': 'application/json' });
        res.end(JSON.stringify({ error: 'unauthorized' }));
        return;
      }
      if (expireNextBearer) {
        expireNextBearer = false;
        res.writeHead(401, { 'Content-Type': 'application/json' });
        res.end(JSON.stringify({ error: 'token_expired' }));
        return;
      }

      res.writeHead(200, {
        'Content-Type': 'text/event-stream; charset=utf-8',
        'Cache-Control': 'no-cache',
        Connection: 'keep-alive',
      });
      activeSseStreams.add(res);
      res.write(
        `event: contract.progress\ndata: ${JSON.stringify({
          topic: 'zone:ironhaven',
          event: 'contract.progress',
          payload: { contract_id: 'ctr-001', knowledge_variant: 'iron_sword:folded', gateway_secret: 'must-be-scrubbed' },
          timestamp: '2026-12-28T18:50:00Z',
        })}\n\n`,
      );
      const timer = setInterval(() => {
        if (!res.writableEnded) res.write(': keepalive\n\n');
      }, 250);
      req.on('close', () => {
        clearInterval(timer);
        activeSseStreams.delete(res);
        sseUpstreamClosedCount++;
      });
      return;
    }

    const chunks = [];
    for await (const chunk of req) chunks.push(chunk);
    const rawBody = Buffer.concat(chunks).toString('utf8');
    const jsonBody = rawBody ? JSON.parse(rawBody) : null;

    gatewayRequests.push({
      method: req.method,
      pathname: url.pathname,
      search: url.search,
      headers: { ...req.headers },
      body: jsonBody,
    });

    const reply = (status, payload) => {
      const buf = Buffer.from(JSON.stringify({ server_time: '2026-12-28T18:50:00Z', ...payload }), 'utf8');
      res.writeHead(status, { 'Content-Type': 'application/json; charset=utf-8', 'Content-Length': buf.length });
      res.end(buf);
    };

    if (req.method === 'POST' && url.pathname === '/api/v1/auth/discord-exchange') {
      if (req.headers['x-gateway-secret'] !== GATEWAY_SECRET) {
        return reply(401, { error: 'invalid_gateway_secret' });
      }
      const discordId = jsonBody?.discord_id;
      const issued = `gw-jwt-${discordId}-${++tokenCounter}`;
      return reply(200, {
        token: issued,
        account: { id: `acc-${discordId}`, discord_id: discordId, byond_ckey: 'ada_smith' },
      });
    }

    const authHeader = String(req.headers.authorization ?? '');
    if (!authHeader.startsWith('Bearer gw-jwt-')) {
      return reply(401, { error: 'unauthorized' });
    }
    if (expireNextBearer) {
      expireNextBearer = false;
      return reply(401, { error: 'token_expired' });
    }

    // Phase 1-6 routes
    if (req.method === 'GET' && url.pathname === '/api/v1/account/skillpoints') {
      return reply(200, {
        banked: 25,
        invested: 10,
        lifetime_earned: 85,
        minimum_per_character: 5,
        living_characters: 1,
        gateway_secret: 'should-be-stripped-if-ever-present',
      });
    }
    if (req.method === 'GET' && url.pathname === '/api/v1/contracts') {
      return reply(200, {
        contracts: [
          {
            id: 'ctr-001',
            owner_id: 'char-1',
            type: 'CRAFT',
            knowledge_variant: 'iron_sword:folded',
            status: 'ACTIVE',
            contribution_mode: url.searchParams.get('contribution_mode') || 'OPEN',
            effort: { required: 160, invested: 80, drain_rate: 1.4 },
          },
        ],
      });
    }
    if (req.method === 'PATCH' && url.pathname === '/api/v1/contracts/ctr-001') {
      return reply(200, { id: 'ctr-001', status: jsonBody?.action === 'pause' ? 'PAUSED' : 'ACTIVE' });
    }
    if (req.method === 'GET' && url.pathname === '/api/v1/gamedata/species') {
      return reply(200, {
        catalog: 'species',
        redacted_secret_count: 3,
        data: {
          species: {
            human: { id: 'human', name: 'Human', visibility: 'public' },
            orc: { id: 'orc', name: 'Orc', visibility: 'public' },
          },
          redacted_secret_count: 3,
        },
      });
    }
    if (req.method === 'GET' && url.pathname === '/api/v1/knowledge') {
      return reply(200, {
        redacted_secret_count: 5,
        knowledge: [
          {
            id: 'iron_sword',
            display_name: 'Iron Sword',
            variants: [
              { id: 'iron_sword:cast', known: true },
              { id: '???', discovered: false, redacted: true },
            ],
          },
        ],
      });
    }
    if (req.method === 'GET' && url.pathname === '/api/v1/gamedata/ruins') {
      return reply(200, { catalog: 'ruins', data: { ruins: { sunken_guild_vault: { name: 'Sunken Guild Vault' } } } });
    }
    if (req.method === 'GET' && url.pathname === '/api/v1/gamedata/great-works') {
      return reply(200, { catalog: 'great-works', data: { great_works: { great_library: { name: 'Great Library' } } } });
    }
    if (req.method === 'GET' && url.pathname === '/api/v1/world/regions') {
      return reply(200, { regions: [{ id: 'ironhaven', name: 'Ironhaven Core' }, { id: 'ashen_frontier', name: 'Ashen Frontier' }] });
    }

    // Wave A routes
    if (req.method === 'GET' && url.pathname === '/api/v1/characters/char-1/standing-orders') {
      return reply(200, { character_id: 'char-1', standing_orders: { priority_list: ['CHALICE', 'REPAIR', 'GATHER', 'REST'], rest_stamina_threshold: 25, miasma_retreat_threshold: 0.45 } });
    }
    if (req.method === 'PUT' && url.pathname === '/api/v1/characters/char-1/standing-orders') {
      return reply(200, { character_id: 'char-1', standing_orders: jsonBody });
    }
    if (req.method === 'GET' && url.pathname === '/api/v1/governance/bounties') {
      return reply(200, { bounties: [{ id: 'bty-1', title: 'Reinforce North Wall', reward_wu: 30, status: 'open' }] });
    }
    if (req.method === 'POST' && url.pathname === '/api/v1/governance/bounties') {
      return reply(201, { id: 'bty-new', status: 'open', ...jsonBody });
    }
    if (req.method === 'POST' && url.pathname === '/api/v1/governance/bounties/bty-1/claim') {
      return reply(200, { bounty_id: 'bty-1', paid_wu: 30, character_id: jsonBody?.character_id });
    }
    if (req.method === 'POST' && url.pathname === '/api/v1/governance/elections/elec-1/nominate') {
      return reply(201, { election_id: 'elec-1', nominated: true, character_id: jsonBody?.character_id });
    }

    // Wave B routes
    if (req.method === 'POST' && url.pathname === '/api/v1/characters/char-1/equip') {
      return reply(200, { character_id: 'char-1', slot: jsonBody?.slot || 'tool', equipped: { id: jsonBody?.item_id, durability: 100, max_durability: 100 } });
    }
    if (req.method === 'GET' && url.pathname === '/api/v1/world/zones/ironhaven/armory') {
      return reply(200, { zone_id: 'ironhaven', defense_rating: 42, minuteman_count: 3, items: [] });
    }
    if (req.method === 'POST' && url.pathname === '/api/v1/world/zones/ironhaven/armory') {
      return reply(201, { zone_id: 'ironhaven', defense_rating: 55, donated_item_id: jsonBody?.item_id });
    }
    if (req.method === 'GET' && url.pathname === '/api/v1/market/commissions') {
      return reply(200, { commissions: [{ id: 'comm-1', item_type: 'iron_sword', min_quality: 'FINE', price_wu: 80 }] });
    }
    if (req.method === 'POST' && url.pathname === '/api/v1/market/commissions') {
      return reply(201, { id: 'comm-new', status: 'open', ...jsonBody });
    }
    if (req.method === 'POST' && url.pathname === '/api/v1/market/commissions/comm-1/fulfill') {
      return reply(200, { commission_id: 'comm-1', fulfilled: true, character_id: jsonBody?.character_id });
    }

    // Wave C routes
    if (req.method === 'GET' && url.pathname === '/api/v1/world/zones/ironhaven/ruins') {
      return reply(200, { ruins: [{ id: 'sunken_guild_vault', name: 'Sunken Guild Vault', min_storey: -2 }] });
    }
    if (req.method === 'POST' && url.pathname === '/api/v1/contracts/excavate') {
      return reply(201, { id: 'ctr-exc-1', type: 'EXCAVATE_RUIN', ruin_id: jsonBody?.ruin_id, status: 'ACTIVE' });
    }
    if (req.method === 'GET' && url.pathname === '/api/v1/world/zones/ironhaven/anomalies') {
      return reply(200, { anomalies: [{ id: 'crystalline_fog', name: 'Crystalline Fog', scout_detectable: true }] });
    }
    if (req.method === 'POST' && url.pathname === '/api/v1/characters/char-1/transmogrify') {
      return reply(201, { id: 'ctr-tm-1', type: 'TRANSMOGRIFY', target_species: jsonBody?.target_species, status: 'ACTIVE' });
    }
    if (req.method === 'GET' && url.pathname === '/api/v1/account/soul-echoes') {
      return reply(200, { soul_echoes: [{ id: 'echo-1', name: 'Master Aldric', discipline: 'smithing', bonus: '+5% smithing expertise' }] });
    }
    if (req.method === 'GET' && url.pathname === '/api/v1/world/heirlooms') {
      return reply(200, { heirlooms: [{ id: 'hl-1', name: 'Ironhaven Hammer', quality: 'MASTERWORK', forged_by: 'Aldric', contracts_completed: 42, raids_defended: 3 }] });
    }

    // Wave D routes
    if (req.method === 'GET' && url.pathname === '/api/v1/world/great-works') {
      return reply(200, { great_works: [{ id: 'great_library', name: 'Great Library', current_stage: 1, effort_invested: 250, effort_required: 1000, treasury_funded_wu: 100 }] });
    }
    if (req.method === 'POST' && url.pathname === '/api/v1/world/great-works/great_library/fund') {
      return reply(200, { great_work_id: 'great_library', funded_wu: jsonBody?.amount_wu });
    }
    if (req.method === 'POST' && url.pathname === '/api/v1/world/great-works/great_library/contribute') {
      return reply(200, { great_work_id: 'great_library', effort_added: jsonBody?.effort ?? 25 });
    }
    if (req.method === 'GET' && url.pathname === '/api/v1/world/frontier-rings') {
      return reply(200, { frontier_rings: [{ ring_number: 4, region_id: 'ring_4_ash', miasma_baseline: 0.72, status: 'frontier' }] });
    }
    if (req.method === 'POST' && url.pathname === '/api/v1/world/frontier-rings') {
      return reply(201, { ring_number: jsonBody?.ring_number ?? 4, region_id: 'ring_4_ash', status: 'frontier' });
    }
    if (req.method === 'GET' && url.pathname === '/api/v1/world/chronicle') {
      return reply(200, { entries: [{ id: 'chr-1', category: 'raid_defended', title: 'Defense of Ironhaven', summary: 'North Wall held.' }] });
    }
    if (req.method === 'GET' && url.pathname === '/api/v1/world/chronicle.md') {
      const md = '# Living Chronicle of Ironhaven\n\n- **Defense of Ironhaven**: North Wall held.\n';
      const buf = Buffer.from(md, 'utf8');
      res.writeHead(200, { 'Content-Type': 'text/markdown; charset=utf-8', 'Content-Length': buf.length });
      res.end(buf);
      return;
    }

    return reply(404, { error: 'not_found' });
  });

  gatewayUrl = await listenServer(gatewayServer);
});

beforeEach(() => {
  gatewayRequests = [];
  sseUpstreamClosedCount = 0;
  tokenCounter = 0;
  expireNextBearer = false;
});

after(async () => {
  for (const s of activeSseStreams) s.destroy();
  activeSseStreams.clear();
  gatewayServer?.closeAllConnections?.();
  await new Promise(resolve => gatewayServer?.close(resolve));
  await rm(tempRoot, { recursive: true, force: true });
});

// ---------------------------------------------------------------------------
// 1. Fail-closed Gateway config & route allowlist tests (Phase 1-6 + Waves A-D)
// ---------------------------------------------------------------------------

test('fails closed on missing, invalid, or non-loopback gateway configuration', async () => {
  assert.equal(validateGatewayConfig({}).configured, false);
  assert.equal(validateGatewayConfig({ gatewayUrl: 'http://127.0.0.1:8080' }).configured, false);
  assert.equal(validateGatewayConfig({ gatewayUrl: 'http://127.0.0.1:8080', gatewaySecret: 'short' }).configured, false);
  assert.equal(validateGatewayConfig({ gatewayUrl: 'https://evil.example.com', gatewaySecret: GATEWAY_SECRET }).configured, false);
  assert.equal(validateGatewayConfig({ gatewayUrl: 'ftp://127.0.0.1:8080', gatewaySecret: GATEWAY_SECRET }).configured, false);
  assert.equal(validateGatewayConfig({ gatewayUrl: 'http://user:pass@127.0.0.1:8080', gatewaySecret: GATEWAY_SECRET }).configured, false);
  assert.equal(validateGatewayConfig({ gatewayUrl: 'http://127.0.0.1:8080', gatewaySecretFile: path.join(tempRoot, 'missing-secret.txt') }).configured, false);

  const valid = validateGatewayConfig({ gatewayUrl: 'http://127.0.0.1:8080/', gatewaySecret: GATEWAY_SECRET });
  assert.equal(valid.configured, true);
  assert.equal(valid.gatewayUrl, 'http://127.0.0.1:8080');

  let calledUpstream = false;
  const unconfiguredProxy = new IaGatewayProxy({
    gatewayUrl: '',
    gatewaySecret: '',
    httpRequest: async () => { calledUpstream = true; throw new Error('must not be called'); },
  });

  const [status, body] = await unconfiguredProxy.handle(ADA, 'GET', '/contracts', new URLSearchParams());
  assert.equal(status, 503);
  assert.equal(body.error, 'gateway_unconfigured');
  assert.equal(calledUpstream, false);

  const [unauthStatus, unauthBody] = await unconfiguredProxy.handle('not-a-snowflake', 'GET', '/contracts', new URLSearchParams());
  assert.equal(unauthStatus, 401);
  assert.equal(unauthBody.error, 'signed_out');
});

test('enforces strict Phase 1-6 + Wave A-D route allowlist and blocks auth, internal, admin, and traversal paths', () => {
  // All 12 gamedata catalogs
  for (const catalog of ['materials', 'recipes', 'research-materials', 'buildings', 'species', 'consumables', 'runes', 'raids', 'governance', 'regions', 'ruins', 'great-works']) {
    assert.ok(matchAllowedRoute('GET', `/gamedata/${catalog}`), `gamedata/${catalog}`);
  }
  assert.equal(matchAllowedRoute('GET', '/gamedata/secrets'), null);

  // Wave A-D player routes
  const allowedChecks = [
    ['GET', '/characters/char-1/standing-orders'],
    ['PUT', '/characters/char-1/standing-orders'],
    ['POST', '/characters/char-1/equip'],
    ['POST', '/characters/char-1/transmogrify'],
    ['GET', '/account/soul-echoes'],
    ['GET', '/world/zones/ironhaven/armory'],
    ['POST', '/world/zones/ironhaven/armory'],
    ['GET', '/world/zones/ironhaven/ruins'],
    ['GET', '/world/zones/ironhaven/anomalies'],
    ['POST', '/contracts/excavate'],
    ['GET', '/governance/bounties'],
    ['POST', '/governance/bounties'],
    ['POST', '/governance/bounties/bty-1/claim'],
    ['POST', '/governance/elections/elec-1/nominate'],
    ['GET', '/market/commissions'],
    ['POST', '/market/commissions'],
    ['POST', '/market/commissions/comm-1/fulfill'],
    ['GET', '/world/great-works'],
    ['POST', '/world/great-works/great_library/fund'],
    ['POST', '/world/great-works/great_library/contribute'],
    ['GET', '/world/frontier-rings'],
    ['POST', '/world/frontier-rings'],
    ['GET', '/world/heirlooms'],
    ['GET', '/world/chronicle'],
    ['GET', '/world/chronicle.md'],
  ];
  for (const [m, p] of allowedChecks) {
    assert.ok(matchAllowedRoute(m, p), `${m} ${p}`);
  }
  assert.equal(matchAllowedRoute('GET', '/world/chronicle.md').responseFormat, 'markdown');

  // Blocked routes (auth, internal, admin-only)
  assert.deepEqual(matchAllowedRoute('POST', '/auth/discord-exchange'), { blocked: true });
  assert.deepEqual(matchAllowedRoute('POST', '/auth/api-keys'), { blocked: true });
  assert.deepEqual(matchAllowedRoute('POST', '/internal/world-events'), { blocked: true });
  assert.deepEqual(matchAllowedRoute('POST', '/world/raids/trigger'), { blocked: true });
  assert.deepEqual(matchAllowedRoute('POST', '/governance/elections/elec-1/close'), { blocked: true });

  // Traversal & malformed paths
  assert.equal(matchAllowedRoute('GET', '/../internal/world-events'), null);
  assert.equal(matchAllowedRoute('GET', '/contracts/%2e%2e/auth/login'), null);
  assert.equal(matchAllowedRoute('GET', '/contracts\\evil'), null);
  assert.equal(matchAllowedRoute('GET', '//contracts'), null);

  assert.equal(matchAllowedRoute('DELETE', '/account/skillpoints').methodNotAllowed, true);
});

// ---------------------------------------------------------------------------
// 2. Integration with createApp(): Waves A-D proxy forwarding + secret redaction + Markdown
// ---------------------------------------------------------------------------

test('mountIaPanel proxies all Wave A-D routes, passes through secret redaction, serves chronicle.md, and enforces fail-closed auth', async () => {
  const discord = pretendDiscord();
  const app = await createIaActivityApp(
    {
      port: 0,
      application_id: APP,
      public_key: PUBLIC,
      group_root: tempRoot,
      servers: [SERVER],
      profile_origin: null,
      session_cookie: 'ia_session',
      state_cookie: 'ia_oauth_state',
      device_cookie: 'ia_device',
      ia_gateway_url: gatewayUrl,
      ia_gateway_secret: GATEWAY_SECRET,
    },
    { decodeDmi: mockDecodeDmi, ingameRender: 'export {};', discord },
  );
  const base = await listenServer(app.server);
  try {
    // Fail-closed auth checks
    assert.equal((await fetch(`${base}/api/ia/account/skillpoints`)).status, 401);
    assert.equal((await fetch(`${base}/api/ia/world/chronicle.md`)).status, 401);
    assert.equal((await fetch(`${base}/api/ia/account/skillpoints`, { headers: signedHeaders({}, wrongKeys.privateKey) })).status, 401);
    assert.equal((await fetch(`${base}/api/ia/account/skillpoints`, { headers: signedHeaders({ user_id: TOM, guild_id: OTHER_SERVER }) })).status, 403);
    assert.equal(gatewayRequests.length, 0);

    // Blocked admin/auth routes -> 403
    for (const blockedPath of ['/api/ia/auth/discord-exchange', '/api/ia/world/raids/trigger', '/api/ia/governance/elections/elec-1/close']) {
      const bRes = await fetch(`${base}${blockedPath}`, {
        method: 'POST',
        headers: { ...signedHeaders(), 'Content-Type': 'application/json' },
        body: JSON.stringify({}),
      });
      assert.equal(bRes.status, 403, blockedPath);
      assert.equal((await bRes.json()).error, 'forbidden_route');
    }

    // Secret-redaction pass-through (species + knowledge)
    const speciesRes = await fetch(`${base}/api/ia/gamedata/species`, { headers: signedHeaders() });
    assert.equal(speciesRes.status, 200);
    const speciesJson = await speciesRes.json();
    assert.equal(speciesJson.redacted_secret_count, 3);
    assert.equal(speciesJson.data.species.cinderborn, undefined);

    const knowRes = await fetch(`${base}/api/ia/knowledge`, { headers: signedHeaders() });
    assert.equal(knowRes.status, 200);
    const knowJson = await knowRes.json();
    assert.equal(knowJson.redacted_secret_count, 5);
    assert.equal(knowJson.knowledge[0].variants[1].id, '???');

    // Wave A: Standing Orders GET & PUT, Bounties GET/POST/claim, Election nominate
    const soGet = await fetch(`${base}/api/ia/characters/char-1/standing-orders`, { headers: signedHeaders() });
    assert.equal(soGet.status, 200);
    assert.deepEqual((await soGet.json()).standing_orders.priority_list, ['CHALICE', 'REPAIR', 'GATHER', 'REST']);

    const soPut = await fetch(`${base}/api/ia/characters/char-1/standing-orders`, {
      method: 'PUT',
      headers: { ...signedHeaders(), 'Content-Type': 'application/json' },
      body: JSON.stringify({ priority_list: ['REPAIR', 'CHALICE', 'GATHER', 'REST'], rest_stamina_threshold: 30, miasma_retreat_threshold: 0.4 }),
    });
    assert.equal(soPut.status, 200);
    assert.equal((await soPut.json()).standing_orders.rest_stamina_threshold, 30);

    const btyPost = await fetch(`${base}/api/ia/governance/bounties`, {
      method: 'POST',
      headers: { ...signedHeaders(), 'Content-Type': 'application/json' },
      body: JSON.stringify({ character_id: 'char-1', zone_id: 'ironhaven', title: 'Repair Wall', reward_wu: 30 }),
    });
    assert.equal(btyPost.status, 201);

    const btyClaim = await fetch(`${base}/api/ia/governance/bounties/bty-1/claim`, {
      method: 'POST',
      headers: { ...signedHeaders(), 'Content-Type': 'application/json' },
      body: JSON.stringify({ character_id: 'char-1' }),
    });
    assert.equal(btyClaim.status, 200);
    assert.equal((await btyClaim.json()).paid_wu, 30);

    const nomRes = await fetch(`${base}/api/ia/governance/elections/elec-1/nominate`, {
      method: 'POST',
      headers: { ...signedHeaders(), 'Content-Type': 'application/json' },
      body: JSON.stringify({ character_id: 'char-1' }),
    });
    assert.equal(nomRes.status, 201);

    // Wave B: Equip, Armory GET/POST, Commissions GET/POST/fulfill
    const eqRes = await fetch(`${base}/api/ia/characters/char-1/equip`, {
      method: 'POST',
      headers: { ...signedHeaders(), 'Content-Type': 'application/json' },
      body: JSON.stringify({ item_id: 'hammer-1', slot: 'tool' }),
    });
    assert.equal(eqRes.status, 200);
    assert.equal((await eqRes.json()).slot, 'tool');

    const armPost = await fetch(`${base}/api/ia/world/zones/ironhaven/armory`, {
      method: 'POST',
      headers: { ...signedHeaders(), 'Content-Type': 'application/json' },
      body: JSON.stringify({ character_id: 'char-1', item_id: 'sword-1', minuteman_opt_in: true }),
    });
    assert.equal(armPost.status, 201);
    assert.equal((await armPost.json()).defense_rating, 55);

    const commPost = await fetch(`${base}/api/ia/market/commissions`, {
      method: 'POST',
      headers: { ...signedHeaders(), 'Content-Type': 'application/json' },
      body: JSON.stringify({ character_id: 'char-1', item_type: 'iron_sword', min_quality: 'FINE', price_wu: 80 }),
    });
    assert.equal(commPost.status, 201);

    const commFulfill = await fetch(`${base}/api/ia/market/commissions/comm-1/fulfill`, {
      method: 'POST',
      headers: { ...signedHeaders(), 'Content-Type': 'application/json' },
      body: JSON.stringify({ character_id: 'char-1', item_id: 'sword-fine-1' }),
    });
    assert.equal(commFulfill.status, 200);
    assert.equal((await commFulfill.json()).fulfilled, true);

    // Wave C: Ruins, Excavate, Anomalies, Transmogrify, Soul Echoes, Heirlooms
    assert.equal((await (await fetch(`${base}/api/ia/world/zones/ironhaven/ruins`, { headers: signedHeaders() })).json()).ruins[0].id, 'sunken_guild_vault');
    const excRes = await fetch(`${base}/api/ia/contracts/excavate`, {
      method: 'POST',
      headers: { ...signedHeaders(), 'Content-Type': 'application/json' },
      body: JSON.stringify({ character_id: 'char-1', zone_id: 'ironhaven', ruin_id: 'sunken_guild_vault' }),
    });
    assert.equal(excRes.status, 201);
    assert.equal((await excRes.json()).type, 'EXCAVATE_RUIN');

    assert.equal((await (await fetch(`${base}/api/ia/world/zones/ironhaven/anomalies`, { headers: signedHeaders() })).json()).anomalies[0].id, 'crystalline_fog');
    const tmRes = await fetch(`${base}/api/ia/characters/char-1/transmogrify`, {
      method: 'POST',
      headers: { ...signedHeaders(), 'Content-Type': 'application/json' },
      body: JSON.stringify({ target_species: 'orc' }),
    });
    assert.equal(tmRes.status, 201);
    assert.equal((await tmRes.json()).type, 'TRANSMOGRIFY');

    assert.equal((await (await fetch(`${base}/api/ia/account/soul-echoes`, { headers: signedHeaders() })).json()).soul_echoes[0].id, 'echo-1');
    assert.equal((await (await fetch(`${base}/api/ia/world/heirlooms`, { headers: signedHeaders() })).json()).heirlooms[0].id, 'hl-1');

    // Wave D: Great Works, Frontier Rings, Chronicle JSON & Markdown
    assert.equal((await (await fetch(`${base}/api/ia/world/great-works`, { headers: signedHeaders() })).json()).great_works[0].id, 'great_library');
    const gwFund = await fetch(`${base}/api/ia/world/great-works/great_library/fund`, {
      method: 'POST',
      headers: { ...signedHeaders(), 'Content-Type': 'application/json' },
      body: JSON.stringify({ character_id: 'char-1', zone_id: 'ironhaven', amount_wu: 25 }),
    });
    assert.equal(gwFund.status, 200);
    const gwContrib = await fetch(`${base}/api/ia/world/great-works/great_library/contribute`, {
      method: 'POST',
      headers: { ...signedHeaders(), 'Content-Type': 'application/json' },
      body: JSON.stringify({ character_id: 'char-1', zone_id: 'ironhaven', effort: 25 }),
    });
    assert.equal(gwContrib.status, 200);

    const ringPost = await fetch(`${base}/api/ia/world/frontier-rings`, {
      method: 'POST',
      headers: { ...signedHeaders(), 'Content-Type': 'application/json' },
      body: JSON.stringify({ ring_number: 4, character_id: 'char-1' }),
    });
    assert.equal(ringPost.status, 201);
    assert.equal((await ringPost.json()).ring_number, 4);

    assert.equal((await (await fetch(`${base}/api/ia/world/chronicle`, { headers: signedHeaders() })).json()).entries[0].id, 'chr-1');
    const mdRes = await fetch(`${base}/api/ia/world/chronicle.md`, { headers: signedHeaders() });
    assert.equal(mdRes.status, 200);
    assert.match(mdRes.headers.get('content-type') ?? '', /^text\/markdown/i);
    assert.match(await mdRes.text(), /# Living Chronicle of Ironhaven/);

    // Browser OAuth2 PKCE session cookie works on Wave A-D routes
    const login = await fetch(`${base}/auth/login`, { redirect: 'manual' });
    const stateCookie = cookieValue(login, 'ia_oauth_state');
    const state = stateCookie.slice('ia_oauth_state='.length);
    const cb = await fetch(`${base}/auth/callback?code=good&state=${encodeURIComponent(state)}&iss=https://discord.com`, {
      redirect: 'manual',
      headers: { Cookie: stateCookie },
    });
    const sessCookie = cookieValue(cb, 'ia_session');
    assert.ok(sessCookie);
    assert.equal((await fetch(`${base}/api/ia/world/great-works`, { headers: { Cookie: sessCookie } })).status, 200);
    assert.equal((await fetch(`${base}/api/ia/world/great-works`, { headers: { Cookie: `${sessCookie}bad` } })).status, 401);

    // Raw mountIaPanel without gateway config fails closed with 503
    const rawApp = await createApp(
      { port: 0, application_id: APP, public_key: PUBLIC, group_root: tempRoot, servers: [SERVER], profile_origin: null },
      { decodeDmi: mockDecodeDmi, ingameRender: 'export {};' },
    );
    mountIaPanel(rawApp, { gatewayUrl: '', gatewaySecret: '' });
    const rawBase = await listenServer(rawApp.server);
    try {
      assert.equal((await fetch(`${rawBase}/api/ia/world/great-works`, { headers: signedHeaders() })).status, 503);
      assert.equal((await fetch(`${rawBase}/api/ia/stream`, { headers: signedHeaders() })).status, 503);
    } finally {
      await closeApp(rawApp);
    }
  } finally {
    await closeApp(app);
  }
});

// ---------------------------------------------------------------------------
// 3. Live SSE proxy streaming, secret scrubbing, and client-disconnect abort
// ---------------------------------------------------------------------------

test('SSE proxy streams live Gateway events without leaking secrets and aborts upstream on client disconnect', async () => {
  const app = await createIaActivityApp(
    {
      port: 0,
      application_id: APP,
      public_key: PUBLIC,
      group_root: tempRoot,
      servers: [SERVER],
      profile_origin: null,
      ia_gateway_url: gatewayUrl,
      ia_gateway_secret: GATEWAY_SECRET,
    },
    { decodeDmi: mockDecodeDmi, ingameRender: 'export {};' },
  );
  const base = await listenServer(app.server);
  try {
    const controller = new AbortController();
    const res = await fetch(`${base}/api/ia/stream?topics=world,zone:ironhaven&token=ignored-browser-token`, {
      headers: signedHeaders(),
      signal: controller.signal,
    });
    assert.equal(res.status, 200);
    assert.match(res.headers.get('content-type') ?? '', /^text\/event-stream/i);

    const reader = res.body.getReader();
    const decoder = new TextDecoder();
    let collected = '';
    while (!collected.includes('contract.progress')) {
      const { value, done } = await reader.read();
      if (done) break;
      collected += decoder.decode(value, { stream: true });
    }

    assert.match(collected, /retry: 3000/);
    assert.match(collected, /event: contract\.progress/);
    assert.doesNotMatch(collected, /must-be-scrubbed/);
    assert.doesNotMatch(collected, new RegExp(GATEWAY_SECRET));
    assert.doesNotMatch(collected, /gw-jwt-/);

    controller.abort();
    await reader.cancel().catch(() => {});

    const deadline = Date.now() + 1500;
    while (sseUpstreamClosedCount === 0 && Date.now() < deadline) {
      await new Promise(r => setTimeout(r, 25));
    }
    assert.ok(sseUpstreamClosedCount >= 1, 'upstream SSE stream should abort cleanly when browser disconnects');
  } finally {
    await closeApp(app);
  }
});

// ---------------------------------------------------------------------------
// 4. Unmodified core/tools/discord_activity/server.mjs `hotel_module` integration (+ chronicle.md & SSE)
// ---------------------------------------------------------------------------

test('unmodified core server.mjs loads ia_panel.mjs via hotel_module + public_dirs including chronicle.md and stream', async () => {
  await writeFile(
    path.join(tempRoot, 'ia-gateway.json'),
    JSON.stringify({ gateway_url: gatewayUrl, gateway_secret: GATEWAY_SECRET }),
  );
  const app = await createApp(
    {
      port: 0,
      application_id: APP,
      public_key: PUBLIC,
      group_root: tempRoot,
      servers: [SERVER],
      hotel: 'ironhaven',
      hotel_module: path.join(HERE, 'ia_panel.mjs'),
      hotel_dir: path.join(HERE, 'hotel'),
      public_dirs: [path.join(HERE, 'public')],
      profile_origin: null,
    },
    { decodeDmi: mockDecodeDmi, ingameRender: 'export {};' },
  );
  const base = await listenServer(app.server);
  try {
    assert.equal(app.hotel, true);
    assert.equal((await fetch(`${base}/api/hotel/ia/world/chronicle.md`)).status, 401);

    const mdRes = await fetch(`${base}/api/hotel/ia/world/chronicle.md`, { headers: signedHeaders() });
    assert.equal(mdRes.status, 200);
    assert.match(mdRes.headers.get('content-type') ?? '', /^text\/markdown/i);
    assert.match(await mdRes.text(), /Living Chronicle of Ironhaven/);

    const sseRes = await fetch(`${base}/api/hotel/ia/stream?topics=world`, { headers: signedHeaders() });
    assert.equal(sseRes.status, 200);
    assert.match(sseRes.headers.get('content-type') ?? '', /^text\/event-stream/i);
    assert.match(await sseRes.text(), /event: contract\.progress/);

    const directHotel = new IaPanelHotel(null, null, 'ironhaven', null, { gatewayUrl: '', gatewaySecret: '' });
    const [hStatus, hBody] = await directHotel.answer(ADA, 'GET', new URL('http://localhost/api/hotel/ia/stream'));
    assert.equal(hStatus, 503);
    assert.equal(hBody.error, 'gateway_unconfigured');

    const exampleRaw = JSON.parse(await readFile(path.join(HERE, 'discord-activity.example.json'), 'utf8'));
    const checked = checkConfig(exampleRaw);
    assert.equal(checked.default_game_id, 'in-absentia');
  } finally {
    await closeApp(app);
    await rm(path.join(tempRoot, 'ia-gateway.json'), { force: true });
  }
});

// ---------------------------------------------------------------------------
// 5. Static CSP compliance, Wave A-D UI presence, & zero secret-spoiler audit
// ---------------------------------------------------------------------------

test('public/ and hotel/ assets comply with Discord Activity CSP, include Wave A-D UI, and never spoil hidden secrets', async () => {
  const dirs = [path.join(HERE, 'public'), path.join(HERE, 'hotel')];
  let checkedFiles = 0;

  for (const dir of dirs) {
    const names = await readdir(dir);
    for (const name of names) {
      const full = path.join(dir, name);
      const ext = path.extname(name).toLowerCase();
      const text = await readFile(full, 'utf8');
      checkedFiles++;

      if (ext === '.html') {
        const scriptRe = /<script\b([^>]*)>([\s\S]*?)<\/script>/gi;
        for (const match of text.matchAll(scriptRe)) {
          assert.match(match[1], /\bsrc=["']\/[^"']+["']/i, `${name}: <script> must load an external file`);
          assert.equal(match[2].trim(), '', `${name}: inline <script> body is forbidden by CSP`);
        }
        assert.doesNotMatch(text, /\bon[a-z]{2,}\s*=/i, `${name}: inline event handler attributes violate CSP`);
        assert.doesNotMatch(text, /javascript:/i, `${name}: javascript: URIs violate CSP`);
      }

      if (ext === '.js') {
        assert.doesNotMatch(text, /\beval\s*\(/, `${name}: eval() is forbidden`);
        assert.doesNotMatch(text, /\bnew\s+Function\s*\(/, `${name}: new Function() is forbidden`);
        assert.doesNotMatch(text, /\binnerHTML\b/, `${name}: innerHTML is forbidden`);
        assert.doesNotMatch(text, /\bouterHTML\b/, `${name}: outerHTML is forbidden`);
        assert.doesNotMatch(text, /\binsertAdjacentHTML\b/, `${name}: insertAdjacentHTML is forbidden`);
        assert.doesNotMatch(text, /\bdocument\.write\s*\(/, `${name}: document.write() is forbidden`);
        assert.doesNotMatch(text, /['"`]\s*on(?:click|change|input|submit|load|error)\s*=/i, `${name}: inline on... attribute strings are forbidden`);
        assert.doesNotMatch(text, /javascript:/i, `${name}: javascript: URIs are forbidden`);
      }
    }
  }

  assert.ok(checkedFiles >= 4, 'expected at least 4 static files audited');

  const panelJs = await readFile(path.join(HERE, 'public', 'ia_panel.js'), 'utf8');
  for (const tabId of ['contracts', 'craft', 'research', 'civic', 'market', 'governance', 'legacy']) {
    assert.match(panelJs, new RegExp(`id:\\s*'${tabId}'`), `missing tab: ${tabId}`);
  }
  for (const featureMarker of [
    'Standing Orders',
    'Equipment & Durability',
    'Civic Armory',
    'Noticeboard Bounties',
    'Commission Buy Orders',
    'National Great Works',
    'Frontier Ruins & Miasma Anomalies',
    'Endless Frontier Rings',
    'Transmogrification Ritual',
    'Ancestral Soul Echoes',
    'Fabled Heirlooms',
    'Living Nation Chronicle',
  ]) {
    assert.match(panelJs, new RegExp(featureMarker), `missing Wave A-D UI section: ${featureMarker}`);
  }
  // Client code must NEVER hardcode secret variant/runeword/species identifiers (must come from server when discovered)
  for (const secretSpoiler of [
    'ichor_folded',
    'ley_quenched',
    'warded_bastion_wall',
    'ember_loaf',
    'elixir_of_longevity',
    'beacon_of_the_watch',
    'artisans_tempo',
    'abyssal_siphon',
    'cinderborn',
    'ley_touched',
    'deep_delver',
  ]) {
    assert.doesNotMatch(panelJs, new RegExp(secretSpoiler), `client UI must not hardcode hidden secret: ${secretSpoiler}`);
  }
});

// ---------------------------------------------------------------------------
// 6. Pure client-side helper unit tests
// ---------------------------------------------------------------------------

test('pure client-side ETA, failure risk, material, SSE parser, durability, and secret-redaction helpers work accurately', () => {
  assert.equal(formatDuration(0), '0s');
  assert.equal(formatDuration(125), '2m 5s');

  const proj = projectContractEta({
    id: 'c1',
    status: 'ACTIVE',
    effort: { required: 100, invested: 40, drain_rate: 1.0 },
    contributors: [{ character_id: 'a', status: 'ACTIVE', current_efficiency: 2.0 }],
  }, 10_000, 0);
  assert.equal(proj.projectedInvested, 60);
  assert.equal(proj.etaSeconds, 20);

  assert.equal(estimateFailureRisk(45, 40).warning, null);
  assert.equal(estimateFailureRisk(10, 40).severity, 'high');

  const mats = checkMaterialAvailability({ iron_ingot: 5 }, [{ item_type: 'iron_ingot', quantity: 3 }], [{ item_type: 'iron_ingot', quantity: 2 }]);
  assert.equal(mats.allAvailable, true);

  const parsedEvt = parseSseEventPayload('world.great_work_completed', JSON.stringify({
    topic: 'world',
    event: 'world.great_work_completed',
    payload: { great_work_id: 'great_library', summary: 'Great Library completed!' },
  }));
  assert.equal(parsedEvt.event, 'world.great_work_completed');
  assert.match(parsedEvt.summary, /Great Library/);

  assert.equal(evaluateRuneInstability(35, 100).overAllocated, false);
  assert.equal(evaluateRuneInstability(120, 100).overAllocated, true);

  assert.deepEqual(formatDurabilityPercent(15, 100), { percent: 15, tone: 'bad' });
  assert.deepEqual(formatDurabilityPercent(40, 100), { percent: 40, tone: 'warn' });
  assert.deepEqual(formatDurabilityPercent(90, 100), { percent: 90, tone: 'sage' });

  const red = summarizeRedactedSecrets({
    redacted_secret_count: 3,
    knowledge: [{ id: 'iron_sword', variants: [{ id: '???', discovered: false }] }],
  });
  assert.equal(red.totalHidden, 3);
  assert.match(red.label, /3 undiscovered secrets/);
});
