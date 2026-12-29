// Zones, turfs (interior, frontier, Miasma, walls), and governance/environment summaries.

/turf/open
	icon = 'icons/ia_turfs.dmi'
	icon_state = "floor_stone"
	density = FALSE
	opacity = FALSE

/turf/open/floor/stone
	name = "stone floor"
	icon_state = "floor_stone"

/turf/open/floor/wood
	name = "wooden floor"
	icon_state = "floor_wood"

/turf/open/frontier
	name = "frontier grass"
	icon_state = "frontier"
	ia_miasma_ambient = 0.35

/turf/open/miasma
	name = "miasma wastes"
	icon_state = "miasma"
	ia_miasma_ambient = IA_MIASMA_FRONTIER_LEVEL

/turf/closed
	icon = 'icons/ia_turfs.dmi'
	icon_state = "wall_stone"
	density = TRUE
	opacity = TRUE

/turf/closed/wall/stone
	name = "fortified stone wall"
	icon_state = "wall_stone"

/datum/ia_zone
	var/id = null
	var/zone_id = null
	var/name = "Ironhaven Core"
	var/mana_level = 75
	var/mana_capacity = 100
	var/miasma_pressure = 0.20
	var/tax_rate = 0.05
	var/civic_treasury_wu = 0
	var/next_raid_epoch = 0
	var/morale = 1.0
	var/list/building_ids = null
	var/datum/lazy_ref/chalice_ref = null
	var/datum/lazy_ref/main_stockpile_ref = null
	var/list/policies = null
	// Wave A: Active office holders & live sector buffs synced from GovernanceService
	var/list/active_offices = null
	// Wave B: Civic Armory defense rating & items
	var/list/armory_items = null
	var/armory_defense_rating = 0
	// Wave C/D: World seed & arcane season for deterministic research drift / frontier rings
	var/world_seed = "ironhaven_seed_v1"
	var/arcane_season = "vernal_tide"

/datum/ia_zone/New(p_id = "ironhaven", p_name = "Ironhaven Core")
	..()
	id = p_id
	zone_id = p_id
	name = p_name
	building_ids = list()
	policies = list()
	active_offices = list()
	armory_items = list()
	ia_zones_repo().add(src)

/datum/ia_zone/Destroy(force = FALSE)
	if (id)
		ia_zones_repo().remove(src)
	chalice_ref = null
	main_stockpile_ref = null
	building_ids = null
	return ..()

/datum/ia_zone/proc/register_building(datum/ia_building/B)
	if (!istype(B) || !B.id)
		return FALSE
	LAZYINITLIST(building_ids)
	building_ids |= B.id
	return TRUE

/datum/ia_zone/proc/set_chalice(obj/structure/ia_chalice/C)
	if (!istype(C) || QDELETED(C))
		chalice_ref = null
		return FALSE
	chalice_ref = lazy_ref(C)
	return TRUE

/datum/ia_zone/proc/get_chalice()
	return istype(chalice_ref) ? chalice_ref.resolve() : null

/datum/ia_zone/proc/set_main_stockpile(obj/structure/ia_stockpile/S)
	if (!istype(S) || QDELETED(S))
		main_stockpile_ref = null
		return FALSE
	main_stockpile_ref = lazy_ref(S)
	return TRUE

/datum/ia_zone/proc/get_main_stockpile()
	return istype(main_stockpile_ref) ? main_stockpile_ref.resolve() : null

/datum/ia_zone/proc/get_building(b_id)
	return ia_buildings_repo().get(b_id)

/datum/ia_zone/proc/get_building_by_type(b_type)
	if (!islist(building_ids))
		return null
	for (var/b_id in building_ids)
		var/datum/ia_building/B = ia_buildings_repo().get(b_id)
		if (istype(B) && (B.building_type == b_type || B.id == b_type))
			return B
	return null

/datum/ia_zone/proc/find_workstation(w_type, b_type = null, require_free = FALSE)
	if (b_type)
		var/datum/ia_building/B = get_building_by_type(b_type)
		if (B)
			return B.find_workstation(w_type, require_free)
		return null
	if (!islist(building_ids))
		return null
	for (var/b_id in building_ids)
		var/datum/ia_building/B = ia_buildings_repo().get(b_id)
		if (!istype(B))
			continue
		var/obj/structure/ia_workstation/W = B.find_workstation(w_type, require_free)
		if (W)
			return W
	return null

/// Computes effective Miasma concentration (0..1) at turf T (and optional building B),
/// accounting for Town Hall Chalice ward radiation aura via env_rad_local_rate_at().
/datum/ia_zone/proc/miasma_at_turf(turf/T, datum/ia_building/B = null)
	if (istype(B))
		var/b_miasma = B.effective_miasma()
		if (B.breached)
			return b_miasma
		return clamp(b_miasma, 0, 1)
	var/base_miasma = isturf(T) && T.ia_miasma_ambient > 0 ? T.ia_miasma_ambient : miasma_pressure
	var/ward_rate = isturf(T) ? env_rad_local_rate_at(T, 0) : 0
	var/ward_suppression = clamp(ward_rate / 25, 0, 0.9)
	return clamp(base_miasma * (1 - ward_suppression), 0, 1)

/datum/ia_zone/proc/add_mana(amount)
	if (!isnum(amount))
		return mana_level
	mana_level = clamp(mana_level + amount, 0, mana_capacity)
	return mana_level

/// Applies a governance policy enacted via the ReactPHP Gateway (ia_governance_apply).
/datum/ia_zone/proc/apply_governance_policy(policy_type, list/payload)
	if (!istext(policy_type) || !length(policy_type))
		return list("ok" = FALSE, "error" = "policy_type is required")
	LAZYINITLIST(policies)
	switch (policy_type)
		if ("tax_rate", "set_tax_rate")
			var/raw_rate = islist(payload) ? (isnull(payload["tax_rate"]) ? payload["rate"] : payload["tax_rate"]) : null
			var/rate = isnull(raw_rate) ? null : text2num("[raw_rate]")
			if (!isnum(rate) || rate < 0 || rate > 0.25)
				return list("ok" = FALSE, "error" = "tax_rate must be between 0.0 and 0.25")
			tax_rate = rate
			policies["tax_rate"] = tax_rate
			return list("ok" = TRUE, "policy_type" = policy_type, "tax_rate" = tax_rate)
		if ("building_designation", "public_designation")
			var/b_id = islist(payload) ? payload["building_id"] : null
			var/desig = islist(payload) ? payload["designation"] : null
			var/datum/ia_building/B = get_building(b_id) || get_building_by_type(b_id)
			if (!B || !istext(desig))
				return list("ok" = FALSE, "error" = "invalid building_id or designation")
			B.public_designation = desig
			policies["building_designation:[B.id]"] = desig
			return list("ok" = TRUE, "policy_type" = policy_type, "building_id" = B.id, "designation" = desig)
		if ("public_priority", "building_priority")
			var/priority = islist(payload) ? (isnull(payload["priority"]) ? payload["building_id"] : payload["priority"]) : null
			policies["public_priority"] = priority
			return list("ok" = TRUE, "policy_type" = policy_type, "public_priority" = priority)
		else
			policies[policy_type] = payload
			return list("ok" = TRUE, "policy_type" = policy_type)

/// Applies live Office Sector Buffs synced via ia_office_buffs_sync (Wave A).
/datum/ia_zone/proc/sync_office_buffs(list/offices_map)
	active_offices = list()
	var/list/applied = list()
	var/datum/ia_gamedata/GD = ia_gamedata()
	if (islist(offices_map))
		for (var/office_id in offices_map)
			var/holder = offices_map[office_id]
			if (!holder)
				continue
			var/list/odef = GD.office_def(office_id)
			var/list/sb = islist(odef) && islist(odef["sector_buff"]) ? odef["sector_buff"].Copy() : list()
			active_offices[office_id] = list(
				"office_id" = office_id,
				"holder" = holder,
				"sector_buff" = sb,
			)
			applied[office_id] = sb
	return list("zone_id" = zone_id, "active_offices" = active_offices.Copy(), "sector_buffs" = applied)

/datum/ia_zone/proc/office_efficiency_bonus(discipline)
	var/bonus = 0
	if (islist(active_offices))
		for (var/oid in active_offices)
			var/list/row = active_offices[oid]
			var/list/sb = islist(row) ? row["sector_buff"] : null
			if (islist(sb) && sb["discipline"] == discipline && isnum(sb["efficiency_bonus"]))
				bonus += sb["efficiency_bonus"]
	return round(bonus, 0.01)

/datum/ia_zone/proc/office_chalice_decay_mult()
	var/mult = 1.0
	if (islist(active_offices))
		for (var/oid in active_offices)
			var/list/row = active_offices[oid]
			var/list/sb = islist(row) ? row["sector_buff"] : null
			if (islist(sb) && isnum(sb["chalice_decay_reduction"]))
				mult *= max(0.5, 1.0 - sb["chalice_decay_reduction"])
	var/gw_mult = ia_great_works_bonus("chalice_decay_mult")
	if (isnum(gw_mult) && gw_mult > 0 && gw_mult < 1)
		mult *= gw_mult
	return round(mult, 0.02)

/datum/ia_zone/proc/office_stamina_regen_bonus()
	var/bonus = 0
	if (islist(active_offices))
		for (var/oid in active_offices)
			var/list/row = active_offices[oid]
			var/list/sb = islist(row) ? row["sector_buff"] : null
			if (islist(sb) && isnum(sb["stamina_regen_bonus"]))
				bonus += sb["stamina_regen_bonus"]
	return round(bonus, 0.01)

/datum/ia_zone/proc/office_raid_wall_mitigation()
	var/mit = 0
	if (islist(active_offices))
		for (var/oid in active_offices)
			var/list/row = active_offices[oid]
			var/list/sb = islist(row) ? row["sector_buff"] : null
			if (islist(sb) && isnum(sb["raid_wall_mitigation"]))
				mit += sb["raid_wall_mitigation"]
	return clamp(round(mit, 0.02), 0, 0.4)

/datum/ia_zone/proc/snapshot()
	var/list/blds = list()
	for (var/b_id in building_ids)
		var/datum/ia_building/B = ia_buildings_repo().get(b_id)
		if (istype(B))
			blds += list(B.snapshot())
	var/obj/structure/ia_chalice/C = get_chalice()
	var/obj/structure/ia_stockpile/S = get_main_stockpile()
	return list(
		"zone_id" = zone_id,
		"name" = name,
		"mana_level" = mana_level,
		"mana_capacity" = mana_capacity,
		"miasma_pressure" = miasma_pressure,
		"tax_rate" = tax_rate,
		"civic_treasury_wu" = civic_treasury_wu,
		"next_raid_epoch" = next_raid_epoch,
		"morale" = morale,
		"chalice" = C ? C.chalice_snapshot() : null,
		"main_stockpile" = S ? S.snapshot() : null,
		"buildings" = blds,
		"policies" = islist(policies) ? policies.Copy() : list(),
		"active_offices" = islist(active_offices) ? active_offices.Copy() : list(),
		"armory_defense_rating" = armory_defense_rating,
		"world_seed" = world_seed,
		"arcane_season" = arcane_season,
	)

/// Helper returning a zone datum by id.
/proc/ia_zone_get(zone_id = "ironhaven")
#ifdef SPACEMAN_DMM
	set SpacemanDMM_return_type = /datum/ia_zone
#endif
	return ia_zones_repo().get(zone_id)
