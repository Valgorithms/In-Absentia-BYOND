# In Absentia

**In Absentia** is a persistent, cooperative, time-gated civilization-building RPG powered by **BYOND (`civ13-core`)** and **Discord**.

Characters live, craft, study, excavate ruins, and maintain the settlement's arcane wards in a shared 2.5D multi-storey world — continuing their declared contracts and Standing Orders physically *in absentia* even after their players disconnect.

Live Wiki: **https://valgorithms.github.io/In-Absentia-BYOND/**

---

## Core Design Pillars

- **True *In Absentia* Presence &amp; Standing Orders**: Declare crafting, gathering, building, repair, channeling, artificing, mentorship, excavation, reclamation, or Great Work contracts from Dream Seeker, Discord Activity, Discord slash commands, or the public REST API — or configure a **Standing Orders** fallback queue so offline citizens automatically keep the Chalice lit and walls repaired.
- **Single-Authority Split-Plane Architecture**:
  - **BYOND (`civ13-core` submodule at `core/`)** owns multi-storey spatial world state, physical items/equipment durability/stockpiles, atomic contract reservation and ticking, 64-bit stream persistence + lazy catch-up, Miasma/Mana environmental simulation (`env_sim`), Town Hall Chalice &amp; Civic Armory, Rune Artificing &amp; Harmonic Runewords, Buried Ruins &amp; Miasma Anomalies, scheduled Demonspawn raids, National Great Works, and Ring 4+ procedural frontier transfers.
  - **ReactPHP API Gateway &amp; Ledger Sidecar (`sidecar/`)** owns cross-region account identity (unified Discord `d:<snowflake>` + BYOND `ckey`), Skillpoints bank, Ancestral Soul Echoes, append-only Account Knowledge Library, double-entry ACID Work Unit (WU) ledger, Escrowed Wages, Treasury Bounties, Commission Buy Orders, secret-safe `???` API redaction, Living Nation Chronicle (`/api/v1/world/chronicle.md`), and the public `/api/v1/*` REST + WebSocket + SSE API.
- **Shared Deterministic Game Data (`data/gamedata/` — 12 Catalogs)**: `materials.json`, `recipes.json`, `research_materials.json`, `buildings.json`, `species.json`, `consumables.json`, `runes.json`, `raids.json`, `governance.json`, `regions.json`, `ruins.json`, and `great_works.json` are defined once in JSON and loaded by both BYOND and ReactPHP.
- **Four First-Class Ways to Play the Same Character**:
  1. **Native BYOND Client (Dream Seeker via `byond-server-manager`)** — full desktop play, multi-storey 2.5D view, pop-out MFD consoles, Discord Social SDK Rich Presence &amp; proximity voice (`config/byond-server-manager.example.json`).
  2. **Discord Activity &amp; Browser WebGL2 (`activity-plugin/` + `core/tools/discord_activity/`)** — zero-install 2.5D playable viewport with a CSP-safe 7-tab drawer (Standing Orders, Equipment, Armory, Bounties, Commissions, Ruins/Anomalies, Great Works, Frontier Rings, Chronicle) and live SSE event streaming.
  3. **Companion Discord Bot ([Valgorithms/DiscordPHP-IA](https://github.com/Valgorithms/DiscordPHP-IA))** — user-installable slash commands (`/ia dashboard|craft|research|civic|legacy|market|govern|raid|artifice|orders|noticeboard|frontier|nation|verify|play`) and self-updating guild Civic Boards built with Discord Components V2.
  4. **Public `/api/v1/*` REST + WebSocket + SSE API** — API-first, bot-friendly interface with personal API keys, OpenAPI 3.1 contract (`sidecar/openapi.yaml`), and walkthrough guide ([`wiki/src/architecture/bot-api-guide.md`](wiki/src/architecture/bot-api-guide.md)).

---

## Repository Structure

```text
In-Absentia-BYOND/
├── core/                   # git submodule -> valzargaming/civ13-core (pinned, read-only)
├── in_absentia.dme         # BYOND project file (includes core/core.dme)
├── code/                   # BYOND DM modules (hooks, contracts, standing orders, equipment, armory, discovery, raids, regions, great works, MFD, agent_actions, smoke tests)
├── config/                 # Operational templates (byond-server-manager.example.json)
├── data/gamedata/          # 12 shared JSON catalogs loaded by both BYOND and ReactPHP
├── maps/                   # Multi-storey Ironhaven map & storey fold manifest
├── icons/                  # Renaissance tiles, workstations, Chalice, citizens, items
├── sidecar/                # ReactPHP /api/v1/* Gateway (REST/WS/SSE), ACID WU Ledger, migrations, OpenAPI, PHPUnit & live E2E
├── activity-plugin/        # Zero-core-edit Node plugin + CSP-safe drawer extending core/tools/discord_activity/server.mjs
├── tools/                  # Offline BYOND smoke runner (run_smoke.py) & CDN asset pack config (assets/packs.json)
├── wiki/                   # 16-page mdBook player, lore, secrets, great works & bot/API documentation
├── docker-compose.yml      # PostgreSQL 16 + ReactPHP Gateway local stack
└── .github/workflows/      # Cross-platform BYOND/PHP/Node CI (ci.yml) + mdBook GitHub Pages deploy (wiki.yml)
```

---

## Quick Start &amp; Verification

### Clone with Submodules

```bash
git clone --recurse-submodules https://github.com/Valgorithms/In-Absentia-BYOND.git
cd In-Absentia-BYOND
```

### 1. Compile, Smoke-Test &amp; Static-Ratchet BYOND World

**Windows (PowerShell):**
```powershell
& 'C:\Program Files (x86)\BYOND\bin\dm.exe' -max_errors 0 in_absentia.dme
py -3 tools/run_smoke.py --byond-bin 'C:\Program Files (x86)\BYOND\bin'
py -3 core/tools/refs/check_refs.py check --dme in_absentia.dme --baseline refs-baseline.json
py -3 core/tools/storeys/check_storey_lookups.py check --dme in_absentia.dme --baseline storey-baseline.json
```

**Linux:**
```bash
DreamMaker -max_errors 0 in_absentia.dme
python3 tools/run_smoke.py --byond-bin "$BYOND_BIN"
python3 core/tools/refs/check_refs.py check --dme in_absentia.dme --baseline refs-baseline.json
python3 core/tools/storeys/check_storey_lookups.py check --dme in_absentia.dme --baseline storey-baseline.json
```

### 2. Run the ReactPHP Gateway Tests &amp; Live Loopback E2E

```powershell
cd sidecar
composer install
# Windows:
php vendor\phpunit\phpunit\phpunit -c phpunit.xml.dist
# Linux/macOS:
vendor/bin/phpunit -c phpunit.xml.dist
# Real DreamDaemon <-> ReactPHP Gateway public API playthrough:
php bin/run-live-e2e.php
```

Or launch PostgreSQL + Gateway locally with Docker:

```bash
docker compose up --build
```

### 3. Run the Discord Activity Plugin Tests

```bash
node --test core/tools/discord_activity/test_server.mjs
node --test activity-plugin/test_ia_panel.mjs
```

### 4. Read or Build the Wiki

```bash
cd wiki
mdbook serve
```

---

## License

This repository is licensed under the **GNU Affero General Public License v3.0 (AGPL-3.0)** — see [LICENSE](LICENSE), matching [`valzargaming/civ13-core`](https://github.com/valzargaming/civ13-core).

The companion Discord bot ([`Valgorithms/DiscordPHP-IA`](https://github.com/Valgorithms/DiscordPHP-IA)) lives in a separate repository communicating exclusively over documented network protocols (`/api/v1/*` and `discord_link`/`discord_bridge`).
