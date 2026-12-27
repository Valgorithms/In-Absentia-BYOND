/**
 * Standalone Node 24 built-in test suite for `activity-plugin/` (`ia_panel.mjs`,
 * `public/ia_panel.js`, `public/ia_panel.css`, `public/index.html`, `hotel/index.html`,
 * and `discord-activity.example.json`).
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
  formatDuration,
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
// Mock ReactPHP Gateway HTTP server
// ---------------------------------------------------------------------------

let gatewayServer;
let gatewayUrl;
let gatewayRequests = [];
let tokenCounter = 0;
let expireNextBearer = false;
let tempRoot;

before(async () => {
  tempRoot = await mkdtemp(path.join(os.tmpdir(), 'ia-activity-plugin-'));
  await mkdir(path.join(tempRoot, 'ironhaven'), { recursive: true });
  await writeFile(path.join(tempRoot, 'discordplay-token.txt'), `${'a'.repeat(48)}\n`);

  gatewayServer = http.createServer(async (req, res) => {
    const url = new URL(req.url, 'http://127.0.0.1');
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
      const buf = Buffer.from(JSON.stringify({ server_time: '2026-12-27T01:45:00Z', ...payload }), 'utf8');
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
      return reply(200, { zone_id: 'ironhaven', mana_charge: 74, mana_capacity: 100, miasma_pressure: 12, resurrection_stability: 0.74 });
    }
    if (req.method === 'POST' && url.pathname === '/api/v1/governance/elections/elec-1/vote') {
      return reply(200, { election_id: 'elec-1', recorded: true, candidate_id: jsonBody?.candidate_id });
    }
    if (req.method === 'DELETE' && url.pathname === '/api/v1/characters/char-1') {
      return reply(200, { id: 'char-1', status: 'retired', skillpoints_awarded: 14 });
    }

    return reply(404, { error: 'not_found' });
  });

  gatewayUrl = await listenServer(gatewayServer);
});

beforeEach(() => {
  gatewayRequests = [];
  tokenCounter = 0;
  expireNextBearer = false;
});

after(async () => {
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

test('enforces strict route allowlist and blocks auth, internal, and traversal paths', () => {
  assert.ok(matchAllowedRoute('GET', '/contracts'));
  assert.ok(matchAllowedRoute('POST', '/contracts'));
  assert.ok(matchAllowedRoute('PATCH', '/contracts/ctr-1'));
  assert.ok(matchAllowedRoute('DELETE', '/contracts/ctr-1'));
  assert.ok(matchAllowedRoute('POST', '/contracts/ctr-1/trial'));
  assert.ok(matchAllowedRoute('GET', '/world/zones/ironhaven/chalice'));
  assert.ok(matchAllowedRoute('POST', '/governance/elections/elec-1/vote'));
  assert.ok(matchAllowedRoute('DELETE', '/characters/char-1'));

  assert.deepEqual(matchAllowedRoute('POST', '/auth/discord-exchange'), { blocked: true });
  assert.deepEqual(matchAllowedRoute('POST', '/auth/api-keys'), { blocked: true });
  assert.deepEqual(matchAllowedRoute('POST', '/internal/world-events'), { blocked: true });

  assert.equal(matchAllowedRoute('GET', '/../internal/world-events'), null);
  assert.equal(matchAllowedRoute('GET', '/contracts/%2e%2e/auth/login'), null);
  assert.equal(matchAllowedRoute('GET', '/contracts\\evil'), null);
  assert.equal(matchAllowedRoute('GET', '//contracts'), null);

  const wrongMethod = matchAllowedRoute('DELETE', '/account/skillpoints');
  assert.equal(wrongMethod.methodNotAllowed, true);
});

// ---------------------------------------------------------------------------
// 2. Integration with core/tools/discord_activity/server.mjs (mountIaPanel & /api/ia/*)
// ---------------------------------------------------------------------------

test('mountIaPanel integrates with createApp(), enforces auth fail-closed, and proxies to mocked Gateway', async () => {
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
    // Static assets are served and index.html includes external ia_panel assets (CSP-safe)
    const homeRes = await fetch(`${base}/`);
    assert.equal(homeRes.status, 200);
    const homeHtml = await homeRes.text();
    assert.match(homeHtml, /<link rel="stylesheet" href="\/ia_panel\.css">/);
    assert.match(homeHtml, /<script type="module" src="\/ia_panel\.js"><\/script>/);

    const jsRes = await fetch(`${base}/ia_panel.js`);
    assert.equal(jsRes.status, 200);
    assert.match(jsRes.headers.get('content-type') ?? '', /javascript/);

    const cssRes = await fetch(`${base}/ia_panel.css`);
    assert.equal(cssRes.status, 200);
    assert.match(cssRes.headers.get('content-type') ?? '', /text\/css/);

    // Auth fail-closed: unauthenticated -> 401
    const unauth = await fetch(`${base}/api/ia/account/skillpoints`);
    assert.equal(unauth.status, 401);
    assert.equal((await unauth.json()).error, 'signed_out');
    assert.equal(gatewayRequests.length, 0);

    // Forged Ed25519 signature -> 401
    const forged = await fetch(`${base}/api/ia/account/skillpoints`, { headers: signedHeaders({}, wrongKeys.privateKey) });
    assert.equal(forged.status, 401);
    assert.equal(gatewayRequests.length, 0);

    // Uninvited Discord guild/user -> 403
    const uninvited = await fetch(`${base}/api/ia/account/skillpoints`, {
      headers: signedHeaders({ user_id: TOM, guild_id: OTHER_SERVER }),
    });
    assert.equal(uninvited.status, 403);
    assert.equal((await uninvited.json()).error, 'not_invited');
    assert.equal(gatewayRequests.length, 0);

    // Blocked auth/internal routes -> 403
    const blockedAuth = await fetch(`${base}/api/ia/auth/discord-exchange`, {
      method: 'POST',
      headers: { ...signedHeaders(), 'Content-Type': 'application/json' },
      body: JSON.stringify({ discord_id: TOM }),
    });
    assert.equal(blockedAuth.status, 403);
    assert.equal((await blockedAuth.json()).error, 'forbidden_route');

    // Valid Discord Proxy request exchanges identity once, caches JWT, strips inbound secrets, never leaks secret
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
    const spJson = JSON.parse(spText);
    assert.equal(spJson.banked, 25);
    assert.equal(spJson.gateway_secret, undefined);

    // Verify Gateway saw server-side secret on exchange and Bearer JWT (not browser header) on resource call
    assert.equal(gatewayRequests.length, 2);
    assert.equal(gatewayRequests[0].pathname, '/api/v1/auth/discord-exchange');
    assert.equal(gatewayRequests[0].headers['x-gateway-secret'], GATEWAY_SECRET);
    assert.deepEqual(gatewayRequests[0].body, { discord_id: ADA });
    assert.equal(gatewayRequests[1].pathname, '/api/v1/account/skillpoints');
    assert.equal(gatewayRequests[1].headers.authorization, `Bearer gw-jwt-${ADA}-1`);
    assert.equal(gatewayRequests[1].headers['x-gateway-secret'], undefined);

    // Second call reuses cached JWT without another discord-exchange
    const openContractsRes = await fetch(`${base}/api/ia/contracts?contribution_mode=OPEN&status=ACTIVE`, {
      headers: signedHeaders(),
    });
    assert.equal(openContractsRes.status, 200);
    const openJson = await openContractsRes.json();
    assert.equal(openJson.contracts[0].id, 'ctr-001');
    assert.equal(gatewayRequests.length, 3);
    assert.equal(gatewayRequests[2].search, '?contribution_mode=OPEN&status=ACTIVE');

    // Upstream 401 triggers automatic single re-exchange and succeeds transparently
    expireNextBearer = true;
    const pauseRes = await fetch(`${base}/api/ia/contracts/ctr-001`, {
      method: 'PATCH',
      headers: { ...signedHeaders(), 'Content-Type': 'application/json' },
      body: JSON.stringify({ action: 'pause' }),
    });
    assert.equal(pauseRes.status, 200);
    assert.equal((await pauseRes.json()).status, 'PAUSED');
    assert.equal(tokenCounter, 2);

    // Experimental trial, Chalice, Election vote, and Voluntary Retirement forwarding
    const trialRes = await fetch(`${base}/api/ia/contracts/ctr-exp/trial`, {
      method: 'POST',
      headers: { ...signedHeaders(), 'Content-Type': 'application/json' },
      body: JSON.stringify({ character_id: 'char-1', parameters: { temperature: 'white_hot', technique: 'fold_weld' } }),
    });
    assert.equal(trialRes.status, 200);
    assert.equal((await trialRes.json()).trial_id, 'trial-1');

    const chaliceRes = await fetch(`${base}/api/ia/world/zones/ironhaven/chalice`, { headers: signedHeaders() });
    assert.equal(chaliceRes.status, 200);
    assert.equal((await chaliceRes.json()).mana_charge, 74);

    const voteRes = await fetch(`${base}/api/ia/governance/elections/elec-1/vote`, {
      method: 'POST',
      headers: { ...signedHeaders(), 'Content-Type': 'application/json' },
      body: JSON.stringify({ character_id: 'char-1', candidate_id: 'char-2' }),
    });
    assert.equal(voteRes.status, 200);
    assert.equal((await voteRes.json()).recorded, true);

    const retireRes = await fetch(`${base}/api/ia/characters/char-1`, {
      method: 'DELETE',
      headers: signedHeaders(),
    });
    assert.equal(retireRes.status, 200);
    assert.equal((await retireRes.json()).status, 'retired');

    // Browser OAuth2 PKCE signed session cookie works seamlessly on /api/ia/*
    const login = await fetch(`${base}/auth/login`, { redirect: 'manual' });
    const stateCookie = cookieValue(login, 'ia_oauth_state');
    assert.ok(stateCookie);
    const state = stateCookie.slice('ia_oauth_state='.length);
    const cb = await fetch(`${base}/auth/callback?code=good&state=${encodeURIComponent(state)}&iss=https://discord.com`, {
      redirect: 'manual',
      headers: { Cookie: stateCookie },
    });
    assert.equal(cb.status, 302);
    const sessCookie = cookieValue(cb, 'ia_session');
    assert.ok(sessCookie);

    const browserChalice = await fetch(`${base}/api/ia/world/zones/ironhaven/chalice`, {
      headers: { Cookie: sessCookie },
    });
    assert.equal(browserChalice.status, 200);
    assert.equal((await browserChalice.json()).zone_id, 'ironhaven');

    // Tampered session cookie fails closed with 401
    const badCookie = await fetch(`${base}/api/ia/world/zones/ironhaven/chalice`, {
      headers: { Cookie: `${sessCookie}tampered` },
    });
    assert.equal(badCookie.status, 401);
    // Also verify mountIaPanel() directly on a raw createApp() fails closed when gateway config is missing
    const rawApp = await createApp(
      { port: 0, application_id: APP, public_key: PUBLIC, group_root: tempRoot, servers: [SERVER], profile_origin: null },
      { decodeDmi: mockDecodeDmi, ingameRender: 'export {};' },
    );
    mountIaPanel(rawApp, { gatewayUrl: '', gatewaySecret: '' });
    const rawBase = await listenServer(rawApp.server);
    try {
      const failClosed = await fetch(`${rawBase}/api/ia/contracts`, { headers: signedHeaders() });
      assert.equal(failClosed.status, 503);
      assert.equal((await failClosed.json()).error, 'gateway_unconfigured');
      const statusOk = await fetch(`${rawBase}/api/ia/status`, { headers: signedHeaders() });
      assert.equal(statusOk.status, 200);
      assert.equal((await statusOk.json()).configured, false);
    } finally {
      await closeApp(rawApp);
    }

    // Verify IaPanelHotel constructor works directly and fails closed without config
    const directHotel = new IaPanelHotel(null, null, 'ironhaven', null, { gatewayUrl: '', gatewaySecret: '' });
    const [hStatus, hBody] = await directHotel.answer(ADA, 'GET', new URL('http://localhost/api/hotel/ia/contracts'));
    assert.equal(hStatus, 503);
    assert.equal(hBody.error, 'gateway_unconfigured');
  } finally {
    await closeApp(app);
  }
});

// ---------------------------------------------------------------------------
// 3. Unmodified core/tools/discord_activity/server.mjs `hotel_module` integration
// ---------------------------------------------------------------------------

test('unmodified core server.mjs loads ia_panel.mjs via hotel_module + public_dirs and enforces auth', async () => {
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

    // Authenticated -> forwarded via IaPanelHotel -> mocked Gateway
    const res = await fetch(`${base}/api/hotel/ia/contracts`, { headers: signedHeaders() });
    assert.equal(res.status, 200);
    const body = await res.json();
    assert.equal(body.contracts[0].id, 'ctr-001');

    // Also verify discord-activity.example.json passes core's checkConfig() cleanly
    const exampleRaw = JSON.parse(await readFile(path.join(HERE, 'discord-activity.example.json'), 'utf8'));
    const checked = checkConfig(exampleRaw);
    assert.equal(checked.default_game_id, 'in-absentia');
    assert.ok(checked.games['in-absentia']);
    assert.equal(checked.hotel, 'ironhaven');
    assert.equal(checked.hotel_module, './activity-plugin/ia_panel.mjs');
    assert.deepEqual(checked.public_dirs, ['./activity-plugin/public']);
  } finally {
    await closeApp(app);
    await rm(path.join(tempRoot, 'ia-gateway.json'), { force: true });
  }
});

// ---------------------------------------------------------------------------
// 4. Static CSP compliance audit on public/ and hotel/
// ---------------------------------------------------------------------------

test('public/ and hotel/ assets strictly comply with Discord Activity CSP (zero inline scripts or on... handlers)', async () => {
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
        // Every <script> tag MUST have a src= attribute and empty body (no inline script code)
        const scriptRe = /<script\b([^>]*)>([\s\S]*?)<\/script>/gi;
        for (const match of text.matchAll(scriptRe)) {
          assert.match(match[1], /\bsrc=["']\/[^"']+["']/i, `${name}: <script> must load an external file`);
          assert.equal(match[2].trim(), '', `${name}: inline <script> body is forbidden by CSP`);
        }
        // Zero inline on...= event attributes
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
});

// ---------------------------------------------------------------------------
// 5. Client-side helper unit tests (cosmetic ETA, failure risk, materials)
// ---------------------------------------------------------------------------

test('pure client-side ETA projection, failure risk, and material availability helpers work accurately', () => {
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
  // Combined rate = 1.0 * (1.5 + 0.5) = 2.0 effort/s; after 10s -> 60 invested, 40 remaining -> 20s ETA
  const proj = projectContractEta(contract, 10_000, 0);
  assert.equal(proj.projectedInvested, 60);
  assert.equal(proj.percent, 60);
  assert.equal(proj.etaSeconds, 20);
  assert.equal(proj.etaLabel, '~20s (est.)');

  const paused = projectContractEta({ status: 'PAUSED', pause_reason: 'STAMINA_DEPLETED', effort: { required: 100, invested: 40, drain_rate: 1 } }, 50_000, 0);
  assert.equal(paused.projectedInvested, 40);
  assert.equal(paused.etaSeconds, null);
  assert.match(paused.etaLabel, /STAMINA_DEPLETED/);

  const lowRisk = estimateFailureRisk(45, 40);
  assert.equal(lowRisk.warning, null);
  const highRisk = estimateFailureRisk(10, 40);
  assert.equal(highRisk.severity, 'high');
  assert.ok(highRisk.riskPercent >= 40);
  assert.match(highRisk.warning, /failure risk/);

  const mats = checkMaterialAvailability(
    { iron_ingot: 5, flux: 1 },
    [{ item_type: 'iron_ingot', quantity: 3 }, { item_type: 'iron_ingot', quantity: 10, reserved_by: 'other' }],
    [{ item_type: 'iron_ingot', quantity: 2 }, { item_type: 'flux', quantity: 1 }],
  );
  assert.equal(mats.allAvailable, true);
  assert.deepEqual(mats.entries, [
    { itemId: 'iron_ingot', need: 5, have: 5, ok: true },
    { itemId: 'flux', need: 1, have: 1, ok: true },
  ]);
});
