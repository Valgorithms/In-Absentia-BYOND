// Multi-Region Miasma Reclamation & Cross-Region Character Travel
// Wired directly onto core/modules/regions/region_travel.dm.

/obj/structure/ia_region_portal
	name = "Reclaimed Frontier Portal"
	icon = 'icons/ia_structures.dmi'
	icon_state = "ward_pylon"
	density = FALSE
	var/target_region = "ashen_frontier"
	var/zone_id = "ironhaven"
	var/unlocked = FALSE

/obj/structure/ia_region_portal/New(loc, p_target = "ashen_frontier", p_zone = "ironhaven")
	..()
	target_region = p_target
	zone_id = p_zone
	name = "Ward Portal -> [target_region]"

/datum/ia_zone
	var/list/reclaimed_pylons = null // target_region -> count
	var/list/unlocked_regions = null
	var/list/frontier_rings = null // "[ring_number]" -> ring metadata
	var/neglected_raid_count = 0

/// Deterministic procedural Ring 4+ frontier generator (Wave D Endless Frontier).
/proc/ia_generate_frontier_ring(ring_number, zone_id = "ironhaven")
	var/list/cfg = ia_gamedata().procedural_frontier_rings
	var/start_ring = (islist(cfg) && isnum(cfg["start_ring"])) ? cfg["start_ring"] : 4
	ring_number = max(start_ring, round(text2num("[ring_number]") || start_ring))
	var/offset = ring_number - start_ring
	var/datum/ia_zone/Z = ia_zone_get(zone_id)
	var/salt = (islist(cfg) && istext(cfg["seed_salt"])) ? cfg["seed_salt"] : "in_absentia_frontier_v1"
	var/seed = copytext(md5("[Z ? Z.world_seed : "ironhaven"]:[salt]:ring:[ring_number]"), 1, 17)

	var/miasma_base = (islist(cfg) && isnum(cfg["miasma_base"])) ? cfg["miasma_base"] : 0.95
	var/miasma_step = (islist(cfg) && isnum(cfg["miasma_per_ring"])) ? cfg["miasma_per_ring"] : 0.12
	var/miasma_cap = (islist(cfg) && isnum(cfg["miasma_cap"])) ? cfg["miasma_cap"] : 2.5
	var/mana_base = (islist(cfg) && isnum(cfg["mana_base"])) ? cfg["mana_base"] : 120
	var/mana_step = (islist(cfg) && isnum(cfg["mana_per_ring"])) ? cfg["mana_per_ring"] : 20
	var/ruin_base = (islist(cfg) && isnum(cfg["ruin_density_base"])) ? cfg["ruin_density_base"] : 0.35
	var/ruin_step = (islist(cfg) && isnum(cfg["ruin_density_per_ring"])) ? cfg["ruin_density_per_ring"] : 0.08
	var/ruin_cap = (islist(cfg) && isnum(cfg["ruin_density_cap"])) ? cfg["ruin_density_cap"] : 0.95
	var/pylons_base = (islist(cfg) && isnum(cfg["pylons_base"])) ? cfg["pylons_base"] : 3
	var/pylons_step = (islist(cfg) && isnum(cfg["pylons_per_ring"])) ? cfg["pylons_per_ring"] : 1

	var/region_id = "frontier_ring_[ring_number]"
	var/list/ring = list(
		"ring_number" = ring_number,
		"region_id" = region_id,
		"name" = "Frontier Ring [ring_number] ([copytext(seed, 1, 7)])",
		"seed" = seed,
		"miasma_baseline" = round(min(miasma_cap, miasma_base + offset * miasma_step), 0.02),
		"mana_baseline" = round(mana_base + offset * mana_step, 1),
		"ruin_density" = round(min(ruin_cap, ruin_base + offset * ruin_step), 0.02),
		"reclamation_pylons_required" = pylons_base + offset * pylons_step,
		"status" = "UNRECLAIMED",
		"integrity" = 100,
	)
	if (Z)
		LAZYINITLIST(Z.frontier_rings)
		Z.frontier_rings["[ring_number]"] = ring
	return ring

/// Evaluates Wave D "Losing Ground" Miasma overexpansion decay during/after neglected raids.
/// If Chalice charge ratio < min_chalice_charge_ratio across neglected raids, outer reclaimed rings slip back to Miasma!
/proc/ia_evaluate_frontier_overexpansion(zone_id = "ironhaven", raid_breached = FALSE)
	var/datum/ia_zone/Z = ia_zone_get(zone_id)
	if (!Z)
		return list("lost_regions" = list(), "degraded" = FALSE)
	var/list/cfg = ia_gamedata().procedural_frontier_rings
	var/list/decay = islist(cfg) && islist(cfg["overexpansion_decay"]) ? cfg["overexpansion_decay"] : list()
	var/min_ratio = isnum(decay["min_chalice_charge_ratio"]) ? decay["min_chalice_charge_ratio"] : 0.35
	var/neglect_limit = isnum(decay["neglect_raids_before_degrade"]) ? decay["neglect_raids_before_degrade"] : 2
	var/obj/structure/ia_chalice/Ch = Z.get_chalice()
	var/ratio = Ch ? Ch.charge_ratio() : 0

	if (ratio < min_ratio || raid_breached)
		Z.neglected_raid_count++
	else
		Z.neglected_raid_count = 0
		return list("lost_regions" = list(), "degraded" = FALSE)

	var/list/lost = list()
	if (Z.neglected_raid_count >= neglect_limit)
		if (islist(Z.unlocked_regions) && length(Z.unlocked_regions))
			var/outer = Z.unlocked_regions[Z.unlocked_regions.len]
			Z.unlocked_regions -= outer
			if (islist(Z.reclaimed_pylons))
				Z.reclaimed_pylons[outer] = 0
			lost += outer
			ia_event_bridge().emit_event("frontier_ring.lost", "ring_lost:[zone_id]:[outer]:[world.time]", list(
				"zone_id" = zone_id,
				"region_id" = outer,
				"chalice_charge_ratio" = ratio,
				"neglected_raids" = Z.neglected_raid_count,
			))
			ia_record_chronicle("frontier_ring_lost", "Frontier Lost to Miasma: [outer]", "Neglected wards allowed Miasma to reclaim [outer].", zone_id, null, list("region_id" = outer))
		if (islist(Z.frontier_rings))
			for (var/rk in Z.frontier_rings)
				var/list/ring = Z.frontier_rings[rk]
				if (islist(ring) && ring["status"] == "RECLAIMED")
					ring["status"] = "LOST_TO_MIASMA"
					lost |= ring["region_id"]
		Z.neglected_raid_count = 0
	return list("lost_regions" = lost, "degraded" = length(lost) > 0 ? TRUE : FALSE)

/// Records an erected Guild Ward Pylon toward reclaiming target_region.
/// Clears perimeter Miasma turfs and unlocks the regional portal when threshold is reached.
/proc/ia_reclaim_region_pylon(zone_id = "ironhaven", target_region = "ashen_frontier")
	var/datum/ia_zone/Z = ia_zone_get(zone_id)
	if (!Z)
		return list("ok" = FALSE, "error" = "zone_not_found")
	var/list/rdef = ia_gamedata().region_def(target_region)
	var/needed = (islist(rdef) && isnum(rdef["reclamation_pylons_required"])) ? rdef["reclamation_pylons_required"] : 1

	LAZYINITLIST(Z.reclaimed_pylons)
	LAZYINITLIST(Z.unlocked_regions)
	Z.reclaimed_pylons[target_region] = (Z.reclaimed_pylons[target_region] || 0) + 1
	var/count = Z.reclaimed_pylons[target_region]

	// Clear a band of frontier Miasma along the north perimeter (y = 23).
	var/cleared = 0
	for (var/x in 10 to 14)
		var/turf/T = locate(x, 23, 1)
		if (istype(T, /turf/open/miasma))
			new /turf/open/frontier(T)
			cleared++
	Z.miasma_pressure = max(0.05, round(Z.miasma_pressure - 0.15, 0.02))

	var/portal_unlocked = FALSE
	if (count >= needed)
		Z.unlocked_regions |= target_region
		portal_unlocked = TRUE
		new /obj/structure/ia_region_portal(locate(12, 23, 1), target_region, zone_id)

	ia_event_bridge().emit_event("zone.sync", "reclaim:[zone_id]:[target_region]:[count]", list(
		"zone_id" = zone_id,
		"target_region" = target_region,
		"pylons_built" = count,
		"pylons_required" = needed,
		"portal_unlocked" = portal_unlocked ? TRUE : FALSE,
		"miasma_turfs_cleared" = cleared,
		"miasma_pressure" = Z.miasma_pressure,
	))

	return list(
		"ok" = TRUE,
		"zone_id" = zone_id,
		"target_region" = target_region,
		"pylons_built" = count,
		"pylons_required" = needed,
		"portal_unlocked" = portal_unlocked ? TRUE : FALSE,
		"miasma_turfs_cleared" = cleared,
	)

// --- core/modules/regions/region_travel.dm Game Adapter --------------------

/datum/region_travel/in_absentia/pack(mob/M)
	if (!istype(M, /mob/living/ia_citizen))
		return "Only In Absentia citizens can travel across regions."
	var/mob/living/ia_citizen/C = M
	if (!C.alive)
		return "Dead or retired citizens cannot travel."
	var/list/inv = list()
	for (var/obj/item/I in C.contents)
		if (!QDELETED(I) && !I.is_reserved())
			inv += list(I.snapshot())
	return list(
		"owner" = C.resolved_account_key() || C.ia_char_id,
		"character_id" = C.ia_char_id,
		"account_id" = C.account_id,
		"discord_id" = C.discord_id,
		"byond_ckey" = C.byond_ckey || C.ckey,
		"name" = C.name,
		"species" = C.species_id,
		"base_stats" = islist(C.base_stats) ? C.base_stats.Copy() : list(),
		"expertise" = islist(C.expertise) ? C.expertise.Copy() : list(),
		"knowledge" = C.known_knowledge_list(),
		"stamina_current" = C.current_stamina,
		"wu_earned_total" = C.wu_earned_total,
		"xp_total" = C.xp_total,
		"skillpoints_invested" = C.skillpoints_invested,
		"inventory" = inv,
		"packed_at_realtime" = "[world.realtime]",
	)

/datum/region_travel/in_absentia/payload_valid(list/payload)
	return islist(payload) && istext(payload["character_id"]) && length(payload["character_id"])

/datum/region_travel/in_absentia/build(list/payload, incoming)
	if (!payload_valid(payload))
		return null
	var/turf/spawn_t = locate(12, 12, 1)
	var/mob/living/ia_citizen/C = new(spawn_t, payload["character_id"], payload["account_id"], payload["species"], payload["base_stats"])
	if (istext(payload["name"]) && length(payload["name"]))
		C.name = payload["name"]
	C.discord_id = payload["discord_id"]
	C.byond_ckey = payload["byond_ckey"]
	if (islist(payload["expertise"]))
		C.expertise = payload["expertise"].Copy()
	if (islist(payload["knowledge"]))
		for (var/k in payload["knowledge"])
			C.grant_knowledge(k, IA_KNOWLEDGE_LEGACY, TRUE)
	if (isnum(payload["stamina_current"]))
		C.current_stamina = clamp(payload["stamina_current"], 0, C.max_stamina)
	if (isnum(payload["wu_earned_total"]))
		C.wu_earned_total = payload["wu_earned_total"]
	if (isnum(payload["xp_total"]))
		C.xp_total = payload["xp_total"]
	if (isnum(payload["skillpoints_invested"]))
		C.skillpoints_invested = payload["skillpoints_invested"]
	if (islist(payload["inventory"]))
		for (var/list/irow in payload["inventory"])
			if (irow["item_kind"] == "research_material")
				new /obj/item/ia_research_material(C, irow["item_id"], irow["quantity"] || 1)
			else if (irow["item_kind"] == "crafted")
				new /obj/item/ia_crafted(C, irow["item_id"], irow["variant"], irow["quality"], irow["quantity"] || 1, irow["recipe_id"])
			else if (istext(irow["item_id"]))
				new /obj/item/ia_material(C, irow["item_id"], irow["quantity"] || 1)
	var/packed_rt = text2num("[payload["packed_at_realtime"]]")
	if (isnum(packed_rt) && world.realtime > packed_rt)
		var/elapsed_sec = round((world.realtime - packed_rt) / 10)
		if (elapsed_sec > 0)
			ia_contracts_ss().catch_up_elapsed(min(elapsed_sec, 3600), 5)
	return C
