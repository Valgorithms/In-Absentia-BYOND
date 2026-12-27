# In Absentia

**In Absentia** is a persistent, cooperative, time-gated civilization-building RPG powered by **BYOND (`civ13-core`)** and **Discord**.

Characters live, craft, study, and maintain the settlement's arcane wards in a shared 2.5D multi-storey world — continuing their declared contracts physically *in absentia* even after their players disconnect.

---

## Core Design Pillars

- **True *In Absentia* Presence**: Declare a crafting, repair, channeling, or research contract from Dream Seeker, Discord Activity, Discord slash commands, or the public REST API — your character stays physically at the workstation in the live BYOND world, draining stamina into the effort bucket, resting when spent, and resuming automatically on recovery.
- **Single-Authority Split-Plane Architecture**:
  - **BYOND (`civ13-core` submodule at `core/`)** owns spatial world state, multi-storey buildings, physical items and stockpiles, atomic contract reservation and ticking, Miasma/Mana environmental simulation (`env_sim`), Town Hall Chalice wards, and scheduled raids.
  - **ReactPHP API Gateway & Ledger Sidecar (`sidecar/`)** owns cross-region account identity (unified Discord `d:<snowflake>` + BYOND `ckey`), Skillpoints bank, append-only Account Knowledge Library, double-entry ACID Work Unit (WU) ledger, market escrow, governance offices/elections, Research Journals, and the public `/api/v1/*` REST + WebSocket API.
- **Shared Deterministic Game Data (`data/gamedata/`)**: Materials, Recipe Variants, Research Materials & Experimental Trial Spaces, Buildings, and Species are defined once in JSON and loaded by both BYOND and ReactPHP.
- **Four First-Class Ways to Play the Same Character**:
  1. **Native BYOND Client (Dream Seeker)** — full desktop play, multi-storey 2.5D view, pop-out MFD consoles.
  2. **Discord Activity & Browser WebGL2 (`activity-plugin/` + `core/tools/discord_activity/`)** — zero-install 2.5D playable viewport with an In Absentia Contracts/Craft/Research/Civic/Legacy drawer and Discord-only `d:<snowflake>` support.
  3. **Companion Discord Bot ([Valgorithms/DiscordPHP-IA](https://github.com/Valgorithms/DiscordPHP-IA))** — user-installable + guild civic boards built with Discord Components V2.
  4. **Public `/api/v1/*` REST + WebSocket API** — API-first, bot-friendly interface with personal API keys and OpenAPI 3.1 contract (`sidecar/openapi.yaml`).

---

## Repository Structure

```text
In-Absentia-BYOND/
├── core/                   # git submodule -> valzargaming/civ13-core (pinned, read-only)
├── in_absentia.dme         # BYOND project file (includes core/core.dme)
├── code/                   # In Absentia BYOND DM modules, core_hooks, contracts, magic, MFD, agent_actions, smoke tests
├── data/gamedata/          # Shared JSON definitions (materials, recipes, research_materials, buildings, species)
├── maps/                   # Playable settlement maps (Ironhaven Core) & storey manifests
├── icons/                  # Renaissance tiles, workstations, Chalice, citizens, items
├── sidecar/                # ReactPHP /api/v1/* Gateway, ACID WU Ledger, Postgres/SQLite migrations, OpenAPI & PHPUnit suite
├── activity-plugin/        # Zero-core-edit plugin extending core/tools/discord_activity/server.mjs
├── tools/                  # Offline BYOND smoke runner and helper scripts
├── wiki/                   # mdBook player, lore, and architecture documentation
├── docker-compose.yml      # PostgreSQL 16 + ReactPHP Gateway local stack
└── .github/workflows/      # Cross-platform BYOND, sidecar PHPUnit, and Activity plugin CI
```

---

## Quick Start & Verification

### Clone with Submodules

```bash
git clone --recurse-submodules https://github.com/Valgorithms/In-Absentia-BYOND.git
cd In-Absentia-BYOND
```

### 1. Compile & Smoke-Test BYOND World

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

### 2. Run the ReactPHP Gateway & Ledger Sidecar Tests

```powershell
cd sidecar
composer install
# Windows:
php vendor\phpunit\phpunit\phpunit -c phpunit.xml.dist
# Linux/macOS:
vendor/bin/phpunit -c phpunit.xml.dist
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
