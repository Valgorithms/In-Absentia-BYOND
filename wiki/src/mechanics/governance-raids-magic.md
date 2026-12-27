# Governance, Raids & Magic

<span class="ia-badge ia-badge--implemented">Implemented (Phase 2–6 Catalogs &amp; Simulation)</span>

Without direct PvP combat, tension in In Absentia comes from two forces: **internal political governance** over shared civic resources, and **external scheduled Demonspawn raids** + **frontier Miasma** that test whether a zone's fortifications and Town Hall Chalice can hold.

## Political Governance (`data/gamedata/governance.json`)

### Civic Offices &amp; Eligibility
Offices are term-limited (`14` days) and require account prestige and civic Work Unit contributions. Each office grants a passive sector buff and bounded policy powers:

| Office | Sector Buff | Eligibility | Powers |
|---|---|---|---|
| **Guildmaster of the Forge** (`guildmaster_smith`) | Smithing `+8%` efficiency, `+5%` quality | `50` prestige, `30 WU` | `building_priority`, `trade_regulation` |
| **High Arcanist of the Chalice** (`high_arcanist`) | Arcanism `+8%` efficiency, `-10%` Chalice decay | `60` prestige, `30 WU` | `building_designation`, `building_priority` |
| **Civic Steward** (`civic_steward`) | Civic `+5%` efficiency, `+5%` stamina regen | `40` prestige, `25 WU` | `tax_rate`, `building_priority`, `building_designation`, `trade_regulation` |
| **Warden Marshal** (`warden_marshal`) | Masonry `+10%` efficiency, `+12%` raid wall mitigation | `50` prestige, `30 WU` | `building_priority`, `building_designation` |

### Bounded Policies &amp; Transparent Civic Treasury
- **`tax_rate`**: Strictly bounded between **`0%` and `25%`** (`0.00–0.25`, default `5%`). Enacted changes sync immediately to the live BYOND zone via `ia_governance_apply` and adjust the WU tax split on every subsequent contract completion.
- **`building_priority`**: `balanced`, `defense`, `industry`, `research`, `housing`, or `arcane`.
- **`building_designation`**: `public`, `guild_reserved`, or `emergency_only`.
- **`trade_regulation`**: `open_market`, `strategic_reserve`, or `research_subsidy`.
- **Transparent Civic Treasury**: Funded by WU taxation and publicly auditable at `GET /api/v1/world/zones/{id}/treasury`.

## Scheduled Demonspawn Raids (`data/gamedata/raids.json`)

Coordinated Demonspawn waves strike settlements on fixed real-world schedules (`SSraids`), scaling dynamically by **zone prosperity (`0.25`)**, **infrastructure density (`0.30`)**, **average expertise (`0.20`)**, and **stored magical reserves (`0.25`)**. A charged **Town Hall Chalice** mitigates up to `50%` of raid threat.

### Demonspawn Archetypes

| Archetype | Tier | HP | Wall Damage | Threat | Notable Loot |
|---|---|---|---|---|---|
| **Ash Imp** (`ash_imp`) | 1 | `35` | `12` | `4` | Coal, Arcane Essence |
| **Miasma Hound** (`miasma_hound`) | 1 | `65` | `20` | `7` | Arcane Essence, Mana Crystal |
| **Breach Brute** (`breach_brute`) | 2 | `140` | `55` | `14` | Iron Ore, Demon Ichor, Refined Flux |
| **Dread Warden** (`dread_warden`) | 3 | `260` | `85` | `26` | Demon Ichor, Mithril Ore, Mana Crystal |

### Defense Prep, Wall Breaches &amp; Recovery
- **Cooperative Prep**: `OPEN` contracts (`stone_wall_repair:basic`, `chalice_refill:channel`) let any citizen reinforce walls or overcharge the Chalice before impact.
- **Breach Consequence**: If Demonspawn shatter a `wall_segment`, **frontier Miasma seeps through the breach**, automatically pausing dependent workshops as `INFRASTRUCTURE_UNAVAILABLE`. Completing an emergency `stone_wall_repair:basic` contract reseals the room and auto-resumes paused contracts!
- **Victory Rewards**: Prestige gain, rare crafting loot (`arcane_essence`, `demon_ichor`, `mithril_ore`), and stabilized frontier wards.

## The Magic System, Chalice &amp; Rune Artificing (`data/gamedata/runes.json`)

### 1. Town Hall Chalice, Miasma &amp; Mana Storms
- The **Town Hall Chalice** drives a `civ13-core` `env_rad_source` ward aura whose radius and `resurrection_stability()` scale directly with its charge.
- Periodic **Mana Storms / Miasma Surges** (`ss_env_radiation` flare cycles) spike ambient Miasma pressure and reward high-charge wards.
- **Miasma Reclamation**: Completing `RECLAIM_TERRITORY` (`guild_ward_pylon:basic`) clears Miasma along frontier borders and opens regional travel portals (`data/gamedata/regions.json`: `ironhaven` &rarr; `ashen_frontier` &rarr; `mithril_deep`).

### 2. Mana Infusion &amp; Over-Infusion Rupture
Physical items carry a `/datum/component/mana_infused` gauge (`stored_mana / max_mana_capacity`). Exceeding safe allocation ratios (`> 85%` strained, `> 100%` unstable) accelerates structural degradation and risks catastrophic rupture, venting stored mana back into the zone pool.

### 3. Rune Artificing (`ARTIFICE_RUNE`)
Artificers at a Guild Sanctum `artificing_table` bind balanced runes (`artifice_rune:bind`):

| Rune | Mana Cost | Cap | Instability Weight | Effect |
|---|---|---|---|---|
| **Rune of Sharpness** (`rune_sharpness`) | `12` | `30` | `1.1` | `+15` edge power, `+10%` quality bonus |
| **Rune of Durability** (`rune_durability`) | `10` | `25` | `0.8` | `1.35×` integrity, `-25%` wear |
| **Rune of Warding** (`rune_warding`) | `16` | `40` | `1.0` | `+35%` Miasma resist, `+12` ward strength |
| **Rune of Haste** (`rune_haste`) | `18` | `45` | `1.4` | `+12%` contract efficiency, `+2` DEX |
| **Rune of Channeling** (`rune_channeling`) | `15` | `50` | `1.2` | `1.25×` Chalice transfer, `+15%` mana efficiency |
| **Rune of Lantern Light** (`rune_light`) | `6` | `15` | `0.5` | `+5` light radius, Miasma visibility |
