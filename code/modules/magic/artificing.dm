// Rune Artificing (binding runes.json into /datum/component/mana_infused items with
// capacity & instability checks) and Mana Storms / Miasma Surges over ss_env_radiation.

/// Binds rune_id from data/gamedata/runes.json into target_item's /datum/component/mana_infused.
/// Evaluates effective_cap and instability_thresholds; over-allocation causes degradation or rupture!
/proc/ia_artifice_bind_rune(obj/item/target_item, rune_id, mana_allocation = null, zone_id = "ironhaven")
	if (!istype(target_item) || QDELETED(target_item))
		return list("ok" = FALSE, "code" = "ITEM_NOT_FOUND", "detail" = "Target item not found.")
	var/datum/ia_gamedata/GD = ia_gamedata()
	var/list/rdef = GD.rune_def(rune_id)
	if (!islist(rdef))
		return list("ok" = FALSE, "code" = "UNKNOWN_RUNE", "detail" = "Unknown rune [rune_id].")

	var/cost = isnum(rdef["mana_cost"]) ? rdef["mana_cost"] : 10
	var/alloc = isnum(mana_allocation) && mana_allocation > 0 ? mana_allocation : cost
	var/instab_weight = isnum(rdef["instability_weight"]) ? rdef["instability_weight"] : 1.0

	var/datum/component/mana_infused/MI = target_item.GetComponent(/datum/component/mana_infused)
	if (!MI)
		MI = target_item.AddComponent(/datum/component/mana_infused, max(1, target_item.mana_capacity))
	if (!MI)
		return list("ok" = FALSE, "code" = "INFUSION_INCOMPATIBLE", "detail" = "Item cannot hold mana.")

	var/list/thresh = islist(GD.instability_thresholds) ? GD.instability_thresholds : list()
	var/stable_max = isnum(thresh["stable_max_ratio"]) ? thresh["stable_max_ratio"] : 0.85
	var/strained_max = isnum(thresh["strained_max_ratio"]) ? thresh["strained_max_ratio"] : 1.0

	var/projected_load = (MI.rune_capacity_used() + alloc) * instab_weight
	var/load_ratio = projected_load / max(1, MI.max_mana_capacity)
	var/stability_state = "STABLE"
	if (load_ratio > strained_max)
		stability_state = "RUPTURED"
		var/list/rup = MI.rupture(zone_id)
		return list(
			"ok" = FALSE,
			"code" = "RUNE_OVERALLOCATION_RUPTURE",
			"detail" = "Rune [rune_id] exceeded item mana capacity and ruptured.",
			"rune_id" = rune_id,
			"load_ratio" = round(load_ratio, 0.02),
			"stability_state" = stability_state,
			"ruptured" = TRUE,
			"released_mana" = rup["released_mana"],
		)
	else if (load_ratio > stable_max)
		stability_state = "STRAINED"

	var/list/applied = MI.apply_rune(rune_id, alloc, zone_id)
	if (!applied["ok"])
		return list(
			"ok" = FALSE,
			"code" = "RUNE_OVERALLOCATION_RUPTURE",
			"detail" = "Item ruptured while binding [rune_id].",
			"rune_id" = rune_id,
			"stability_state" = "RUPTURED",
			"ruptured" = TRUE,
		)

	return list(
		"ok" = TRUE,
		"rune_id" = rune_id,
		"mana_allocated" = alloc,
		"remaining_capacity" = MI.effective_capacity(),
		"load_ratio" = round(load_ratio, 0.02),
		"stability_state" = stability_state,
		"stat_bonus" = islist(rdef["stat_bonus"]) ? rdef["stat_bonus"].Copy() : list(),
		"ruptured" = FALSE,
	)

/// Bridges civ13-core ss_env_radiation solar wind / CME states to In Absentia Mana Storms & Miasma Surges.
/proc/ia_sync_mana_storm(datum/ia_zone/Z, force_state = null)
	var/datum/subsystem/env_radiation/R = env_radiation_ss()
	if (!isnull(force_state))
		R.force_solar_state(force_state, 600)
	var/s = R.solar_state
	var/storm_name = "CALM"
	var/mana_boost = 0
	var/miasma_surge = 0
	switch (s)
		if (ENV_SOLAR_ELEVATED)
			storm_name = "LEY_TIDE"
			mana_boost = 5
			miasma_surge = 0.05
		if (ENV_SOLAR_CME_WARNING)
			storm_name = "MANA_SURGE_WARNING"
			mana_boost = 10
			miasma_surge = 0.12
		if (ENV_SOLAR_CME_STORM)
			storm_name = "MIASMA_STORM"
			mana_boost = 20
			miasma_surge = 0.25
	if (istype(Z))
		if (mana_boost > 0)
			Z.add_mana(mana_boost)
		if (miasma_surge > 0)
			Z.miasma_pressure = clamp(Z.miasma_pressure + miasma_surge, 0.05, 0.95)
	return list(
		"solar_state" = s,
		"storm_name" = storm_name,
		"flux_multiplier" = R.solar_flux_multiplier,
		"mana_level" = istype(Z) ? Z.mana_level : 0,
		"miasma_pressure" = istype(Z) ? Z.miasma_pressure : 0,
	)
