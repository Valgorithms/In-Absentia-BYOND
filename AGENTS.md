# AGENTS.md — Contributor & Agent Guidelines

This document defines architectural boundaries, invariants, and verification commands for human contributors and coding agents working in `In-Absentia-BYOND`.

---

## 1. Architectural Boundaries

- **`core/` is a read-only `civ13-core` git submodule.** Never edit files inside `core/`. Integrate with `civ13-core` exclusively through `/datum/core_hooks/in_absentia` (`code/hooks/ia_core_hooks.dm`), registered subsystems/actions, and the Discord Activity plugin hook (`activity-plugin/`).
- **Single Source of Truth for Game Data**: `data/gamedata/*.json` (`materials.json`, `recipes.json`, `research_materials.json`, `buildings.json`, `species.json`) is loaded by **both** BYOND (`code/modules/gamedata/`) and ReactPHP (`sidecar/src/Domain/GameDataLoader.php`). Keep `schema_version`, IDs, and field names deterministic and backwards-compatible across both consumers.
- **Dual-Authority Split**:
  - **BYOND** is authoritative for spatial state, physical items/workstations, atomic contract validation/reservation/ticking, Miasma/Mana (`env_sim`), Town Hall Chalice, and raids.
  - **ReactPHP Sidecar (`sidecar/`)** is authoritative for accounts, Discord/BYOND identity links, Skillpoints, Account Knowledge Library, double-entry ACID Work Unit (WU) transactions, market escrow, governance records, and Research Journals.
- **Companion Bot Separation**: The Discord bot lives in `Valgorithms/DiscordPHP-IA` (MIT) and communicates strictly over `/api/v1/*` and `civ13-core`'s documented `discord_link` / `discord_bridge` protocols.

---

## 2. BYOND DM Coding Rules (`code/`, `in_absentia.dme`)

1. **Zero Errors, Zero Warnings**: `in_absentia.dme` must compile cleanly with `-max_errors 0` and produce `0 errors, 0 warnings` on both Windows and Linux.
2. **No Eager Global List Initializers**: Never initialize global associative/populated lists eagerly at file scope in ways that break BYOND initialization order. Use lazy initialization procs (e.g., load `data/gamedata/*.json` on first access or in subsystem init).
3. **No Raw Persistent Object References**: Saved datums (`/datum/ia_contract`, buildings, characters, items) must reference other persistent objects via `lazy_ref` + `repository(...)`, never raw object pointers. Verified by `core/tools/refs/check_refs.py`.
4. **Storey-Safe Tile Lookups**: Respect `civ13-core` multi-storey lookup helpers; verified by `core/tools/storeys/check_storey_lookups.py`.
5. **Lifecycle Guards**: Always guard cached or deferred datum accesses with `QDELETED(x)` before dereferencing.
6. **Agent API Actions**: Expose external mutations as `/datum/agent_action/ia_*` subtypes on `core/modules/agent/agent_api.dm` supporting `swift=1` low-latency loopback calls.

---

## 3. ReactPHP Sidecar Rules (`sidecar/`)

1. **PHP 8.3+ Compatibility**: Code must run cleanly on PHP 8.3 through PHP 8.6+.
2. **Dual DB Driver Support**: Production targets PostgreSQL 16; offline CI and unit/integration tests must run cleanly on SQLite PDO without requiring a running Postgres instance.
3. **Fail-Closed Auth & Idempotent Ledger**:
   - Reject missing/invalid JWTs, API keys, gateway secrets, and webhook tokens with `401`/`403`.
   - Every WU mint, tax split, and skillpoint refund triggered by world events must enforce `ledger_idempotency_keys` and double-entry balance invariants.
4. **OpenAPI Fidelity**: Keep `sidecar/openapi.yaml` synchronized with `sidecar/src/Api/Router.php` and `sidecar/src/Bridge/TopicClient.php` synchronized with BYOND's `ia_*` agent actions.

---

## 4. Discord Activity Plugin Rules (`activity-plugin/`)

1. **Zero Core Edits**: Extend `core/tools/discord_activity/server.mjs` only via its documented plugin/public directory configuration.
2. **Strict CSP Compliance**: Never emit inline `<script>` tags, `javascript:` URLs, or inline `on*` event attributes (`onclick`, `onchange`, etc.) in `activity-plugin/public/`.
3. **Fail-Closed Proxy**: Never expose gateway secrets to the browser; forward verified Discord user identities over loopback only when authenticated and configured.

---

## 5. Windows Environment Conventions

- **Python**: Always invoke `py -3` on Windows (never bare `python` or `python3`).
- **PHPUnit**: On Windows, run `php vendor\phpunit\phpunit\phpunit -c phpunit.xml.dist` (never `php vendor\bin\phpunit`).
- **GitHub CLI**: Use bare `gh`.
- **Line Endings**: `.gitattributes` enforces LF for text files across Windows and Linux.

---

## 6. Verification Checklist

Run all applicable checks before opening a PR or marking a milestone complete:

```powershell
# 1. Validate shared gamedata JSON
py -3 -c "import glob, json; [json.load(open(f, encoding='utf-8')) for f in sorted(glob.glob('data/gamedata/*.json'))]; print('GAMEDATA OK')"

# 2. Compile BYOND world (0 errors, 0 warnings)
& 'C:\Program Files (x86)\BYOND\bin\dm.exe' -max_errors 0 in_absentia.dme

# 3. Run BYOND offline smoke probes
py -3 tools/run_smoke.py --byond-bin 'C:\Program Files (x86)\BYOND\bin'

# 4. Run civ13-core static ratchets
py -3 core/tools/refs/check_refs.py check --dme in_absentia.dme --baseline refs-baseline.json
py -3 core/tools/storeys/check_storey_lookups.py check --dme in_absentia.dme --baseline storey-baseline.json

# 5. Run ReactPHP Sidecar PHPUnit suite
Push-Location sidecar; php vendor\phpunit\phpunit\phpunit -c phpunit.xml.dist; Pop-Location

# 6. Run Discord Activity proxy & plugin tests
node --test core/tools/discord_activity/test_server.mjs
node --test activity-plugin/test_ia_panel.mjs
```
