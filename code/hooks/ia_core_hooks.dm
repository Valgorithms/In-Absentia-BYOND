// civ13-core game hooks, storey helpers, assets/free_view/voice/tickets/lifecycle adapters,
// persistent ruleset, and strong-retention repositories for In Absentia.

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
	var/saving = FALSE
	var/loading = FALSE
	var/tilted_clients = 0

/datum/core_hooks/in_absentia/world_id()
	return world_key

/datum/core_hooks/in_absentia/save_in_progress()
	return saving

/datum/core_hooks/in_absentia/load_in_progress()
	return loading

/datum/core_hooks/in_absentia/storey_of(atom/movable/A)
	return istype(A) ? (A.ia_storey || 0) : 0

/datum/core_hooks/in_absentia/storey_range(turf/T)
	if (!isturf(T))
		return list(0, 0)
	return list(T.ia_min_storey, T.ia_max_storey)

/datum/core_hooks/in_absentia/storey_floor_between(turf/T, storey)
	return isturf(T) ? T.ia_has_floor_above(storey) : FALSE

/datum/core_hooks/in_absentia/storey_connector(atom/A, atom/other)
	if (istype(A, /obj/structure/ia_stairs))
		return TRUE
	return FALSE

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

// --- Volumetric rolling mist / fog hooks (core/modules/env_sim/fog_view.dm) -

/datum/core_hooks/in_absentia/fog_view_icon()
	return 'core/core/icons/weather_fog.dmi'

/datum/core_hooks/in_absentia/fog_view_density_at(mob/M)
	if (!M)
		return 0
	var/atom/A = M
	while (A && !isturf(A))
		A = A.loc
	var/turf/T = A
	if (!isturf(T))
		return 0
	var/miasma = isnum(T.ia_miasma_ambient) ? clamp(T.ia_miasma_ambient, 0, 1) : 0
	if (istype(T, /turf/open/miasma))
		miasma = max(miasma, 0.75)
	if (SSenv_weather && !QDELETED(SSenv_weather))
		var/datum/env_field_grid/EG = SSenv_weather.get_grid(T.z)
		if (EG && EG.survey_done)
			miasma = max(miasma, EG.fog_at(T.x, T.y))
	return clamp(miasma, 0, 1)

/datum/core_hooks/in_absentia/fog_view_tint(mob/M)
	var/atom/A = M
	while (A && !isturf(A))
		A = A.loc
	var/turf/T = A
	if (istype(T, /turf/open/miasma) || (isturf(T) && T.ia_miasma_ambient > 0.35))
		return "#766e92"
	return "#6c748c"

/datum/core_hooks/in_absentia/fog_view_light_beam(mob/M)
	if (!M || !M.luminosity)
		return null
	return list(
		"dir" = M.dir,
		"power" = clamp(M.luminosity / 5, 0.5, 1.2),
		"range" = clamp(M.luminosity + 1, 3, 10),
		"color" = "#ffdfb4",
		"directional" = FALSE,
	)

// --- 2.5D Free View hooks (core/modules/free_view/) ------------------------

/datum/core_hooks/in_absentia/free_view_new_view(client/C)
	return new /datum/free_view(C)

/datum/core_hooks/in_absentia/free_view_on_tilt_changed(client/C, on)
	tilted_clients = max(0, tilted_clients + (on ? 1 : -1))

// --- Asset Streaming hooks (civ13-core assets module) ----------------------

/datum/core_hooks/in_absentia/asset_manifest_path()
	return "tools/assets/packs.json"

/datum/core_hooks/in_absentia/asset_preload_policy()
	return 1

/datum/core_hooks/in_absentia/asset_client_context(C)
	return list(
		"region" = world_key,
		"ruleset" = round_rules().current ? round_rules().current.id : "in_absentia_persistent",
		"zone" = "ironhaven",
		"tech_level" = "renaissance",
	)

// --- Discord Voice & Tickets adapters (core/modules/discord/) --------------

/datum/discord_voice/in_absentia
	enable_voice_controls = TRUE

/datum/discord_voice/in_absentia/can_speak(mob/M)
	if (istype(M, /mob/living/ia_citizen))
		var/mob/living/ia_citizen/C = M
		return C.alive && !QDELETED(C)
	return ismob(M)

/datum/discord_voice/in_absentia/can_hear(mob/M)
	return ismob(M) && !QDELETED(M)

/datum/discord_voice/in_absentia/team_of(mob/M)
	if (istype(M, /mob/living/ia_citizen))
		var/mob/living/ia_citizen/C = M
		return C.zone_id || "ironhaven"
	return "ironhaven"

/datum/discord_voice/in_absentia/roster_world()
	return core_hooks().world_id()

/datum/discord_tickets/in_absentia
	var/list/notified = null

/datum/discord_tickets/in_absentia/round_id()
	return "ia-[core_hooks().world_id()]"

/datum/discord_tickets/in_absentia/staff_online()
	return 1

/datum/discord_tickets/in_absentia/notify_player(ckey, message)
	LAZYADD(notified, "[ckey]: [message]")
	core_hooks().log_core("TICKET_NOTIFY [ckey]: [message]")

// --- Host Lifecycle adapter (core/modules/host/host_lifecycle.dm) ----------

/datum/host_lifecycle/in_absentia/save_generation()
	return ia_persistence().generation

/datum/host_lifecycle/in_absentia/save_for_stop(operation)
	var/list/res = ia_persistence().save_world(null, "host_shutdown:[operation]")
	return islist(res) && res["saved"] ? TRUE : FALSE

/datum/host_lifecycle/in_absentia/status_extra(list/state)
	state["map"] = "Ironhaven Core"
	state["save_generation"] = save_generation()
	state["zones"] = ia_zones_repo().count()
	state["characters"] = repository("characters").count()
	state["contracts"] = ia_contracts_repo().count()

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
