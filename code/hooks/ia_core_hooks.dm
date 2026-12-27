// civ13-core game hooks, storey helpers, persistent ruleset, and base tech level for In Absentia.

/atom/movable
	var/ia_storey = 0

/turf
	var/ia_min_storey = 0
	var/ia_max_storey = 0
	var/ia_miasma_ambient = 0
	var/ia_zone_id = "ironhaven"

/turf/proc/ia_has_floor_above(storey)
	return storey >= ia_min_storey && storey < ia_max_storey

/datum/core_hooks/in_absentia
	var/world_key = "ironhaven"

/datum/core_hooks/in_absentia/world_id()
	return world_key

/datum/core_hooks/in_absentia/storey_of(atom/movable/A)
	return istype(A) ? (A.ia_storey || 0) : 0

/datum/core_hooks/in_absentia/storey_range(turf/T)
	if (!isturf(T))
		return list(0, 0)
	return list(T.ia_min_storey, T.ia_max_storey)

/datum/core_hooks/in_absentia/storey_floor_between(turf/T, storey)
	return isturf(T) ? T.ia_has_floor_above(storey) : FALSE

/datum/core_hooks/in_absentia/storeys_in_use()
	return TRUE

/datum/core_hooks/in_absentia/tech_scope_of(datum/thing)
	if (istype(thing, /mob/living/ia_citizen))
		var/mob/living/ia_citizen/C = thing
		return "char:[C.ia_char_id]"
	if (istype(thing, /datum/ia_zone))
		var/datum/ia_zone/Z = thing
		return "zone:[Z.zone_id]"
	return "world"

/datum/core_hooks/in_absentia/tech_start_level(scope_key)
	return "renaissance"

/datum/core_hooks/in_absentia/http_request(method, url, body = "", list/headers = null)
	return ia_sidecar_http(method, url, body, headers)

/datum/core_hooks/in_absentia/http_post(url, body, list/headers)
	return ia_sidecar_http("POST", url, body, headers)

/datum/core_hooks/in_absentia/http_get(url, list/headers)
	return ia_sidecar_http("GET", url, "", headers)

/datum/core_hooks/in_absentia/env_sim_enabled(z = 0)
	return z >= 1 && z <= world.maxz

/datum/core_hooks/in_absentia/env_cell_is_exterior(turf/T, storey = 0)
	return istype(T, /turf/open/frontier) || istype(T, /turf/open/miasma)

/datum/core_hooks/in_absentia/env_cell_sealed(turf/T, storey = 0)
	return isturf(T) ? T.density : TRUE

// Base tech level so tech_levels() scopes initialize cleanly on Renaissance Kingdom.
/datum/tech_level/ia_renaissance
	id = "renaissance"
	name = "Renaissance Kingdom"
	description = "Ironhaven's baseline craft, masonry, and warding traditions."
	order = 10
	techs = list()

// Persistent world ruleset (never ends automatically).
/datum/ruleset/in_absentia_persistent
	id = "in_absentia_persistent"
	name = "In Absentia Persistent"
	description = "Persistent cooperative civilization-building world."
	rules = list("raids", "miasma", "governance", "pvp_disabled")
	settings = list(
		"time_scale" = 1.0,
		"pause_cap" = IA_DEFAULT_PAUSE_CAP,
		"pause_decay_hours" = 24,
		"min_char_skillpoints" = 5,
	)

/datum/ruleset/in_absentia_persistent/check_finished()
	return null

// Strong-retention repository for pure datums (zones, buildings, contracts) that aren't map atoms.
/datum/repository/ia_memory/make_backend()
	return new /datum/cache_backend/memory

/proc/ia_zones_repo()
#ifdef SPACEMAN_DMM
	set SpacemanDMM_return_type = /datum/repository
#endif
	return repository("zones", /datum/repository/ia_memory)

/proc/ia_buildings_repo()
#ifdef SPACEMAN_DMM
	set SpacemanDMM_return_type = /datum/repository
#endif
	return repository("buildings", /datum/repository/ia_memory)

/proc/ia_contracts_repo()
#ifdef SPACEMAN_DMM
	set SpacemanDMM_return_type = /datum/repository
#endif
	return repository("contracts", /datum/repository/ia_memory)
