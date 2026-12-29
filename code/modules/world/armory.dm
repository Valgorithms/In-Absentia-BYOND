// Wave B: Town Hall Civic Armory & Voluntary Minuteman Garrison Defense.
// Integrates directly with SSia_raids to cut wall damage, upgrade loot, apply gear wear,
// and introduce voluntary raid injury/death stakes for Minutemen.

/datum/ia_zone/proc/zone_minutemen()
	. = list()
	for (var/mob/living/ia_citizen/C in repository("characters").all())
		if (!QDELETED(C) && C.alive && C.zone_id == zone_id && C.minuteman_garrison)
			. += C

/datum/ia_zone/proc/donate_to_armory(mob/living/ia_citizen/donor, item_id, qty = 1, quality = IA_QUALITY_COMMON, defense_power = null, minuteman_opt_in = null)
	if (!istext(item_id) || !length(item_id))
		return list("ok" = FALSE, "code" = "BAD_ITEM", "detail" = "item_id is required.")
	qty = max(1, round(qty))
	var/list/mdef = ia_gamedata().material(item_id)
	var/base_def = isnum(defense_power) && defense_power > 0 ? defense_power : ((islist(mdef) && isnum(mdef["defense_power"])) ? mdef["defense_power"] : 10)
	var/q_mult = ia_gamedata().quality_multiplier(quality)
	var/eff_def = round(base_def * q_mult * qty, 1)

	LAZYINITLIST(armory_items)
	armory_items += list(list(
		"item_id" = item_id,
		"donor_char_id" = istype(donor) ? donor.ia_char_id : null,
		"quantity" = qty,
		"quality" = quality,
		"defense_power" = eff_def,
		"durability" = 100,
	))
	if (istype(donor) && !isnull(minuteman_opt_in))
		donor.minuteman_garrison = minuteman_opt_in ? TRUE : FALSE
		var/list/so = donor.ensure_standing_orders()
		so["minuteman_garrison"] = donor.minuteman_garrison

	recalculate_armory_defense()
	return list(
		"ok" = TRUE,
		"zone_id" = zone_id,
		"armory_defense_rating" = armory_defense_rating,
		"minuteman_count" = length(zone_minutemen()),
		"armory" = list(
			"defense_rating" = armory_defense_rating,
			"item_count" = length(armory_items),
			"items" = armory_items.Copy(),
		),
	)

/datum/ia_zone/proc/recalculate_armory_defense()
	var/total = 0
	if (islist(armory_items))
		for (var/list/row in armory_items)
			if (islist(row) && (row["durability"] || 0) > 0)
				total += (row["defense_power"] || 0)
	for (var/mob/living/ia_citizen/M in zone_minutemen())
		total += 12 + M.equipped_defense_power()
	armory_defense_rating = round(total, 1)
	return armory_defense_rating

/// Returns fractional wall damage reduction (0.0 .. 0.65) provided by Civic Armory + Minuteman Garrison.
/datum/ia_zone/proc/armory_raid_mitigation()
	var/rating = recalculate_armory_defense()
	if (rating <= 0)
		return 0
	// Diminishing returns curve: 50 rating -> ~33% reduction, 120 rating -> ~55%, capped at 65%.
	return clamp(round(rating / (rating + 100), 0.02), 0, 0.65)

/// Applies combat wear to Armory gear & Minuteman defenders during a raid, returning defense casualty summary.
/datum/ia_zone/proc/apply_raid_armory_engagement(threat_score, breached = FALSE)
	var/wear_amt = max(5, round(threat_score * 0.2))
	var/list/worn_items = 0
	if (islist(armory_items))
		for (var/list/row in armory_items)
			if (islist(row) && (row["durability"] || 0) > 0)
				row["durability"] = max(0, row["durability"] - wear_amt)
				worn_items++
	var/list/casualties = list()
	var/list/defenders = zone_minutemen()
	for (var/mob/living/ia_citizen/M in defenders)
		if (istype(M.equip_weapon) && !QDELETED(M.equip_weapon))
			M.equip_weapon.apply_wear(wear_amt * 0.25)
			ia_record_heirloom_deed(M.equip_weapon, "raid", M.ia_char_id, zone_id)
		if (istype(M.equip_ward) && !QDELETED(M.equip_ward))
			M.equip_ward.apply_wear(wear_amt * 0.25)
			ia_record_heirloom_deed(M.equip_ward, "raid", M.ia_char_id, zone_id)
		// Voluntary Minuteman stakes: drain stamina; breached extreme raids carry real injury/death risk.
		M.current_stamina = max(0, round(M.current_stamina - min(35, threat_score * 0.4), 0.1))
		if (breached && threat_score >= 80 && prob(10))
			ia_process_character_end(M, FALSE, "raid_defense_death")
			casualties += M.ia_char_id
	recalculate_armory_defense()
	return list("defenders" = length(defenders), "worn_armory_items" = worn_items, "casualties" = casualties)
