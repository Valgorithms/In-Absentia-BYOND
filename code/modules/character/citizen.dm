// Three-layer character mob (/mob/living/ia_citizen):
// 1. Base stats x species modifiers
// 2. Binary Knowledge via tech_levels() on scopes char:<id> and account:<id>
// 3. Continuous Expertise[discipline] (always starts at 0.0)
// Plus stamina pool/regen, encumbrance (STR * 15), sneaking, mounts, and Discord/BYOND identity.

/mob/living
	icon = 'icons/ia_mobs.dmi'
	icon_state = "human"
	var/alive = TRUE

/mob/living/ia_citizen
	name = "Citizen"
	var/id = null
	var/ia_char_id = null
	var/account_id = null
	var/discord_id = null
	var/byond_ckey = null
	var/zone_id = "ironhaven"
	var/species_id = IA_SPECIES_HUMAN
	var/retired = FALSE

	// Layer 1: Base Stats
	var/list/base_stats = null
	// Layer 3: Continuous Expertise (discipline -> numeric level)
	var/list/expertise = null

	// Stamina & Recovery
	var/max_stamina = 100
	var/current_stamina = 100
	var/stamina_regen_per_sec = IA_BASE_STAMINA_REGEN_PER_SEC
	var/food_regen_bonus = 0
	var/housing_regen_bonus = 0
	var/resting = FALSE

	// Encumbrance & Sneaking
	var/sneaking = FALSE

	// Active contracts & cooldowns (IDs only -> zero raw refs)
	var/list/active_contract_ids = null
	var/list/contract_cooldowns = null

	// Legacy & Economic tracking
	var/wu_earned_total = 0
	var/xp_total = 0
	var/skillpoints_invested = 0
	var/list/research_journal = null

/mob/living/ia_citizen/New(loc, p_char_id = null, p_account_id = null, p_species = IA_SPECIES_HUMAN, list/p_stats = null)
	..()
	ia_char_id = p_char_id || "char_[persistent_id_of(src)]"
	id = ia_char_id
	account_id = p_account_id || ia_char_id
	species_id = p_species || IA_SPECIES_HUMAN
	base_stats = list(
		IA_STAT_STR = 10,
		IA_STAT_DEX = 10,
		IA_STAT_CON = 10,
		IA_STAT_INT = 10,
		IA_STAT_WIS = 10,
		IA_STAT_CHA = 10,
	)
	if (islist(p_stats))
		for (var/k in base_stats)
			if (isnum(p_stats[k]))
				base_stats[k] = p_stats[k]
	expertise = list()
	active_contract_ids = list()
	contract_cooldowns = list()
	research_journal = list()
	apply_species_defaults()
	repository("characters").add(src)

/mob/living/ia_citizen/Destroy(force = FALSE)
	SET_LAZY(equip_tool, null)
	SET_LAZY(equip_weapon, null)
	SET_LAZY(equip_ward, null)
	SET_LAZY(equip_focus, null)
	SET_LAZY(equip_pack, null)
	SET_LAZY(mounted_on, null)
	if (id)
		repository("characters").remove(src)
	return ..()

/mob/living/ia_citizen/proc/apply_species_defaults()
	var/list/sp = ia_gamedata().species_def(species_id)
	if (islist(sp))
		var/list/starter = sp["starter_knowledge"]
		if (islist(starter))
			for (var/k in starter)
				grant_knowledge(k, IA_KNOWLEDGE_STARTER, FALSE)
		var/list/sp_traits = sp["traits"]
		if (islist(sp_traits))
			for (var/t in sp_traits)
				ADD_TRAIT(src, "species_[t]", "species")
	switch (species_id)
		if (IA_SPECIES_ORC)
			icon_state = "orc"
		if (IA_SPECIES_AVIAN)
			icon_state = "avian"
		if (IA_SPECIES_STRIDER)
			icon_state = "strider"
		else
			icon_state = "human"
	recalculate_stamina_pool(TRUE)

// --- Layer 1: Base Stats x Species Modifiers -------------------------------

/mob/living/ia_citizen/proc/effective_stat(stat_key)
	var/raw = islist(base_stats) && isnum(base_stats[stat_key]) ? base_stats[stat_key] : 10
	var/mult = 1.0
	var/list/sp = ia_gamedata().species_def(species_id)
	if (islist(sp) && islist(sp["stat_modifiers"]) && isnum(sp["stat_modifiers"][stat_key]))
		mult = sp["stat_modifiers"][stat_key]
	if (stat_key == IA_STAT_INT || stat_key == IA_STAT_WIS)
		mult *= elder_mental_multiplier()
	return round(raw * mult, 0.01)

/mob/living/ia_citizen/proc/meets_stat_mins(list/stat_mins)
	if (!islist(stat_mins) || !length(stat_mins))
		return TRUE
	for (var/stat_key in stat_mins)
		var/need = stat_mins[stat_key]
		if (isnum(need) && effective_stat(stat_key) < need)
			return FALSE
	return TRUE

// --- Layer 2: Binary Knowledge (civ13-core tech_levels) --------------------

/mob/living/ia_citizen/proc/account_tech_scope()
	return "account:[account_id]"

/mob/living/ia_citizen/proc/knows(knowledge_id)
	if (!istext(knowledge_id) || !length(knowledge_id))
		return FALSE
	return tech_levels().knows(src, knowledge_id)

/mob/living/ia_citizen/proc/grant_knowledge(knowledge_id, source = IA_KNOWLEDGE_RESEARCH, sync_account = TRUE)
	if (!istext(knowledge_id) || !length(knowledge_id))
		return FALSE
	tech_levels().unlock(src, knowledge_id, source)
	if (sync_account && account_id)
		tech_levels().unlock(account_tech_scope(), knowledge_id, source)
	return TRUE

/mob/living/ia_citizen/proc/known_knowledge_list()
	var/datum/tech_scope/S = tech_levels().scope(src)
	var/list/out = list()
	if (S && islist(S._traits))
		for (var/k in S._traits)
			out += k
	return out

// --- Layer 3: Continuous Expertise -----------------------------------------

/mob/living/ia_citizen/proc/get_expertise(discipline)
	if (!istext(discipline) || !islist(expertise))
		return 0
	return isnum(expertise[discipline]) ? expertise[discipline] : 0

/mob/living/ia_citizen/proc/add_expertise(discipline, delta)
	if (!istext(discipline) || !isnum(delta) || delta <= 0)
		return get_expertise(discipline)
	LAZYINITLIST(expertise)
	expertise[discipline] = round((expertise[discipline] || 0) + delta, 0.001)
	xp_total += delta * 10
	return expertise[discipline]

// --- Stamina & Regeneration ------------------------------------------------

/mob/living/ia_citizen/proc/recalculate_stamina_pool(refill = FALSE)
	var/list/sp = ia_gamedata().species_def(species_id)
	var/base_pool = (islist(sp) && isnum(sp["base_stamina_pool"])) ? sp["base_stamina_pool"] : 100
	var/regen_mult = (islist(sp) && isnum(sp["stamina_regen_multiplier"])) ? sp["stamina_regen_multiplier"] : 1.0
	var/eff_con = effective_stat(IA_STAT_CON)
	max_stamina = round(base_pool * (eff_con / 10), 0.1)
	stamina_regen_per_sec = round(IA_BASE_STAMINA_REGEN_PER_SEC * (eff_con / 10) * regen_mult, 0.01)
	if (refill)
		current_stamina = max_stamina
	else
		current_stamina = min(current_stamina, max_stamina)

/mob/living/ia_citizen/proc/regen_stamina(delta_seconds)
	if (!alive || !isnum(delta_seconds) || delta_seconds <= 0)
		return current_stamina
	var/datum/ia_zone/Z = ia_zone_get(zone_id)
	var/office_bonus = Z ? Z.office_stamina_regen_bonus() : 0
	var/gw_mult = ia_great_works_bonus("stamina_regen_mult") || 1.0
	var/mult = (1.0 + max(0, food_regen_bonus) + max(0, housing_regen_bonus) + max(0, office_bonus)) * gw_mult
	if (resting)
		mult *= IA_REST_REGEN_MULTIPLIER
	var/gain = stamina_regen_per_sec * mult * delta_seconds
	current_stamina = min(max_stamina, round(current_stamina + gain, 0.01))
	return current_stamina

// --- Encumbrance, Sneaking, & Mount Weight Helpers -------------------------

/mob/living/ia_citizen/proc/carry_capacity()
	var/list/sp = ia_gamedata().species_def(species_id)
	var/cap_mult = (islist(sp) && isnum(sp["carry_capacity_multiplier"])) ? sp["carry_capacity_multiplier"] : 1.0
	return round(effective_stat(IA_STAT_STR) * IA_CARRY_PER_STR * cap_mult, 0.1)

/mob/living/ia_citizen/proc/carried_weight()
	var/total = 0
	for (var/obj/item/I in contents)
		if (!QDELETED(I))
			total += I.total_weight()
	return round(total, 0.1)

/mob/living/ia_citizen/proc/is_overencumbered()
	return carried_weight() > carry_capacity()

/mob/living/ia_citizen/proc/can_be_mounted()
	var/list/sp = ia_gamedata().species_def(species_id)
	return (islist(sp) && sp["allow_mount"]) ? TRUE : FALSE

/// Computes effective weight added by carrying rider (halved for mount-adapted species like ironhoof_strider).
/mob/living/ia_citizen/proc/rider_weight_for(mob/living/ia_citizen/rider)
	if (!istype(rider))
		return 0
	var/raw_weight = 70 + rider.carried_weight()
	var/list/sp = ia_gamedata().species_def(species_id)
	var/discount = (islist(sp) && isnum(sp["rider_weight_discount"])) ? clamp(sp["rider_weight_discount"], 0, 0.9) : 0
	return round(raw_weight * (1 - discount), 0.1)

/mob/living/ia_citizen/proc/effective_move_delay()
	var/delay = 1.0
	if (is_overencumbered())
		delay *= 1.75
	if (sneaking)
		delay *= 1.5
	return delay

// --- Identity Resolution (Discord-only d:<snowflake> & BYOND ckey) ---------

/mob/living/ia_citizen/proc/resolved_account_key()
	if (istext(discord_id) && length(discord_id))
		var/d_key = findtext(discord_id, "d:") == 1 ? discord_id : "d:[discord_id]"
		var/resolved = discord_link().resolve_account_ckey(d_key)
		if (resolved)
			return resolved
	if (istext(byond_ckey) && length(byond_ckey))
		return discord_link().resolve_account_ckey(byond_ckey)
	if (ckey)
		return ckey
	return account_id

// --- Commitment Slots & Pause Cap Helpers ----------------------------------

/mob/living/ia_citizen/proc/trait_for_commitment(category)
	switch (category)
		if (IA_COMMIT_PHYSICAL)
			return TRAIT_COMMIT_PHYSICAL
		if (IA_COMMIT_MENTAL)
			return TRAIT_COMMIT_MENTAL
		if (IA_COMMIT_CIVIC)
			return TRAIT_COMMIT_CIVIC
		if (IA_COMMIT_PASSIVE)
			return TRAIT_COMMIT_PASSIVE
	return null

/// Checks commitment slot conflicts:
/// PHYSICAL conflicts with PHYSICAL or CIVIC; MENTAL with MENTAL or CIVIC; CIVIC with PHYSICAL, MENTAL, or CIVIC.
/mob/living/ia_citizen/proc/has_commitment_conflict(category)
	switch (category)
		if (IA_COMMIT_PHYSICAL)
			return HAS_TRAIT(src, TRAIT_COMMIT_PHYSICAL) || HAS_TRAIT(src, TRAIT_COMMIT_CIVIC)
		if (IA_COMMIT_MENTAL)
			return HAS_TRAIT(src, TRAIT_COMMIT_MENTAL) || HAS_TRAIT(src, TRAIT_COMMIT_CIVIC)
		if (IA_COMMIT_CIVIC)
			return HAS_TRAIT(src, TRAIT_COMMIT_PHYSICAL) || HAS_TRAIT(src, TRAIT_COMMIT_MENTAL) || HAS_TRAIT(src, TRAIT_COMMIT_CIVIC)
		if (IA_COMMIT_PASSIVE)
			return FALSE
	return FALSE

/mob/living/ia_citizen/proc/acquire_commitment(category, source_id)
	var/t = trait_for_commitment(category)
	if (t)
		ADD_TRAIT(src, t, source_id)

/mob/living/ia_citizen/proc/release_commitment(category, source_id)
	var/t = trait_for_commitment(category)
	if (t)
		REMOVE_TRAIT(src, t, source_id)

/mob/living/ia_citizen/proc/paused_contract_count()
	var/count = 0
	for (var/datum/ia_contract/C in ia_contracts_repo().all())
		if (C.owner_char_id == ia_char_id && C.status == IA_STATUS_PAUSED)
			count++
	return count

/mob/living/ia_citizen/proc/snapshot()
	var/list/eff_stats = list()
	for (var/k in base_stats)
		eff_stats[k] = effective_stat(k)
	var/list/inv = list()
	for (var/obj/item/I in contents)
		if (!QDELETED(I))
			inv += list(I.snapshot())
	return list(
		"character_id" = ia_char_id,
		"account_id" = account_id,
		"resolved_account_key" = resolved_account_key(),
		"discord_id" = discord_id,
		"byond_ckey" = byond_ckey || ckey,
		"name" = name,
		"species" = species_id,
		"zone_id" = zone_id,
		"alive" = alive ? TRUE : FALSE,
		"retired" = retired ? TRUE : FALSE,
		"base_stats" = islist(base_stats) ? base_stats.Copy() : list(),
		"effective_stats" = eff_stats,
		"knowledge" = known_knowledge_list(),
		"expertise" = islist(expertise) ? expertise.Copy() : list(),
		"stamina" = list(
			"current" = current_stamina,
			"max" = max_stamina,
			"regen_per_sec" = stamina_regen_per_sec,
			"resting" = resting ? TRUE : FALSE,
		),
		"encumbrance" = list(
			"carried_weight" = carried_weight(),
			"carry_capacity" = carry_capacity(),
			"overencumbered" = is_overencumbered() ? TRUE : FALSE,
			"sneaking" = sneaking ? TRUE : FALSE,
		),
		"commitments" = list(
			"physical" = HAS_TRAIT(src, TRAIT_COMMIT_PHYSICAL) ? TRUE : FALSE,
			"mental" = HAS_TRAIT(src, TRAIT_COMMIT_MENTAL) ? TRUE : FALSE,
			"civic" = HAS_TRAIT(src, TRAIT_COMMIT_CIVIC) ? TRUE : FALSE,
		),
		"paused_contracts" = paused_contract_count(),
		"wu_earned_total" = round(wu_earned_total, 0.01),
		"xp_total" = round(xp_total, 0.1),
		"life_stage" = life_stage,
		"age_seconds" = round(age_seconds, 1),
		"minuteman_garrison" = minuteman_garrison ? TRUE : FALSE,
		"standing_orders" = ensure_standing_orders().Copy(),
		"equipment" = equipment_snapshot(),
		"inventory" = inv,
	)

/proc/ia_citizen_get(char_id)
#ifdef SPACEMAN_DMM
	set SpacemanDMM_return_type = /mob/living/ia_citizen
#endif
	return repository("characters").get(char_id)
