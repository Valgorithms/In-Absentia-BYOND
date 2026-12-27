// 64-bit Stream Saves (/datum/save_stream with pure-DM JSON fallback) + Unloaded Store helpers.
// Zero raw persistent object references.

var/global/datum/ia_persistence/ia_persistence_instance = null

/proc/ia_persistence()
#ifdef SPACEMAN_DMM
	set SpacemanDMM_return_type = /datum/ia_persistence
#endif
	if (!ia_persistence_instance)
		ia_persistence_instance = new /datum/ia_persistence
	return ia_persistence_instance

/datum/ia_persistence
	var/default_path = "data/saves/ironhaven.stream"
	var/generation = null
	var/save_serial = 0
	var/last_saved_epoch_ms = 0
	var/last_mode = "none"

/datum/ia_persistence/proc/build_world_state()
	var/list/zones_out = list()
	for (var/datum/ia_zone/Z in ia_zones_repo().all())
		if (!QDELETED(Z))
			zones_out += list(Z.snapshot())

	var/list/chars_out = list()
	for (var/mob/living/ia_citizen/C in repository("characters").all())
		if (!QDELETED(C))
			chars_out += list(C.snapshot())

	var/list/contracts_out = list()
	for (var/datum/ia_contract/ctr in ia_contracts_repo().all())
		if (!QDELETED(ctr))
			contracts_out += list(ctr.snapshot())

	return list(
		"schema_version" = 1,
		"world_id" = core_hooks().world_id(),
		"generation" = generation,
		"saved_at_realtime" = world.realtime,
		"last_tick_epoch_ms" = ia_contracts_ss().last_tick_epoch_ms,
		"zones" = zones_out,
		"characters" = chars_out,
		"contracts" = contracts_out,
	)

/// Saves world state via core/modules/persistence/save_stream.dm when savestream helper is present,
/// falling back cleanly to a pure-DM JSON stream file when native savestream binaries are absent.
/datum/ia_persistence/proc/save_world(save_path = null, reason = "manual")
	var/path = (istext(save_path) && length(save_path)) ? save_path : default_path
	var/datum/core_hooks/in_absentia/H = core_hooks()
	if (istype(H))
		H.saving = TRUE

	save_serial++
	generation = "gen-[core_hooks().world_id()]-[world.realtime]-[save_serial]"
	last_saved_epoch_ms = world.realtime * 100
	var/list/state = build_world_state()
	state["reason"] = reason
	var/encoded = json_encode(state)

	var/used_mode = "json_fallback"
	var/saved_ok = FALSE
	var/datum/save_stream/S = new /datum/save_stream
	if (S.available() && S.open_write(path))
		S.put("/ia/schema_version", 1)
		S.put("/ia/generation", generation)
		S.put("/ia/last_tick_epoch_ms", state["last_tick_epoch_ms"])
		S.put("/ia/world_json", encoded)
		var/list/summary = S.finish()
		if (islist(summary))
			used_mode = "savestream"
			saved_ok = TRUE
	qdel(S)

	if (!saved_ok)
		var/fallback_path = "[path].json"
		if (fexists(fallback_path))
			fdel(fallback_path)
		saved_ok = text2file(encoded, fallback_path) ? TRUE : FALSE
		if (saved_ok)
			used_mode = "json_fallback"

	last_mode = used_mode
	if (istype(H))
		H.saving = FALSE

	return list(
		"saved" = saved_ok ? TRUE : FALSE,
		"path" = used_mode == "savestream" ? path : "[path].json",
		"mode" = used_mode,
		"generation" = generation,
		"zones" = length(state["zones"]),
		"characters" = length(state["characters"]),
		"contracts" = length(state["contracts"]),
		"last_tick_epoch_ms" = state["last_tick_epoch_ms"],
	)

/// Loads world state from savestream or JSON fallback, restoring Chalice/zone/building/citizen metrics
/// and optionally running deterministic catch_up_elapsed(catch_up_delta_sec) for offline time!
/datum/ia_persistence/proc/load_world(save_path = null, catch_up_delta_sec = 0)
	var/path = (istext(save_path) && length(save_path)) ? save_path : default_path
	var/datum/core_hooks/in_absentia/H = core_hooks()
	if (istype(H))
		H.loading = TRUE

	var/raw_json = null
	var/used_mode = "none"
	var/datum/save_stream/S = new /datum/save_stream
	if (S.available() && fexists(path) && S.open_read(path))
		raw_json = S.get("/ia/world_json")
		S.close()
		if (istext(raw_json) && length(raw_json))
			used_mode = "savestream"
	qdel(S)

	if (!raw_json)
		var/fallback_path = fexists("[path].json") ? "[path].json" : path
		if (fexists(fallback_path))
			raw_json = file2text(fallback_path)
			used_mode = "json_fallback"

	if (!istext(raw_json) || !length(raw_json))
		if (istype(H))
			H.loading = FALSE
		return list("loaded" = FALSE, "error" = "save_not_found")

	var/list/state = null
	try
		state = json_decode(raw_json)
	catch
		state = null

	if (!islist(state))
		if (istype(H))
			H.loading = FALSE
		return list("loaded" = FALSE, "error" = "invalid_save_json")

	// Restore zone & Chalice state
	var/restored_zones = 0
	if (islist(state["zones"]))
		for (var/list/zrow in state["zones"])
			var/datum/ia_zone/Z = ia_zone_get(zrow["zone_id"])
			if (!Z)
				continue
			if (isnum(zrow["mana_level"]))
				Z.mana_level = zrow["mana_level"]
			if (isnum(zrow["tax_rate"]))
				Z.tax_rate = clamp(zrow["tax_rate"], 0, 0.25)
			if (isnum(zrow["civic_treasury_wu"]))
				Z.civic_treasury_wu = zrow["civic_treasury_wu"]
			if (islist(zrow["chalice"]))
				var/obj/structure/ia_chalice/Ch = Z.get_chalice()
				if (Ch && isnum(zrow["chalice"]["mana_charge"]))
					Ch.mana_charge = clamp(zrow["chalice"]["mana_charge"], 0, Ch.mana_capacity)
					Ch.sync_ward_aura()
			restored_zones++

	// Restore citizen expertise, WU, stamina
	var/restored_chars = 0
	if (islist(state["characters"]))
		for (var/list/crow in state["characters"])
			var/mob/living/ia_citizen/C = ia_citizen_get(crow["character_id"])
			if (!C)
				continue
			if (islist(crow["expertise"]))
				C.expertise = crow["expertise"].Copy()
			if (isnum(crow["wu_earned_total"]))
				C.wu_earned_total = crow["wu_earned_total"]
			if (islist(crow["stamina"]) && isnum(crow["stamina"]["current"]))
				C.current_stamina = clamp(crow["stamina"]["current"], 0, C.max_stamina)
			restored_chars++

	generation = state["generation"] || generation
	if (istype(H))
		H.loading = FALSE

	var/catch_up_steps = 0
	if (isnum(catch_up_delta_sec) && catch_up_delta_sec > 0)
		catch_up_steps = ia_contracts_ss().catch_up_elapsed(catch_up_delta_sec, 5)

	return list(
		"loaded" = TRUE,
		"mode" = used_mode,
		"generation" = generation,
		"restored_zones" = restored_zones,
		"restored_characters" = restored_chars,
		"catch_up_steps" = catch_up_steps,
	)

/// Archives an unloaded world datum into civ13-core's loopback unloaded_store (proc-db).
/datum/ia_persistence/proc/archive_unloaded(store_key, list/payload)
	var/datum/unloaded_store/U = lazy_ref_unloaded_store()
	if (!U || !U.is_ready())
		return FALSE
	return U.put_object(store_key, json_encode(payload))

/// Restores an archived object payload from civ13-core's loopback unloaded_store (proc-db).
/datum/ia_persistence/proc/restore_unloaded(store_key)
	var/datum/unloaded_store/U = lazy_ref_unloaded_store()
	if (!U || !U.is_ready())
		return null
	var/raw = U.get_object(store_key)
	if (!istext(raw) || !length(raw))
		return null
	try
		return json_decode(raw)
	catch
		return null
