# Core Gameplay Loop

In Absentia operates on three interlocking rhythms: the **tactical contract loop** that governs day-to-day work, the **generational legacy loop** that governs mortal aging and account evolution, and the **national frontier loop** that pushes Ironhaven's wards outward into the Miasma.

## The Tactical Loop: Contracts in Motion

Every meaningful action in the world — gathering ore, building forges, crafting blades, excavating buried ruins, etching runes, repairing walls, or contributing to a Great Work — moves through the same deterministic lifecycle:

<div class="ia-flow" aria-label="Contract lifecycle">
  <span class="ia-flow-step">DECLARE</span>
  <span class="ia-flow-arrow">&rarr;</span>
  <span class="ia-flow-step">VALIDATE</span>
  <span class="ia-flow-arrow">&rarr;</span>
  <span class="ia-flow-step">RESERVE</span>
  <span class="ia-flow-arrow">&rarr;</span>
  <span class="ia-flow-step">ACTIVE</span>
  <span class="ia-flow-arrow">&rarr;</span>
  <span class="ia-flow-step ia-flow-step--paused">[PAUSED]</span>
  <span class="ia-flow-arrow">&rarr;</span>
  <span class="ia-flow-step">RESOLVE</span>
  <span class="ia-flow-arrow">&rarr;</span>
  <span class="ia-flow-step">APPLY</span>
</div>

1. **Declare an Intent (or Set Standing Orders)** — Choose a contract manually or let your citizen's *in absentia* **Standing Orders** queue pick up urgent Chalice, Repair, Gather, or Rest duties automatically when idle.
2. **Pass Preconditions &amp; Reserve Atomically** — The server verifies base stats, binary Knowledge (for creation), functional infrastructure, and commitment slots, then atomically locks materials and workstations.
3. **Pour Stamina into Effort** — While `ACTIVE`, equipped tools (`smith_hammer`, `mason_trowel`, `arcane_focus`) and elected office sector buffs amplify efficiency while draining stamina into Effort, continuous Expertise, and Work Units (capped fairly per contract to prevent labor-time inflation).
4. **Adapt to World Conditions** — If stamina runs dry, fuel runs out, or a raid breaches a wall and floods a workshop with Miasma, the contract pauses automatically (preserving reserved materials and progress) until conditions recover.
5. **Resolve &amp; Mutate the World** — Once the effort bucket is full, weighted contributor expertise resolves quality, distributes WU (plus any escrowed contributor wages minus civic tax), applies tool durability wear, rolls passive research drops, and mutates world state atomically.

## The Cooperative Loop: Armory, Bounties &amp; Great Works

No single character needs to know every recipe or supply all the labor:

- **Knowledge gates creation, not contribution.** Apprentices can join `OPEN` contracts, earn pro-rata **Escrowed Wages** or **Treasury Bounties**, and fulfill **Commission Buy Orders** posted on the Civic Noticeboard.
- **Civic Armory &amp; Scheduled Raids.** Donating forged arms and ward lanterns to the Town Hall Armory and opting into **Minuteman Garrison** duty turns artisan quality into real siege mitigation.
- **National Great Works &amp; Endless Frontier.** Pooling Treasury WU and collective labor builds permanent megaprojects (`Great Library`, `Mithril Conduit Network`, `Sky-Spire Observatory`, `Grand Exchange`, `Eternal Hearth`) and pushes wards into procedural Ring 4+ frontier shards — while risking **Losing Ground** if outer wards are neglected.

## The Generational Loop: Aging, Echoes &amp; Reincarnation

Zooming out across days and weeks, the meta-loop turns mortal lifespans into permanent lineage depth:

1. **Begin with a Free Starter Character** — Your first living character costs `0` skillpoints and starts with starter Knowledge.
2. **Age Through Four Life Stages** — Citizens progress through `YOUTH` &rarr; `PRIME` &rarr; `VETERAN` &rarr; `ELDER` (where Elders gain `+20%` INT/WIS and Mentorship mastery before passing naturally unless sustained by rare longevity elixirs).
3. **Earn Real Legacy Before Retirement** — Meaningful retirement prestige and bonus Skillpoints require proven civic work (`>= 120 WU` earned, preventing zero-work starter farming) and follow a progressive lifetime prestige curve.
4. **Preserve Knowledge, Echoes &amp; Heirlooms** — Unlocked Knowledge stays permanently in your **Account Knowledge Library**; storied masters leave **Ancestral Soul Echoes**; seasoned tools and blades awaken as **Fabled Heirlooms**; and extreme deeds unlock hidden lineages.
5. **Reincarnate Stronger** — Spend refunded Skillpoints to pre-load Library Knowledge and attune a successor to an Ancestral Soul Echo.

<div class="ia-callout ia-callout--tip">
  <div class="ia-callout-title">Key Distinction: Knowledge vs. Expertise</div>
  <p>
    Pre-loading Knowledge onto a newly created character lets them <strong>initiate</strong> advanced contracts
    on day one, but every new character starts with <strong>zero Expertise</strong>. Quality and reliability
    must still be earned through practice.
  </p>
</div>
