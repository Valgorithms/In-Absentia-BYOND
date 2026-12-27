// The "In Absentia" puppet component: keeps online and offline characters physically at their
// workstation, animates labor, moves them to rest when SPENT, and auto-resumes on recovery.

/datum/component/contract_worker
	dupe_mode = COMPONENT_DUPE_ALLOWED
	var/contract_id = null
	var/datum/lazy_ref/workstation_ref = null
	var/is_resting = FALSE
	var/work_ticks = 0

/datum/component/contract_worker/Initialize(p_contract_id, obj/structure/ia_workstation/W = null)
	if (!istype(parent, /mob/living/ia_citizen))
		return COMPONENT_INCOMPATIBLE
	contract_id = p_contract_id
	if (istype(W) && !QDELETED(W))
		workstation_ref = lazy_ref(W)
	move_to_workstation()

/datum/component/contract_worker/Destroy(force = FALSE)
	var/mob/living/ia_citizen/C = parent
	if (istype(C) && !QDELETED(C))
		C.resting = FALSE
		restore_idle_icon(C)
	workstation_ref = null
	return ..()

/datum/component/contract_worker/proc/restore_idle_icon(mob/living/ia_citizen/C)
	switch (C.species_id)
		if (IA_SPECIES_ORC)
			C.icon_state = "orc"
		if (IA_SPECIES_AVIAN)
			C.icon_state = "avian"
		if (IA_SPECIES_STRIDER)
			C.icon_state = "strider"
		else
			C.icon_state = "human"

/datum/component/contract_worker/proc/move_to_workstation()
	var/mob/living/ia_citizen/C = parent
	if (!istype(C) || QDELETED(C))
		return
	var/obj/structure/ia_workstation/W = istype(workstation_ref) ? workstation_ref.resolve() : null
	if (istype(W) && !QDELETED(W))
		var/turf/T = turf_of(W)
		if (T)
			C.loc = T
			C.ia_storey = W.ia_storey
	C.resting = FALSE
	is_resting = FALSE
	C.icon_state = "working"

/datum/component/contract_worker/proc/enter_rest()
	var/mob/living/ia_citizen/C = parent
	if (!istype(C) || QDELETED(C))
		return
	var/datum/ia_zone/Z = ia_zone_get(C.zone_id)
	if (Z)
		var/obj/structure/ia_workstation/bunk = Z.find_workstation("rest_bunk", null, FALSE)
		if (bunk && !QDELETED(bunk))
			var/turf/T = turf_of(bunk)
			if (T)
				C.loc = T
				C.ia_storey = bunk.ia_storey
	C.resting = TRUE
	is_resting = TRUE
	C.icon_state = "resting"

/datum/component/contract_worker/proc/resume_work()
	move_to_workstation()

/datum/component/contract_worker/proc/step_animation()
	var/mob/living/ia_citizen/C = parent
	if (!istype(C) || QDELETED(C) || is_resting)
		return
	work_ticks++
	C.icon_state = "working"
	C.dir = (work_ticks % 2) ? EAST : WEST
