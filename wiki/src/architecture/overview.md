# System Architecture & API

<span class="ia-badge ia-badge--implemented">BYOND civ13-core + ReactPHP + Discord</span>

In Absentia is built on a **single-authority split-plane architecture** combining **BYOND (`civ13-core`)** for live, persistent 2.5D spatial simulation with a **ReactPHP API Gateway & ACID Ledger Sidecar** and **Discord** (Activity + Components V2 Bot) — while preserving the **API-first, bot-friendly** core philosophy.

## True *In Absentia* Presence

When you declare a contract — from Dream Seeker, Discord Activity, a Discord `/ia craft` card, or a `curl` script — and disconnect, **your character physically remains at the workstation in the live BYOND world**: hammering iron, draining stamina into the effort bucket, resting when `STAMINA_DEPLETED`, and resuming automatically on recovery. Other citizens walking through Ironhaven see your character working and can step up alongside you to pour effort into an `OPEN` contract.

## Four First-Class Ways to Play

Every client speaks through the same authoritative execution path with zero privileged shortcuts:

1. **Native BYOND Client (Dream Seeker)** — full desktop play, multi-storey 2.5D view (`core/modules/storeys` + `free_view`), and pop-out MFD instrument panels (`core/modules/mfd`).
2. **Discord Activity & Browser WebGL2 (`activity-plugin/` + `core/tools/discord_activity/`)** — zero-install 15×15 2.5D playable viewport right inside Discord or any browser, extended with an In Absentia Contracts/Craft/Research/Civic/Legacy drawer and native Discord-only (`d:<snowflake>`) account support.
3. **Companion Discord Bot ([Valgorithms/DiscordPHP-IA](https://github.com/Valgorithms/DiscordPHP-IA))** — user-installable slash commands and self-updating guild Civic Boards built with **Discord Components V2**, plus BYOND account linking (`discord_link`) and live event bridging (`discord_bridge`).
4. **Public `/api/v1/*` REST + WebSocket API** — versioned HTTP + WebSocket interface with JWT & personal API key authentication, server timestamps (`server_time`), and canonical OpenAPI 3.1 contract (`sidecar/openapi.yaml`) for community dashboards, scripts, and player-run bots.

## Dual-Authority Split

Splitting state cleanly between spatial simulation and relational accounting eliminates both database-only abstraction and pure-BYOND persistence bottlenecks:

| Domain | Authoritative Owner | Persistence &amp; Sync |
|---|---|---|
| **Physical World, Storeys, Buildings, Workstations, Stockpiles, Mobs** | BYOND Region (`civ13-core`) | 64-bit `savestream` sparse world saves + `unloaded_store` + multi-region `transfer_agent`. |
| **Active Contracts, Atomic Reservations, Stamina, Effort Buckets** | BYOND Region (`SScontracts`) | Single-threaded DM atomic reservation via `repository("contracts")` + `lazy_ref`; signed world events pushed to Gateway. |
| **Miasma Containment, Town Hall Chalice Ward Aura &amp; Mana** | BYOND Region (`env_sim` + `SSmana`) | `env_atmos` sealed-room topology blocks Miasma; Chalice drives `env_rad_source` ward radius; zone state synced to Gateway. |
| **Accounts, Unified Identity (`d:<snowflake>` &harr; `ckey`), JWT &amp; API Keys** | PostgreSQL / SQLite via ReactPHP Sidecar | Approved identity links mirrored to BYOND via `discord_link.dm`. |
| **Skillpoints Bank, Account Knowledge Library, Species Unlocks** | PostgreSQL / SQLite + `tech_levels()` | Append-only account progression hydrated into BYOND `tech_levels()` (`account:<id>`, `char:<id>`). |
| **Work Unit (WU) Currency, Civic Tax Treasury, Market Escrow** | PostgreSQL / SQLite (Double-Entry ACID) | BYOND emits signed idempotent receipts (`POST /internal/world-events`); Sidecar commits immutable `wu_transactions`. |
| **Governance Offices, Elections, Policies &amp; Research Journals** | PostgreSQL / SQLite via ReactPHP Sidecar | Enacted policies pushed to live BYOND zones via `agent_api` (`ia_governance_apply`). |

## Shared Game Data (`data/gamedata/*.json`)

Core definitions are stored once in deterministic JSON under `data/gamedata/` and loaded at startup by **both** BYOND (`code/modules/gamedata/`) and ReactPHP (`sidecar/src/Domain/GameDataLoader.php`):

- `materials.json` — Raw and refined resources (Oak, Ash, Tin, Iron, Copper, Iron Ingot, Coal, Flux, Leather Strip, Wood Handle, Oil, Mana Crystal, Stone Block, Iron Ore, Mithril Ore, Refined Flux).
- `recipes.json` — Abstract Parent Knowledge entries and concrete Recipe Variants (`iron_sword:cast`, `iron_sword:folded`, `iron_sword:tempered`, `iron_ingot:smelt`, `stone_wall_repair:basic`, `chalice_refill:channel`, `guild_ward_pylon:basic`).
- `research_materials.json` — Tradeable research materials, deconstruction drop tables, passive craft drop relevance, and hidden experimental trial parameter spaces.
- `buildings.json` — Settlement structures, workstation contributor slots, Miasma shielding, ward radii, and stamina regen bonuses.
- `species.json` — Species stat modifiers, traits, starter knowledge, and unlockable avian/mount-adapted species.

## Public API Surface (`/api/v1/`)

All JSON responses include `server_time` (ISO-8601). Authentication uses `Authorization: Bearer <jwt>` or `X-API-Key: <key>`.

| Domain | Core Endpoints | Purpose |
|---|---|---|
| **Auth &amp; Identity** | `POST /auth/{register,login,refresh,discord-exchange,link-byond}`, `GET/POST/DELETE /auth/api-keys` | Account auth, Discord-only provisioning (`d:<id>`), BYOND linking, personal bot keys |
| **Account &amp; Legacy** | `GET /account`, `/account/skillpoints`, `/account/knowledge-library`, `/account/characters` | Skillpoint bank, append-only Knowledge Library, living/legacy roster |
| **Characters** | `GET/POST /characters`, `GET/DELETE /characters/{id}`, `/{id}/{stats,expertise,knowledge,inventory,contracts,wallet,research-journal,research-discoveries}` | Creation, retirement, 3-layer character inspection, and trial journals |
| **Contracts** | `GET/POST /contracts`, `GET/PATCH/DELETE /contracts/{id}`, `/{id}/{contribute,withdraw,contributions,approve,invite,trial,trials}` | Declaring, pausing, resuming, cancelling, multi-contributor work, and trials (forwarded to BYOND via `world/Topic` `agent_control`, `swift=1`) |
| **Knowledge** | `GET /knowledge`, `/knowledge/{id}`, `/knowledge/{id}/research-paths` | Parent knowledge, discovered variants, and 3-path research guidance |
| **World State** | `GET /world/{time,zones,events,raids/next}`, `/world/zones/{id}/{buildings,stockpile,mana,chalice,treasury}` | Live settlement status, Chalice charge, Miasma pressure, and raid schedules |
| **Economy** | `GET/POST /market/listings`, `POST /market/buy`, `GET /market/history`, `POST /transfers`, `GET /economy/stats` | WU-priced trade listings, direct transfers, and auditable economic stats |
| **Governance** | `GET /governance/{offices,elections,policies}`, `POST /elections/{id}/vote`, `POST /policies` | Elections, voting, bounded tax rate adjustments (`0–25%`), and civic policies |
| **Realtime** | `WS /api/v1/ws` | Topic fan-out for `character:{id}`, `zone:{id}`, and `world` events |

## Tick Cadences & Lazy Catch-Up

| Cadence | Interval | Responsibilities |
|---|---|---|
| **Fast Tick (`SScontracts`)** | Every `2s` (`20ds`) | Stamina regeneration, active contract effort accrual, infrastructure/Miasma checks, *in absentia* puppet animation, completion, auto-pause/auto-resume, and passive research drops. |
| **Slow Tick (`SScontracts` / World)** | Every `60s` (`600ds`) | Continuation costs, pause decay timers, Chalice mana drain, zone metric sync, and raid/civic timers. |
| **Lazy Catch-Up** | On wake / restart | `catch_up_elapsed(delta_seconds)` deterministically fast-forwards stamina regen, pause decay, and contract completions across restarts or sleeping frontier regions. |
