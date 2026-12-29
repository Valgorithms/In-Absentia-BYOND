# Development Status & Roadmap

<div class="ia-callout ia-callout--status">
  <div class="ia-callout-title">Active Implementation: Phases 0–6 &amp; Waves A–D Full-Stack Build</div>
  <p>
    In Absentia is actively implemented, verified on local and GitHub Actions CI (Linux + Windows),
    and deployed across <strong><code>Valgorithms/In-Absentia-BYOND</code></strong> (AGPL-3.0, pinned
    <code>valzargaming/civ13-core</code> submodule) and its companion
    <strong><code>Valgorithms/DiscordPHP-IA</code></strong> Components V2 bot (MIT).
  </p>
</div>

## What Exists Today

### Unified Monorepo (`Valgorithms/In-Absentia-BYOND`)
- **Pinned `civ13-core` Submodule (`core/`)**: Zero-edit integration via `/datum/core_hooks/in_absentia` covering `lazy_ref`, `repository`, `tech_levels`, `rounds/rulesets`, `env_sim` (Miasma + Chalice ward aura + Mana Storms), multi-storey `storeys` + `free_view`, `limbs`, `vehicles/turn_swing`, `save_stream` + `unloaded_store`, `regions` + `transfer_agent`, `mfd`, `agent_api` (`swift=1`), and `discord_*` modules.
- **Shared Game Data (`data/gamedata/*.json` — 12 Catalogs)**: `materials.json` (35), `recipes.json` (40 across Gather/Craft/Build/Research/Secret), `research_materials.json` (15 incl. Lost Research &amp; `regional_drift_keys`), `buildings.json` (7), `species.json` (7 incl. secret deed lineages &amp; transmogrification), `consumables.json` (5 + 4 housing tiers), `runes.json` (6 + 3 secret Harmonic Runewords), `raids.json` (4 archetypes), `governance.json` (4 offices + 4 bounded policies), `regions.json` (3 core/frontier shards + Ring 4+ procedural rules), `ruins.json` (5 ruins + 3 Miasma anomalies), and `great_works.json` (5 National Great Works).
- **BYOND Simulation (`in_absentia.dme`, `code/`, `maps/`, `icons/`)**:
  - Multi-storey `ironhaven_src.dmm` + `maps/storeys.json`, 3-layer `/mob/living/ia_citizen` with Mortal Aging Arc (`YOUTH..ELDER`), equipment slots &amp; durability, Standing Orders *in absentia* autonomy, WU mint caps, anti-exploit retirement gating, live Office Sector Buffs, Town Hall Civic Armory &amp; Minuteman Garrison defense, Secret-Safe Discovery Engine (Buried Ruins, Unidentified Relics, Miasma Anomalies, Harmonic Runewords, Seeded Experimental Drift, Transmogrification, Soul Echoes, Fabled Heirlooms), National Great Works, Ring 4+ Procedural Frontier &amp; Losing Ground, 35 `ia_*` Agent API actions, and offline smoke suite (`tools/run_smoke.py`).
- **ReactPHP Gateway &amp; ACID Ledger Sidecar (`sidecar/`, `docker-compose.yml`)**:
  - Full `/api/v1/*` HTTP + live RFC 6455 WebSocket + SSE (`/api/v1/events/stream`) server with 1:1 `openapi.yaml` parity, PostgreSQL + SQLite migrations (`001`–`004`), secret-redacting `/gamedata/*` &amp; `/knowledge`, Treasury Bounties, Escrowed Contract Wages, Commission Buy Orders, Voter WU &amp; Election Lifecycle guards, Living Nation Chronicle (`/api/v1/world/chronicle.md`), PHPUnit suite, and a **real DreamDaemon &harr; Gateway loopback E2E runner** (`sidecar/bin/run-live-e2e.php`).
- **Discord Activity Plugin (`activity-plugin/`)**:
  - Zero-core-edit Node ESM plugin with authenticated SSE streaming and CSP-safe drawer UI covering Contracts + Standing Orders + Equipment, Craft/Artifice/Teach, Research + Ruins/Anomalies/Runeword Clues, Civic/Armory/Bounties/Great Works/Frontier Rings, Market + Commissions, Governance, and Legacy + Soul Echoes/Heirlooms/Chronicle.
- **Operations, Assets, CI &amp; Live Wiki**:
  - `tools/assets/packs.json`, `config/byond-server-manager.example.json`, 4-job cross-platform CI (`.github/workflows/ci.yml`), automated GitHub Pages deployment (`.github/workflows/wiki.yml`), and this 16-page mdBook wiki.

### Companion Discord Bot (`Valgorithms/DiscordPHP-IA`)
- Full **Discord Components V2 (`IS_COMPONENTS_V2`)** user-installable &amp; guild bot with 15 `/ia` subcommands (`dashboard`, `craft`, `research`, `civic`, `legacy`, `market`, `govern`, `raid`, `artifice`, `verify`, `play`, `orders`, `noticeboard`, `frontier`, `nation`), stateless `custom_id` routing, `civ13-core` link/bridge/voice/tickets adapters, standalone CI, PHPUnit tests, and automated Components V2 payload auditing (`0 errors, 0 warnings`).

## Delivery Ledger

| Milestone | Scope | Status |
|---|---|---|
| **Phases 0–6: Core Engine &amp; Vertical Slice** | Pinned `civ13-core`, multi-storey Ironhaven, contracts, 3-path research, WU ACID ledger, raids, governance, multi-region, artificing, live WS/SSE &amp; DreamDaemon E2E | <span class="ia-badge ia-badge--implemented">Implemented &amp; CI Green</span> |
| **Wave A: Integrity, Aging &amp; Standing Orders** | 0-XP retirement &amp; WU cap fixes, 10 WU voter guard, Treasury Bounties, Gather/Build contracts, Office Buffs, Mortal Aging Arc, Standing Orders | <span class="ia-badge ia-badge--implemented">Implemented</span> |
| **Wave B: Gear, Armory &amp; Market Depth** | Equipment durability, Civic Armory &amp; Minuteman Garrison raid integration, Escrowed Contract Wages, Commission Buy Orders | <span class="ia-badge ia-badge--implemented">Implemented</span> |
| **Wave C: Secret-Safe Discovery** | `???` redaction, Syncretic/Phenomenon variants, Buried Ruins/Relics/Lost Research, Miasma Anomalies, Harmonic Runewords, Seeded Drift, Secret Lineages, Transmogrification, Soul Echoes &amp; Fabled Heirlooms | <span class="ia-badge ia-badge--implemented">Implemented</span> |
| **Wave D: Nation Endgame** | 5 National Great Works, Ring 4+ Procedural Frontier &amp; Losing Ground Miasma pushback, Living Nation Chronicle (`/chronicle.md` &amp; Discord export) | <span class="ia-badge ia-badge--implemented">Implemented</span> |
