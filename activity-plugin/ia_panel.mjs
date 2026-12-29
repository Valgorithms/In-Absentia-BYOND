/**
 * In Absentia Discord Activity Plugin (`ia_panel.mjs`).
 *
 * Extends `core/tools/discord_activity/server.mjs` with zero edits to `core/`.
 *
 * Supported integration modes:
 * 1. Native `hotel_module` hook in unmodified `core/tools/discord_activity/server.mjs`:
 *    Configure `"hotel": "ironhaven"`, `"hotel_module": "./activity-plugin/ia_panel.mjs"`,
 *    `"hotel_dir": "./activity-plugin/hotel"`, and `"public_dirs": ["./activity-plugin/public"]`.
 *    `server.mjs` verifies Discord Proxy Ed25519 signatures and browser OAuth2 PKCE sessions
 *    plus `servers`/`players`/`everyone` allowlists, then invokes `Hotel.answer(user, ...)`
 *    on `/api/hotel/ia/*`.
 * 2. Direct `/api/ia/*` mounting via `mountIaPanel(app, options)` or CLI launcher
 *    `node activity-plugin/ia_panel.mjs --config <file>`, reusing `server.mjs`'s exact
 *    `createApp()`, `signedUser()`, and browser session verification.
 *
 * Security invariants:
 * - Fail-closed if unauthenticated, uninvited, or gateway URL/secret is missing or invalid.
 * - Loopback-only Gateway URLs by default (`127.0.0.1`, `localhost`, `[::1]`) to prevent SSRF.
 * - Never exposes `gateway_secret` or Gateway JWT tokens to the browser.
 * - Strictly allowlists player-facing `/api/v1/*` proxy routes (never proxies `/api/v1/auth/*`,
 *   `/api/v1/world/raids/trigger`, `/api/v1/governance/elections/{id}/close`, or `/internal/*`).
 * - Authenticated SSE proxy (`/api/ia/stream`, `/api/hotel/ia/stream`) forwarding Gateway
 *   `GET /api/v1/events/stream` with zero secrets exposed and immediate upstream abort on
 *   browser disconnect.
 */
import { readFileSync } from 'node:fs';
import { readFile } from 'node:fs/promises';
import http from 'node:http';
import https from 'node:https';
import path from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';
import {
  cookieOf,
  createApp,
  DEFAULT_GAME_NAME,
  parseCliArgs,
  publicKey,
  signedUser,
} from '../core/tools/discord_activity/server.mjs';

const HERE = path.dirname(fileURLToPath(import.meta.url));
const PUBLIC_DIR = path.join(HERE, 'public');
const DISCORD_ID_RE = /^[1-9]\d{16,19}$/;
const SAFE_SEGMENT = '[A-Za-z0-9_.:-]{1,128}';
const GAMEDATA_CATALOGS = '(?:materials|recipes|research-materials|buildings|species|consumables|runes|raids|governance|regions|ruins|great-works|great_works)';
const MAX_REQUEST_BODY = 64 * 1024;
const MAX_RESPONSE_BODY = 2 * 1024 * 1024;
const DEFAULT_TIMEOUT_MS = 10000;
const DEFAULT_TOKEN_TTL_MS = 5 * 60 * 1000;
const DEFAULT_HOTEL_SSE_HOLD_MS = 1500;
const LOOPBACK_HOSTS = new Set(['127.0.0.1', 'localhost', '::1', '[::1]']);

const STRIP_UPSTREAM_HEADERS = new Set([
  'authorization',
  'cookie',
  'x-gateway-secret',
  'x-api-key',
  'x-webhook-token',
  'x-webhook-signature',
]);

/**
 * Strictly allowlisted player-facing routes mapped from `/api/ia/<path>` (or `/api/hotel/ia/<path>`)
 * to the ReactPHP Gateway `/api/v1/<path>`.
 *
 * Auth routes (`/auth/*`), internal webhooks (`/internal/*`), admin raid triggers
 * (`/world/raids/trigger`), and admin election closures (`/governance/elections/{id}/close`)
 * are intentionally excluded.
 */
const ALLOWED_ROUTES = [
  // Health & Gamedata catalogs (12 catalogs; secret entries redacted server-side)
  { methods: ['GET'], pattern: /^\/health$/ },
  { methods: ['GET'], pattern: new RegExp(`^/gamedata/${GAMEDATA_CATALOGS}$`) },

  // Account & Legacy (Phase 1 + Wave C Soul Echoes)
  { methods: ['GET'], pattern: /^\/account$/ },
  { methods: ['GET'], pattern: /^\/account\/skillpoints$/ },
  { methods: ['GET'], pattern: /^\/account\/knowledge-library$/ },
  { methods: ['GET'], pattern: /^\/account\/characters$/ },
  { methods: ['GET'], pattern: /^\/account\/soul-echoes$/ },

  // Characters (Phase 1-6 + Waves A-C: standing-orders, equip, transmogrify)
  { methods: ['GET', 'POST'], pattern: /^\/characters$/ },
  { methods: ['GET', 'DELETE'], pattern: new RegExp(`^/characters/${SAFE_SEGMENT}$`) },
  {
    methods: ['GET'],
    pattern: new RegExp(
      `^/characters/${SAFE_SEGMENT}/(?:stats|expertise|knowledge|inventory|contracts|wallet|research-journal|research-discoveries|discoveries)$`,
    ),
  },
  {
    methods: ['GET'],
    pattern: new RegExp(`^/characters/${SAFE_SEGMENT}/research-journal/${SAFE_SEGMENT}$`),
  },
  {
    methods: ['GET', 'PUT'],
    pattern: new RegExp(`^/characters/${SAFE_SEGMENT}/standing-orders$`),
  },
  {
    methods: ['POST'],
    pattern: new RegExp(`^/characters/${SAFE_SEGMENT}/(?:consume|transfer|equip|transmogrify)$`),
  },

  // Contracts (Phase 1-6 + Wave C: excavate)
  { methods: ['GET', 'POST'], pattern: /^\/contracts$/ },
  { methods: ['POST'], pattern: /^\/contracts\/(?:artifice|teach|reclaim|excavate)$/ },
  { methods: ['GET', 'PATCH', 'DELETE'], pattern: new RegExp(`^/contracts/${SAFE_SEGMENT}$`) },
  {
    methods: ['GET'],
    pattern: new RegExp(`^/contracts/${SAFE_SEGMENT}/(?:contributions|trials)$`),
  },
  {
    methods: ['POST', 'DELETE'],
    pattern: new RegExp(`^/contracts/${SAFE_SEGMENT}/contribute$`),
  },
  {
    methods: ['DELETE'],
    pattern: new RegExp(`^/contracts/${SAFE_SEGMENT}/withdraw$`),
  },
  {
    methods: ['POST'],
    pattern: new RegExp(`^/contracts/${SAFE_SEGMENT}/(?:approve|invite)/${SAFE_SEGMENT}$`),
  },
  {
    methods: ['POST'],
    pattern: new RegExp(`^/contracts/${SAFE_SEGMENT}/trial$`),
  },

  // Knowledge & Research
  { methods: ['GET'], pattern: /^\/knowledge$/ },
  { methods: ['GET'], pattern: new RegExp(`^/knowledge/${SAFE_SEGMENT}$`) },
  { methods: ['GET'], pattern: new RegExp(`^/knowledge/${SAFE_SEGMENT}/research-paths$`) },

  // World, Chalice, Mana, Treasury, Raids, Regions, Armory, Ruins, Anomalies, Great Works, Rings, Heirlooms, Chronicle
  { methods: ['GET'], pattern: /^\/world\/(?:time|zones|events|raids|regions|great-works|heirlooms|chronicle)$/ },
  { methods: ['GET'], pattern: /^\/world\/chronicle\.md$/, responseFormat: 'markdown' },
  { methods: ['GET', 'POST'], pattern: /^\/world\/frontier-rings$/ },
  { methods: ['GET'], pattern: /^\/world\/raids\/next$/ },
  { methods: ['GET'], pattern: new RegExp(`^/world/zones/${SAFE_SEGMENT}$`) },
  {
    methods: ['GET'],
    pattern: new RegExp(`^/world/zones/${SAFE_SEGMENT}/(?:buildings|stockpile|mana|chalice|treasury|ruins|anomalies)$`),
  },
  {
    methods: ['GET', 'POST'],
    pattern: new RegExp(`^/world/zones/${SAFE_SEGMENT}/armory$`),
  },
  {
    methods: ['POST'],
    pattern: new RegExp(`^/world/great-works/${SAFE_SEGMENT}/(?:fund|contribute)$`),
  },

  // Economy, Market & Commission Buy Orders (Wave B)
  { methods: ['GET', 'POST'], pattern: /^\/market\/listings$/ },
  { methods: ['POST'], pattern: /^\/market\/buy$/ },
  { methods: ['GET'], pattern: /^\/market\/history$/ },
  { methods: ['GET', 'POST'], pattern: /^\/market\/commissions$/ },
  { methods: ['POST'], pattern: new RegExp(`^/market/commissions/${SAFE_SEGMENT}/fulfill$`) },
  { methods: ['POST'], pattern: /^\/transfers$/ },
  { methods: ['GET'], pattern: /^\/economy\/stats$/ },

  // Governance, Elections, Bounties & Policies (Wave A)
  { methods: ['GET'], pattern: /^\/governance\/(?:offices|elections)$/ },
  { methods: ['GET', 'POST'], pattern: /^\/governance\/policies$/ },
  { methods: ['GET', 'POST'], pattern: /^\/governance\/bounties$/ },
  { methods: ['POST'], pattern: new RegExp(`^/governance/bounties/${SAFE_SEGMENT}/claim$`) },
  { methods: ['POST'], pattern: new RegExp(`^/governance/elections/${SAFE_SEGMENT}/(?:vote|nominate)$`) },

  // Audit Log
  { methods: ['GET'], pattern: /^\/audit\/events$/ },
];

const BLOCKED_ADMIN_ROUTE_RE = new RegExp(`^/governance/elections/${SAFE_SEGMENT}/close$`);

/**
 * Validates gateway URL and secret. Returns `{ configured: true, gatewayUrl, gatewaySecret }`
 * or `{ configured: false, reason }` — always fails closed on missing or unsafe config.
 */
export function validateGatewayConfig(raw = {}) {
  const urlRaw = typeof raw.gatewayUrl === 'string'
    ? raw.gatewayUrl.trim()
    : (typeof raw.ia_gateway_url === 'string' ? raw.ia_gateway_url.trim() : '');

  let secret = typeof raw.gatewaySecret === 'string'
    ? raw.gatewaySecret.trim()
    : (typeof raw.ia_gateway_secret === 'string' ? raw.ia_gateway_secret.trim() : '');

  if (!secret) {
    const secretFile = typeof raw.gatewaySecretFile === 'string'
      ? raw.gatewaySecretFile.trim()
      : (typeof raw.ia_gateway_secret_file === 'string' ? raw.ia_gateway_secret_file.trim() : '');
    if (secretFile && !secretFile.includes('\0')) {
      try {
        secret = readFileSync(path.resolve(secretFile), 'utf8').trim();
      } catch {
        return { configured: false, reason: 'Gateway secret file could not be read.' };
      }
    }
  }

  if (!urlRaw) {
    return { configured: false, reason: 'In Absentia gateway URL is not configured.' };
  }

  let parsed;
  try {
    parsed = new URL(urlRaw);
  } catch {
    return { configured: false, reason: 'In Absentia gateway URL is invalid.' };
  }

  if (!['http:', 'https:'].includes(parsed.protocol)) {
    return { configured: false, reason: 'In Absentia gateway URL must use http or https.' };
  }
  if (parsed.username || parsed.password || parsed.search || parsed.hash) {
    return { configured: false, reason: 'In Absentia gateway URL must not include credentials, query, or hash.' };
  }

  const allowRemote = raw.allowRemoteGateway === true;
  if (!allowRemote && !LOOPBACK_HOSTS.has(parsed.hostname.toLowerCase())) {
    return { configured: false, reason: 'In Absentia gateway URL must target a loopback host.' };
  }

  if (!secret || secret.length < 8) {
    return { configured: false, reason: 'In Absentia gateway secret is not configured.' };
  }

  const basePath = parsed.pathname.replace(/\/+$/, '');
  return {
    configured: true,
    gatewayUrl: `${parsed.origin}${basePath}`,
    gatewaySecret: secret,
  };
}

/**
 * Loads gateway configuration from explicit options, config fields, env vars, or an optional
 * `ia-gateway.json` file in `groupRoot`.
 */
export function resolveGatewayConfig(options = {}, groupRoot = null) {
  let fileCfg = {};
  if (groupRoot) {
    try {
      const text = readFileSync(path.join(groupRoot, 'ia-gateway.json'), 'utf8').replace(/^\ufeff/, '');
      const parsed = JSON.parse(text);
      if (parsed && typeof parsed === 'object' && !Array.isArray(parsed)) fileCfg = parsed;
    } catch {
      // Optional file absent; fall through to options/env.
    }
  }

  return validateGatewayConfig({
    gatewayUrl: options.gatewayUrl ?? options.ia_gateway_url ?? fileCfg.gateway_url ?? fileCfg.ia_gateway_url ?? process.env.IA_GATEWAY_URL ?? '',
    gatewaySecret: options.gatewaySecret ?? options.ia_gateway_secret ?? fileCfg.gateway_secret ?? fileCfg.ia_gateway_secret ?? process.env.IA_GATEWAY_SECRET ?? '',
    gatewaySecretFile: options.gatewaySecretFile ?? options.ia_gateway_secret_file ?? fileCfg.gateway_secret_file ?? fileCfg.ia_gateway_secret_file ?? process.env.IA_GATEWAY_SECRET_FILE ?? '',
    allowRemoteGateway: options.allowRemoteGateway === true,
  });
}

/**
 * Validates and normalizes a sub-path under `/api/ia` or `/api/hotel/ia`.
 * Rejects path traversal, null bytes, backslashes, admin-only endpoints, and non-allowlisted paths.
 */
export function matchAllowedRoute(method, subPath) {
  if (typeof method !== 'string' || typeof subPath !== 'string') return null;
  if (!subPath.startsWith('/') || subPath.includes('\0') || subPath.includes('\\') || subPath.includes('//')) {
    return null;
  }

  const segments = subPath.slice(1).split('/');
  for (const rawSegment of segments) {
    let decoded;
    try {
      decoded = decodeURIComponent(rawSegment);
    } catch {
      return null;
    }
    if (!decoded || decoded === '.' || decoded === '..' || decoded.includes('/') || decoded.includes('\\') || /[\u0000-\u001f]/.test(decoded)) {
      return null;
    }
  }

  const upper = method.toUpperCase();
  if (
    subPath === '/auth'
    || subPath.startsWith('/auth/')
    || subPath === '/internal'
    || subPath.startsWith('/internal/')
    || subPath === '/world/raids/trigger'
    || BLOCKED_ADMIN_ROUTE_RE.test(subPath)
  ) {
    return { blocked: true };
  }

  const allowedMethods = new Set();
  for (const rule of ALLOWED_ROUTES) {
    if (rule.pattern.test(subPath)) {
      if (rule.methods.includes(upper)) {
        return { method: upper, subPath, responseFormat: rule.responseFormat ?? 'json' };
      }
      for (const m of rule.methods) allowedMethods.add(m);
    }
  }

  if (allowedMethods.size > 0) {
    return { methodNotAllowed: true, allowed: [...allowedMethods] };
  }

  return null;
}

/**
 * Removes any secret/token fields from objects before sending to the browser.
 */
function sanitizeUpstreamPayload(value) {
  if (!value || typeof value !== 'object') return value;
  if (Array.isArray(value)) return value.map(sanitizeUpstreamPayload);
  const out = {};
  for (const [k, v] of Object.entries(value)) {
    const lower = k.toLowerCase();
    if (lower === 'gateway_secret' || lower === 'x-gateway-secret' || lower === 'access_token' || lower === 'jwt') {
      continue;
    }
    out[k] = sanitizeUpstreamPayload(v);
  }
  return out;
}

/**
 * Sanitizes a single SSE text chunk so JSON `data:` lines can never leak secrets.
 */
function sanitizeSseChunk(chunk) {
  const text = Buffer.isBuffer(chunk) ? chunk.toString('utf8') : String(chunk);
  return text.split('\n').map(line => {
    if (!line.startsWith('data:')) return line;
    const raw = line.slice(5).trim();
    if (!raw || (!raw.startsWith('{') && !raw.startsWith('['))) return line;
    try {
      const parsed = JSON.parse(raw);
      return `data: ${JSON.stringify(sanitizeUpstreamPayload(parsed))}`;
    } catch {
      return line;
    }
  }).join('\n');
}

function buildSafeQuery(searchParams) {
  const queryPairs = [];
  if (searchParams && typeof searchParams.entries === 'function') {
    for (const [k, v] of searchParams.entries()) {
      if (typeof k === 'string' && typeof v === 'string' && k.length <= 64 && v.length <= 256) {
        const lower = k.toLowerCase();
        if (lower === 'token' || lower === 'api_key' || lower === 'gateway_secret' || lower === 'authorization') continue;
        queryPairs.push(`${encodeURIComponent(k)}=${encodeURIComponent(v)}`);
      }
    }
  }
  return queryPairs.length ? `?${queryPairs.join('&')}` : '';
}

/**
 * Performs a loopback HTTP/HTTPS request to the ReactPHP Gateway using Node's
 * standard library (works offline without any third-party packages).
 */
function defaultHttpRequest(targetUrl, { method = 'GET', headers = {}, body = null, timeoutMs = DEFAULT_TIMEOUT_MS } = {}) {
  return new Promise((resolve, reject) => {
    const url = new URL(targetUrl);
    const client = url.protocol === 'https:' ? https : http;
    const payload = body !== null && body !== undefined
      ? (Buffer.isBuffer(body) ? body : Buffer.from(typeof body === 'string' ? body : JSON.stringify(body), 'utf8'))
      : null;

    const reqHeaders = { Accept: 'application/json', ...headers };
    if (payload !== null) {
      reqHeaders['Content-Type'] = 'application/json; charset=utf-8';
      reqHeaders['Content-Length'] = String(payload.length);
    }

    const req = client.request(url, { method, headers: reqHeaders, timeout: timeoutMs }, res => {
      const chunks = [];
      let total = 0;
      res.on('data', chunk => {
        total += chunk.length;
        if (total > MAX_RESPONSE_BODY) {
          req.destroy(new Error('Gateway response exceeded size limit.'));
          return;
        }
        chunks.push(chunk);
      });
      res.on('end', () => {
        const text = Buffer.concat(chunks).toString('utf8');
        let json = null;
        if (text) {
          try {
            json = JSON.parse(text);
          } catch {
            json = null;
          }
        }
        resolve({ status: res.statusCode ?? 502, headers: res.headers, json, text });
      });
    });

    req.on('timeout', () => req.destroy(new Error('Gateway request timed out.')));
    req.on('error', reject);
    if (payload !== null) req.write(payload);
    req.end();
  });
}

/**
 * Opens a streaming loopback HTTP/HTTPS GET connection to the Gateway's SSE endpoint.
 * Resolves with `{ status, headers, stream, abort }` once response headers arrive.
 */
function defaultOpenStream(targetUrl, { headers = {}, timeoutMs = DEFAULT_TIMEOUT_MS } = {}) {
  return new Promise((resolve, reject) => {
    const url = new URL(targetUrl);
    const client = url.protocol === 'https:' ? https : http;
    let settled = false;
    const req = client.request(url, {
      method: 'GET',
      headers: {
        Accept: 'text/event-stream',
        'Cache-Control': 'no-cache',
        ...headers,
      },
    }, res => {
      if (settled) {
        res.destroy();
        return;
      }
      settled = true;
      clearTimeout(connectTimer);
      resolve({
        status: res.statusCode ?? 502,
        headers: res.headers,
        stream: res,
        abort: () => {
          res.destroy();
          req.destroy();
        },
      });
    });

    const connectTimer = setTimeout(() => {
      if (!settled) {
        settled = true;
        req.destroy(new Error('Gateway SSE connect timed out.'));
      }
    }, timeoutMs);

    req.on('error', err => {
      clearTimeout(connectTimer);
      if (!settled) {
        settled = true;
        reject(err);
      }
    });
    req.end();
  });
}

/**
 * Authenticated proxy bridging verified Discord Activity users to the In Absentia ReactPHP Gateway.
 */
export class IaGatewayProxy {
  constructor(options = {}) {
    this.config = options.validatedConfig ?? resolveGatewayConfig(options, options.groupRoot ?? null);
    this.requestImpl = options.httpRequest ?? defaultHttpRequest;
    this.openStreamImpl = options.openStream ?? defaultOpenStream;
    this.timeoutMs = Number.isFinite(options.timeoutMs) && options.timeoutMs > 0 ? options.timeoutMs : DEFAULT_TIMEOUT_MS;
    this.tokenTtlMs = Number.isFinite(options.tokenTtlMs) && options.tokenTtlMs > 0 ? options.tokenTtlMs : DEFAULT_TOKEN_TTL_MS;
    this.hotelSseHoldMs = Number.isFinite(options.hotelSseHoldMs) && options.hotelSseHoldMs > 0 ? options.hotelSseHoldMs : DEFAULT_HOTEL_SSE_HOLD_MS;
    this.now = options.now ?? (() => Date.now());
    this.tokens = new Map(); // discord_id -> { token, expiresAt }
  }

  get configured() {
    return this.config.configured === true;
  }

  clearToken(discordId) {
    this.tokens.delete(discordId);
  }

  /**
   * Exchanges a verified Discord user snowflake for a short-lived Gateway JWT using the
   * server-side `X-Gateway-Secret`. Never called with browser-supplied credentials.
   */
  async #getBearerToken(discordId, { forceRefresh = false } = {}) {
    if (!forceRefresh) {
      const cached = this.tokens.get(discordId);
      if (cached && cached.expiresAt > this.now()) {
        return cached.token;
      }
    }

    const res = await this.requestImpl(`${this.config.gatewayUrl}/api/v1/auth/discord-exchange`, {
      method: 'POST',
      headers: { 'X-Gateway-Secret': this.config.gatewaySecret },
      body: { discord_id: discordId },
      timeoutMs: this.timeoutMs,
    });

    if (res.status < 200 || res.status >= 300 || typeof res.json?.token !== 'string' || !res.json.token) {
      const err = new Error('Gateway authentication exchange failed.');
      err.code = 'exchange_failed';
      err.upstreamStatus = res.status;
      throw err;
    }

    this.tokens.set(discordId, {
      token: res.json.token,
      expiresAt: this.now() + this.tokenTtlMs,
    });
    return res.json.token;
  }

  /**
   * Handles one authenticated API call for `discordId` at `subPath` (e.g. `/contracts` or `/world/chronicle.md`).
   * Returns `[statusCode, responseBody]` or `[statusCode, Buffer, contentType, cacheControl]`.
   */
  async handle(discordId, method, subPath, searchParams, readBodyFn) {
    if (!DISCORD_ID_RE.test(String(discordId ?? ''))) {
      return [401, { error: 'signed_out', message: 'Sign in with Discord to use In Absentia.' }];
    }

    if (method.toUpperCase() === 'GET' && subPath === '/status') {
      return [200, {
        ok: this.configured,
        configured: this.configured,
        discord_id: discordId,
        stream_supported: true,
      }];
    }

    if (!this.configured) {
      return [503, { error: 'gateway_unconfigured', message: this.config.reason || 'In Absentia gateway is not configured.' }];
    }

    const matched = matchAllowedRoute(method, subPath);
    if (!matched) {
      return [404, { error: 'not_found', message: 'Unknown In Absentia endpoint.' }];
    }
    if (matched.blocked) {
      return [403, { error: 'forbidden_route', message: 'This endpoint is restricted to server-side authentication.' }];
    }
    if (matched.methodNotAllowed) {
      return [405, { error: 'method_not_allowed', message: `Allowed methods: ${matched.allowed.join(', ')}` }];
    }

    let body = null;
    if (['POST', 'PATCH', 'PUT'].includes(matched.method)) {
      if (typeof readBodyFn === 'function') {
        try {
          body = await readBodyFn(MAX_REQUEST_BODY);
        } catch (err) {
          if (err instanceof RangeError) {
            return [413, { error: 'payload_too_large', message: 'Request body is too large.' }];
          }
          return [400, { error: 'bad_request', message: 'Request body must be valid JSON.' }];
        }
        if (body !== null && (typeof body !== 'object' || Array.isArray(body))) {
          return [400, { error: 'bad_request', message: 'Request body must be a JSON object.' }];
        }
      } else {
        body = {};
      }
    }

    const qs = buildSafeQuery(searchParams);
    const targetUrl = `${this.config.gatewayUrl}/api/v1${matched.subPath}${qs}`;
    const accept = matched.responseFormat === 'markdown'
      ? 'text/markdown, text/plain;q=0.9, application/json;q=0.5'
      : 'application/json';

    try {
      let token = await this.#getBearerToken(discordId);
      let upstream = await this.#forward(targetUrl, matched.method, token, discordId, body, accept);
      if (upstream.status === 401) {
        this.clearToken(discordId);
        token = await this.#getBearerToken(discordId, { forceRefresh: true });
        upstream = await this.#forward(targetUrl, matched.method, token, discordId, body, accept);
      }

      if (matched.responseFormat === 'markdown' && upstream.status >= 200 && upstream.status < 300) {
        const mdText = typeof upstream.text === 'string' ? upstream.text : '';
        return [upstream.status, Buffer.from(mdText, 'utf8'), 'text/markdown; charset=utf-8', 'no-store'];
      }
      if (upstream.json !== null && typeof upstream.json === 'object') {
        return [upstream.status, sanitizeUpstreamPayload(upstream.json)];
      }
      if (upstream.status === 204) {
        return [200, { ok: true }];
      }
      return [502, { error: 'bad_gateway', message: 'In Absentia gateway returned an unexpected response.' }];
    } catch (err) {
      if (err?.code === 'exchange_failed') {
        return [502, { error: 'gateway_auth_failed', message: 'Could not establish a session with the In Absentia gateway.' }];
      }
      return [502, { error: 'gateway_unreachable', message: 'In Absentia gateway is unreachable right now.' }];
    }
  }

  /**
   * Opens an authenticated SSE stream against Gateway `GET /api/v1/events/stream` and pipes
   * sanitized SSE events directly to `res`, aborting the upstream Gateway request immediately
   * if the browser client disconnects.
   */
  async streamEvents(discordId, searchParams, req, res) {
    if (!DISCORD_ID_RE.test(String(discordId ?? ''))) {
      return sendJson(res, 401, { error: 'signed_out', message: 'Sign in with Discord to stream In Absentia events.' });
    }
    if (!this.configured) {
      return sendJson(res, 503, { error: 'gateway_unconfigured', message: this.config.reason || 'In Absentia gateway is not configured.' });
    }

    const qs = buildSafeQuery(searchParams);
    const targetUrl = `${this.config.gatewayUrl}/api/v1/events/stream${qs}`;
    const lastEventId = typeof req?.headers?.['last-event-id'] === 'string' && req.headers['last-event-id'].length <= 128
      ? req.headers['last-event-id'].replace(/[\r\n]/g, '')
      : null;

    const openWithToken = async token => this.openStreamImpl(targetUrl, {
      headers: {
        Authorization: `Bearer ${token}`,
        'X-Discord-User-Id': discordId,
        ...(lastEventId ? { 'Last-Event-ID': lastEventId } : {}),
      },
      timeoutMs: this.timeoutMs,
    });

    let upstream;
    try {
      let token = await this.#getBearerToken(discordId);
      upstream = await openWithToken(token);
      if (upstream.status === 401) {
        upstream.abort();
        this.clearToken(discordId);
        token = await this.#getBearerToken(discordId, { forceRefresh: true });
        upstream = await openWithToken(token);
      }
    } catch (err) {
      if (err?.code === 'exchange_failed') {
        return sendJson(res, 502, { error: 'gateway_auth_failed', message: 'Could not establish a stream session with the In Absentia gateway.' });
      }
      return sendJson(res, 502, { error: 'gateway_unreachable', message: 'In Absentia event stream is unreachable right now.' });
    }

    if (upstream.status < 200 || upstream.status >= 300) {
      upstream.abort();
      return sendJson(res, upstream.status === 403 ? 403 : 502, {
        error: 'stream_unavailable',
        message: 'In Absentia event stream is unavailable.',
      });
    }

    res.writeHead(200, {
      'Content-Type': 'text/event-stream; charset=utf-8',
      'Cache-Control': 'no-cache, no-transform',
      Connection: 'keep-alive',
      'X-Accel-Buffering': 'no',
      'X-Content-Type-Options': 'nosniff',
      'Referrer-Policy': 'no-referrer',
    });
    res.write('retry: 3000\n\n');

    let closed = false;
    const cleanup = () => {
      if (closed) return;
      closed = true;
      upstream.abort();
      if (!res.writableEnded) res.end();
    };

    req?.on?.('close', cleanup);
    res?.on?.('close', cleanup);

    upstream.stream.on('data', chunk => {
      if (closed || res.writableEnded) return;
      res.write(sanitizeSseChunk(chunk));
    });
    upstream.stream.on('end', () => {
      if (!closed) {
        closed = true;
        if (!res.writableEnded) res.end();
      }
    });
    upstream.stream.on('error', () => {
      cleanup();
    });
  }

  /**
   * Collects an SSE burst for unmodified `server.mjs`'s `Hotel.answer()` contract (where
   * `server.mjs` calls `send(req, res, status, body, type, cacheControl)` after `answer()`).
   * Aborts upstream immediately on client disconnect or once an SSE frame arrives.
   */
  async pollStreamBurst(discordId, searchParams, clientRes = null) {
    if (!DISCORD_ID_RE.test(String(discordId ?? ''))) {
      return [401, { error: 'signed_out', message: 'Sign in with Discord to stream In Absentia events.' }];
    }
    if (!this.configured) {
      return [503, { error: 'gateway_unconfigured', message: this.config.reason || 'In Absentia gateway is not configured.' }];
    }

    const qs = buildSafeQuery(searchParams);
    const targetUrl = `${this.config.gatewayUrl}/api/v1/events/stream${qs}`;
    let upstream;
    try {
      let token = await this.#getBearerToken(discordId);
      upstream = await this.openStreamImpl(targetUrl, {
        headers: { Authorization: `Bearer ${token}`, 'X-Discord-User-Id': discordId },
        timeoutMs: this.timeoutMs,
      });
      if (upstream.status === 401) {
        upstream.abort();
        this.clearToken(discordId);
        token = await this.#getBearerToken(discordId, { forceRefresh: true });
        upstream = await this.openStreamImpl(targetUrl, {
          headers: { Authorization: `Bearer ${token}`, 'X-Discord-User-Id': discordId },
          timeoutMs: this.timeoutMs,
        });
      }
    } catch (err) {
      if (err?.code === 'exchange_failed') {
        return [502, { error: 'gateway_auth_failed', message: 'Could not establish a stream session with the In Absentia gateway.' }];
      }
      return [502, { error: 'gateway_unreachable', message: 'In Absentia event stream is unreachable right now.' }];
    }

    if (upstream.status < 200 || upstream.status >= 300) {
      upstream.abort();
      return [502, { error: 'stream_unavailable', message: 'In Absentia event stream is unavailable.' }];
    }

    const payload = await new Promise(resolve => {
      let text = 'retry: 3000\n\n';
      let done = false;
      const finish = () => {
        if (done) return;
        done = true;
        clearTimeout(timer);
        clientRes?.off?.('close', finish);
        upstream.abort();
        resolve(text);
      };
      const timer = setTimeout(finish, this.hotelSseHoldMs);
      clientRes?.on?.('close', finish);
      upstream.stream.on('data', chunk => {
        text += sanitizeSseChunk(chunk);
        if (text.includes('\n\n') && text.length > 16) finish();
      });
      upstream.stream.on('end', finish);
      upstream.stream.on('error', finish);
    });

    return [200, Buffer.from(payload, 'utf8'), 'text/event-stream; charset=utf-8', 'no-cache, no-transform'];
  }

  async #forward(targetUrl, method, token, discordId, body, accept = 'application/json') {
    const headers = {
      Accept: accept,
      Authorization: `Bearer ${token}`,
      'X-Discord-User-Id': discordId,
    };
    return this.requestImpl(targetUrl, {
      method,
      headers,
      body: ['POST', 'PATCH', 'PUT'].includes(method) ? (body ?? {}) : null,
      timeoutMs: this.timeoutMs,
    });
  }
}

/**
 * `Hotel`-compatible adapter so unmodified `core/tools/discord_activity/server.mjs` can load
 * `ia_panel.mjs` directly via `"hotel_module": "./activity-plugin/ia_panel.mjs"`.
 *
 * Routes `/api/hotel/ia/*` -> `IaGatewayProxy.handle(user, ...)` and `/api/hotel/ia/stream`
 * -> `IaGatewayProxy.pollStreamBurst(user, ...)`.
 */
export class Hotel {
  constructor(game, files, land, root, options = {}) {
    this.game = game;
    this.files = files;
    this.land = land;
    this.root = root;
    const groupRoot = game?.root ?? (root ? path.dirname(root) : null);
    this.proxy = new IaGatewayProxy({ ...options, groupRoot });
  }

  async answer(user, method, url, readBody, res) {
    const prefix = '/api/hotel/ia';
    if (url.pathname === prefix) {
      return this.proxy.handle(user, method, '/status', url.searchParams, readBody);
    }
    if (!url.pathname.startsWith(`${prefix}/`)) {
      return [404, { error: 'not_found', message: 'Unknown In Absentia plugin route.' }];
    }
    const subPath = url.pathname.slice(prefix.length);
    if (subPath === '/stream') {
      if (String(method).toUpperCase() !== 'GET') {
        return [405, { error: 'method_not_allowed', message: 'Allowed methods: GET' }];
      }
      return this.proxy.pollStreamBurst(user, url.searchParams, res);
    }
    return this.proxy.handle(user, method, subPath, url.searchParams, readBody);
  }
}

export { Hotel as IaPanelHotel };

/**
 * Reads and parses a JSON request body from an IncomingMessage with strict byte cap.
 */
async function readJsonBody(req, maxBytes = MAX_REQUEST_BODY) {
  const chunks = [];
  let total = 0;
  for await (const chunk of req) {
    const buf = Buffer.isBuffer(chunk) ? chunk : Buffer.from(chunk);
    total += buf.length;
    if (total > maxBytes) throw new RangeError('body');
    chunks.push(buf);
  }
  const text = Buffer.concat(chunks).toString('utf8').trim();
  return text ? JSON.parse(text) : {};
}

function sendJson(res, status, body) {
  const bytes = Buffer.from(JSON.stringify(body), 'utf8');
  res.writeHead(status, {
    'Content-Type': 'application/json; charset=utf-8',
    'Cache-Control': 'no-store',
    'X-Content-Type-Options': 'nosniff',
    'Referrer-Policy': 'no-referrer',
    'Content-Length': bytes.length,
  });
  res.end(bytes);
}

function sendProxyResult(res, resultTuple) {
  const [status, body, contentType = 'application/json; charset=utf-8', cacheControl = 'no-store'] = resultTuple;
  if (Buffer.isBuffer(body)) {
    res.writeHead(status, {
      'Content-Type': contentType,
      'Cache-Control': cacheControl,
      'X-Content-Type-Options': 'nosniff',
      'Referrer-Policy': 'no-referrer',
      'Content-Length': body.length,
    });
    res.end(body);
    return;
  }
  sendJson(res, status, body);
}

/**
 * Invokes `server.mjs`'s original request listener in-process to verify a browser session
 * cookie against `server.mjs`'s private session HMAC key and `servers`/`players`/`everyone`
 * allowlist — without modifying `core/` or making any network call.
 */
function probeCoreAuth(origListener, cookieHeader, pathname) {
  return new Promise(resolve => {
    const fakeReq = {
      method: 'GET',
      url: pathname,
      headers: { cookie: cookieHeader, host: '127.0.0.1' },
      socket: { encrypted: false },
      on() { return this; },
      once() { return this; },
      off() { return this; },
      [Symbol.asyncIterator]: async function* () {},
    };
    const chunks = [];
    let statusCode = 500;
    const headers = {};
    const fakeRes = {
      headersSent: false,
      writableEnded: false,
      setHeader(name, value) { headers[String(name).toLowerCase()] = value; },
      getHeader(name) { return headers[String(name).toLowerCase()]; },
      writeHead(code, hdrs = {}) {
        statusCode = code;
        for (const [k, v] of Object.entries(hdrs)) headers[k.toLowerCase()] = v;
        this.headersSent = true;
      },
      write(chunk) {
        chunks.push(Buffer.isBuffer(chunk) ? chunk : Buffer.from(chunk));
      },
      end(chunk) {
        if (chunk !== undefined && chunk !== null) {
          chunks.push(Buffer.isBuffer(chunk) ? chunk : Buffer.from(chunk));
        }
        this.writableEnded = true;
        const text = Buffer.concat(chunks).toString('utf8');
        let json = null;
        try { json = JSON.parse(text); } catch { json = null; }
        resolve({ status: statusCode, json });
      },
      on() { return this; },
      off() { return this; },
      destroy() { resolve({ status: 500, json: null }); },
    };
    origListener(fakeReq, fakeRes);
  });
}

/**
 * Verifies a request's Discord identity reusing `core/tools/discord_activity/server.mjs`'s
 * exact Ed25519 proxy verification and browser OAuth2 session verification, plus the
 * `everyone` / `servers` / `players` invite policy.
 */
async function authenticateActivityRequest(req, config, pubKey, origListener) {
  const fromProxy = signedUser(req.headers, config.application_id, pubKey);
  if (fromProxy) {
    const allowed = config.everyone
      || config.servers.includes(fromProxy.server)
      || config.players.includes(fromProxy.user);
    if (!allowed) {
      return { ok: false, status: 403, body: { error: 'not_invited', message: "This app isn't open here yet." } };
    }
    return { ok: true, user: fromProxy.user, server: fromProxy.server };
  }

  const sessionCookie = cookieOf(req.headers, config.session_cookie);
  if (!sessionCookie) {
    return {
      ok: false,
      status: 401,
      body: { error: 'signed_out', message: 'Sign in with Discord to use this page, or open it from Discord.', login: '/auth/login' },
    };
  }

  const cookieHeader = `${config.session_cookie}=${sessionCookie}`;
  const inviteCheck = await probeCoreAuth(origListener, cookieHeader, '/api/games');
  if (inviteCheck.status === 401 || inviteCheck.status === 403) {
    return {
      ok: false,
      status: inviteCheck.status,
      body: inviteCheck.json ?? { error: inviteCheck.status === 401 ? 'signed_out' : 'not_invited' },
    };
  }
  if (inviteCheck.status !== 200) {
    return { ok: false, status: 401, body: { error: 'signed_out', message: 'Session verification failed.', login: '/auth/login' } };
  }

  const meCheck = await probeCoreAuth(origListener, cookieHeader, '/api/auth/me');
  if (meCheck.status === 200 && meCheck.json?.signed_in && DISCORD_ID_RE.test(String(meCheck.json.user ?? ''))) {
    return { ok: true, user: meCheck.json.user, server: null };
  }

  return { ok: false, status: 401, body: { error: 'signed_out', message: 'Sign in with Discord to use this page.', login: '/auth/login' } };
}

/**
 * Strips sensitive browser headers from a cloned header map (never forwarded upstream).
 */
export function stripSensitiveHeaders(headers = {}) {
  const cleaned = {};
  for (const [k, v] of Object.entries(headers)) {
    if (!STRIP_UPSTREAM_HEADERS.has(k.toLowerCase())) cleaned[k] = v;
  }
  return cleaned;
}

/**
 * Mounts `/api/ia/*`, `/api/ia/stream`, and `/api/hotel/ia/stream` (plus static `/ia_panel.js`
 * and `/ia_panel.css` fallback) onto an app created by `core/tools/discord_activity/server.mjs`'s
 * `createApp()`, with zero edits to `core/`.
 */
export function mountIaPanel(app, options = {}) {
  if (!app?.server || !app?.config) {
    throw new Error('mountIaPanel requires the { server, config } object returned by createApp().');
  }

  const proxy = options.proxy ?? new IaGatewayProxy({
    gatewayUrl: options.gatewayUrl ?? app.config.ia_gateway_url,
    gatewaySecret: options.gatewaySecret ?? app.config.ia_gateway_secret,
    gatewaySecretFile: options.gatewaySecretFile ?? app.config.ia_gateway_secret_file,
    allowRemoteGateway: options.allowRemoteGateway === true,
    groupRoot: app.config.group_root ?? null,
    httpRequest: options.httpRequest,
    openStream: options.openStream,
    timeoutMs: options.timeoutMs,
    tokenTtlMs: options.tokenTtlMs,
    hotelSseHoldMs: options.hotelSseHoldMs,
    now: options.now,
  });

  const pubKey = publicKey(app.config.public_key);
  const listeners = app.server.listeners('request');
  if (!listeners.length) {
    throw new Error('createApp() server has no request listener to wrap.');
  }
  const origListener = listeners[0];
  app.server.removeAllListeners('request');

  const staticCache = new Map();
  async function serveStaticAsset(res, filename, contentType) {
    if (!staticCache.has(filename)) {
      const body = await readFile(path.join(PUBLIC_DIR, filename));
      staticCache.set(filename, body);
    }
    const body = staticCache.get(filename);
    res.writeHead(200, {
      'Content-Type': contentType,
      'Cache-Control': 'no-store',
      'X-Content-Type-Options': 'nosniff',
      'Referrer-Policy': 'no-referrer',
      'Content-Length': body.length,
    });
    res.end(body);
  }

  app.server.on('request', (req, res) => {
    let url;
    try {
      url = new URL(req.url ?? '/', 'http://localhost');
    } catch {
      return sendJson(res, 400, { error: 'bad_request' });
    }

    if (req.method === 'GET' && url.pathname === '/ia_panel.js') {
      return serveStaticAsset(res, 'ia_panel.js', 'text/javascript; charset=utf-8').catch(() => {
        if (!res.headersSent) sendJson(res, 404, { error: 'not_found' });
      });
    }
    if (req.method === 'GET' && url.pathname === '/ia_panel.css') {
      return serveStaticAsset(res, 'ia_panel.css', 'text/css; charset=utf-8').catch(() => {
        if (!res.headersSent) sendJson(res, 404, { error: 'not_found' });
      });
    }

    if (url.pathname === '/api/ia/stream' || url.pathname === '/api/hotel/ia/stream') {
      if ((req.method ?? 'GET').toUpperCase() !== 'GET') {
        return sendJson(res, 405, { error: 'method_not_allowed', message: 'Allowed methods: GET' });
      }
      return (async () => {
        const auth = await authenticateActivityRequest(req, app.config, pubKey, origListener);
        if (!auth.ok) {
          return sendJson(res, auth.status, auth.body);
        }
        await proxy.streamEvents(auth.user, url.searchParams, req, res);
      })().catch(err => {
        console.error('IA stream request failed:', err?.message ?? err);
        if (!res.headersSent) sendJson(res, 500, { error: 'failed', message: 'Event stream failed.' });
      });
    }

    if (url.pathname === '/api/ia' || url.pathname.startsWith('/api/ia/')) {
      const subPath = url.pathname === '/api/ia' ? '/status' : url.pathname.slice('/api/ia'.length);
      return (async () => {
        const auth = await authenticateActivityRequest(req, app.config, pubKey, origListener);
        if (!auth.ok) {
          return sendJson(res, auth.status, auth.body);
        }
        const resultTuple = await proxy.handle(
          auth.user,
          req.method ?? 'GET',
          subPath,
          url.searchParams,
          max => readJsonBody(req, max),
        );
        return sendProxyResult(res, resultTuple);
      })().catch(err => {
        console.error('IA panel request failed:', err?.message ?? err);
        if (!res.headersSent) sendJson(res, 500, { error: 'failed', message: 'Something went wrong here.' });
      });
    }

    return origListener(req, res);
  });

  app.iaProxy = proxy;
  return app;
}

/**
 * Convenience helper that creates the `civ13-core` Discord Activity app with `activity-plugin/public`
 * automatically included in `public_dirs` and `/api/ia/*` mounted on the HTTP server.
 */
export async function createIaActivityApp(rawConfig, options = {}) {
  const existingPublicDirs = Array.isArray(rawConfig?.public_dirs) ? rawConfig.public_dirs : [];
  const mergedConfig = {
    ...rawConfig,
    public_dirs: existingPublicDirs.includes(PUBLIC_DIR)
      ? existingPublicDirs
      : [...existingPublicDirs, PUBLIC_DIR],
  };
  const { iaProxyOptions = {}, ...coreOptions } = options;
  const app = await createApp(mergedConfig, coreOptions);
  return mountIaPanel(app, iaProxyOptions);
}

if (process.argv[1] && import.meta.url === pathToFileURL(path.resolve(process.argv[1])).href) {
  const { configPath, overrides } = parseCliArgs(process.argv.slice(2));
  if (!configPath) {
    console.error('Usage: node activity-plugin/ia_panel.mjs --config <file> [--port <n>]');
    process.exit(2);
  }
  const rawConfig = JSON.parse((await readFile(configPath, 'utf8')).replace(/^\ufeff/, ''));
  const { server, config, iaProxy } = await createIaActivityApp({ ...rawConfig, ...overrides });
  const label = config.app_name ?? Object.values(config.games)[0]?.name ?? DEFAULT_GAME_NAME;
  server.listen(config.port, '127.0.0.1', () => {
    const gwState = iaProxy.configured ? 'connected' : 'unconfigured (fail-closed)';
    console.log(`${label} + IA Panel in Discord: listening on 127.0.0.1:${server.address().port} [gateway: ${gwState}]`);
  });
}
