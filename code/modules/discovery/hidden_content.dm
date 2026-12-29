// Wave C & D: Hidden Content & Discovery Engine, Secret-Safe Visibility,
// World Phenomena, Buried Ruins & Miasma Anomalies, Deed-Based Secret Species,
// Mid-Life Transmogrification, and Living World Chronicle.

/mob/living/ia_citizen
	var/list/unlocked_secrets = null
	var/list/deed_counters = null

// --- Living World Chronicle (zero eager globals) ---------------------------

var/global/datum/ia_chronicle/ia_chronicle_instance = null

/proc/ia_chronicle()
#ifdef SPACEMAN_DMM
	set SpacemanDMM_return_type = /datum/ia_chronicle
#endif
	if (!ia_chronicle_instance)
		ia_chronicle_instance = new /datum/ia_chronicle
	return ia_chronicle_instance

/datum/ia_chronicle
	var/list/entries = null
	var/max_entries = 250
	var/serial = 0

/datum/ia_chronicle/proc/record(category, title, summary, zone_id = "ironhaven", actor_id = null, list/metadata = null)
	LAZYINITLIST(entries)
	serial++
	var/list/entry = list(
		"id" = "chr_[world.realtime]_[serial]",
		"category" = category || "milestone",
		"title" = title || "World Milestone",
		"summary" = summary || "",
		"zone_id" = zone_id,
		"actor_id" = actor_id,
		"world_time" = world.time,
		"realtime" = world.realtime,
		"metadata" = islist(metadata) ? metadata.Copy() : list(),
	)
	entries += list(entry)
	if (entries.len > max_entries)
		entries.Cut(1, 2)
	ia_event_bridge().emit_event("chronicle.recorded", "chronicle:[entry["id"]]", entry)
	return entry

/datum/ia_chronicle/proc/query(limit = 50, event_type = null)
	var/list/out = list()
	if (!islist(entries))
		return out
	var/cap = isnum(limit) && limit > 0 ? min(round(limit), 200) : 50
	for (var/i = entries.len, i >= 1 && out.len < cap, i--)
		var/list/e = entries[i]
		if (istext(event_type) && length(event_type) && e["category"] != event_type)
			continue
		out += list(e)
	return out

/proc/ia_record_chronicle(category, title, summary, zone_id = "ironhaven", actor_id = null, list/metadata = null)
	return ia_chronicle().record(category, title, summary, zone_id, actor_id, metadata)

// --- Secret-Safe Visibility & World Phenomena ------------------------------

/proc/ia_is_secret_unlocked(mob/living/ia_citizen/C, secret_id)
	if (!istype(C) || QDELETED(C) || !istext(secret_id))
		return FALSE
	if (islist(C.unlocked_secrets) && (secret_id in C.unlocked_secrets))
		return TRUE
	if (C.knows(secret_id))
		return TRUE
	return FALSE

/proc/ia_unlock_secret(mob/living/ia_citizen/C, secret_type, secret_id, via = IA_DISCOVER_PHENOMENON)
	if (!istype(C) || QDELETED(C) || !istext(secret_id) || !length(secret_id))
		return FALSE
	LAZYINITLIST(C.unlocked_secrets)
	if (secret_id in C.unlocked_secrets)
		return FALSE
	C.unlocked_secrets[secret_id] = list(
		"secret_type" = secret_type,
		"secret_id" = secret_id,
		"via" = via,
		"discovered_at" = world.realtime,
	)
	var/list/ev = list(
		"account_id" = C.account_id,
		"character_id" = C.ia_char_id,
		"secret_type" = secret_type,
		"secret_id" = secret_id,
		"via" = via,
	)
	ia_event_bridge().emit_event("secret.discovered", "secret:[C.account_id]:[secret_id]", ev)
	return TRUE

/// Returns ONLY public recipes plus any secret recipes this citizen has genuinely discovered (never leaks secrets!).
/proc/ia_visible_recipes_for(mob/living/ia_citizen/C)
	var/datum/ia_gamedata/GD = ia_gamedata()
	var/list/visible = list()
	var/redacted = 0
	for (var/rec_id in GD.recipes)
		var/list/rec = GD.recipes[rec_id]
		if (!islist(rec))
			continue
		if (GD.is_secret_entry(rec) && !ia_is_secret_unlocked(C, rec_id))
			redacted++
			continue
		visible += rec_id
	return list("visible" = visible, "redacted_secret_count" = redacted)

/// Evaluates active World Phenomena at (Z, storey) that can unlock hidden syncretic/phenomenon variants.
/proc/ia_active_world_phenomena(datum/ia_zone/Z, storey = 0)
	var/list/active = list()
	if (env_radiation_ss().solar_state == ENV_SOLAR_CME_STORM)
		active |= "mana_storm"
	if (istype(Z))
		var/obj/structure/ia_chalice/Ch = Z.get_chalice()
		if (Ch)
			if (Ch.charge_ratio() >= 0.95)
				active |= "chalice_golden_convergence"
			if (Ch.charge_ratio() <= 0.10)
				active |= "miasma_eclipse"
	if (storey <= -2)
		active |= "subterranean_depth"
	return active

/// Checks syncretic dual-discipline & world phenomenon triggers to organically reveal secret recipes.
/proc/ia_check_syncretic_secrets(mob/living/ia_citizen/C, datum/ia_zone/Z = null)
	if (!istype(C) || QDELETED(C))
		return list()
	var/list/revealed = list()
	var/list/phenom = ia_active_world_phenomena(Z || ia_zone_get(C.zone_id), C.ia_storey)
	if (C.get_expertise("smithing") >= 25 && C.get_expertise("arcanism") >= 10)
		if (ia_unlock_secret(C, "recipe", "iron_sword:ichor_folded", IA_DISCOVER_EXPERTISE))
			revealed += "iron_sword:ichor_folded"
	if (("mana_storm" in phenom) || ("chalice_golden_convergence" in phenom))
		if (C.get_expertise("smithing") >= 20 && C.get_expertise("arcanism") >= 15)
			if (ia_unlock_secret(C, "recipe", "mithril_blade:ley_quenched", IA_DISCOVER_PHENOMENON))
				revealed += "mithril_blade:ley_quenched"
	if (C.get_expertise("masonry") >= 20 && C.get_expertise("arcanism") >= 10)
		if (ia_unlock_secret(C, "recipe", "warded_bastion_wall:runed", IA_DISCOVER_EXPERTISE))
			revealed += "warded_bastion_wall:runed"
	if (C.get_expertise("cooking") >= 15 && C.get_expertise("apothecary") >= 10)
		if (ia_unlock_secret(C, "recipe", "ember_loaf:warded", IA_DISCOVER_EXPERTISE))
			revealed += "ember_loaf:warded"
	return revealed

// --- Buried Ruins & Miasma Anomalies ---------------------------------------

/// Scans zone_id for accessible buried Ruins and active Miasma Anomalies (boosted by miasma_scouting / Observatory).
/proc/ia_scan_zone_ruins_and_anomalies(zone_id = "ironhaven", mob/living/ia_citizen/scout = null)
	var/datum/ia_gamedata/GD = ia_gamedata()
	var/datum/ia_zone/Z = ia_zone_get(zone_id)
	var/list/rdef = GD.region_def(zone_id)
	var/role = (islist(rdef) && rdef["role"]) ? rdef["role"] : "core"
	var/scout_bonus = (istype(scout) && HAS_TRAIT(scout, "species_miasma_scouting")) ? TRUE : FALSE
	var/obs_bonus = ia_great_works_bonus("anomaly_detection_bonus") || 0

	var/list/ruins_out = list()
	for (var/ruin_id in GD.ruins)
		var/list/ruin = GD.ruins[ruin_id]
		if (!islist(ruin))
			continue
		var/list/roles = ruin["region_roles"]
		if (islist(roles) && !(role in roles))
			continue
		ruins_out += list(list(
			"id" = ruin_id,
			"name" = ruin["name"],
			"min_storey" = ruin["min_storey"],
			"effort_required" = ruin["effort_required"],
			"lore_fragment" = ruin["lore_fragment"],
		))

	var/list/anomalies_out = list()
	var/miasma = Z ? Z.miasma_pressure : 0.2
	for (var/anom_id in GD.miasma_anomalies)
		var/list/anom = GD.miasma_anomalies[anom_id]
		if (!islist(anom))
			continue
		var/min_m = isnum(anom["min_miasma"]) ? anom["min_miasma"] : 0.3
		if (miasma >= min_m || scout_bonus || obs_bonus > 0)
			anomalies_out += list(list(
				"id" = anom_id,
				"name" = anom["name"],
				"duration_sec" = anom["duration_sec"],
				"min_miasma" = min_m,
				"detected_via_scout" = scout_bonus ? TRUE : FALSE,
				"description" = anom["description"],
			))

	return list(
		"zone_id" = zone_id,
		"role" = role,
		"scout_bonus" = scout_bonus ? TRUE : FALSE,
		"ruins" = ruins_out,
		"anomalies" = anomalies_out,
	)

/// Resolves an EXCAVATE_RUIN contract: spawns physical relic_* items into owner/stockpile,
/// increments deep_delver deed for subterranean ruins (min_storey <= -2), and logs lore!
/proc/ia_resolve_ruin_excavation(datum/ia_contract/C, mob/living/ia_citizen/owner, obj/structure/ia_stockpile/S, guaranteed = FALSE)
	var/list/produced = list()
	var/datum/ia_gamedata/GD = ia_gamedata()
	var/list/ruin = GD.ruin_def(C.target_knowledge)
	if (!islist(ruin))
		return produced
	var/list/drops = ruin["relic_drops"]
	if (islist(drops))
		for (var/list/d in drops)
			var/chance = isnum(d["chance"]) ? d["chance"] : 0.5
			if (guaranteed || prob(chance * 100))
				var/mat_id = d["material_id"]
				var/qty = isnum(d["min_qty"]) ? d["min_qty"] : 1
				if (istype(owner) && !QDELETED(owner))
					new /obj/item/ia_material(owner, mat_id, qty)
				else if (istype(S) && !QDELETED(S))
					S.deposit_material(mat_id, qty)
				produced += list(list("material_id" = mat_id, "quantity" = qty, "category" = "unidentified_relic"))
	if (istype(owner) && isnum(ruin["min_storey"]) && ruin["min_storey"] <= -2)
		ia_record_deed(owner, "subterranean_ruins_excavated", 1)
	ia_record_chronicle("ruin", "Excavated [ruin["name"]]", ruin["lore_fragment"], C.zone_id, owner ? owner.ia_char_id : null, list("ruin_id" = C.target_knowledge, "relics" = produced))
	return produced

// --- Deed-Based Secret Species Unlocks & Mid-Life Transmogrification -------

/proc/ia_record_deed(mob/living/ia_citizen/C, deed_key, delta = 1)
	if (!istype(C) || QDELETED(C) || !istext(deed_key))
		return 0
	LAZYINITLIST(C.deed_counters)
	C.deed_counters[deed_key] = (C.deed_counters[deed_key] || 0) + delta
	var/val = C.deed_counters[deed_key]
	// Check deed thresholds for secret lineages!
	if (deed_key == "breached_raids_with_ichor" && val >= 5)
		ia_unlock_secret_species(C, "cinderborn", "cinderborn")
	else if ((deed_key == "chalice_wu_channeled" && val >= 500) || (deed_key == "mana_storm_rupture_survived" && val >= 1))
		ia_unlock_secret_species(C, "ley_touched", "ley_touched")
	else if (deed_key == "subterranean_ruins_excavated" && val >= 10)
		ia_unlock_secret_species(C, "deep_delver", "deep_delver")
	else if (deed_key == "frontier_caravan_deliveries" && val >= 10)
		ia_unlock_secret_species(C, "ironhoof_strider", "frontier_caravan_master")
	return val

/proc/ia_unlock_secret_species(mob/living/ia_citizen/C, species_id, deed_id)
	if (!istype(C) || QDELETED(C))
		return FALSE
	if (!ia_unlock_secret(C, "species", species_id, "DEED:[deed_id]"))
		return FALSE
	var/list/payload = list(
		"account_id" = C.account_id,
		"character_id" = C.ia_char_id,
		"species_id" = species_id,
		"deed_id" = deed_id,
	)
	ia_event_bridge().emit_event("legacy.species_unlocked", "species_unlock:[C.account_id]:[species_id]", payload)
	ia_record_chronicle("species_discovered", "Hidden Lineage Awakened: [species_id]", "[C.name] unlocked the [species_id] lineage through deed [deed_id].", C.zone_id, C.ia_char_id, payload)
	return TRUE

/// Resolves a risky mid-life Transmogrification ritual scaled by Chalice stability.
/proc/ia_resolve_transmogrification(mob/living/ia_citizen/C, target_species, deterministic_outcome = null)
	if (!istype(C) || QDELETED(C) || !C.alive)
		return list("ok" = FALSE, "code" = "CHARACTER_NOT_FOUND", "detail" = "Character not found or not alive.")
	var/list/ritual = ia_gamedata().transmog_ritual(target_species)
	if (!islist(ritual))
		return list("ok" = FALSE, "code" = "UNKNOWN_RITUAL", "detail" = "No transmogrification ritual for [target_species].")
	var/datum/ia_zone/Z = ia_zone_get(C.zone_id)
	var/obj/structure/ia_chalice/Ch = Z ? Z.get_chalice() : null
	var/stability = Ch ? Ch.resurrection_stability() : 0.5
	var/min_stab = isnum(ritual["min_chalice_stability"]) ? ritual["min_chalice_stability"] : 0.5
	if (stability < min_stab)
		return list("ok" = FALSE, "code" = "CHALICE_UNSTABLE", "detail" = "Chalice stability ([stability]) below required [min_stab].")

	var/outcome = deterministic_outcome
	if (!istext(outcome))
		var/success_p = clamp((ritual["base_success_chance"] || 0.7) * (0.85 + 0.3 * stability), 0.1, 0.98)
		var/death_p = clamp((ritual["death_risk"] || 0.05) * (1.5 - stability), 0.01, 0.4)
		var/roll = rand(1, 100) / 100
		if (roll <= success_p)
			outcome = "SUCCESS"
		else if (roll <= 1.0 - death_p)
			outcome = "MUTATION"
		else
			outcome = "DEATH"

	var/old_species = C.species_id
	if (outcome == "SUCCESS")
		C.species_id = target_species
		C.apply_species_defaults()
		ia_record_chronicle("transmogrification", "[C.name] Transmogrified", "[C.name] transformed from [old_species] into [target_species].", C.zone_id, C.ia_char_id)
	else if (outcome == "MUTATION")
		C.species_id = target_species
		C.apply_species_defaults()
		C.current_stamina = max(1, round(C.current_stamina * 0.5, 0.1))
		ADD_TRAIT(C, "transmog_scarred", "transmogrification")
	else
		ia_process_character_end(C, FALSE, "transmogrification_failure")

	return list(
		"ok" = TRUE,
		"character_id" = C.ia_char_id,
		"old_species" = old_species,
		"target_species" = target_species,
		"outcome" = outcome,
		"chalice_stability" = stability,
		"alive" = C.alive ? TRUE : FALSE,
	)
