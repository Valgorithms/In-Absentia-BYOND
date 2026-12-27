// Buildings in In Absentia zones, registered in repository("buildings").
// Holds lazy_refs to workstations and stockpiles (zero raw persistent refs).

/datum/ia_building
	var/id = null
	var/building_type = null
	var/name = null
	var/zone_id = "ironhaven"
	var/integrity = 200
	var/max_integrity = 200
	var/condition = "functional"
	var/sealed_against_miasma = TRUE
	var/miasma_shielding = 0.85
	var/stamina_regen_bonus = 0.0
	var/breached = FALSE
	var/public_designation = "public"
	var/list/workstation_refs = null
	var/datum/lazy_ref/stockpile_ref = null

/datum/ia_building/New(p_id, p_type, p_zone = "ironhaven")
	..()
	id = p_id
	building_type = p_type
	zone_id = p_zone
	workstation_refs = list()
	var/list/def = ia_gamedata().building(p_type)
	if (islist(def))
		name = def["name"] || p_type
		max_integrity = isnum(def["max_integrity"]) ? def["max_integrity"] : 200
		integrity = max_integrity
		sealed_against_miasma = def["sealed_against_miasma"] ? TRUE : FALSE
		miasma_shielding = isnum(def["miasma_shielding"]) ? def["miasma_shielding"] : 0.8
		stamina_regen_bonus = isnum(def["stamina_regen_bonus"]) ? def["stamina_regen_bonus"] : 0.0
	else
		name = p_type || p_id
	if (id)
		ia_buildings_repo().add(src)

/datum/ia_building/Destroy(force = FALSE)
	if (id)
		ia_buildings_repo().remove(src)
	workstation_refs = null
	stockpile_ref = null
	return ..()

/datum/ia_building/proc/add_workstation(obj/structure/ia_workstation/W)
	if (!istype(W) || QDELETED(W))
		return FALSE
	W.building_id = id
	W.zone_id = zone_id
	LAZYINITLIST(workstation_refs)
	workstation_refs += lazy_ref(W)
	return TRUE

/datum/ia_building/proc/set_stockpile(obj/structure/ia_stockpile/S)
	if (!istype(S) || QDELETED(S))
		stockpile_ref = null
		return FALSE
	S.building_id = id
	S.zone_id = zone_id
	stockpile_ref = lazy_ref(S)
	return TRUE

/datum/ia_building/proc/get_stockpile()
	return istype(stockpile_ref) ? stockpile_ref.resolve() : null

/datum/ia_building/proc/find_workstation(w_type, require_free = FALSE)
	if (!islist(workstation_refs))
		return null
	for (var/datum/lazy_ref/R in workstation_refs)
		var/obj/structure/ia_workstation/W = R.resolve()
		if (!istype(W) || QDELETED(W))
			continue
		if (w_type && W.workstation_type != w_type && W.workstation_id != w_type)
			continue
		if (require_free && W.is_occupied())
			continue
		return W
	return null

/datum/ia_building/proc/is_functional()
	return condition == "functional" && !breached && integrity > 0

/datum/ia_building/proc/take_damage(amount)
	if (!isnum(amount) || amount <= 0)
		return
	integrity = max(0, integrity - amount)
	if (integrity <= 0)
		condition = "destroyed"
		breached = TRUE
	else if (integrity < max_integrity * 0.5)
		condition = "damaged"
		breached = TRUE
	SEND_SIGNAL(src, COMSIG_IA_BUILDING_CHANGED, condition, breached)

/datum/ia_building/proc/repair(amount)
	if (!isnum(amount) || amount <= 0)
		return
	integrity = min(max_integrity, integrity + amount)
	if (integrity >= max_integrity * 0.5)
		condition = "functional"
		breached = FALSE
	else if (integrity > 0)
		condition = "damaged"
	SEND_SIGNAL(src, COMSIG_IA_BUILDING_CHANGED, condition, breached)

/datum/ia_building/proc/set_breached(is_breached)
	breached = is_breached ? TRUE : FALSE
	SEND_SIGNAL(src, COMSIG_IA_BUILDING_CHANGED, condition, breached)

/datum/ia_building/proc/effective_miasma()
	var/datum/ia_zone/Z = ia_zone_get(zone_id)
	var/ambient = Z ? Z.miasma_pressure : 0
	if (breached || !sealed_against_miasma)
		return max(ambient, breached ? IA_MIASMA_BREACH_LEVEL : ambient)
	return clamp(ambient * (1 - clamp(miasma_shielding, 0, 1)), 0, 1)

/datum/ia_building/proc/snapshot()
	var/list/ws = list()
	for (var/datum/lazy_ref/R in workstation_refs)
		var/obj/structure/ia_workstation/W = R.resolve()
		if (istype(W) && !QDELETED(W))
			ws += list(W.snapshot())
	var/obj/structure/ia_stockpile/S = get_stockpile()
	return list(
		"id" = id,
		"building_type" = building_type,
		"name" = name,
		"zone_id" = zone_id,
		"integrity" = integrity,
		"max_integrity" = max_integrity,
		"condition" = condition,
		"sealed_against_miasma" = sealed_against_miasma ? TRUE : FALSE,
		"breached" = breached ? TRUE : FALSE,
		"effective_miasma" = effective_miasma(),
		"public_designation" = public_designation,
		"workstations" = ws,
		"stockpile" = S ? S.snapshot() : null,
	)
