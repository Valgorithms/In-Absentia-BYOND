// Standing Orders: per-citizen offline/in-absentia fallback routine queue
// ticked automatically by SScontracts when the citizen has a free commitment slot.

/mob/living/ia_citizen
	var/list/standing_orders = null
	var/minuteman_garrison = FALSE

/mob/living/ia_citizen/proc/ensure_standing_orders()
	if (!islist(standing_orders))
		standing_orders = list(
			"enabled" = FALSE,
			"priority_list" = list("CHALICE", "REPAIR", "GATHER", "REST"),
			"rest_stamina_threshold" = 20,
			"miasma_retreat_threshold" = 0.5,
			"minuteman_garrison" = minuteman_garrison ? TRUE : FALSE,
		)
	return standing_orders

/mob/living/ia_citizen/proc/set_standing_orders(list/cfg)
	var/list/so = ensure_standing_orders()
	if (!islist(cfg))
		return so
	if (islist(cfg["priority_list"]))
		var/list/clean = list()
		for (var/item in cfg["priority_list"])
			var/u = uppertext("[item]")
			if (u in list("CHALICE", "REPAIR", "GATHER", "REST"))
				clean |= u
		if (length(clean))
			so["priority_list"] = clean
	if (isnum(cfg["rest_stamina_threshold"]))
		so["rest_stamina_threshold"] = clamp(cfg["rest_stamina_threshold"], 0, 100)
	if (isnum(cfg["miasma_retreat_threshold"]))
		so["miasma_retreat_threshold"] = clamp(cfg["miasma_retreat_threshold"], 0.05, 1.0)
	if ("enabled" in cfg)
		so["enabled"] = cfg["enabled"] ? TRUE : FALSE
	else
		so["enabled"] = TRUE
	if ("minuteman_garrison" in cfg)
		minuteman_garrison = cfg["minuteman_garrison"] ? TRUE : FALSE
		so["minuteman_garrison"] = minuteman_garrison
	return so.Copy()

/// Evaluates Standing Orders when this citizen is idle and has a free commitment slot.
/// Returns the action/contract_id started, or null if no fallback triggered.
/mob/living/ia_citizen/proc/tick_standing_orders()
	if (!alive || QDELETED(src) || !islist(standing_orders) || !standing_orders["enabled"])
		return null
	var/datum/ia_zone/Z = ia_zone_get(zone_id)
	if (!Z)
		return null

	// Safety threshold checks first: retreat to REST if low stamina or high Miasma.
	var/rest_thresh = isnum(standing_orders["rest_stamina_threshold"]) ? standing_orders["rest_stamina_threshold"] : 20
	var/miasma_thresh = isnum(standing_orders["miasma_retreat_threshold"]) ? standing_orders["miasma_retreat_threshold"] : 0.5
	var/turf/T = turf_of(src)
	var/local_miasma = T ? Z.miasma_at_turf(T, null) : Z.miasma_pressure
	var/eff_miasma = local_miasma * (1 - buff_miasma_resist())
	if (current_stamina <= rest_thresh || eff_miasma >= miasma_thresh)
		if (!resting)
			resting = TRUE
			icon_state = "resting"
			return "REST_SAFETY"
		return null

	// Only dispatch a new labor/mental task if citizen isn't already busy in both categories.
	var/list/prio = standing_orders["priority_list"]
	if (!islist(prio))
		return null
	for (var/entry in prio)
		switch (entry)
			if ("CHALICE")
				if (has_commitment_conflict(IA_COMMIT_MENTAL))
					continue
				// Join an open CHANNEL_CHALICE contract or start one if Chalice < 85%.
				for (var/datum/ia_contract/ctr in ia_contracts_repo().all())
					if (ctr.zone_id == zone_id && ctr.contract_type == IA_CONTRACT_CHANNEL_CHALICE && ctr.contribution_mode == IA_CONTRIB_OPEN && (ctr.status == IA_STATUS_ACTIVE || ctr.status == IA_STATUS_PAUSED))
						if (!(ia_char_id in ctr.contributors))
							var/list/jr = ctr.add_contributor(src)
							if (jr["ok"])
								return ctr.id
				var/obj/structure/ia_chalice/Ch = Z.get_chalice()
				if (Ch && Ch.charge_ratio() < 0.85 && knows("chalice_refill:channel"))
					var/datum/ia_contract/new_c = new
					new_c.configure_from_spec(src, list(
						"type" = IA_CONTRACT_CHANNEL_CHALICE,
						"knowledge_variant" = "chalice_refill:channel",
						"contribution_mode" = IA_CONTRIB_OPEN,
					))
					var/list/vr = new_c.validate_and_reserve()
					if (vr["ok"])
						return new_c.id
					qdel(new_c)
			if ("REPAIR")
				if (has_commitment_conflict(IA_COMMIT_PHYSICAL))
					continue
				var/datum/ia_building/wall = Z.get_building_by_type("wall_segment")
				if (wall && (wall.breached || wall.integrity < wall.max_integrity) && knows("stone_wall_repair:basic"))
					var/datum/ia_contract/rep_c = new
					rep_c.configure_from_spec(src, list(
						"type" = IA_CONTRACT_REPAIR,
						"knowledge_variant" = "stone_wall_repair:basic",
						"contribution_mode" = IA_CONTRIB_OPEN,
						"location" = list("building_id" = wall.id),
					))
					var/list/rv = rep_c.validate_and_reserve()
					if (rv["ok"])
						return rep_c.id
					qdel(rep_c)
			if ("GATHER")
				if (has_commitment_conflict(IA_COMMIT_PHYSICAL))
					continue
				var/datum/ia_contract/g_c = new
				g_c.configure_from_spec(src, list(
					"type" = IA_CONTRACT_GATHER,
					"knowledge_variant" = "gather_iron_ore:mine",
					"contribution_mode" = IA_CONTRIB_OPEN,
				))
				var/list/gv = g_c.validate_and_reserve()
				if (gv["ok"])
					return g_c.id
				qdel(g_c)
			if ("REST")
				if (!resting && current_stamina < max_stamina)
					resting = TRUE
					icon_state = "resting"
					return "REST_IDLE"
	return null
