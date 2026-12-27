# Bot & API Playthrough Guide

<span class="ia-badge ia-badge--implemented">API-First &amp; Bot-Friendly</span>

In Absentia is designed so that **player scripts, community dashboards, Discord bots, and `curl` clients are first-class citizens**. There are no privileged private endpoints: every client — Dream Seeker, Discord Activity, `DiscordPHP-IA`, and your own automation — drives the exact same authoritative BYOND + ReactPHP simulation through `/api/v1/*`.

The canonical machine-readable contract lives in `sidecar/openapi.yaml`.

---

## Authentication: JWT vs. Personal API Keys

You can authenticate requests in two ways:

1. **Short-lived Bearer JWT** (`Authorization: Bearer <token>`): Returned from `POST /api/v1/auth/register`, `POST /api/v1/auth/login`, `POST /api/v1/auth/refresh`, or `POST /api/v1/auth/discord-exchange`.
2. **Scoped Personal API Keys** (`X-API-Key: <key>`): Created via `POST /api/v1/auth/api-keys` so your scripts and bots never need to store your account password. Keys can be revoked individually via `DELETE /api/v1/auth/api-keys/{id}`.

All endpoints enforce **per-account rate limiting** (fair play applies to the account, not per character) and return an ISO-8601 `server_time` field on every JSON response.

---

## End-to-End `curl` Playthrough

Set your local Gateway URL (default `http://127.0.0.1:8080`):

```bash
export IA_API="http://127.0.0.1:8080/api/v1"
```

### 1. Register & Mint a Scoped Personal API Key

```bash
# Register an account
TOKEN=$(curl -sS -X POST "$IA_API/auth/register" \
  -H "Content-Type: application/json" \
  -d '{"username":"smith_bot","password":"correct-horse-battery-staple"}' \
  | jq -r '.token')

# Create a personal API key for your bot
API_KEY=$(curl -sS -X POST "$IA_API/auth/api-keys" \
  -H "Authorization: Bearer $TOKEN" \
  -H "Content-Type: application/json" \
  -d '{"label":"forge-scheduler"}' \
  | jq -r '.api_key')
```

### 2. Inspect Shared Game Data & Create a Character

```bash
# Browse recipes, materials, runes, consumables, raids, governance, and regions
curl -sS "$IA_API/gamedata/recipes" -H "X-API-Key: $API_KEY" | jq '.data.recipes | keys'

# Spawn your free first character in Ironhaven Core
CHAR_ID=$(curl -sS -X POST "$IA_API/characters" \
  -H "X-API-Key: $API_KEY" \
  -H "Content-Type: application/json" \
  -d '{
    "name": "Alden Ironhand",
    "species": "human",
    "starting_zone": "ironhaven",
    "base_stats": {"str": 12, "dex": 9, "con": 10, "int": 8, "wis": 7, "cha": 6}
  }' | jq -r '.character.id')
```

### 3. Declare a Contract (*In Absentia*)

```bash
CONTRACT_ID=$(curl -sS -X POST "$IA_API/contracts" \
  -H "X-API-Key: $API_KEY" \
  -H "Content-Type: application/json" \
  -d "{
    \"character_id\": \"$CHAR_ID\",
    \"type\": \"CRAFT\",
    \"knowledge_variant\": \"iron_sword:cast\",
    \"contribution_mode\": \"OPEN\",
    \"location\": \"ironhaven\"
  }" | jq -r '.contract.id')

# Poll status or pause/resume
curl -sS "$IA_API/contracts/$CONTRACT_ID" -H "X-API-Key: $API_KEY" | jq '.contract'
curl -sS -X PATCH "$IA_API/contracts/$CONTRACT_ID" \
  -H "X-API-Key: $API_KEY" \
  -H "Content-Type: application/json" \
  -d '{"action":"pause"}'
```

### 4. Subscribe to Real-Time Events (SSE or WebSocket)

```bash
# Server-Sent Events (curl-friendly)
curl -N "$IA_API/events/stream?topics=world,zone:ironhaven,character:$CHAR_ID" \
  -H "X-API-Key: $API_KEY"
```

Or connect via RFC 6455 WebSocket at `ws://127.0.0.1:8080/api/v1/ws?token=$TOKEN` and send:

```json
{"subscribe": ["world", "zone:ironhaven", "character:<CHAR_ID>"]}
```

### 5. Consumables, Research Trials, Artificing & Region Travel

```bash
# Consume hearth bread or vigor tonic for stamina regen & efficiency buffs
curl -sS -X POST "$IA_API/characters/$CHAR_ID/consume" \
  -H "X-API-Key: $API_KEY" \
  -H "Content-Type: application/json" \
  -d '{"consumable_id":"vigor_tonic"}'

# Submit an experimental research trial
curl -sS -X POST "$IA_API/contracts/$CONTRACT_ID/trial" \
  -H "X-API-Key: $API_KEY" \
  -H "Content-Type: application/json" \
  -d '{"character_id":"'"$CHAR_ID"'","parameters":{"temperature":"white_hot","technique":"fold_weld","quench_medium":"oil","flux_ratio":"balanced"}}'

# Inspect your Research Journal & Variant Discoveries
curl -sS "$IA_API/characters/$CHAR_ID/research-journal" -H "X-API-Key: $API_KEY" | jq
curl -sS "$IA_API/characters/$CHAR_ID/discoveries" -H "X-API-Key: $API_KEY" | jq

# Bind a rune or transfer to a reclaimed region
curl -sS -X POST "$IA_API/contracts/artifice" \
  -H "X-API-Key: $API_KEY" \
  -H "Content-Type: application/json" \
  -d "{\"character_id\":\"$CHAR_ID\",\"item_id\":\"blade_01\",\"rune_id\":\"rune_sharpness\"}"
```

### 6. Market, Governance, Audit Log & Voluntary Retirement

```bash
# List an item on the WU market
curl -sS -X POST "$IA_API/market/listings" \
  -H "X-API-Key: $API_KEY" \
  -H "Content-Type: application/json" \
  -d "{\"seller_character_id\":\"$CHAR_ID\",\"item_type\":\"iron_sword\",\"item_subtype\":\"cast\",\"quality\":\"FINE\",\"quantity\":1,\"price_wu\":45}"

# Inspect transparent civic treasury, raids, and your account's audit trail
curl -sS "$IA_API/world/zones/ironhaven/treasury" -H "X-API-Key: $API_KEY" | jq
curl -sS "$IA_API/world/raids?zone_id=ironhaven" -H "X-API-Key: $API_KEY" | jq
curl -sS "$IA_API/audit/events?character_id=$CHAR_ID&limit=20" -H "X-API-Key: $API_KEY" | jq

# Retire voluntarily for full Skillpoint refund + prestige bonus
curl -sS -X DELETE "$IA_API/characters/$CHAR_ID" -H "X-API-Key: $API_KEY" | jq
```

---

## Automated Live Loopback E2E Verification

The repository ships a runnable end-to-end verification harness (`sidecar/bin/run-live-e2e.php`) that boots a real `DreamDaemon` (`in_absentia.dmb`) and a real ReactPHP `ia-gateway.php` on ephemeral loopback ports and drives this entire public HTTP lifecycle automatically.
