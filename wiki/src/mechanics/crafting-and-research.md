# Recipe Variants, Research &amp; Mentorship

<span class="ia-badge ia-badge--implemented">Implemented (Shared JSON Catalogs &amp; 3-Path Engine)</span>

Crafting in In Absentia is not a single static recipe list. Each parent Knowledge entry can branch into **multiple valid recipe variants**, and acquiring the Knowledge to initiate them is powered by a **two-stage research economy** built around physical, tradeable **Research Materials** — plus **Formal Mentorship** between citizens.

## Recipe Variants (`data/gamedata/recipes.json`)

A parent Knowledge concept (such as `iron_sword`) is abstract and not directly craftable. Instead, crafters learn and execute concrete **variants**, each with distinct materials, infrastructure, effort cost, research prerequisites, and **quality ceiling**.

### Example: Three Variants of `iron_sword`

| Variant | Technique &amp; Infrastructure | Base Effort | Quality Ceiling | Research Materials Needed |
|---|---|---|---|---|
| **Cast Iron Blade** (`iron_sword:cast`) | `cast_and_grind` &bull; Basic forge, grinding wheel | `80` | `FINE` | `iron_metallurgy ×3`, `casting ×2`, `hilting ×1` |
| **Tempered Iron Blade** (`iron_sword:tempered`) | `forge_and_temper` &bull; Basic forge, anvil, tempering oven | `120` | `EXCEPTIONAL` | `iron_metallurgy ×4`, `edge_geometry ×2`, `hilting ×1`, `tempering ×3` |
| **Folded Iron Blade** (`iron_sword:folded`) | `fold_and_quench` &bull; Advanced forge, anvil, quench tank | `160` | `MASTERWORK` | `iron_metallurgy ×5`, `fold_forging ×4`, `edge_geometry ×3`, `hilting ×1`, `quenching ×2` |

### Tier 1–3 Expanded Production Catalog

Beyond iron blades and smelting (`iron_ingot:smelt`), settlements unlock specialized recipes across cooking, apothecary, carpentry, masonry, arcanism, and civic mentorship:

| Variant | Discipline | Tier | Quality Ceiling | Role |
|---|---|---|---|---|
| **Hearth Bread** (`hearth_bread:bake`) | Cooking | 1 | `SUPERIOR` | Non-lethal stamina regen &amp; efficiency food buff |
| **Repair Stone Wall** (`stone_wall_repair:basic`) | Masonry | 1 | `SUPERIOR` | `OPEN` raid defense &amp; Miasma breach sealing |
| **Channel Chalice** (`chalice_refill:channel`) | Arcanism | 1 | `EXCEPTIONAL` | `OPEN` cooperative Town Hall Chalice ward refill |
| **Formal Mentorship** (`teach_knowledge:mentor`) | Civic | 1 | `SUPERIOR` | `TEACH_KNOWLEDGE` contract transferring a variant to an apprentice |
| **Brew Vigor Tonic** (`vigor_tonic:brew`) | Apothecary | 2 | `EXCEPTIONAL` | High-potency stamina regen, efficiency &amp; Miasma resist tonic |
| **Build Supply Wagon** (`supply_wagon:build`) | Carpentry | 2 | `EXCEPTIONAL` | Fuel-burning heavy cargo wagon (`turn_swing`) for frontier logistics |
| **Erect Guild Ward Pylon** (`guild_ward_pylon:basic`) | Arcanism | 2 | `MASTERWORK` | `RECLAIM_TERRITORY` contract pushing back Miasma &amp; opening regions |
| **Bind Artificing Rune** (`artifice_rune:bind`) | Arcanism | 2 | `MASTERWORK` | `ARTIFICE_RUNE` contract etching balanced runes into items |
| **Folded Mithril Blade** (`mithril_blade:folded`) | Smithing | 3 | `MASTERWORK` | End-tier arcane metal blade forged at an Advanced Forge with high mana |

### Variant Discovery
Hidden variants are revealed through four triggers tracked per character (`GET /api/v1/characters/{id}/discoveries`):
- **`ENCOUNTER`**: Inspecting or deconstructing an item crafted via that variant.
- **`RESEARCH_CLUE`**: Close or partial matches during experimental trials.
- **`EXPERTISE`**: Reaching discipline expertise thresholds.
- **`CROSS_POLLINATION`**: Learning a related variant in an adjacent discipline.

## Research Materials: Tradeable Understanding

Research produces **physical items** stored in your inventory (`data/gamedata/research_materials.json`), spanning metallurgy, casting, hilting, fold-forging, edge geometry, quenching, tempering, mithril crystallography, apothecary distillation, wainwright joinery, rune-binding, and guild pedagogy.

- **Tradeable**: Buy, sell, and stockpile them on the WU market like any other resource.
- **Cross-disciplinary**: `technique_research:hilting` drops from swords, axes, and tools alike.
- **Specialist Career**: Dedicated researchers can supply crafters who prefer focusing on production.

## Two-Stage Knowledge Acquisition

```text
Stage 1: Research Activity (3 Paths)  →  Produces physical Research Materials
Stage 2: Knowledge Completion Contract →  Consumes Research Materials → Grants Knowledge
```

### Path 1: Deconstruction Research
Consume existing items at an Analysis Bench to extract research materials:

```text
effective_chance = base_chance × quality_multiplier × expertise_multiplier
```

Quality scales drop odds from `CRUDE` (`0.5×`) up to `MASTERWORK` (`2.0×`).

### Path 2: Experimental Research
At an Analysis Bench, submit parameter combinations (temperature, technique, quench medium, flux ratio, grounding, steep heat, etc.) via MFD, Discord Components V2 Trial Modal, Discord Activity, or `POST /api/v1/contracts/{id}/trial`. The server evaluates against hidden parameter vectors for `iron_sword:folded`, `iron_sword:tempered`, `material_research:mithril_crystallography`, `artifice_rune:bind`, and `vigor_tonic:brew`, writing structured observations and drops to your persistent **Research Journal**.

### Path 3: Passive Research Material Drops
Every completed production contract rolls:

```text
chance = base_passive_chance × expertise × relevance
```

Allowing dedicated artisans and apprentices to accumulate research materials organically through work.

### Stage 2: Knowledge Completion &amp; Formal Mentorship
- **Knowledge Completion (`KNOWLEDGE_COMPLETION`)**: Consumes exact required research materials and guarantees Knowledge unlock for both the character (`char:<id>`) and the Account Knowledge Library (`account:<id>`).
- **Formal Mentorship (`TEACH_KNOWLEDGE`)**: A mentor who already knows a variant invites an apprentice meeting its stat minimums (`POST /api/v1/contracts/teach`). On completion, the apprentice learns the variant and records it into their Account Knowledge Library.
