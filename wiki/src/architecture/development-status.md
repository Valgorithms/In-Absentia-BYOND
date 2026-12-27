# Development Status & Roadmap

<div class="ia-callout ia-callout--status">
  <div class="ia-callout-title">Active Implementation: Phases 0–6 Vertical &amp; Full-Stack Build</div>
  <p>
    In Absentia is actively implemented and verified across all four runtimes in
    <strong><code>Valgorithms/In-Absentia-BYOND</code></strong> (AGPL-3.0, pinned
    <code>valzargaming/civ13-core</code> submodule) and its companion
    <strong><code>Valgorithms/DiscordPHP-IA</code></strong> Components V2 bot (MIT).
  </p>
</div>

## What Exists Today

### Unified Monorepo (`Valgorithms/In-Absentia-BYOND`)
- **Pinned `civ13-core` Submodule (`core/`)**: Zero-edit integration via `/datum/core_hooks/in_absentia` covering `lazy_ref`, `repository`, `tech_levels`, `rounds/rulesets`, `env_sim` (Miasma + Chalice ward aura + Mana Storms), multi-storey `storeys` + `free_view`, `limbs`, `vehicles/turn_swing`, `save_stream` + `unloaded_store`, `regions` + `transfer_agent`, `mfd`, `agent_api` (`swift=1`), `discord_link` / `discord_bridge` / `discord_voice` / `discord_tickets` / `discord_activity`.
- **Shared Game Data (`data/gamedata/*.json` — 10 Catalogs)**: `materials.json`, `recipes.json`, `research_materials.json`, `buildings.json`, `species.json`, `consumables.json`, `runes.json`, `raids.json`, `governance.json`, and `regions.json` — cross-reference validated and loaded deterministically by both BYOND and ReactPHP.
- **BYOND World (`in_absentia.dme`, `code/`, `maps/`, `icons/`)**:
  - Multi-storey `ironhaven_src.dmm` (Vault Cellar, Ground Ironhaven + Frontier, Upper Council Hall) + `maps/storeys.json`, 3-layer `/mob/living/ia_citizen`, `/datum/ia_contract` + `SScontracts` + *in absentia* `contract_worker`, 64-bit stream persistence + `catch_up_elapsed()`, consumables &amp; housing rest buffs, supply wagons &amp; rideable mounts, 3-path Research + Variant Discovery + `TEACH_KNOWLEDGE` mentorship, `SSraids` Demonspawn waves + Miasma wall-breach pauses, `RECLAIM_TERRITORY` + multi-region transfer, `ARTIFICE_RUNE` + Mana Storms, MFD consoles, 25 `ia_*` Agent API actions, and offline smoke suite (`tools/run_smoke.py`).
- **ReactPHP Gateway &amp; ACID Ledger Sidecar (`sidecar/`, `docker-compose.yml`)**:
  - Full `/api/v1/*` HTTP + live RFC 6455 WebSocket + SSE (`/api/v1/events/stream`) server with 1:1 `openapi.yaml` parity, PostgreSQL + SQLite dual-driver migrations (`001`–`003`), `ia-sidecars.php` supervisor, `TopicClient` (`swift=1`), idempotent double-entry WU ledger, audit snapshots, concurrency tests, PHPUnit suite, and a **real DreamDaemon &harr; Gateway loopback E2E runner** (`sidecar/bin/run-live-e2e.php`).
- **Discord Activity Plugin (`activity-plugin/`)**:
  - Zero-core-edit Node ESM plugin with authenticated SSE streaming (`/api/ia/stream`) and a 7-tab CSP-safe drawer (**Contracts**, **Craft/Artifice/Teach**, **Research**, **Civic/Raids/Regions**, **Market**, **Governance**, **Legacy**) verified with `node --test`.
- **Operations, Assets &amp; CI**:
  - `tools/assets/packs.json` (`civ13-core` `build_packs.py` schema), `config/byond-server-manager.example.json` (Discord Social SDK presence &amp; voice lobbies), `.github/workflows/ci.yml`, `.github/workflows/wiki.yml`, and this mdBook wiki.

### Companion Discord Bot (`Valgorithms/DiscordPHP-IA`)
- Full **Discord Components V2 (`IS_COMPONENTS_V2`)** user-installable &amp; guild bot (`/ia dashboard`, `/ia craft`, `/ia research`, `/ia civic`, `/ia legacy`, `/ia market`, `/ia govern`, `/ia raid`, `/ia artifice`, `/ia verify`, `/ia play`), stateless `custom_id` routing, `discord_link` / `discord_bridge` / `discord_voice` / `discord_tickets` adapters, standalone CI, PHPUnit tests, and automated Components V2 payload auditing (`0 errors, 0 warnings`).

## Phased Delivery Status

| Phase | Milestone Goal | Status |
|---|---|---|
| **Phase 0: Scaffolding &amp; CI** | Repo bootstrap, pinned `civ13-core`, shared JSON schemas, cross-platform CI | <span class="ia-badge ia-badge--implemented">Implemented</span> |
| **Phase 1: Ironhaven Core Vertical Slice** | Playable Ironhaven settlement, contracts, *in absentia* puppet, `/api/v1/*`, Activity &amp; V2 Bot | <span class="ia-badge ia-badge--implemented">Implemented</span> |
| **Phase 2: World, Commitment &amp; Miasma** | Multi-storey map, 64-bit stream saves + catch-up, consumables/housing, wagons/mounts, Miasma breaches | <span class="ia-badge ia-badge--implemented">Implemented</span> |
| **Phase 3: Three-Path Research &amp; Mentorship** | Deconstruction, experimental trials + journal, passive drops, variant discovery, formal teaching | <span class="ia-badge ia-badge--implemented">Implemented</span> |
| **Phase 4: Economy, Market &amp; Legacy** | Double-entry WU ledger, market escrow, transfers, Guild Mage reincarnation, Skillpoints &amp; Library | <span class="ia-badge ia-badge--implemented">Implemented</span> |
| **Phase 5: Scheduled Raids, Governance &amp; Multi-Region** | `SSraids` Demonspawn waves, wall breach &amp; repair loop, offices/elections/policies, Miasma reclamation &amp; region transfer | <span class="ia-badge ia-badge--implemented">Implemented</span> |
| **Phase 6: Artificing, Streaming &amp; Bot Audit** | Rune artificing &amp; instability, Mana Storms, live WS/SSE streaming, asset packs, launcher config, live DreamDaemon E2E | <span class="ia-badge ia-badge--implemented">Implemented</span> |
