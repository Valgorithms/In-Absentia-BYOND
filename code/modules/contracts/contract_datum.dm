// Unified Contract datum registered in repository("contracts").
// Zero raw persistent object refs: links to world atoms use /datum/lazy_ref or persistent string IDs.

var/global/ia_contract_serial = 0

/proc/ia_next_contract_id()
	ia_contract_serial++
	return "ctr_[core_hooks().world_id()]_[world.realtime]_[ia_contract_serial]"

/proc/ia_contract_get(contract_id)
#ifdef SPACEMAN_DMM
	set SpacemanDMM_return_type = /datum/ia_contract
#endif
	return ia_contracts_repo().get(contract_id)

/datum/ia_contract
	var/id = null
	var/owner_char_id = null
	var/zone_id = "ironhaven"
	var/building_id = null
	var/workstation_id = null
	var/contract_type = IA_CONTRACT_CRAFT
	var/knowledge_variant = null
	var/target_knowledge = null
	var/discipline = "smithing"
	var/commitment_category = IA_COMMIT_PHYSICAL
	var/contribution_mode = IA_CONTRIB_OWNER_ONLY
	var/quantity = 1

	var/status = IA_STATUS_PENDING
	var/pause_reason = null
	var/pause_elapsed_seconds = 0
	var/continuation_elapsed_seconds = 0

	// Effort bucket & stat scaling
	var/base_effort = 80
	var/base_drain = 1.0
	var/effort_required = 80
	var/effort_invested = 0
	var/drain_rate = 1.0
	var/relevant_stat = IA_STAT_STR
	var/reference_value = 10
	var/difficulty = 15
	var/quality_ceiling = IA_QUALITY_FINE
	var/list/stat_mins = null

	// Materials, costs, infrastructure requirements
	var/list/materials_required = null
	var/list/startup_cost = null
	var/list/continuation_resources = null
	var/continuation_interval_seconds = 300
	var/list/infrastructure_reqs = null

	// Lazy references to physical world objects (zero raw refs!)
	var/datum/lazy_ref/workstation_ref = null
	var/datum/lazy_ref/stockpile_ref = null
	var/datum/lazy_ref/artifice_item_ref = null
	var/list/reserved_item_refs = null

	// Phase 2-6 & Wave A-D specialized contract fields
	var/target_apprentice_id = null
	var/target_region = "ashen_frontier"
	var/artifice_rune_id = null
	var/artifice_mana_allocation = 0
	var/target_ruin_id = null
	var/target_great_work_id = null
	var/target_transmog_species = null
	var/target_build_type = null

	// Multi-contributor state: char_id -> assoc list
	var/list/contributors = null
	var/list/approved_char_ids = null
	var/list/invited_char_ids = null

	// Resolution outputs
	var/output_quality = null
	var/list/output_summary = null
	var/list/passive_drops = null
	var/failure_reason = null
	var/deterministic_no_fail = FALSE

/datum/ia_contract/New(p_id = null)
	..()
	id = (istext(p_id) && length(p_id)) ? p_id : ia_next_contract_id()
	contributors = list()
	approved_char_ids = list()
	invited_char_ids = list()
	reserved_item_refs = list()
	stat_mins = list()
	materials_required = list()
	startup_cost = list()
	continuation_resources = list()
	infrastructure_reqs = list()
	ia_contracts_repo().add(src)

/datum/ia_contract/Destroy(force = FALSE)
	if (id)
		ia_contracts_repo().remove(src)
	workstation_ref = null
	stockpile_ref = null
	artifice_item_ref = null
	reserved_item_refs = null
	return ..()

/datum/ia_contract/proc/get_owner()
	return ia_citizen_get(owner_char_id)

/datum/ia_contract/proc/get_zone()
	return ia_zone_get(zone_id)

/datum/ia_contract/proc/get_building()
	return building_id ? ia_buildings_repo().get(building_id) : null

/datum/ia_contract/proc/get_workstation()
	return istype(workstation_ref) ? workstation_ref.resolve() : null

/datum/ia_contract/proc/get_stockpile()
	return istype(stockpile_ref) ? stockpile_ref.resolve() : null

/datum/ia_contract/proc/pause_cap()
	var/cap = round_rules().setting("pause_cap", IA_DEFAULT_PAUSE_CAP)
	return isnum(cap) && cap > 0 ? cap : IA_DEFAULT_PAUSE_CAP

/datum/ia_contract/proc/pause_decay_seconds()
	var/hrs = round_rules().setting("pause_decay_hours", 24)
	return isnum(hrs) && hrs > 0 ? hrs * 3600 : IA_DEFAULT_PAUSE_DECAY_SECONDS

/// Populates contract parameters from gamedata based on contract_type and knowledge_variant/target_knowledge.
/datum/ia_contract/proc/configure_from_spec(mob/living/ia_citizen/owner, list/spec)
	if (istype(owner))
		owner_char_id = owner.ia_char_id
		zone_id = owner.zone_id || "ironhaven"
	if (istext(spec["zone_id"]) && length(spec["zone_id"]))
		zone_id = spec["zone_id"]
	if (istext(spec["type"]) && length(spec["type"]))
		contract_type = uppertext(spec["type"])
	knowledge_variant = spec["knowledge_variant"]
	target_knowledge = spec["target_knowledge"] || knowledge_variant
	quantity = max(1, round(text2num("[spec["quantity"]]") || 1))
	if (istext(spec["contribution_mode"]) && length(spec["contribution_mode"]))
		contribution_mode = uppertext(spec["contribution_mode"])

	if (istext(spec["target_region"]) && length(spec["target_region"]))
		target_region = spec["target_region"]
	if (istext(spec["apprentice_character_id"]) && length(spec["apprentice_character_id"]))
		target_apprentice_id = spec["apprentice_character_id"]
	else if (istext(spec["apprentice_char_id"]) && length(spec["apprentice_char_id"]))
		target_apprentice_id = spec["apprentice_char_id"]
	if (istext(spec["rune_id"]) && length(spec["rune_id"]))
		artifice_rune_id = spec["rune_id"]
	if (isnum(spec["mana_allocation"]) && spec["mana_allocation"] > 0)
		artifice_mana_allocation = spec["mana_allocation"]
	if (istext(spec["ruin_id"]) && length(spec["ruin_id"]))
		target_ruin_id = spec["ruin_id"]
	if (istext(spec["great_work_id"]) && length(spec["great_work_id"]))
		target_great_work_id = spec["great_work_id"]
	if (istext(spec["target_species"]) && length(spec["target_species"]))
		target_transmog_species = spec["target_species"]

	var/datum/ia_gamedata/GD = ia_gamedata()
	var/list/rec = knowledge_variant ? GD.recipe(knowledge_variant) : null

	if (contract_type == IA_CONTRACT_EXCAVATE_RUIN)
		var/rid = target_ruin_id || target_knowledge
		target_ruin_id = rid
		target_knowledge = rid
		var/list/r_def = GD.ruin_def(rid)
		discipline = "masonry"
		commitment_category = IA_COMMIT_PHYSICAL
		if (!spec["contribution_mode"])
			contribution_mode = IA_CONTRIB_OPEN
		base_effort = (islist(r_def) && isnum(r_def["effort_required"])) ? r_def["effort_required"] : 120
		base_drain = 1.1
		relevant_stat = IA_STAT_STR
		reference_value = 10
		difficulty = 25
		stat_mins = list(IA_STAT_STR = 6, IA_STAT_CON = 6)
		materials_required = list()
		infrastructure_reqs = list()
	else if (contract_type == IA_CONTRACT_GREAT_WORK)
		var/gwid = target_great_work_id || target_knowledge
		target_great_work_id = gwid
		target_knowledge = gwid
		var/list/gw_def = GD.great_work_def(gwid)
		discipline = "masonry"
		commitment_category = IA_COMMIT_CIVIC
		contribution_mode = IA_CONTRIB_OPEN
		base_effort = isnum(spec["effort"]) && spec["effort"] > 0 ? spec["effort"] : (islist(gw_def) ? max(50, round((gw_def["effort_required"] || 300) / max(1, gw_def["stages"] || 3))) : 100)
		base_drain = 1.2
		relevant_stat = IA_STAT_STR
		reference_value = 10
		difficulty = 30
		stat_mins = list(IA_STAT_STR = 6, IA_STAT_CON = 6)
		materials_required = list()
		infrastructure_reqs = list(
			list("type" = "building", "building_type" = "town_hall", "condition" = "functional"),
		)
	else if (contract_type == IA_CONTRACT_TRANSMOGRIFY)
		var/sp_id = target_transmog_species || target_knowledge
		target_transmog_species = sp_id
		target_knowledge = sp_id
		var/list/rit = GD.transmog_ritual(sp_id)
		discipline = "arcanism"
		commitment_category = IA_COMMIT_MENTAL
		contribution_mode = IA_CONTRIB_OWNER_ONLY
		base_effort = (islist(rit) && isnum(rit["effort_required"])) ? rit["effort_required"] : 100
		base_drain = 1.2
		relevant_stat = IA_STAT_CON
		reference_value = 10
		difficulty = 35
		stat_mins = list(IA_STAT_CON = 7, IA_STAT_WIS = 7)
		materials_required = (islist(rit) && islist(rit["reagents"])) ? rit["reagents"].Copy() : list()
		infrastructure_reqs = list(
			list("type" = "building", "building_type" = "guild_sanctum", "condition" = "functional"),
		)
	else if (contract_type == IA_CONTRACT_TEACH_KNOWLEDGE)
		var/list/t_rec = GD.recipe("teach_knowledge:mentor")
		discipline = "civic"
		commitment_category = IA_COMMIT_MENTAL
		contribution_mode = IA_CONTRIB_INVITE_ONLY
		base_effort = (islist(t_rec) && isnum(t_rec["base_effort"])) ? t_rec["base_effort"] : 60
		base_drain = (islist(t_rec) && isnum(t_rec["base_drain"])) ? t_rec["base_drain"] : 0.8
		relevant_stat = IA_STAT_CHA
		reference_value = 10
		difficulty = 14
		stat_mins = list(IA_STAT_INT = 6, IA_STAT_WIS = 6, IA_STAT_CHA = 6)
		materials_required = list()
		infrastructure_reqs = list(
			list("type" = "building", "building_type" = "analysis_bench", "condition" = "functional"),
		)
	else if (contract_type == IA_CONTRACT_ARTIFICE_RUNE)
		var/list/a_rec = GD.recipe("artifice_rune:bind")
		var/list/rdef = artifice_rune_id ? GD.rune_def(artifice_rune_id) : null
		discipline = "arcanism"
		commitment_category = IA_COMMIT_MENTAL
		base_effort = (islist(a_rec) && isnum(a_rec["base_effort"])) ? a_rec["base_effort"] : 110
		base_drain = (islist(a_rec) && isnum(a_rec["base_drain"])) ? a_rec["base_drain"] : 1.15
		relevant_stat = IA_STAT_INT
		reference_value = 10
		difficulty = 36
		quality_ceiling = IA_QUALITY_MASTERWORK
		stat_mins = list(IA_STAT_INT = 9, IA_STAT_WIS = 8)
		materials_required = (islist(rdef) && islist(rdef["required_materials"])) ? rdef["required_materials"].Copy() : list("mana_crystal" = 1)
		startup_cost = list("mana_crystal" = 1)
		infrastructure_reqs = list(
			list("type" = "building", "building_type" = "guild_sanctum", "condition" = "functional"),
			list("type" = "workstation", "workstation_type" = "artificing_table", "condition" = "functional"),
			list("type" = "mana_pool", "min_level" = 25),
		)
	else if (contract_type == IA_CONTRACT_KNOWLEDGE_COMPLETION)
		var/list/target_rec = target_knowledge ? GD.recipe(target_knowledge) : rec
		discipline = islist(target_rec) && target_rec["discipline"] ? target_rec["discipline"] : "smithing"
		commitment_category = IA_COMMIT_MENTAL
		base_effort = islist(target_rec) ? max(30, round((target_rec["base_effort"] || 60) * 0.5)) : 40
		base_drain = 1.0
		relevant_stat = IA_STAT_INT
		reference_value = 10
		difficulty = islist(target_rec) ? (target_rec["difficulty"] || 15) : 15
		quality_ceiling = IA_QUALITY_MASTERWORK
		stat_mins = list(IA_STAT_INT = 6)
		materials_required = list()
		if (islist(target_rec) && islist(target_rec["research_materials_needed"]))
			for (var/rm_id in target_rec["research_materials_needed"])
				materials_required[rm_id] = target_rec["research_materials_needed"][rm_id]
		infrastructure_reqs = list(
			list("type" = "building", "building_type" = "analysis_bench", "condition" = "functional"),
			list("type" = "workstation", "workstation_type" = "analysis_bench", "condition" = "functional"),
		)
	else if (contract_type == IA_CONTRACT_DECONSTRUCTION_RESEARCH)
		var/list/tbl = GD.deconstruction_table(target_knowledge)
		discipline = islist(tbl) && tbl["discipline"] ? tbl["discipline"] : "smithing"
		commitment_category = IA_COMMIT_MENTAL
		base_effort = (islist(tbl) && isnum(tbl["effort_per_cycle"]) ? tbl["effort_per_cycle"] : 30) * quantity
		base_drain = 1.0
		relevant_stat = IA_STAT_INT
		reference_value = 10
		difficulty = 15
		stat_mins = list(IA_STAT_INT = 6)
		materials_required = list()
		if (istext(target_knowledge) && length(target_knowledge))
			materials_required[target_knowledge] = quantity
		infrastructure_reqs = list(
			list("type" = "building", "building_type" = "analysis_bench", "condition" = "functional"),
			list("type" = "workstation", "workstation_type" = "analysis_bench", "condition" = "functional"),
		)
	else if (contract_type == IA_CONTRACT_EXPERIMENTAL_RESEARCH)
		var/list/space = GD.trial_space(target_knowledge)
		discipline = islist(space) && space["discipline"] ? space["discipline"] : "smithing"
		commitment_category = IA_COMMIT_MENTAL
		base_effort = (islist(space) && isnum(space["effort_per_trial"]) ? space["effort_per_trial"] : 25) * quantity
		base_drain = 1.0
		relevant_stat = IA_STAT_INT
		reference_value = 10
		difficulty = 20
		stat_mins = list(IA_STAT_INT = 7)
		materials_required = list()
		infrastructure_reqs = list(
			list("type" = "building", "building_type" = "analysis_bench", "condition" = "functional"),
			list("type" = "workstation", "workstation_type" = "analysis_bench", "condition" = "functional"),
		)
	else if (islist(rec))
		if (!spec["type"] && rec["contract_type"])
			contract_type = rec["contract_type"]
		discipline = rec["discipline"] || "smithing"
		commitment_category = rec["commitment_category"] || IA_COMMIT_PHYSICAL
		if (!spec["contribution_mode"] && rec["default_contribution_mode"])
			contribution_mode = rec["default_contribution_mode"]
		base_effort = (isnum(rec["base_effort"]) ? rec["base_effort"] : 80) * quantity
		base_drain = isnum(rec["base_drain"]) ? rec["base_drain"] : 1.0
		relevant_stat = rec["relevant_stat"] || IA_STAT_STR
		reference_value = isnum(rec["reference_value"]) && rec["reference_value"] > 0 ? rec["reference_value"] : 10
		difficulty = isnum(rec["difficulty"]) ? rec["difficulty"] : 15
		quality_ceiling = rec["quality_ceiling"] || IA_QUALITY_FINE
		stat_mins = islist(rec["stat_mins"]) ? rec["stat_mins"].Copy() : list()
		materials_required = list()
		if (islist(rec["materials"]))
			for (var/m_id in rec["materials"])
				materials_required[m_id] = rec["materials"][m_id] * quantity
		startup_cost = islist(rec["startup_cost"]) ? rec["startup_cost"].Copy() : list()
		if (islist(rec["continuation_cost"]))
			var/list/cc = rec["continuation_cost"]
			continuation_interval_seconds = isnum(cc["interval_seconds"]) ? cc["interval_seconds"] : 300
			continuation_resources = islist(cc["resources"]) ? cc["resources"].Copy() : list()
		infrastructure_reqs = islist(rec["infrastructure"]) ? rec["infrastructure"].Copy() : list()
	else if (contract_type == IA_CONTRACT_REST)
		discipline = "survival"
		commitment_category = IA_COMMIT_PASSIVE
		base_effort = 30
		base_drain = 0
		relevant_stat = IA_STAT_CON
		reference_value = 10

	// Scale effort_required and drain_rate by owner's relevant stat (Game Design §2.1).
	var/eff_ratio = 1.0
	if (istype(owner))
		eff_ratio = max(0.25, owner.effective_stat(relevant_stat) / max(1, reference_value))
	effort_required = max(1, round(base_effort / eff_ratio, 0.1))
	drain_rate = max(0.1, round(base_drain / eff_ratio, 0.01))

	// Explicit workstation / building overrides via location parameter if supplied.
	var/list/loc_spec = islist(spec["location"]) ? spec["location"] : null
	if (islist(loc_spec))
		if (istext(loc_spec["building_id"]))
			building_id = loc_spec["building_id"]
		if (istext(loc_spec["workstation_id"]))
			workstation_id = loc_spec["workstation_id"]
	else if (istext(spec["location"]) && length(spec["location"]))
		workstation_id = spec["location"]

/// Returns TRUE when all required buildings, workstations, mana levels, and Miasma limits are healthy.
/datum/ia_contract/proc/check_infrastructure_ok()
	var/datum/ia_zone/Z = get_zone()
	if (!Z)
		return FALSE
	var/datum/ia_building/B = get_building()
	var/obj/structure/ia_workstation/W = get_workstation()
	var/exempt_miasma = (contract_type in list(IA_CONTRACT_REPAIR, IA_CONTRACT_CHANNEL_CHALICE, IA_CONTRACT_RECLAIM_TERRITORY, IA_CONTRACT_REST))
	if (B)
		var/allow_damaged = (contract_type == IA_CONTRACT_REPAIR)
		if (!allow_damaged && !B.is_functional())
			return FALSE
		if (!exempt_miasma && B.effective_miasma() > IA_MIASMA_SAFE_MAX)
			return FALSE
	if (W)
		if (!W.is_functional())
			return FALSE
	for (var/list/req in infrastructure_reqs)
		if (!islist(req))
			continue
		if (req["type"] == "mana_pool")
			var/min_lvl = isnum(req["min_level"]) ? req["min_level"] : 0
			if (Z.mana_level < min_lvl)
				return FALSE
		else if (req["type"] == "building")
			var/datum/ia_building/RB = B || Z.get_building_by_type(req["building_type"])
			if (!RB)
				return FALSE
			if (req["condition"] != "damaged_or_functional" && !RB.is_functional())
				return FALSE
			if (!exempt_miasma && RB.effective_miasma() > IA_MIASMA_SAFE_MAX)
				return FALSE
	return TRUE

/// Atomically validates preconditions and reserves materials + workstation + commitment slot.
/// Returns list("ok" = TRUE) or list("ok" = FALSE, "code" = "...", "detail" = "...").
/datum/ia_contract/proc/validate_and_reserve()
	var/mob/living/ia_citizen/owner = get_owner()
	if (!istype(owner) || QDELETED(owner) || !owner.alive)
		return list("ok" = FALSE, "code" = "CHARACTER_NOT_FOUND", "detail" = "Owner character not found or not alive.")
	var/datum/ia_zone/Z = get_zone()
	if (!Z)
		return list("ok" = FALSE, "code" = "ZONE_NOT_FOUND", "detail" = "Zone [zone_id] not found.")

	// 1. Binary Knowledge gate (creation only; contributors skip this check).
	if ((contract_type in list(IA_CONTRACT_CRAFT, IA_CONTRACT_RECLAIM_TERRITORY, IA_CONTRACT_BUILD)) && knowledge_variant)
		var/list/r_chk = ia_gamedata().recipe(knowledge_variant)
		if (!islist(r_chk) || !r_chk["starter_knowledge"])
			if (!owner.knows(knowledge_variant))
				return list("ok" = FALSE, "code" = "KNOWLEDGE_REQUIRED", "detail" = "Character lacks Knowledge for [knowledge_variant].")
	if (contract_type == IA_CONTRACT_EXCAVATE_RUIN && (!target_ruin_id || !ia_gamedata().ruin_def(target_ruin_id)))
		return list("ok" = FALSE, "code" = "UNKNOWN_RUIN", "detail" = "Unknown ruin [target_ruin_id].")
	if (contract_type == IA_CONTRACT_GREAT_WORK && (!target_great_work_id || !ia_gamedata().great_work_def(target_great_work_id)))
		return list("ok" = FALSE, "code" = "UNKNOWN_GREAT_WORK", "detail" = "Unknown Great Work [target_great_work_id].")
	if (contract_type == IA_CONTRACT_TRANSMOGRIFY && (!target_transmog_species || !ia_gamedata().transmog_ritual(target_transmog_species)))
		return list("ok" = FALSE, "code" = "UNKNOWN_RITUAL", "detail" = "Unknown transmogrification target [target_transmog_species].")
	if (contract_type == IA_CONTRACT_TEACH_KNOWLEDGE)
		if (!target_knowledge || !owner.knows(target_knowledge))
			return list("ok" = FALSE, "code" = "KNOWLEDGE_REQUIRED", "detail" = "Mentor lacks Knowledge for [target_knowledge].")
		var/mob/living/ia_citizen/apprentice = target_apprentice_id ? ia_citizen_get(target_apprentice_id) : null
		if (!istype(apprentice) || !apprentice.alive)
			return list("ok" = FALSE, "code" = "APPRENTICE_NOT_FOUND", "detail" = "Apprentice [target_apprentice_id] not found.")
		if (!apprentice.meets_stat_mins(stat_mins))
			return list("ok" = FALSE, "code" = "INSUFFICIENT_STATS", "detail" = "Apprentice does not meet base stat minimums.")
	if (contract_type == IA_CONTRACT_ARTIFICE_RUNE)
		if (!owner.knows("artifice_rune:bind"))
			return list("ok" = FALSE, "code" = "KNOWLEDGE_REQUIRED", "detail" = "Character lacks Knowledge for artifice_rune:bind.")
		if (!artifice_rune_id || !ia_gamedata().rune_def(artifice_rune_id))
			return list("ok" = FALSE, "code" = "UNKNOWN_RUNE", "detail" = "Unknown rune [artifice_rune_id].")

	// 2. Base stat minimums.
	if (!owner.meets_stat_mins(stat_mins))
		return list("ok" = FALSE, "code" = "INSUFFICIENT_STATS", "detail" = "Character does not meet base stat minimums.")

	// 3. Commitment slot conflict check.
	if (owner.has_commitment_conflict(commitment_category))
		return list("ok" = FALSE, "code" = "COMMITMENT_CONFLICT", "detail" = "Character already holds a conflicting [commitment_category] commitment.")

	// 4. Pause cap check if starting with 0 stamina (immediately pauses as STAMINA_DEPLETED).
	if (owner.current_stamina <= 0 && owner.paused_contract_count() >= pause_cap())
		return list("ok" = FALSE, "code" = "PAUSE_CAP_REACHED", "detail" = "Pause cap ([pause_cap()]) reached.")

	// 5. Resolve required building & workstation.
	var/datum/ia_building/target_building = building_id ? Z.get_building(building_id) : null
	var/obj/structure/ia_workstation/target_ws = null
	var/req_b_type = null
	var/req_w_type = null
	var/allow_damaged = (contract_type == IA_CONTRACT_REPAIR)

	for (var/list/req in infrastructure_reqs)
		if (!islist(req))
			continue
		if (req["type"] == "building" && !req_b_type)
			req_b_type = req["building_type"]
		if (req["type"] == "workstation" && !req_w_type)
			req_w_type = req["workstation_type"]
		if (req["type"] == "mana_pool")
			var/min_lvl = isnum(req["min_level"]) ? req["min_level"] : 0
			if (Z.mana_level < min_lvl)
				return list("ok" = FALSE, "code" = "INFRASTRUCTURE_UNAVAILABLE", "detail" = "Zone mana level below [min_lvl].")

	if (!target_building && req_b_type)
		target_building = Z.get_building_by_type(req_b_type)
	if (req_b_type && !target_building)
		return list("ok" = FALSE, "code" = "INFRASTRUCTURE_UNAVAILABLE", "detail" = "Required building [req_b_type] not found.")
	if (target_building)
		if (!allow_damaged && !target_building.is_functional())
			return list("ok" = FALSE, "code" = "INFRASTRUCTURE_UNAVAILABLE", "detail" = "Building [target_building.name] is not functional.")
		var/exempt_miasma = (contract_type in list(IA_CONTRACT_REPAIR, IA_CONTRACT_CHANNEL_CHALICE, IA_CONTRACT_RECLAIM_TERRITORY, IA_CONTRACT_REST))
		if (!exempt_miasma && target_building.effective_miasma() > IA_MIASMA_SAFE_MAX)
			return list("ok" = FALSE, "code" = "INFRASTRUCTURE_UNAVAILABLE", "detail" = "Miasma concentration in [target_building.name] is unsafe.")
		building_id = target_building.id

	// Find requested workstation (check occupied status explicitly!).
	if (workstation_id)
		target_ws = Z.find_workstation(workstation_id, null, FALSE)
	else if (req_w_type)
		target_ws = target_building ? target_building.find_workstation(req_w_type, TRUE) : Z.find_workstation(req_w_type, null, TRUE)
		if (!target_ws)
			// Check if one exists but is occupied!
			var/obj/structure/ia_workstation/busy_ws = target_building ? target_building.find_workstation(req_w_type, FALSE) : Z.find_workstation(req_w_type, null, FALSE)
			if (busy_ws)
				if (busy_ws.is_occupied())
					return list("ok" = FALSE, "code" = "WORKSTATION_OCCUPIED", "detail" = "Workstation [busy_ws.workstation_id] is already occupied.")
				target_ws = busy_ws
	if ((req_w_type || workstation_id) && !target_ws)
		return list("ok" = FALSE, "code" = "INFRASTRUCTURE_UNAVAILABLE", "detail" = "Required workstation not found.")
	if (target_ws)
		if (!target_ws.is_functional())
			return list("ok" = FALSE, "code" = "INFRASTRUCTURE_UNAVAILABLE", "detail" = "Workstation [target_ws.workstation_id] is damaged.")
		if (target_ws.is_occupied() && target_ws.occupied_by_contract_id != id)
			return list("ok" = FALSE, "code" = "WORKSTATION_OCCUPIED", "detail" = "Workstation [target_ws.workstation_id] is occupied by [target_ws.occupied_by_contract_id].")

	// 6. Check stockpile + owner materials & startup costs atomically BEFORE mutating anything.
	var/obj/structure/ia_stockpile/S = (target_building && target_building.get_stockpile()) ? target_building.get_stockpile() : Z.get_main_stockpile()
	var/list/combined_need = list()
	for (var/m_id in materials_required)
		combined_need[m_id] = (combined_need[m_id] || 0) + materials_required[m_id]
	for (var/s_id in startup_cost)
		combined_need[s_id] = (combined_need[s_id] || 0) + startup_cost[s_id]

	if (length(combined_need))
		if (!S || !S.has_all_available(combined_need, owner))
			return list("ok" = FALSE, "code" = "INSUFFICIENT_MATERIALS", "detail" = "Missing required materials or startup resources.")

	// 7. Atomic reservation commit!
	if (target_ws)
		if (!target_ws.occupy(id))
			return list("ok" = FALSE, "code" = "WORKSTATION_OCCUPIED", "detail" = "Workstation claimed concurrently.")
		workstation_id = target_ws.workstation_id
		workstation_ref = lazy_ref(target_ws)
	if (S)
		stockpile_ref = lazy_ref(S)
		if (length(startup_cost))
			S.consume_unreserved(startup_cost, owner)
		if (length(materials_required))
			var/list/res_refs = S.reserve_items(materials_required, id, owner)
			if (isnull(res_refs))
				if (target_ws)
					target_ws.vacate(id)
				return list("ok" = FALSE, "code" = "INSUFFICIENT_MATERIALS", "detail" = "Atomic reservation failed.")
			reserved_item_refs = res_refs

	// 8. Acquire commitment slot & attach In Absentia contract_worker component.
	owner.acquire_commitment(commitment_category, id)
	LAZYADD(owner.active_contract_ids, id)
	var/initial_contrib_state = owner.current_stamina > 0 ? IA_CONTRIB_ACTIVE : IA_CONTRIB_SPENT
	contributors[owner.ia_char_id] = list(
		"char_id" = owner.ia_char_id,
		"character_id" = owner.ia_char_id,
		"state" = initial_contrib_state,
		"effort_invested" = 0,
		"active_seconds" = 0,
		"expertise_sum" = 0,
		"expertise_samples" = 0,
		"avg_expertise" = owner.get_expertise(discipline),
	)
	var/datum/component/contract_worker/CW = owner.AddComponent(/datum/component/contract_worker, id, target_ws, discipline)
	if (initial_contrib_state == IA_CONTRIB_SPENT)
		status = IA_STATUS_PAUSED
		pause_reason = IA_PAUSE_STAMINA
		pause_elapsed_seconds = 0
		if (CW)
			CW.enter_rest()
	else
		status = IA_STATUS_ACTIVE
		pause_reason = null

	SEND_SIGNAL(src, COMSIG_IA_CONTRACT_STATE, status, pause_reason)
	ia_event_bridge().emit_event("contract.started", "contract_started:[id]", snapshot())
	return list("ok" = TRUE, "contract" = snapshot())

/datum/ia_contract/proc/get_worker_component(mob/living/ia_citizen/C)
	if (!istype(C) || QDELETED(C))
		return null
	for (var/datum/component/contract_worker/CW in C.GetComponents(/datum/component/contract_worker))
		if (CW.contract_id == id)
			return CW
	return null

/datum/ia_contract/proc/detach_worker(mob/living/ia_citizen/C)
	if (!istype(C) || QDELETED(C))
		return
	C.release_commitment(commitment_category, id)
	LAZYREMOVE(C.active_contract_ids, id)
	var/datum/component/contract_worker/CW = get_worker_component(C)
	if (CW)
		qdel(CW)

/datum/ia_contract/proc/active_contributor_count()
	var/n = 0
	for (var/cid in contributors)
		var/list/row = contributors[cid]
		if (row["state"] != IA_CONTRIB_WITHDRAWN)
			n++
	return n

/// Adds another citizen as a contributor. Knowledge is NOT required to contribute (only stat minimums!).
/datum/ia_contract/proc/add_contributor(mob/living/ia_citizen/C)
	if (!istype(C) || QDELETED(C) || !C.alive)
		return list("ok" = FALSE, "code" = "CHARACTER_NOT_FOUND", "detail" = "Contributor not found.")
	if (status != IA_STATUS_ACTIVE && status != IA_STATUS_PAUSED)
		return list("ok" = FALSE, "code" = "CONTRACT_NOT_JOINABLE", "detail" = "Contract is [status].")
	if (C.ia_char_id in contributors)
		var/list/existing = contributors[C.ia_char_id]
		if (existing["state"] != IA_CONTRIB_WITHDRAWN)
			return list("ok" = TRUE, "contract" = snapshot())
	if (C.ia_char_id != owner_char_id)
		switch (contribution_mode)
			if (IA_CONTRIB_OWNER_ONLY)
				return list("ok" = FALSE, "code" = "OWNER_ONLY", "detail" = "Contract is OWNER_ONLY.")
			if (IA_CONTRIB_APPROVAL_REQUIRED)
				if (!(C.ia_char_id in approved_char_ids))
					return list("ok" = FALSE, "code" = "APPROVAL_REQUIRED", "detail" = "Owner approval is required.")
			if (IA_CONTRIB_INVITE_ONLY)
				if (!(C.ia_char_id in invited_char_ids))
					return list("ok" = FALSE, "code" = "INVITE_ONLY", "detail" = "Owner invitation is required.")
	if (!C.meets_stat_mins(stat_mins))
		return list("ok" = FALSE, "code" = "INSUFFICIENT_STATS", "detail" = "Contributor does not meet base stat minimums.")
	if (C.has_commitment_conflict(commitment_category))
		return list("ok" = FALSE, "code" = "COMMITMENT_CONFLICT", "detail" = "Contributor has a conflicting commitment.")
	var/obj/structure/ia_workstation/W = get_workstation()
	if (W && active_contributor_count() >= W.contributor_slots)
		return list("ok" = FALSE, "code" = "WORKSTATION_FULL", "detail" = "Workstation contributor slots full.")

	C.acquire_commitment(commitment_category, id)
	LAZYADD(C.active_contract_ids, id)
	var/c_state = C.current_stamina > 0 ? IA_CONTRIB_ACTIVE : IA_CONTRIB_SPENT
	contributors[C.ia_char_id] = list(
		"char_id" = C.ia_char_id,
		"character_id" = C.ia_char_id,
		"state" = c_state,
		"effort_invested" = 0,
		"active_seconds" = 0,
		"expertise_sum" = 0,
		"expertise_samples" = 0,
		"avg_expertise" = C.get_expertise(discipline),
	)
	var/datum/component/contract_worker/CW = C.AddComponent(/datum/component/contract_worker, id, W, discipline)
	if (c_state == IA_CONTRIB_SPENT && CW)
		CW.enter_rest()
	if (status == IA_STATUS_PAUSED && pause_reason == IA_PAUSE_STAMINA && c_state == IA_CONTRIB_ACTIVE)
		status = IA_STATUS_ACTIVE
		pause_reason = null
		pause_elapsed_seconds = 0
		ia_event_bridge().emit_event("contract.resumed", "contract_resumed:[id]:[world.time]", snapshot())
	return list("ok" = TRUE, "contract" = snapshot())

/datum/ia_contract/proc/approve_contributor(actor_char_id, target_char_id)
	if (actor_char_id != owner_char_id)
		return list("ok" = FALSE, "code" = "NOT_OWNER", "detail" = "Only contract owner may approve contributors.")
	LAZYINITLIST(approved_char_ids)
	approved_char_ids |= target_char_id
	return list("ok" = TRUE, "approved" = target_char_id)

/datum/ia_contract/proc/invite_contributor(actor_char_id, target_char_id)
	if (actor_char_id != owner_char_id)
		return list("ok" = FALSE, "code" = "NOT_OWNER", "detail" = "Only contract owner may invite contributors.")
	LAZYINITLIST(invited_char_ids)
	invited_char_ids |= target_char_id
	return list("ok" = TRUE, "invited" = target_char_id)

/datum/ia_contract/proc/withdraw_contributor(char_id)
	var/list/row = contributors[char_id]
	if (!islist(row))
		return list("ok" = FALSE, "code" = "NOT_CONTRIBUTOR", "detail" = "Character is not a contributor.")
	row["state"] = IA_CONTRIB_WITHDRAWN
	var/mob/living/ia_citizen/C = ia_citizen_get(char_id)
	if (C)
		detach_worker(C)
	return list("ok" = TRUE, "contract" = snapshot())

/datum/ia_contract/proc/pause_by_player(actor_char_id)
	if (actor_char_id && actor_char_id != owner_char_id)
		return list("ok" = FALSE, "code" = "NOT_OWNER", "detail" = "Only contract owner may pause.")
	if (status != IA_STATUS_ACTIVE)
		return list("ok" = FALSE, "code" = "INVALID_STATE", "detail" = "Contract is [status].")
	var/mob/living/ia_citizen/owner = get_owner()
	if (owner && owner.paused_contract_count() >= pause_cap())
		return list("ok" = FALSE, "code" = "PAUSE_CAP_REACHED", "detail" = "Pause cap ([pause_cap()]) reached.")
	status = IA_STATUS_PAUSED
	pause_reason = IA_PAUSE_PLAYER
	pause_elapsed_seconds = 0
	// Player-initiated pause frees commitment slots so the character can start another contract.
	for (var/cid in contributors)
		var/mob/living/ia_citizen/C = ia_citizen_get(cid)
		if (C)
			C.release_commitment(commitment_category, id)
	SEND_SIGNAL(src, COMSIG_IA_CONTRACT_STATE, status, pause_reason)
	ia_event_bridge().emit_event("contract.paused", "contract_paused:[id]:[world.time]", snapshot())
	return list("ok" = TRUE, "contract" = snapshot())

/datum/ia_contract/proc/resume_by_player(actor_char_id)
	if (actor_char_id && actor_char_id != owner_char_id)
		return list("ok" = FALSE, "code" = "NOT_OWNER", "detail" = "Only contract owner may resume.")
	if (status != IA_STATUS_PAUSED)
		return list("ok" = FALSE, "code" = "INVALID_STATE", "detail" = "Contract is [status].")
	var/mob/living/ia_citizen/owner = get_owner()
	if (!owner || !owner.alive)
		return list("ok" = FALSE, "code" = "CHARACTER_NOT_FOUND", "detail" = "Owner not found.")
	if (owner.has_commitment_conflict(commitment_category))
		return list("ok" = FALSE, "code" = "COMMITMENT_CONFLICT", "detail" = "Owner holds a conflicting commitment.")
	if (!check_infrastructure_ok())
		pause_reason = IA_PAUSE_INFRASTRUCTURE
		return list("ok" = FALSE, "code" = "INFRASTRUCTURE_UNAVAILABLE", "detail" = "Required infrastructure is unavailable.")
	owner.acquire_commitment(commitment_category, id)
	status = IA_STATUS_ACTIVE
	pause_reason = null
	pause_elapsed_seconds = 0
	for (var/cid in contributors)
		var/list/row = contributors[cid]
		var/mob/living/ia_citizen/C = ia_citizen_get(cid)
		if (C && row["state"] != IA_CONTRIB_WITHDRAWN && C.current_stamina > 0)
			row["state"] = IA_CONTRIB_ACTIVE
			var/datum/component/contract_worker/CW = get_worker_component(C)
			if (CW)
				CW.resume_work()
	SEND_SIGNAL(src, COMSIG_IA_CONTRACT_STATE, status, pause_reason)
	ia_event_bridge().emit_event("contract.resumed", "contract_resumed:[id]:[world.time]", snapshot())
	return list("ok" = TRUE, "contract" = snapshot())

/datum/ia_contract/proc/cancel(actor_char_id = null, reason = "player_cancelled")
	if (actor_char_id && actor_char_id != owner_char_id)
		return list("ok" = FALSE, "code" = "NOT_OWNER", "detail" = "Only contract owner may cancel.")
	if (status in list(IA_STATUS_COMPLETED, IA_STATUS_FAILED, IA_STATUS_CANCELLED))
		return list("ok" = FALSE, "code" = "ALREADY_TERMINAL", "detail" = "Contract is already [status].")
	var/progress = clamp(effort_invested / max(1, effort_required), 0, 1)
	// Progress-scaled material recovery: early cancel recovers most, late cancel loses most.
	var/recover_fraction = clamp(1.0 - progress, 0, 1)
	var/obj/structure/ia_stockpile/S = get_stockpile()
	var/list/recovered = S ? S.release_reserved(reserved_item_refs, id, recover_fraction) : list()
	reserved_item_refs = list()
	var/obj/structure/ia_workstation/W = get_workstation()
	if (W)
		W.vacate(id)
	for (var/cid in contributors)
		var/mob/living/ia_citizen/C = ia_citizen_get(cid)
		if (C)
			detach_worker(C)
	status = IA_STATUS_CANCELLED
	pause_reason = null
	failure_reason = reason
	output_summary = list("recovered_materials" = recovered, "recover_fraction" = round(recover_fraction, 0.02))
	distribute_wu()
	SEND_SIGNAL(src, COMSIG_IA_CONTRACT_STATE, status, null)
	ia_event_bridge().emit_event("contract.cancelled", "contract_cancelled:[id]", snapshot())
	return list("ok" = TRUE, "contract" = snapshot(), "recovered_materials" = recovered)

/// Advances contract simulation by delta_seconds.
/datum/ia_contract/proc/tick_contract(delta_seconds)
	if (!isnum(delta_seconds) || delta_seconds <= 0)
		return
	if (status == IA_STATUS_PAUSED)
		pause_elapsed_seconds += delta_seconds
		if (pause_elapsed_seconds >= pause_decay_seconds())
			cancel(null, "pause_decay_expired")
			return
		switch (pause_reason)
			if (IA_PAUSE_STAMINA)
				var/resumed_any = FALSE
				for (var/cid in contributors)
					var/list/row = contributors[cid]
					if (row["state"] == IA_CONTRIB_WITHDRAWN)
						continue
					var/mob/living/ia_citizen/C = ia_citizen_get(cid)
					if (C && C.alive && C.current_stamina >= IA_STAMINA_RESUME_THRESHOLD)
						row["state"] = IA_CONTRIB_ACTIVE
						var/datum/component/contract_worker/CW = get_worker_component(C)
						if (CW)
							CW.resume_work()
						resumed_any = TRUE
				if (resumed_any && check_infrastructure_ok())
					status = IA_STATUS_ACTIVE
					pause_reason = null
					pause_elapsed_seconds = 0
					SEND_SIGNAL(src, COMSIG_IA_CONTRACT_STATE, status, null)
					ia_event_bridge().emit_event("contract.resumed", "contract_auto_resume:[id]:[world.time]:[round(effort_invested)]", snapshot())
			if (IA_PAUSE_INFRASTRUCTURE)
				if (check_infrastructure_ok())
					status = IA_STATUS_ACTIVE
					pause_reason = null
					pause_elapsed_seconds = 0
					SEND_SIGNAL(src, COMSIG_IA_CONTRACT_STATE, status, null)
					ia_event_bridge().emit_event("contract.resumed", "contract_infra_resume:[id]:[world.time]", snapshot())
			if (IA_PAUSE_RESOURCE)
				if (pay_continuation_cost())
					status = IA_STATUS_ACTIVE
					pause_reason = null
					pause_elapsed_seconds = 0
					SEND_SIGNAL(src, COMSIG_IA_CONTRACT_STATE, status, null)
					ia_event_bridge().emit_event("contract.resumed", "contract_res_resume:[id]:[world.time]", snapshot())
		return

	if (status != IA_STATUS_ACTIVE)
		return

	// Continuous infrastructure check (building health, workstation condition, Miasma containment, mana).
	if (!check_infrastructure_ok())
		status = IA_STATUS_PAUSED
		pause_reason = IA_PAUSE_INFRASTRUCTURE
		pause_elapsed_seconds = 0
		SEND_SIGNAL(src, COMSIG_IA_CONTRACT_STATE, status, pause_reason)
		ia_event_bridge().emit_event("contract.paused", "contract_infra_pause:[id]:[world.time]", snapshot())
		return

	// Periodic continuation costs (fuel/mana).
	if (length(continuation_resources))
		continuation_elapsed_seconds += delta_seconds
		if (continuation_elapsed_seconds >= max(10, continuation_interval_seconds))
			continuation_elapsed_seconds = 0
			if (!pay_continuation_cost())
				status = IA_STATUS_PAUSED
				pause_reason = IA_PAUSE_RESOURCE
				pause_elapsed_seconds = 0
				SEND_SIGNAL(src, COMSIG_IA_CONTRACT_STATE, status, pause_reason)
				ia_event_bridge().emit_event("contract.paused", "contract_res_pause:[id]:[world.time]", snapshot())
				return

	// Drain stamina & generate effort across all active contributors.
	var/any_active_left = FALSE
	for (var/cid in contributors)
		var/list/row = contributors[cid]
		if (row["state"] == IA_CONTRIB_WITHDRAWN)
			continue
		var/mob/living/ia_citizen/C = ia_citizen_get(cid)
		if (!C || QDELETED(C) || !C.alive)
			row["state"] = IA_CONTRIB_WITHDRAWN
			continue
		if (row["state"] == IA_CONTRIB_SPENT)
			if (C.current_stamina >= IA_STAMINA_RESUME_THRESHOLD)
				row["state"] = IA_CONTRIB_ACTIVE
				var/datum/component/contract_worker/CW_up = get_worker_component(C)
				if (CW_up)
					CW_up.resume_work()
			else
				continue

		var/need_drain = drain_rate * delta_seconds
		var/actual_drain = min(need_drain, C.current_stamina)
		if (actual_drain <= 0)
			row["state"] = IA_CONTRIB_SPENT
			var/datum/component/contract_worker/CW_rest = get_worker_component(C)
			if (CW_rest)
				CW_rest.enter_rest()
			continue

		C.current_stamina = max(0, round(C.current_stamina - actual_drain, 0.01))
		var/datum/ia_zone/Z_tick = get_zone()
		var/office_eff = Z_tick ? Z_tick.office_efficiency_bonus(discipline) : 0
		var/equip_eff = C.equipped_efficiency_bonus()
		var/elder_eff = (contract_type == IA_CONTRACT_TEACH_KNOWLEDGE) ? (C.elder_mental_multiplier() - 1.0) : 0
		var/efficiency = max(0.25, C.effective_stat(relevant_stat) / max(1, reference_value)) * (1 + C.buff_efficiency_bonus(discipline) + office_eff + equip_eff + elder_eff)
		var/effort_gain = actual_drain * efficiency
		effort_invested = min(effort_required, round(effort_invested + effort_gain, 0.01))
		row["effort_invested"] = round(row["effort_invested"] + effort_gain, 0.01)

		var/active_frac = need_drain > 0 ? clamp(actual_drain / need_drain, 0, 1) : 1
		row["active_seconds"] = round(row["active_seconds"] + delta_seconds * active_frac, 0.01)

		// Difficulty-scaled expertise gain (Game Design §2.3).
		var/cur_exp = C.get_expertise(discipline)
		var/diff_ratio = clamp((difficulty + 10) / max(10, cur_exp + 10), 0.25, 2.5)
		var/exp_gain = round(effort_gain * 0.05 * diff_ratio, 0.001)
		C.add_expertise(discipline, exp_gain)
		var/new_exp = C.get_expertise(discipline)
		row["expertise_sum"] = row["expertise_sum"] + new_exp
		row["expertise_samples"] = row["expertise_samples"] + 1
		row["avg_expertise"] = round(row["expertise_sum"] / max(1, row["expertise_samples"]), 0.01)

		var/datum/component/contract_worker/CW = get_worker_component(C)
		if (CW)
			CW.step_animation()

		if (C.current_stamina <= 0)
			row["state"] = IA_CONTRIB_SPENT
			if (CW)
				CW.enter_rest()
		else
			any_active_left = TRUE

		if (effort_invested >= effort_required)
			break

	if (effort_invested >= effort_required)
		resolve_contract()
		return

	if (!any_active_left)
		status = IA_STATUS_PAUSED
		pause_reason = IA_PAUSE_STAMINA
		pause_elapsed_seconds = 0
		SEND_SIGNAL(src, COMSIG_IA_CONTRACT_STATE, status, pause_reason)
		ia_event_bridge().emit_event("contract.paused", "contract_stam_pause:[id]:[world.time]:[round(effort_invested)]", snapshot())

/datum/ia_contract/proc/pay_continuation_cost()
	if (!length(continuation_resources))
		return TRUE
	var/datum/ia_zone/Z = get_zone()
	var/obj/structure/ia_stockpile/S = get_stockpile()
	var/mob/living/ia_citizen/owner = get_owner()
	var/list/item_needs = list()
	var/mana_need = 0
	for (var/res_id in continuation_resources)
		if (res_id == "mana")
			mana_need += continuation_resources[res_id]
		else
			item_needs[res_id] = continuation_resources[res_id]
	if (mana_need > 0 && (!Z || Z.mana_level < mana_need))
		return FALSE
	if (length(item_needs) && (!S || !S.has_all_available(item_needs, owner)))
		return FALSE
	if (mana_need > 0 && Z)
		Z.add_mana(-mana_need)
	if (length(item_needs) && S)
		S.consume_unreserved(item_needs, owner)
	return TRUE

/// Weighted expertise across all contributors (Game Design §1.8).
/datum/ia_contract/proc/weighted_expertise()
	var/total_eff = max(0.01, effort_invested)
	var/weighted = 0
	for (var/cid in contributors)
		var/list/row = contributors[cid]
		var/share = clamp((row["effort_invested"] || 0) / total_eff, 0, 1)
		weighted += share * (row["avg_expertise"] || 0)
	return round(weighted, 0.01)

/// Maps weighted expertise against recipe difficulty, capped by quality_ceiling.
/datum/ia_contract/proc/roll_quality_tier(w_exp)
	var/datum/ia_gamedata/GD = ia_gamedata()
	var/ceiling_rank = GD.quality_rank(quality_ceiling)
	var/ratio = (w_exp + 5) / max(10, difficulty)
	var/rank = 1
	if (ratio >= 2.2)
		rank = 6
	else if (ratio >= 1.65)
		rank = 5
	else if (ratio >= 1.2)
		rank = 4
	else if (ratio >= 0.85)
		rank = 3
	else if (ratio >= 0.45)
		rank = 2
	else
		rank = 1
	return GD.quality_name(min(rank, ceiling_rank))

/// Distributes WU (active_seconds / 60) with Wave A WU mint cap (1.5x reference time) and civic tax split.
/datum/ia_contract/proc/distribute_wu()
	var/datum/ia_zone/Z = get_zone()
	var/tax = Z ? clamp(Z.tax_rate, 0, 0.25) : 0.05
	// Wave A anti-exploit cap: total WU minted by a contract cannot exceed 1.5 * (base_effort / base_drain / 60).
	var/ref_wu_cap = max(0.05, round(IA_WU_CAP_MULTIPLIER * (max(1, base_effort) / max(0.1, base_drain) / 60), 0.001))
	var/raw_total_wu = 0
	for (var/cid_s in contributors)
		var/list/row_s = contributors[cid_s]
		raw_total_wu += max(0, (row_s["active_seconds"] || 0) / 60)
	var/cap_scale = (raw_total_wu > ref_wu_cap && raw_total_wu > 0) ? (ref_wu_cap / raw_total_wu) : 1.0

	var/list/wu_report = list()
	for (var/cid in contributors)
		var/list/row = contributors[cid]
		var/secs = row["active_seconds"] || 0
		if (secs <= 0)
			continue
		var/wu_gross = round((secs / 60) * cap_scale, 0.001)
		var/civic_share = round(wu_gross * tax, 0.001)
		var/char_share = round(wu_gross - civic_share, 0.001)
		var/mob/living/ia_citizen/C = ia_citizen_get(cid)
		if (C)
			C.wu_earned_total = round(C.wu_earned_total + char_share, 0.001)
			if (contract_type == IA_CONTRACT_CHANNEL_CHALICE)
				ia_record_deed(C, "chalice_wu_channeled", wu_gross)
		if (Z)
			Z.civic_treasury_wu = round(Z.civic_treasury_wu + civic_share, 0.001)
		var/list/mint_payload = list(
			"contract_id" = id,
			"character_id" = cid,
			"zone_id" = zone_id,
			"active_seconds" = secs,
			"gross_wu" = wu_gross,
			"wu_gross" = wu_gross,
			"wu_cap_applied" = cap_scale < 1.0 ? TRUE : FALSE,
			"wu_character" = char_share,
			"wu_civic_tax" = civic_share,
			"tax_rate" = tax,
		)
		wu_report += list(mint_payload)
		ia_event_bridge().emit_event("wu.mint", "[id]:[cid]", mint_payload)
	return wu_report

/datum/ia_contract/proc/resolve_contract()
	var/mob/living/ia_citizen/owner = get_owner()
	var/datum/ia_zone/Z = get_zone()
	var/obj/structure/ia_stockpile/S = get_stockpile()
	var/obj/structure/ia_workstation/W = get_workstation()
	var/w_exp = weighted_expertise()

	// Consume reserved physical materials.
	if (S)
		S.consume_reserved(reserved_item_refs, id)
	reserved_item_refs = list()

	// Release workstation & all contract workers.
	if (W)
		W.vacate(id)
	for (var/cid in contributors)
		var/mob/living/ia_citizen/C = ia_citizen_get(cid)
		if (C)
			detach_worker(C)

	// Failure check for CRAFT contracts only.
	if (contract_type == IA_CONTRACT_CRAFT && !deterministic_no_fail)
		var/fail_chance = clamp((difficulty - w_exp * 2.0) * 0.01, 0, 0.45)
		if (fail_chance > 0 && prob(fail_chance * 100))
			status = IA_STATUS_FAILED
			failure_reason = "craft_failed_low_expertise"
			var/list/wu_fail = distribute_wu()
			output_summary = list("failed" = TRUE, "weighted_expertise" = w_exp, "wu" = wu_fail)
			SEND_SIGNAL(src, COMSIG_IA_CONTRACT_STATE, status, null)
			ia_event_bridge().emit_event("contract.failed", "contract_failed:[id]", snapshot())
			return

	output_quality = roll_quality_tier(w_exp)
	status = IA_STATUS_COMPLETED
	var/list/rec = knowledge_variant ? ia_gamedata().recipe(knowledge_variant) : null
	var/list/out_def = islist(rec) && islist(rec["output"]) ? rec["output"] : null
	var/list/produced = list()

	if (contract_type == IA_CONTRACT_CRAFT && islist(out_def))
		var/out_id = out_def["item_id"] || knowledge_variant
		var/out_var = out_def["variant"]
		var/out_qty = (isnum(out_def["quantity"]) ? out_def["quantity"] : 1) * quantity
		var/atom/movable/dest = owner && !QDELETED(owner) ? owner : S
		if (dest)
			if ((out_id in list("iron_ingot", "mithril_ingot", "refined_flux", "leather_strip", "wood_handle")) && S)
				S.deposit_material(out_id, out_qty)
			else if (ia_gamedata().material(out_id) && islist(ia_gamedata().material(out_id)["equip_slot"]))
				var/obj/item/ia_material/gear = new(dest, out_id, out_qty)
				gear.quality = output_quality
				gear.forged_by = owner_char_id
			else
				var/obj/item/ia_crafted/crafted = new(dest, out_id, out_var, output_quality, out_qty, knowledge_variant)
				crafted.forged_by = owner_char_id
				crafted.ia_storey = dest.ia_storey
		produced += list(list(
			"item_id" = out_id,
			"variant" = out_var,
			"quality" = output_quality,
			"quantity" = out_qty,
		))
		passive_drops = ia_roll_passive_research_drops(src, owner, S)
		if (owner)
			owner.apply_equipped_tool_wear(1)
			ia_check_syncretic_secrets(owner, Z)
	else if (contract_type == IA_CONTRACT_GATHER && islist(out_def))
		var/g_id = out_def["item_id"] || "iron_ore"
		var/g_qty = (isnum(out_def["quantity"]) ? out_def["quantity"] : 2) * quantity
		if (S)
			S.deposit_material(g_id, g_qty)
		else if (owner)
			new /obj/item/ia_material(owner, g_id, g_qty)
		if (owner)
			owner.apply_equipped_tool_wear(1)
		produced += list(list("type" = "gathered", "item_id" = g_id, "quantity" = g_qty))
	else if (contract_type == IA_CONTRACT_BUILD && islist(out_def))
		var/b_type = out_def["building_type"] || target_build_type || "housing_cottage"
		var/new_bid = "[zone_id]_[b_type]_[world.realtime]_[rand(1, 999)]"
		var/datum/ia_building/built = new /datum/ia_building(new_bid, b_type, zone_id)
		if (S)
			built.set_stockpile(S)
		if (Z)
			Z.register_building(built)
		produced += list(list("type" = "building_constructed", "building_id" = new_bid, "building_type" = b_type))
		ia_record_chronicle("building_constructed", "Constructed [built.name]", "Citizens erected a new [built.name] ([new_bid]) in [zone_id].", zone_id, owner_char_id)
	else if (contract_type == IA_CONTRACT_EXCAVATE_RUIN)
		produced = ia_resolve_ruin_excavation(src, owner, S, deterministic_no_fail)
	else if (contract_type == IA_CONTRACT_GREAT_WORK)
		var/list/gw_res = ia_great_works().contribute_effort(target_great_work_id, effort_invested, zone_id, owner_char_id)
		produced += list(gw_res)
	else if (contract_type == IA_CONTRACT_TRANSMOGRIFY)
		var/list/tm_res = ia_resolve_transmogrification(owner, target_transmog_species, deterministic_no_fail ? "SUCCESS" : null)
		produced += list(tm_res)
	else if (contract_type == IA_CONTRACT_CHANNEL_CHALICE)
		var/obj/structure/ia_chalice/Ch = Z ? Z.get_chalice() : null
		var/amt = (islist(out_def) && isnum(out_def["charge_amount"]) ? out_def["charge_amount"] : 25) * quantity
		if (Ch)
			Ch.add_charge(amt)
		produced += list(list("type" = "chalice_charge", "amount" = amt, "new_charge" = Ch ? Ch.mana_charge : amt))
	else if (contract_type == IA_CONTRACT_REPAIR)
		var/datum/ia_building/B = get_building()
		var/amt = (islist(out_def) && isnum(out_def["integrity_restored"]) ? out_def["integrity_restored"] : 50) * quantity
		if (B)
			B.repair(amt)
			// Resealing a breached perimeter wall clears Miasma inflow into nearby workshops so they auto-resume.
			if (B.building_type == "wall_segment" && !B.breached && Z)
				for (var/b_id in Z.building_ids)
					var/datum/ia_building/other_b = ia_buildings_repo().get(b_id)
					if (istype(other_b) && other_b.building_type != "wall_segment" && other_b.breached && other_b.integrity >= other_b.max_integrity * 0.5)
						other_b.set_breached(FALSE)
		produced += list(list("type" = "building_repair", "building_id" = building_id, "restored" = amt))
	else if (contract_type == IA_CONTRACT_RECLAIM_TERRITORY)
		var/list/rec_res = ia_reclaim_region_pylon(zone_id, target_region || "ashen_frontier")
		produced += list(rec_res)
	else if (contract_type == IA_CONTRACT_DECONSTRUCTION_RESEARCH)
		produced = ia_resolve_deconstruction(src, owner, S)
	else if (contract_type == IA_CONTRACT_KNOWLEDGE_COMPLETION)
		if (owner && target_knowledge)
			owner.grant_knowledge(target_knowledge, IA_KNOWLEDGE_RESEARCH, TRUE)
			ia_cross_pollinate_variants(owner, target_knowledge)
		produced += list(list("type" = "knowledge_unlocked", "knowledge_id" = target_knowledge))
	else if (contract_type == IA_CONTRACT_TEACH_KNOWLEDGE)
		var/mob/living/ia_citizen/apprentice = target_apprentice_id ? ia_citizen_get(target_apprentice_id) : null
		if (istype(apprentice) && apprentice.alive && target_knowledge)
			apprentice.grant_knowledge(target_knowledge, IA_KNOWLEDGE_TAUGHT, TRUE)
			ia_discover_variant(apprentice, target_knowledge, IA_DISCOVER_ENCOUNTER)
		produced += list(list("type" = "knowledge_taught", "apprentice_character_id" = target_apprentice_id, "knowledge_id" = target_knowledge))
	else if (contract_type == IA_CONTRACT_ARTIFICE_RUNE)
		var/obj/item/target_it = istype(artifice_item_ref) ? artifice_item_ref.resolve() : null
		if (!istype(target_it) || QDELETED(target_it))
			// Fallback to an unreserved item in owner's inventory or spawn a fresh arcane focus.
			if (owner)
				for (var/obj/item/I in owner.contents)
					if (!QDELETED(I) && !I.is_reserved())
						target_it = I
						break
			if (!target_it && owner)
				target_it = new /obj/item/ia_crafted(owner, "iron_sword", "tempered", IA_QUALITY_FINE, 1, "iron_sword:tempered")
				target_it.mana_capacity = 30
		var/list/art_res = ia_artifice_bind_rune(target_it, artifice_rune_id, artifice_mana_allocation, zone_id, owner)
		produced += list(art_res)

	var/list/wu_list = distribute_wu()
	output_summary = list(
		"quality" = output_quality,
		"weighted_expertise" = w_exp,
		"produced" = produced,
		"passive_drops" = islist(passive_drops) ? passive_drops : list(),
		"wu" = wu_list,
	)
	SEND_SIGNAL(src, COMSIG_IA_CONTRACT_STATE, status, null)
	ia_event_bridge().emit_event("contract.completed", "contract_completed:[id]", snapshot())

/datum/ia_contract/proc/snapshot()
	var/list/c_rows = list()
	for (var/cid in contributors)
		var/list/row = contributors[cid]
		var/list/copy_row = row.Copy()
		copy_row["character_id"] = cid
		c_rows += list(copy_row)
	return list(
		"id" = id,
		"contract_id" = id,
		"owner_id" = owner_char_id,
		"owner_char_id" = owner_char_id,
		"zone_id" = zone_id,
		"building_id" = building_id,
		"workstation_id" = workstation_id,
		"type" = contract_type,
		"knowledge_variant" = knowledge_variant,
		"target_knowledge" = target_knowledge,
		"discipline" = discipline,
		"commitment_category" = commitment_category,
		"contribution_mode" = contribution_mode,
		"quantity" = quantity,
		"status" = status,
		"pause_reason" = pause_reason,
		"effort_required" = effort_required,
		"effort_invested" = effort_invested,
		"progress_ratio" = round(clamp(effort_invested / max(1, effort_required), 0, 1), 0.001),
		"drain_rate" = drain_rate,
		"quality_ceiling" = quality_ceiling,
		"output_quality" = output_quality,
		"contributors" = c_rows,
		"output_summary" = islist(output_summary) ? output_summary : null,
		"failure_reason" = failure_reason,
	)
