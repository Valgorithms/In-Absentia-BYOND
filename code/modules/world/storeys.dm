// Multi-storey floor pieces and stair connectors for Ironhaven's 3-storey Town Hall
// (storey -1: Vault Cellar, storey 0: Ground Atrium, storey 1: Upper Council Hall & Arcane Spire).

/obj/structure/ia_storey_floor
	name = "Timber & Stone Upper Floor"
	icon = 'icons/ia_turfs.dmi'
	icon_state = "floor_wood"
	density = FALSE
	layer = TURF_LAYER + 0.2

/obj/structure/ia_storey_floor/New(loc, p_storey = 1)
	..()
	ia_storey = p_storey

/obj/structure/ia_stairs
	name = "Spiral Stone Staircase"
	icon = 'icons/ia_structures.dmi'
	icon_state = "civic_ledger"
	density = FALSE
	var/low_storey = -1
	var/high_storey = 1

/obj/structure/ia_stairs/New(loc, p_low = -1, p_high = 1, p_storey = 0)
	..()
	low_storey = p_low
	high_storey = p_high
	ia_storey = p_storey

/// Moves citizen C up or down one storey when standing in reach of this staircase.
/obj/structure/ia_stairs/proc/traverse(mob/living/ia_citizen/C, delta = 1)
	if (!istype(C) || QDELETED(C) || !in_reach(C, src))
		return FALSE
	var/target = clamp(C.ia_storey + (delta > 0 ? 1 : -1), low_storey, high_storey)
	if (target == C.ia_storey)
		return FALSE
	C.ia_storey = target
	return TRUE

/// Configures Ironhaven Town Hall's 3-storey column (-1 Vault Cellar, 0 Ground Atrium, 1 Council Hall)
/// and places stair connectors + storey floor pieces cleanly.
/proc/ia_setup_storey_levels(datum/ia_zone/Z)
	if (!istype(Z))
		return FALSE
	for (var/x in 10 to 14)
		for (var/y in 10 to 14)
			var/turf/T = locate(x, y, 1)
			if (!T)
				continue
			T.ia_min_storey = -1
			T.ia_max_storey = 1
			new /obj/structure/ia_storey_floor(T, 1)
			new /obj/structure/ia_storey_floor(T, -1)
	// Staircase connecting Cellar (-1) <-> Ground (0) <-> Upper Council Hall (1) at (10, 12)
	new /obj/structure/ia_stairs(locate(10, 12, 1), -1, 1, 0)
	return TRUE
