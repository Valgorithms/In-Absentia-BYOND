# Development Status & Roadmap

<div class="ia-callout ia-callout--status">
  <div class="ia-callout-title">Active Implementation: Phase 0 &amp; Phase 1 Vertical Slice ("Ironhaven Core")</div>
  <p>
    In Absentia has transitioned from design documents into an active, executable multi-runtime
    implementation in <strong><code>Valgorithms/In-Absentia-BYOND</code></strong> (AGPL-3.0, built on
    the pinned <code>valzargaming/civ13-core</code> submodule) alongside the companion
    <strong><code>Valgorithms/DiscordPHP-IA</code></strong> Components V2 bot (MIT).
  </p>
</div>

## What Exists Today

### Unified Monorepo (`Valgorithms/In-Absentia-BYOND`)
- **Pinned `civ13-core` Submodule (`core/`)**: Reuses `civ13-core` datums (`lazy_ref`, `repository`, `hooks`), `tech_levels`, `rounds/rulesets`, `env_sim` (Miasma &amp; Chalice ward aura), `mfd`, `agent_api` (`swift=1`), `discord_link` / `discord_bridge` / `discord_activity`, and 64-bit `savestream` without modifying `core/`.
- **Shared Game Data (`data/gamedata/*.json`)**: Deterministic schemas for `materials.json`, `recipes.json`, `research_materials.json`, `buildings.json`, and `species.json` consumed by both BYOND and ReactPHP.
- **BYOND Simulation (`in_absentia.dme`, `code/`, `maps/`, `icons/`)**:
  - `/datum/core_hooks/in_absentia`, 3-layer `/mob/living/ia_citizen`, `/datum/ia_contract` + `SScontracts` + `/datum/component/contract_worker` (*in absentia* puppet), Ironhaven Core settlement (Town Hall + Chalice, Basic Forge + Anvil + Stockpile, Analysis Bench, Guild Sanctum, Miasma perimeter), 3-path research engine, MFD consoles, `ia_*` Agent API actions, and automated DreamDaemon smoke probes (`tools/run_smoke.py`).
- **ReactPHP Gateway &amp; ACID Ledger Sidecar (`sidecar/`, `docker-compose.yml`)**:
  - Full `/api/v1/*` HTTP + WebSocket server (`openapi.yaml`), PostgreSQL + SQLite dual-driver migrations (`001_init.sql`, `002_discord_identity_and_ledger.sql`), async/mockable BYOND `world/Topic` client (`swift=1`), idempotent double-entry WU ledger, Account Knowledge Library &amp; Skillpoints service, Market &amp; Governance services, and offline PHPUnit suite.
- **Discord Activity Plugin (`activity-plugin/`)**:
  - Zero-core-edit Node ESM plugin + strict CSP-safe drawer UI (`Contracts`, `Craft`, `Research`, `Civic`, `Legacy`) extending `core/tools/discord_activity/server.mjs`, verified with `node --test`.
- **Cross-Platform CI (`.github/workflows/ci.yml`)**:
  - Zero-error/zero-warning DreamMaker compilation and offline smoke probes on Linux &amp; Windows, `civ13-core` `check_refs` and `check_storey_lookups` ratchets, sidecar PHPUnit suite, and Activity plugin `node --test`.
- **Player &amp; Architecture Wiki (`wiki/`)**: This mdBook documentation site.

### Companion Discord Bot (`Valgorithms/DiscordPHP-IA`)
- **Discord Components V2 (`IS_COMPONENTS_V2`)**: User-installable `/ia dashboard`, `/ia craft`, `/ia research` (with Experimental Trial Modal &amp; Research Journal `File` export), `/ia legacy`, `/ia verify`, `/ia play`, and self-updating Guild Civic Boards with stateless `custom_id` routing and offline V2 payload auditing.

## Phased Implementation Roadmap

| Phase | Milestone Goal | Key Scope | Status |
|---|---|---|---|
| **Phase 0: Scaffolding &amp; CI** | Repo bootstrap &amp; pinned `civ13-core` | Submodule `core/`, `in_absentia.dme`, `data/gamedata/*.json`, `sidecar/` gateway foundation, cross-platform CI, updated wiki. | <span class="ia-badge ia-badge--implemented">Implemented</span> |
| **Phase 1: Ironhaven Core Vertical Slice** | End-to-end playable loop across BYOND + Discord | Town Hall + Chalice + Forge + Analysis Bench, 3-layer characters, crafting &amp; Chalice contracts, *in absentia* worker puppet, `/api/v1/*` Gateway, Discord Activity drawer, and Components V2 bot views. | <span class="ia-badge ia-badge--wip">Active Vertical Slice</span> |
| **Phase 2: World, Commitment &amp; Miasma** | Full tactical depth &amp; persistence | All 4 commitment categories, all 4 pause reasons &amp; decay, startup/continuation costs, cancellation recovery, multi-contributor modes, `env_sim` Miasma breaches, 64-bit `savestream` + lazy catch-up, encumbrance &amp; mounts. | <span class="ia-badge ia-badge--wip">Foundation Wired</span> |
| **Phase 3: Three-Path Research &amp; Variants** | Discovery &amp; knowledge economy | Deconstruction, Experimental Trials + Research Journal + Discord V2 Trial Modal, passive drops, Knowledge Completion, tradeable Research Materials, variant discovery. | <span class="ia-badge ia-badge--wip">Foundation Wired</span> |
| **Phase 4: Economy, Market &amp; Legacy** | WU economy &amp; mortal reincarnation loop | Double-entry `wu_transactions`, market escrow, direct transfers, Guild Mage Reincarnation Altar, permanent death &amp; voluntary retirement, Skillpoint refunds, Account Knowledge Library, unlockable species. | <span class="ia-badge ia-badge--wip">Foundation Wired</span> |
| **Phase 5: Scheduled Raids, Governance &amp; Multi-Region** | Cooperative threat &amp; political meta-game | `SSraids` demonspawn waves, structural damage &amp; wall repair contracts, Governance elections/taxation/treasury policies, Miasma territory reclamation to linked `civ13-core` regions. | <span class="ia-badge ia-badge--designed">Planned</span> |
| **Phase 6: Artificing, Polish &amp; Public Bot Audit** | Magic depth, performance &amp; open API guarantee | Mana infusion &amp; over-infusion blowback, rune artificing, CDN asset packs, `byond-server-manager` + Discord Social SDK presence/voice, live `curl`-only playthrough &amp; load audit. | <span class="ia-badge ia-badge--designed">Planned</span> |

## Architectural Decisions Settled

Several open questions from the original `01-game-design.md` specification are now resolved in the unified architecture:

- **Unified Simulation + Ledger Split**: Replaced the earlier dual Go/PHP backends and custom `webview-bun` shell with **BYOND (`civ13-core`)** + **ReactPHP Gateway/Ledger Sidecar** + **Discord Activity &amp; Components V2 Bot**.
- **Shared JSON Game Data**: Recipes, materials, research spaces, buildings, and species live in `data/gamedata/*.json` and are loaded deterministically by both runtimes.
- **Database Strategy**: PostgreSQL 16 in production (`docker-compose.yml`) paired with an automatic SQLite PDO adapter for zero-dependency offline CI and unit/integration tests.
- **Licensing Boundary**: The BYOND game monorepo (`In-Absentia-BYOND`) is licensed under **AGPL-3.0** matching `civ13-core`, while the companion bot (`DiscordPHP-IA`) communicates strictly over network APIs and stays **MIT**.
