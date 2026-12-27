/**
 * Standalone Node 24 built-in test suite for `activity-plugin/` (`ia_panel.mjs`,
 * `public/ia_panel.js`, `public/ia_panel.css`, `public/index.html`, `hotel/index.html`,
 * and `discord-activity.example.json`).
 *
 * Covers Phase 1 + Phase 2-6:
 * - Fail-closed gateway config & auth (Discord Proxy Ed25519 + Browser OAuth2 PKCE)
 * - Strict route allowlist (blocking `/auth/*`, `/internal/*`, `/world/raids/trigger`, traversal)
 * - Live SSE proxy (`/api/ia/stream` & `/api/hotel/ia/stream`) with secret scrubbing & clean client-disconnect abort
 * - All 7-tab backend endpoints (Contracts, Craft + Artifice/Teach, Research + Discoveries,
 *   Civic + Raids/Regions/Reclaim, Market + Transfers, Governance + Policies, Legacy + Audit)
 * - Integration with unmodified `core/tools/discord_activity/server.mjs` `createApp()`
 * - Strict CSP compliance audit across all static files
 * - Pure client-side helper unit tests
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
  formatDuration,
  parseSseEventPayload,
  projectContractEta,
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

    // Live SSE endpoint (do not drain request body or end immediately)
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
          timestamp: '2026-12-27T02:10:00Z',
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
      const buf = Buffer.from(JSON.stringify({ server_time: '2026-12-27T02:10:00Z', ...payload }), 'utf8');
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

    // Phase 1 routes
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
    if (req.method === 'POST' && url.pathname === '/api/v1/contracts') {
      return reply(201, { id: 'ctr-new', status: 'ACTIVE', ...jsonBody });
    }
    if (req.method === 'PATCH' && url.pathname === '/api/v1/contracts/ctr-001') {
      return reply(200, { id: 'ctr-001', status: jsonBody?.action === 'pause' ? 'PAUSED' : 'ACTIVE' });
    }
    if (req.method === 'DELETE' && url.pathname === '/api/v1/contracts/ctr-001') {
      return reply(200, { id: 'ctr-001', status: 'CANCELLED' });
    }
    if (req.method === 'POST' && url.pathname === '/api/v1/contracts/ctr-001/contribute') {
      return reply(200, { id: 'ctr-001', joined: true, character_id: jsonBody?.character_id });
    }
    if (req.method === 'POST' && url.pathname === '/api/v1/contracts/ctr-exp/trial') {
      return reply(200, {
        trial_id: 'trial-1',
        observations: ['The billet welds seamlessly with luminous grain bands.'],
        research_materials_produced: [{ material: 'technique_research:fold_forging', quantity: 1 }],
      });
    }
    if (req.method === 'GET' && url.pathname === '/api/v1/world/zones/ironhaven/chalice') {
      return reply(200, { zone_id: 'ironhaven', mana_charge: 74, mana_capacity: 100, miasma_pressure: 0.12, resurrection_stability: 0.74 });
    }
    if (req.method === 'POST' && url.pathname === '/api/v1/governance/elections/elec-1/vote') {
      return reply(200, { election_id: 'elec-1', recorded: true, candidate_id: jsonBody?.candidate_id });
    }
    if (req.method === 'DELETE' && url.pathname === '/api/v1/characters/char-1') {
      return reply(200, { id: 'char-1', status: 'retired', skillpoints_awarded: 14 });
    }

    // Phase 2-6 routes
    if (req.method === 'GET' && url.pathname === '/api/v1/gamedata/runes') {
      return reply(200, { catalog: 'runes', data: { runes: { rune_sharpness: { name: 'Rune of Sharpness', mana_cost: 35 } } } });
    }
    if (req.method === 'GET' && url.pathname === '/api/v1/gamedata/consumables') {
      return reply(200, { catalog: 'consumables', data: { consumables: { hearth_bread: { name: 'Hearth Bread', stamina_regen_mult: 1.25 } } } });
    }
    if (req.method === 'POST' && url.pathname === '/api/v1/characters/char-1/consume') {
      return reply(200, { character_id: 'char-1', consumable_id: jsonBody?.consumable_id, buff_active: true });
    }
    if (req.method === 'POST' && url.pathname === '/api/v1/characters/char-1/transfer') {
      return reply(200, { character_id: 'char-1', target_region: jsonBody?.target_region, status: 'transferred' });
    }
    if (req.method === 'GET' && url.pathname === '/api/v1/characters/char-1/discoveries') {
      return reply(200, { character_id: 'char-1', variant_discoveries: [{ variant_id: 'iron_sword:folded', discovered_via: 'RESEARCH_CLUE' }], research_discoveries: [] });
    }
    if (req.method === 'POST' && url.pathname === '/api/v1/contracts/artifice') {
      return reply(201, { id: 'ctr-art-1', type: 'ARTIFICE_RUNE', rune_id: jsonBody?.rune_id, status: 'ACTIVE' });
    }
    if (req.method === 'POST' && url.pathname === '/api/v1/contracts/teach') {
      return reply(201, { id: 'ctr-teach-1', type: 'TEACH_KNOWLEDGE', knowledge_id: jsonBody?.knowledge_id, status: 'ACTIVE' });
    }
    if (req.method === 'POST' && url.pathname === '/api/v1/contracts/reclaim') {
      return reply(201, { id: 'ctr-reclaim-1', type: 'RECLAIM_TERRITORY', target_region: jsonBody?.target_region, status: 'ACTIVE' });
    }
    if (req.method === 'GET' && url.pathname === '/api/v1/world/raids') {
      return reply(200, { raids: [{ id: 'raid-1', zone_id: 'ironhaven', status: 'scheduled', threat_level: 1.35 }] });
    }
    if (req.method === 'GET' && url.pathname === '/api/v1/world/regions') {
      return reply(200, { regions: [{ id: 'ironhaven', name: 'Ironhaven Core' }, { id: 'ashen_frontier', name: 'Ashen Frontier' }] });
    }
    if (req.method === 'GET' && url.pathname === '/api/v1/audit/events') {
      return reply(200, { events: [{ id: 'aud-1', event_type: 'contract.started', entity_id: 'ctr-001' }] });
    }
    if (req.method === 'GET' && url.pathname === '/api/v1/market/listings') {
      return reply(200, { listings: [{ id: 'list-1', seller_id: 'char-2', item_type: 'iron_sword', price_wu: 45, quantity: 1 }] });
    }
    if (req.method === 'POST' && url.pathname === '/api/v1/market/listings') {
      return reply(201, { id: 'list-new', status: 'active', ...jsonBody });
    }
    if (req.method === 'POST' && url.pathname === '/api/v1/market/buy') {
      return reply(200, { purchased: true, listing_id: jsonBody?.listing_id });
    }
    if (req.method === 'POST' && url.pathname === '/api/v1/transfers') {
      return reply(201, { transferred: true, amount_wu: jsonBody?.amount_wu });
    }
    if (req.method === 'POST' && url.pathname === '/api/v1/governance/policies') {
      return reply(201, { id: 'pol-1', policy_type: jsonBody?.policy_type, status: 'enacted' });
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
// 1. Fail-closed Gateway config & route allowlist tests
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

test('enforces strict Phase 1 + Phase 2-6 route allowlist and blocks auth, internal, raid trigger, and traversal paths', () => {
  // Phase 1
  assert.ok(matchAllowedRoute('GET', '/contracts'));
  assert.ok(matchAllowedRoute('POST', '/contracts'));
  assert.ok(matchAllowedRoute('PATCH', '/contracts/ctr-1'));
  assert.ok(matchAllowedRoute('DELETE', '/contracts/ctr-1'));
  assert.ok(matchAllowedRoute('POST', '/contracts/ctr-1/trial'));
  assert.ok(matchAllowedRoute('GET', '/world/zones/ironhaven/chalice'));
  assert.ok(matchAllowedRoute('POST', '/governance/elections/elec-1/vote'));
  assert.ok(matchAllowedRoute('DELETE', '/characters/char-1'));

  // Phase 2-6
  for (const catalog of ['materials', 'recipes', 'research-materials', 'buildings', 'species', 'consumables', 'runes', 'raids', 'governance', 'regions']) {
    assert.ok(matchAllowedRoute('GET', `/gamedata/${catalog}`), `gamedata/${catalog}`);
  }
  assert.equal(matchAllowedRoute('GET', '/gamedata/secrets'), null);
  assert.ok(matchAllowedRoute('POST', '/characters/char-1/consume'));
  assert.ok(matchAllowedRoute('POST', '/characters/char-1/transfer'));
  assert.ok(matchAllowedRoute('GET', '/characters/char-1/discoveries'));
  assert.ok(matchAllowedRoute('POST', '/contracts/artifice'));
  assert.ok(matchAllowedRoute('POST', '/contracts/teach'));
  assert.ok(matchAllowedRoute('POST', '/contracts/reclaim'));
  assert.ok(matchAllowedRoute('GET', '/world/raids'));
  assert.ok(matchAllowedRoute('GET', '/world/regions'));
  assert.ok(matchAllowedRoute('GET', '/audit/events'));
  assert.ok(matchAllowedRoute('POST', '/market/listings'));
  assert.ok(matchAllowedRoute('POST', '/market/buy'));
  assert.ok(matchAllowedRoute('POST', '/transfers'));
  assert.ok(matchAllowedRoute('POST', '/governance/policies'));

  // Blocked routes
  assert.deepEqual(matchAllowedRoute('POST', '/auth/discord-exchange'), { blocked: true });
  assert.deepEqual(matchAllowedRoute('POST', '/auth/api-keys'), { blocked: true });
  assert.deepEqual(matchAllowedRoute('POST', '/internal/world-events'), { blocked: true });
  assert.deepEqual(matchAllowedRoute('POST', '/world/raids/trigger'), { blocked: true });

  // Traversal & malformed paths
  assert.equal(matchAllowedRoute('GET', '/../internal/world-events'), null);
  assert.equal(matchAllowedRoute('GET', '/contracts/%2e%2e/auth/login'), null);
  assert.equal(matchAllowedRoute('GET', '/contracts\\evil'), null);
  assert.equal(matchAllowedRoute('GET', '//contracts'), null);

  const wrongMethod = matchAllowedRoute('DELETE', '/account/skillpoints');
  assert.equal(wrongMethod.methodNotAllowed, true);
});

// ---------------------------------------------------------------------------
// 2. Integration with core/tools/discord_activity/server.mjs (Phase 1 + Phase 2-6 routes)
// ---------------------------------------------------------------------------

test('mountIaPanel integrates with createApp(), enforces auth fail-closed, and proxies Phase 1-6 routes to mocked Gateway', async () => {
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
    // Static assets served & index.html references external CSP-safe plugin files
    const homeRes = await fetch(`${base}/`);
    assert.equal(homeRes.status, 200);
    const homeHtml = await homeRes.text();
    assert.match(homeHtml, /<link rel="stylesheet" href="\/ia_panel\.css">/);
    assert.match(homeHtml, /<script type="module" src="\/ia_panel\.js"><\/script>/);

    // Auth fail-closed: unauthenticated -> 401
    assert.equal((await fetch(`${base}/api/ia/account/skillpoints`)).status, 401);
    assert.equal((await fetch(`${base}/api/ia/stream`)).status, 401);
    assert.equal(gatewayRequests.length, 0);

    // Forged signature -> 401; uninvited server -> 403
    assert.equal((await fetch(`${base}/api/ia/account/skillpoints`, { headers: signedHeaders({}, wrongKeys.privateKey) })).status, 401);
    assert.equal((await fetch(`${base}/api/ia/account/skillpoints`, { headers: signedHeaders({ user_id: TOM, guild_id: OTHER_SERVER }) })).status, 403);
    assert.equal((await fetch(`${base}/api/ia/stream`, { headers: signedHeaders({ user_id: TOM, guild_id: OTHER_SERVER }) })).status, 403);
    assert.equal(gatewayRequests.length, 0);

    // Blocked routes -> 403
    for (const blockedPath of ['/api/ia/auth/discord-exchange', '/api/ia/world/raids/trigger']) {
      const bRes = await fetch(`${base}${blockedPath}`, {
        method: 'POST',
        headers: { ...signedHeaders(), 'Content-Type': 'application/json' },
        body: JSON.stringify({}),
      });
      assert.equal(bRes.status, 403, blockedPath);
      assert.equal((await bRes.json()).error, 'forbidden_route');
    }

    // Valid Discord Proxy request strips inbound secrets, caches JWT, scrubs response
    const spRes = await fetch(`${base}/api/ia/account/skillpoints`, {
      headers: {
        ...signedHeaders(),
        Authorization: 'Bearer browser-forged-token',
        'X-Gateway-Secret': 'browser-forged-secret',
      },
    });
    assert.equal(spRes.status, 200);
    const spText = await spRes.text();
    assert.doesNotMatch(spText, new RegExp(GATEWAY_SECRET));
    assert.doesNotMatch(spText, /gw-jwt-/);
    assert.equal(JSON.parse(spText).gateway_secret, undefined);

    // Upstream 401 triggers single transparent token re-exchange
    expireNextBearer = true;
    const pauseRes = await fetch(`${base}/api/ia/contracts/ctr-001`, {
      method: 'PATCH',
      headers: { ...signedHeaders(), 'Content-Type': 'application/json' },
      body: JSON.stringify({ action: 'pause' }),
    });
    assert.equal(pauseRes.status, 200);
    assert.equal((await pauseRes.json()).status, 'PAUSED');
    assert.equal(tokenCounter, 2);

    // Phase 2-6 endpoints: Gamedata, Consumables, Artifice, Teach, Reclaim, Transfer, Discoveries, Raids, Regions, Market, Governance, Audit
    const runesRes = await fetch(`${base}/api/ia/gamedata/runes`, { headers: signedHeaders() });
    assert.equal(runesRes.status, 200);
    assert.equal((await runesRes.json()).catalog, 'runes');

    const consumeRes = await fetch(`${base}/api/ia/characters/char-1/consume`, {
      method: 'POST',
      headers: { ...signedHeaders(), 'Content-Type': 'application/json' },
      body: JSON.stringify({ consumable_id: 'hearth_bread' }),
    });
    assert.equal(consumeRes.status, 200);
    assert.equal((await consumeRes.json()).buff_active, true);

    const artificeRes = await fetch(`${base}/api/ia/contracts/artifice`, {
      method: 'POST',
      headers: { ...signedHeaders(), 'Content-Type': 'application/json' },
      body: JSON.stringify({ character_id: 'char-1', item_id: 'item-1', rune_id: 'rune_sharpness', mana_allocation: 35 }),
    });
    assert.equal(artificeRes.status, 201);
    assert.equal((await artificeRes.json()).type, 'ARTIFICE_RUNE');

    const teachRes = await fetch(`${base}/api/ia/contracts/teach`, {
      method: 'POST',
      headers: { ...signedHeaders(), 'Content-Type': 'application/json' },
      body: JSON.stringify({ character_id: 'char-1', apprentice_character_id: 'char-2', knowledge_id: 'iron_sword:cast' }),
    });
    assert.equal(teachRes.status, 201);
    assert.equal((await teachRes.json()).type, 'TEACH_KNOWLEDGE');

    const reclaimRes = await fetch(`${base}/api/ia/contracts/reclaim`, {
      method: 'POST',
      headers: { ...signedHeaders(), 'Content-Type': 'application/json' },
      body: JSON.stringify({ character_id: 'char-1', zone_id: 'ironhaven', target_region: 'ashen_frontier' }),
    });
    assert.equal(reclaimRes.status, 201);
    assert.equal((await reclaimRes.json()).type, 'RECLAIM_TERRITORY');

    const transferRes = await fetch(`${base}/api/ia/characters/char-1/transfer`, {
      method: 'POST',
      headers: { ...signedHeaders(), 'Content-Type': 'application/json' },
      body: JSON.stringify({ target_region: 'ashen_frontier' }),
    });
    assert.equal(transferRes.status, 200);
    assert.equal((await transferRes.json()).status, 'transferred');

    const discRes = await fetch(`${base}/api/ia/characters/char-1/discoveries`, { headers: signedHeaders() });
    assert.equal(discRes.status, 200);
    assert.equal((await discRes.json()).variant_discoveries[0].variant_id, 'iron_sword:folded');

    const raidsRes = await fetch(`${base}/api/ia/world/raids?zone_id=ironhaven`, { headers: signedHeaders() });
    assert.equal(raidsRes.status, 200);
    assert.equal((await raidsRes.json()).raids[0].id, 'raid-1');

    const regionsRes = await fetch(`${base}/api/ia/world/regions`, { headers: signedHeaders() });
    assert.equal(regionsRes.status, 200);
    assert.equal((await regionsRes.json()).regions.length, 2);

    const buyRes = await fetch(`${base}/api/ia/market/buy`, {
      method: 'POST',
      headers: { ...signedHeaders(), 'Content-Type': 'application/json' },
      body: JSON.stringify({ character_id: 'char-1', listing_id: 'list-1' }),
    });
    assert.equal(buyRes.status, 200);
    assert.equal((await buyRes.json()).purchased, true);

    const polRes = await fetch(`${base}/api/ia/governance/policies`, {
      method: 'POST',
      headers: { ...signedHeaders(), 'Content-Type': 'application/json' },
      body: JSON.stringify({ character_id: 'char-1', zone_id: 'ironhaven', policy_type: 'set_tax_rate', payload: { tax_rate: 0.08 } }),
    });
    assert.equal(polRes.status, 201);
    assert.equal((await polRes.json()).status, 'enacted');

    const auditRes = await fetch(`${base}/api/ia/audit/events?limit=10`, { headers: signedHeaders() });
    assert.equal(auditRes.status, 200);
    assert.equal((await auditRes.json()).events[0].id, 'aud-1');

    // Browser OAuth2 PKCE signed session cookie works on /api/ia/*
    const login = await fetch(`${base}/auth/login`, { redirect: 'manual' });
    const stateCookie = cookieValue(login, 'ia_oauth_state');
    const state = stateCookie.slice('ia_oauth_state='.length);
    const cb = await fetch(`${base}/auth/callback?code=good&state=${encodeURIComponent(state)}&iss=https://discord.com`, {
      redirect: 'manual',
      headers: { Cookie: stateCookie },
    });
    const sessCookie = cookieValue(cb, 'ia_session');
    assert.ok(sessCookie);

    const browserRegions = await fetch(`${base}/api/ia/world/regions`, { headers: { Cookie: sessCookie } });
    assert.equal(browserRegions.status, 200);
    assert.equal((await fetch(`${base}/api/ia/world/regions`, { headers: { Cookie: `${sessCookie}bad` } })).status, 401);

    // Raw mountIaPanel without gateway config fails closed with 503 on both JSON and SSE routes
    const rawApp = await createApp(
      { port: 0, application_id: APP, public_key: PUBLIC, group_root: tempRoot, servers: [SERVER], profile_origin: null },
      { decodeDmi: mockDecodeDmi, ingameRender: 'export {};' },
    );
    mountIaPanel(rawApp, { gatewayUrl: '', gatewaySecret: '' });
    const rawBase = await listenServer(rawApp.server);
    try {
      assert.equal((await fetch(`${rawBase}/api/ia/contracts`, { headers: signedHeaders() })).status, 503);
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
    assert.match(collected, /iron_sword:folded/);
    // Secret scrubbing + no leaked Gateway secret or JWT in SSE stream
    assert.doesNotMatch(collected, /must-be-scrubbed/);
    assert.doesNotMatch(collected, new RegExp(GATEWAY_SECRET));
    assert.doesNotMatch(collected, /gw-jwt-/);

    // Gateway received Bearer JWT and stripped browser `?token=` query param
    const streamReq = gatewayRequests.find(r => r.pathname === '/api/v1/events/stream');
    assert.ok(streamReq);
    assert.match(streamReq.headers.authorization, /^Bearer gw-jwt-/);
    assert.doesNotMatch(streamReq.search, /ignored-browser-token/);

    // Abort browser stream -> upstream Gateway SSE request must close cleanly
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
// 4. Unmodified core/tools/discord_activity/server.mjs `hotel_module` integration (+ SSE)
// ---------------------------------------------------------------------------

test('unmodified core server.mjs loads ia_panel.mjs via hotel_module + public_dirs including /api/hotel/ia/stream', async () => {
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
    assert.equal((await fetch(`${base}/hotel/`)).status, 200);
    assert.equal((await fetch(`${base}/ia_panel.js`)).status, 200);
    assert.equal((await fetch(`${base}/ia_panel.css`)).status, 200);

    // Unauthenticated -> 401 from core server.mjs
    assert.equal((await fetch(`${base}/api/hotel/ia/contracts`)).status, 401);
    assert.equal((await fetch(`${base}/api/hotel/ia/stream`)).status, 401);

    // Authenticated JSON & SSE via Hotel adapter
    const res = await fetch(`${base}/api/hotel/ia/contracts`, { headers: signedHeaders() });
    assert.equal(res.status, 200);
    assert.equal((await res.json()).contracts[0].id, 'ctr-001');

    const sseRes = await fetch(`${base}/api/hotel/ia/stream?topics=world`, { headers: signedHeaders() });
    assert.equal(sseRes.status, 200);
    assert.match(sseRes.headers.get('content-type') ?? '', /^text\/event-stream/i);
    const sseText = await sseRes.text();
    assert.match(sseText, /event: contract\.progress/);
    assert.doesNotMatch(sseText, /must-be-scrubbed/);

    // Verify IaPanelHotel direct fail-closed guard
    const directHotel = new IaPanelHotel(null, null, 'ironhaven', null, { gatewayUrl: '', gatewaySecret: '' });
    const [hStatus, hBody] = await directHotel.answer(ADA, 'GET', new URL('http://localhost/api/hotel/ia/stream'));
    assert.equal(hStatus, 503);
    assert.equal(hBody.error, 'gateway_unconfigured');

    // Verify discord-activity.example.json passes core's checkConfig()
    const exampleRaw = JSON.parse(await readFile(path.join(HERE, 'discord-activity.example.json'), 'utf8'));
    const checked = checkConfig(exampleRaw);
    assert.equal(checked.default_game_id, 'in-absentia');
    assert.equal(checked.hotel, 'ironhaven');
  } finally {
    await closeApp(app);
    await rm(path.join(tempRoot, 'ia-gateway.json'), { force: true });
  }
});

// ---------------------------------------------------------------------------
// 5. Static CSP compliance & 7-tab drawer audit on public/ and hotel/
// ---------------------------------------------------------------------------

test('public/ and hotel/ assets strictly comply with Discord Activity CSP and include all 7 tabs + SSE feed', async () => {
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
  assert.match(panelJs, /new EventSource\(/, 'expected EventSource live SSE client');
});

// ---------------------------------------------------------------------------
// 6. Pure client-side helper unit tests
// ---------------------------------------------------------------------------

test('pure client-side ETA, failure risk, material, SSE parser, and rune stability helpers work accurately', () => {
  assert.equal(formatDuration(0), '0s');
  assert.equal(formatDuration(45), '45s');
  assert.equal(formatDuration(125), '2m 5s');
  assert.equal(formatDuration(3665), '1h 1m');

  const contract = {
    id: 'c1',
    status: 'ACTIVE',
    effort: { required: 100, invested: 40, drain_rate: 1.0 },
    contributors: [
      { character_id: 'a', status: 'ACTIVE', current_efficiency: 1.5 },
      { character_id: 'b', status: 'ACTIVE', current_efficiency: 0.5 },
    ],
  };
  const proj = projectContractEta(contract, 10_000, 0);
  assert.equal(proj.projectedInvested, 60);
  assert.equal(proj.percent, 60);
  assert.equal(proj.etaSeconds, 20);
  assert.equal(proj.etaLabel, '~20s (est.)');

  assert.equal(estimateFailureRisk(45, 40).warning, null);
  assert.equal(estimateFailureRisk(10, 40).severity, 'high');

  const mats = checkMaterialAvailability(
    { iron_ingot: 5, flux: 1 },
    [{ item_type: 'iron_ingot', quantity: 3 }, { item_type: 'iron_ingot', quantity: 10, reserved_by: 'other' }],
    [{ item_type: 'iron_ingot', quantity: 2 }, { item_type: 'flux', quantity: 1 }],
  );
  assert.equal(mats.allAvailable, true);

  const parsedEvt = parseSseEventPayload('raid.warning', JSON.stringify({
    topic: 'zone:ironhaven',
    event: 'raid.warning',
    payload: { summary: 'Demonspawn horde spotted near north wall!' },
    timestamp: '2026-12-27T02:15:00Z',
  }));
  assert.equal(parsedEvt.event, 'raid.warning');
  assert.equal(parsedEvt.topic, 'zone:ironhaven');
  assert.match(parsedEvt.summary, /Demonspawn horde/);

  assert.equal(evaluateRuneInstability(35, 100).overAllocated, false);
  assert.equal(evaluateRuneInstability(120, 100).overAllocated, true);
});
