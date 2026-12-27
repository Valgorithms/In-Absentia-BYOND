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
