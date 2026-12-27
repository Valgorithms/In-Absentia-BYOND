// Non-lethal Food & Apothecary consumable buffs + Housing tier PASSIVE Rest contracts.
// Reconciled design: Food is NEVER a lethal starvation timer; it buffs stamina regen, efficiency, and Miasma resist.

/mob/living/ia_citizen
	var/list/active_buffs = null
	var/housing_tier_id = "cottage_bunk"

/// Consumes a food or apothecary item from consumables.json (non-lethal).
/// Applies stamina_regen_mult, efficiency_bonus, miasma_resist, discipline_bonus, and optional mana_restore.
/mob/living/ia_citizen/proc/consume_item(consumable_id)
	if (!alive || QDELETED(src))
		return list("ok" = FALSE, "code" = "CHARACTER_NOT_ALIVE", "detail" = "Character is not alive.")
	var/list/def = ia_gamedata().consumable(consumable_id)
	if (!islist(def))
		return list("ok" = FALSE, "code" = "UNKNOWN_CONSUMABLE", "detail" = "Unknown consumable [consumable_id].")

	LAZYINITLIST(active_buffs)
	var/list/buff = list(
		"id" = consumable_id,
		"name" = def["name"] || consumable_id,
		"category" = def["category"] || "food",
		"stamina_regen_mult" = isnum(def["stamina_regen_mult"]) ? def["stamina_regen_mult"] : 1.0,
		"efficiency_bonus" = isnum(def["efficiency_bonus"]) ? def["efficiency_bonus"] : 0.0,
		"miasma_resist" = isnum(def["miasma_resist"]) ? clamp(def["miasma_resist"], 0, 0.9) : 0.0,
		"discipline_bonus" = islist(def["discipline_bonus"]) ? def["discipline_bonus"].Copy() : list(),
		"remaining_sec" = isnum(def["duration_sec"]) ? def["duration_sec"] : 1200,
	)
	active_buffs[consumable_id] = buff

	var/mana_gain = isnum(def["mana_restore"]) ? def["mana_restore"] : 0
	if (mana_gain > 0)
		var/datum/ia_zone/Z = ia_zone_get(zone_id)
		if (Z)
			Z.add_mana(mana_gain * 0.25)
		current_stamina = min(max_stamina, round(current_stamina + mana_gain * 0.2, 0.1))

	recalculate_buff_bonuses()
	return list(
		"ok" = TRUE,
		"character_id" = ia_char_id,
		"consumable_id" = consumable_id,
		"buff" = buff.Copy(),
		"stamina" = list("current" = current_stamina, "max" = max_stamina, "regen_mult" = buff_stamina_regen_mult()),
		"miasma_resist" = buff_miasma_resist(),
	)

/mob/living/ia_citizen/proc/recalculate_buff_bonuses()
	var/best_mult = 1.0
	if (islist(active_buffs))
		for (var/bid in active_buffs)
			var/list/b = active_buffs[bid]
			if (islist(b) && isnum(b["stamina_regen_mult"]))
				best_mult = max(best_mult, b["stamina_regen_mult"])
	food_regen_bonus = max(0, best_mult - 1.0)

/mob/living/ia_citizen/proc/tick_buffs(delta_seconds)
	if (!islist(active_buffs) || !length(active_buffs) || !isnum(delta_seconds) || delta_seconds <= 0)
		return
	var/changed = FALSE
	for (var/bid in active_buffs.Copy())
		var/list/b = active_buffs[bid]
		b["remaining_sec"] = (b["remaining_sec"] || 0) - delta_seconds
		if (b["remaining_sec"] <= 0)
			active_buffs -= bid
			changed = TRUE
	if (changed)
		recalculate_buff_bonuses()

/mob/living/ia_citizen/proc/buff_stamina_regen_mult()
	return round(1.0 + max(0, food_regen_bonus) + max(0, housing_regen_bonus), 0.01)

/mob/living/ia_citizen/proc/buff_efficiency_bonus(discipline = null)
	var/bonus = 0
	if (islist(active_buffs))
		for (var/bid in active_buffs)
			var/list/b = active_buffs[bid]
			if (!islist(b))
				continue
			if (isnum(b["efficiency_bonus"]))
				bonus += b["efficiency_bonus"]
			if (discipline && islist(b["discipline_bonus"]) && isnum(b["discipline_bonus"][discipline]))
				bonus += b["discipline_bonus"][discipline]
	return round(clamp(bonus, 0, 0.5), 0.01)

/mob/living/ia_citizen/proc/buff_miasma_resist()
	var/resist = 0
	if (islist(active_buffs))
		for (var/bid in active_buffs)
			var/list/b = active_buffs[bid]
			if (islist(b) && isnum(b["miasma_resist"]))
				resist = max(resist, b["miasma_resist"])
	if (HAS_TRAIT(src, "species_poison_resistance"))
		resist = clamp(resist + 0.15, 0, 0.9)
	return round(resist, 0.02)

/// Begins a PASSIVE housing rest contract applying housing_tiers[tier_id].rest_regen_mult.
/mob/living/ia_citizen/proc/start_housing_rest(tier_id = "cottage_bunk")
	var/list/hdef = ia_gamedata().housing_tier(tier_id)
	if (!islist(hdef))
		return list("ok" = FALSE, "code" = "UNKNOWN_HOUSING", "detail" = "Unknown housing tier [tier_id].")
	housing_tier_id = tier_id
	var/mult = isnum(hdef["rest_regen_mult"]) ? hdef["rest_regen_mult"] : 1.25
	housing_regen_bonus = max(0, mult - 1.0)
	resting = TRUE
	icon_state = "resting"
	var/datum/ia_contract/C = new
	C.configure_from_spec(src, list("type" = IA_CONTRACT_REST))
	var/list/res = C.validate_and_reserve()
	if (!res["ok"])
		qdel(C)
		return res
	return list("ok" = TRUE, "housing_tier" = tier_id, "rest_regen_mult" = mult, "contract" = res["contract"])
