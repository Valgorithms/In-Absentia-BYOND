# National Great Works, Armory &amp; Endless Frontier

<span class="ia-badge ia-badge--implemented">Implemented (Waves A–D Cooperative Endgame)</span>

Beyond individual crafts and single-settlement survival, In Absentia scales into a **multi-generational nation-building endgame**: standing orders that keep citizens purposeful while offline, a Town Hall Armory that turns craft quality into real siege defense, five monumental Great Works, endless procedural frontier rings, and an automated Living Chronicle.

## Standing Orders (*In Absentia* Autonomy)

Players can configure an ordered **Standing Orders** priority queue per character (`GET|PUT /api/v1/characters/{id}/standing-orders` or `/ia orders`):
- Choose fallback priorities (`CHALICE`, `REPAIR`, `GATHER`, `REST`) plus safety thresholds (`rest_stamina_threshold`, `miasma_retreat_threshold`).
- Whenever an offline or idle citizen finishes a contract and has a free commitment slot, `SScontracts` automatically transitions them into the highest-priority needed task — keeping the Chalice lit, walls mended, and stockpiles fed without manual micromanagement.

## Equipment Durability, Civic Armory &amp; Minuteman Garrison

- **Equipped Gear**: Citizens equip tools, weapons, wards, and arcane foci (`smith_hammer`, `mason_trowel`, `arcane_focus`, `ward_lantern`, forged blades). Equipped gear boosts contract efficiency and wears gradually over completed work (mitigated by `rune_durability`).
- **Civic Armory (`GET|POST /api/v1/world/zones/{id}/armory`)**: Citizens donate forged arms and wards into Ironhaven's Town Hall Armory to raise the settlement's live **Armory Defense Rating**.
- **Minuteman Garrison**: Citizens may voluntarily opt into Minuteman defense before a scheduled Demonspawn raid. Together, the Armory and Minuteman defenders cut structural wall damage and improve rare loot drops — at the real cost of gear wear and voluntary injury or mortal death risk.

## Civic Noticeboard: Bounties, Escrowed Wages &amp; Commissions

The Work Unit economy rewards cooperative specialization through three trustless instruments:
1. **Treasury-Backed Civic Bounties (`/api/v1/governance/bounties`)**: Elected office-holders allocate WU directly from the transparent Civic Treasury to reward public works, raid prep, or rare deliveries — verified by ACID ledger debit.
2. **Escrowed Contract Wages**: Any contract creator can attach a `wage_pool_wu` when declaring an `OPEN` contract. The Gateway escrows the WU upfront and pays contributors automatically **pro-rata by effort invested** on completion (or refunds on cancellation).
3. **Commission Buy Orders (`/api/v1/market/commissions`)**: Buyers escrow WU requesting an exact item type, minimum quality tier, and optional rune — letting specialist smiths and artificers fulfill custom orders directly.

## National Great Works (`data/gamedata/great_works.json`)

Five multi-stage civic megaprojects unite the entire settlement across weeks of Treasury co-funding (`/api/v1/world/great-works/{id}/fund`) and collective `GREAT_WORK` labor (`/api/v1/world/great-works/{id}/contribute`):

| Great Work | Stages | Treasury WU | National Bonus | Era Unlocked |
|---|---|---|---|---|
| **The Great Library of Ironhaven** | `3` | `500 WU` | `+20%` research drop rates, `-15%` mentorship effort | Era of Scholarship |
| **Mithril Conduit Network** | `4` | `800 WU` | `-25%` Chalice decay, `+6` ward radius | Era of Conduits |
| **Sky-Spire Observatory** | `3` | `650 WU` | `+10m` raid warning lead, `+35%` anomaly detection | Era of Horizons |
| **The Grand Exchange** | `3` | `600 WU` | `-50%` market escrow fees, `-25%` region transfer effort | Era of Commerce |
| **The Eternal Hearth** | `4` | `750 WU` | `+20%` stamina regen, `+15%` resurrection stability | Era of Renewal |

## Endless Procedural Frontier Rings &amp; Losing Ground

Once Ironhaven reclaims **Ashen Frontier** and **Mithril Deep**, expansion never hits a dead end:
- **Procedural Frontier Rings (`Ring 4+`)**: Deterministic shard-seeded generators spin up ever-deeper frontier rings (`/api/v1/world/frontier-rings`) with escalating Miasma intensity, higher ambient mana, richer ruin density, and unique regional research drift.
- **Losing Ground (Overexpansion Decay)**: Expanding faster than the settlement can fuel its wards carries real stakes. If the Town Hall Chalice drops below `35%` or outer pylons go unmaintained across consecutive raids, outer frontier rings degrade and slip back beneath the Miasma until reclaimed anew.

## The Living Nation Chronicle

Every turning point — first masterwork crafts, election victories, held sieges, completed Great Works, newly awakened Fabled Heirlooms, discovered lineages, and reclaimed or lost frontier rings — is automatically inscribed into the **Living Nation Chronicle** (`GET /api/v1/world/chronicle` JSON and `GET /api/v1/world/chronicle.md` Markdown export, also delivered via `/ia nation` in Discord).
