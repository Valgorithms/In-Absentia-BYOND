// Agent API actions (/datum/agent_action/ia_*) for ReactPHP Gateway & Discord Bot RPC.
// Strictly aligned with sidecar-eng's canonical action names and JSON argument keys.

/datum/agent_api/in_absentia/extra_scopes()
	return list("ia_write", "ia_admin")

/datum/agent_api/in_absentia/status_extra(list/out)
	var/datum/ia_zone/Z = ia_zone_get("ironhaven")
	out["game"] = "in_absentia"
	out["zone_count"] = ia_zones_repo().count()
	out["character_count"] = repository("characters").count()
	out["contract_count"] = ia_contracts_repo().count()
	if (Z)
		out["ironhaven_miasma"] = Z.miasma_pressure
		out["ironhaven_tax_rate"] = Z.tax_rate

// 1. ia_status ({})
/datum/agent_action/ia_status
	name = "ia_status"
	scope = "observe"
	reads_only = TRUE

/datum/agent_action/ia_status/perform(datum/agent_api/api, datum/agent_identity/A, list/req)
	api.audit_read(A, "ia_status")
	var/datum/ia_zone/Z = ia_zone_get("ironhaven")
	var/obj/structure/ia_chalice/Ch = Z ? Z.get_chalice() : null
	var/active_contracts = 0
	var/paused_contracts = 0
	for (var/datum/ia_contract/C in ia_contracts_repo().all())
		if (C.status == IA_STATUS_ACTIVE)
			active_contracts++
		else if (C.status == IA_STATUS_PAUSED)
			paused_contracts++
	return list(
		"world_id" = core_hooks().world_id(),
		"world_time" = world.time,
		"realtime" = world.realtime,
		"gamedata_loaded" = ia_gamedata().loaded ? TRUE : FALSE,
		"ruleset" = round_rules().current ? round_rules().current.id : null,
		"zones" = ia_zones_repo().ids(),
		"characters" = repository("characters").count(),
		"active_contracts" = active_contracts,
		"paused_contracts" = paused_contracts,
		"chalice" = Ch ? Ch.chalice_snapshot() : null,
	)

// 2. ia_character_snapshot ({"character_id"})
/datum/agent_action/ia_character_snapshot
	name = "ia_character_snapshot"
	scope = "observe"
	reads_only = TRUE

/datum/agent_action/ia_character_snapshot/perform(datum/agent_api/api, datum/agent_identity/A, list/req)
	var/char_id = req["character_id"]
	if (!istext(char_id) || !length(char_id))
		agent_fail("bad_args", "character_id is required")
	var/mob/living/ia_citizen/C = ia_citizen_get(char_id)
	if (!C)
		agent_fail("CHARACTER_NOT_FOUND", "No citizen with id [char_id]")
	api.audit_read(A, "ia_character_snapshot", char_id)
	return C.snapshot()

// 3. ia_character_spawn ({"character_id","account_id","name","species","base_stats","preloaded_knowledge","starting_zone","discord_id","byond_ckey"})
/datum/agent_action/ia_character_spawn
	name = "ia_character_spawn"
	scope = "ia_write"
	reads_only = FALSE

/datum/agent_action/ia_character_spawn/perform(datum/agent_api/api, datum/agent_identity/A, list/req)
	var/char_id = req["character_id"]
	if (istext(char_id) && length(char_id) && ia_citizen_get(char_id))
		agent_fail("CHARACTER_EXISTS", "Character [char_id] already exists")
	var/z_id = (istext(req["starting_zone"]) && length(req["starting_zone"])) ? req["starting_zone"] : "ironhaven"
	var/datum/ia_zone/Z = ia_zone_get(z_id)
	if (!Z)
		agent_fail("ZONE_NOT_FOUND", "Unknown zone [z_id]")
	var/obj/structure/ia_workstation/altar = Z.find_workstation("reincarnation_altar", null, FALSE)
	var/turf/spawn_turf = altar ? turf_of(altar) : locate(round(world.maxx / 2), round(world.maxy / 2), 1)
	var/species = (istext(req["species"]) && length(req["species"])) ? req["species"] : IA_SPECIES_HUMAN
	var/list/stats = islist(req["base_stats"]) ? req["base_stats"] : null
	var/mob/living/ia_citizen/C = new(spawn_turf, char_id, req["account_id"], species, stats)
	C.zone_id = z_id
	if (istext(req["name"]) && length(req["name"]))
		C.name = copytext_char(req["name"], 1, 65)
	if (istext(req["discord_id"]) && length(req["discord_id"]))
		C.discord_id = req["discord_id"]
	if (istext(req["byond_ckey"]) && length(req["byond_ckey"]))
		C.byond_ckey = ckey(req["byond_ckey"])
	if (isnum(req["skillpoints_invested"]))
		C.skillpoints_invested = max(0, round(req["skillpoints_invested"]))
	var/list/preloaded = req["preloaded_knowledge"]
	if (islist(preloaded))
		for (var/k in preloaded)
			if (istext(k) && length(k))
				C.grant_knowledge(k, IA_KNOWLEDGE_LEGACY, TRUE)
	api.audit(A, "ia_character_spawn", "[C.ia_char_id] ([C.name]) in [z_id]", FALSE)
	return C.snapshot()

// 4. ia_character_retire ({"character_id","reason"})
/datum/agent_action/ia_character_retire
	name = "ia_character_retire"
	scope = "ia_write"
	reads_only = FALSE

/datum/agent_action/ia_character_retire/perform(datum/agent_api/api, datum/agent_identity/A, list/req)
	var/char_id = req["character_id"]
	if (!istext(char_id) || !length(char_id))
		agent_fail("bad_args", "character_id is required")
	var/mob/living/ia_citizen/C = ia_citizen_get(char_id)
	if (!C)
		agent_fail("CHARACTER_NOT_FOUND", "No citizen with id [char_id]")
	var/is_retire = req["is_death"] ? FALSE : TRUE
	var/list/res = ia_process_character_end(C, is_retire, req["reason"])
	if (!res["ok"])
		agent_fail(res["code"] || "RETIRE_FAILED", res["detail"])
	api.audit(A, "ia_character_retire", "[char_id] ([is_retire ? "retire" : "death"])", FALSE)
	return res["receipt"]

// 5. ia_contract_create ({"contract_id","character_id","type","knowledge_variant","quantity","contribution_mode","location","target_knowledge"})
/datum/agent_action/ia_contract_create
	name = "ia_contract_create"
	scope = "ia_write"
	reads_only = FALSE

/datum/agent_action/ia_contract_create/perform(datum/agent_api/api, datum/agent_identity/A, list/req)
	var/char_id = req["character_id"]
	if (!istext(char_id) || !length(char_id))
		agent_fail("bad_args", "character_id is required")
	var/mob/living/ia_citizen/owner = ia_citizen_get(char_id)
	if (!owner)
		agent_fail("CHARACTER_NOT_FOUND", "No citizen with id [char_id]")
	var/custom_id = istext(req["contract_id"]) && length(req["contract_id"]) ? req["contract_id"] : null
	if (custom_id && ia_contract_get(custom_id))
		agent_fail("CONTRACT_EXISTS", "Contract [custom_id] already exists")
	var/datum/ia_contract/C = new(custom_id)
	C.configure_from_spec(owner, req)
	var/list/res = C.validate_and_reserve()
	if (!res["ok"])
		qdel(C)
		agent_fail(res["code"] || "VALIDATION_FAILED", res["detail"])
	api.audit(A, "ia_contract_create", "[C.id] by [char_id] ([C.contract_type]:[C.knowledge_variant || C.target_knowledge])", FALSE)
	return res["contract"]

// 6. ia_contract_get ({"contract_id"})
/datum/agent_action/ia_contract_get
	name = "ia_contract_get"
	scope = "observe"
	reads_only = TRUE

/datum/agent_action/ia_contract_get/perform(datum/agent_api/api, datum/agent_identity/A, list/req)
	var/cid = req["contract_id"]
	if (!istext(cid) || !length(cid))
		agent_fail("bad_args", "contract_id is required")
	var/datum/ia_contract/C = ia_contract_get(cid)
	if (!C)
		agent_fail("CONTRACT_NOT_FOUND", "No contract with id [cid]")
	api.audit_read(A, "ia_contract_get", cid)
	return C.snapshot()

// 7. ia_contract_pause ({"contract_id","character_id"})
/datum/agent_action/ia_contract_pause
	name = "ia_contract_pause"
	scope = "ia_write"
	reads_only = FALSE

/datum/agent_action/ia_contract_pause/perform(datum/agent_api/api, datum/agent_identity/A, list/req)
	var/datum/ia_contract/C = ia_contract_get(req["contract_id"])
	if (!C)
		agent_fail("CONTRACT_NOT_FOUND", "Contract not found")
	var/list/res = C.pause_by_player(req["character_id"])
	if (!res["ok"])
		agent_fail(res["code"] || "PAUSE_FAILED", res["detail"])
	api.audit(A, "ia_contract_pause", C.id, FALSE)
	return res["contract"]

// 8. ia_contract_resume ({"contract_id","character_id"})
/datum/agent_action/ia_contract_resume
	name = "ia_contract_resume"
	scope = "ia_write"
	reads_only = FALSE

/datum/agent_action/ia_contract_resume/perform(datum/agent_api/api, datum/agent_identity/A, list/req)
	var/datum/ia_contract/C = ia_contract_get(req["contract_id"])
	if (!C)
		agent_fail("CONTRACT_NOT_FOUND", "Contract not found")
	var/list/res = C.resume_by_player(req["character_id"])
	if (!res["ok"])
		agent_fail(res["code"] || "RESUME_FAILED", res["detail"])
	api.audit(A, "ia_contract_resume", C.id, FALSE)
	return res["contract"]

// 9. ia_contract_cancel ({"contract_id","character_id"})
/datum/agent_action/ia_contract_cancel
	name = "ia_contract_cancel"
	scope = "ia_write"
	reads_only = FALSE

/datum/agent_action/ia_contract_cancel/perform(datum/agent_api/api, datum/agent_identity/A, list/req)
	var/datum/ia_contract/C = ia_contract_get(req["contract_id"])
	if (!C)
		agent_fail("CONTRACT_NOT_FOUND", "Contract not found")
	var/list/res = C.cancel(req["character_id"])
	if (!res["ok"])
		agent_fail(res["code"] || "CANCEL_FAILED", res["detail"])
	api.audit(A, "ia_contract_cancel", C.id, FALSE)
	return res["contract"]

// 10. ia_contract_contribute ({"contract_id","character_id"})
/datum/agent_action/ia_contract_contribute
	name = "ia_contract_contribute"
	scope = "ia_write"
	reads_only = FALSE

/datum/agent_action/ia_contract_contribute/perform(datum/agent_api/api, datum/agent_identity/A, list/req)
	var/datum/ia_contract/C = ia_contract_get(req["contract_id"])
	if (!C)
		agent_fail("CONTRACT_NOT_FOUND", "Contract not found")
	var/mob/living/ia_citizen/contrib = ia_citizen_get(req["character_id"])
	if (!contrib)
		agent_fail("CHARACTER_NOT_FOUND", "Character not found")
	var/list/res = C.add_contributor(contrib)
	if (!res["ok"])
		agent_fail(res["code"] || "CONTRIBUTE_FAILED", res["detail"])
	api.audit(A, "ia_contract_contribute", "[C.id] <- [contrib.ia_char_id]", FALSE)
	return res["contract"]

// 11. ia_contract_withdraw ({"contract_id","character_id"})
/datum/agent_action/ia_contract_withdraw
	name = "ia_contract_withdraw"
	scope = "ia_write"
	reads_only = FALSE

/datum/agent_action/ia_contract_withdraw/perform(datum/agent_api/api, datum/agent_identity/A, list/req)
	var/datum/ia_contract/C = ia_contract_get(req["contract_id"])
	if (!C)
		agent_fail("CONTRACT_NOT_FOUND", "Contract not found")
	var/list/res = C.withdraw_contributor(req["character_id"])
	if (!res["ok"])
		agent_fail(res["code"] || "WITHDRAW_FAILED", res["detail"])
	api.audit(A, "ia_contract_withdraw", "[C.id] -> [req["character_id"]]", FALSE)
	return res["contract"]

// 12. ia_contract_approve ({"contract_id","character_id","target_character_id"})
/datum/agent_action/ia_contract_approve
	name = "ia_contract_approve"
	scope = "ia_write"
	reads_only = FALSE

/datum/agent_action/ia_contract_approve/perform(datum/agent_api/api, datum/agent_identity/A, list/req)
	var/datum/ia_contract/C = ia_contract_get(req["contract_id"])
	if (!C)
		agent_fail("CONTRACT_NOT_FOUND", "Contract not found")
	var/list/res = C.approve_contributor(req["character_id"], req["target_character_id"])
	if (!res["ok"])
		agent_fail(res["code"] || "APPROVE_FAILED", res["detail"])
	api.audit(A, "ia_contract_approve", "[C.id] approved [req["target_character_id"]]", FALSE)
	return res

// 13. ia_contract_invite ({"contract_id","character_id","target_character_id"})
/datum/agent_action/ia_contract_invite
	name = "ia_contract_invite"
	scope = "ia_write"
	reads_only = FALSE

/datum/agent_action/ia_contract_invite/perform(datum/agent_api/api, datum/agent_identity/A, list/req)
	var/datum/ia_contract/C = ia_contract_get(req["contract_id"])
	if (!C)
		agent_fail("CONTRACT_NOT_FOUND", "Contract not found")
	var/list/res = C.invite_contributor(req["character_id"], req["target_character_id"])
	if (!res["ok"])
		agent_fail(res["code"] || "INVITE_FAILED", res["detail"])
	api.audit(A, "ia_contract_invite", "[C.id] invited [req["target_character_id"]]", FALSE)
	return res

// 14. ia_research_trial ({"contract_id","character_id","parameters"})
/datum/agent_action/ia_research_trial
	name = "ia_research_trial"
	scope = "ia_write"
	reads_only = FALSE

/datum/agent_action/ia_research_trial/perform(datum/agent_api/api, datum/agent_identity/A, list/req)
	var/datum/ia_contract/C = ia_contract_get(req["contract_id"])
	if (!C)
		agent_fail("CONTRACT_NOT_FOUND", "Contract not found")
	var/mob/living/ia_citizen/researcher = ia_citizen_get(req["character_id"])
	if (!researcher)
		agent_fail("CHARACTER_NOT_FOUND", "Researcher not found")
	var/list/res = ia_execute_experimental_trial(C, researcher, req["parameters"])
	if (!res["ok"])
		agent_fail(res["code"] || "TRIAL_FAILED", res["detail"])
	api.audit(A, "ia_research_trial", "[C.id] by [researcher.ia_char_id] -> [res["match_tier"]]", FALSE)
	return res

// 15. ia_zone_snapshot ({"zone_id"})
/datum/agent_action/ia_zone_snapshot
	name = "ia_zone_snapshot"
	scope = "observe"
	reads_only = TRUE

/datum/agent_action/ia_zone_snapshot/perform(datum/agent_api/api, datum/agent_identity/A, list/req)
	var/z_id = (istext(req["zone_id"]) && length(req["zone_id"])) ? req["zone_id"] : "ironhaven"
	var/datum/ia_zone/Z = ia_zone_get(z_id)
	if (!Z)
		agent_fail("ZONE_NOT_FOUND", "Unknown zone [z_id]")
	api.audit_read(A, "ia_zone_snapshot", z_id)
	return Z.snapshot()

// 16. ia_governance_apply ({"zone_id","policy_type","payload"})
/datum/agent_action/ia_governance_apply
	name = "ia_governance_apply"
	scope = "ia_admin"
	reads_only = FALSE

/datum/agent_action/ia_governance_apply/perform(datum/agent_api/api, datum/agent_identity/A, list/req)
	var/z_id = (istext(req["zone_id"]) && length(req["zone_id"])) ? req["zone_id"] : "ironhaven"
	var/datum/ia_zone/Z = ia_zone_get(z_id)
	if (!Z)
		agent_fail("ZONE_NOT_FOUND", "Unknown zone [z_id]")
	var/list/res = Z.apply_governance_policy(req["policy_type"], req["payload"])
	if (!res["ok"])
		agent_fail("GOVERNANCE_FAILED", res["error"])
	api.audit(A, "ia_governance_apply", "[z_id]: [req["policy_type"]]", FALSE)
	return res

// 17. ia_raid_status ({"zone_id"?})
/datum/agent_action/ia_raid_status
	name = "ia_raid_status"
	scope = "observe"
	reads_only = TRUE

/datum/agent_action/ia_raid_status/perform(datum/agent_api/api, datum/agent_identity/A, list/req)
	var/z_id = (istext(req["zone_id"]) && length(req["zone_id"])) ? req["zone_id"] : "ironhaven"
	api.audit_read(A, "ia_raid_status", z_id)
	return ia_raids_ss().status_for_zone(z_id)

// 18. ia_raid_trigger ({"zone_id"?,"archetype"?,"intensity"?,"threat_override"?,"resolve_immediately"?})
/datum/agent_action/ia_raid_trigger
	name = "ia_raid_trigger"
	scope = "ia_admin"
	reads_only = FALSE

/datum/agent_action/ia_raid_trigger/perform(datum/agent_api/api, datum/agent_identity/A, list/req)
	var/z_id = (istext(req["zone_id"]) && length(req["zone_id"])) ? req["zone_id"] : "ironhaven"
	var/override = isnum(req["threat_override"]) ? req["threat_override"] : (isnum(req["intensity"]) ? req["intensity"] : null)
	var/resolve_now = ("resolve_immediately" in req) ? (req["resolve_immediately"] ? TRUE : FALSE) : TRUE
	var/list/res = ia_raids_ss().trigger_raid(z_id, req["archetype"], override, resolve_now)
	if (!res["ok"])
		agent_fail(res["code"] || "RAID_FAILED", res["detail"])
	api.audit(A, "ia_raid_trigger", "[z_id]: [res["raid_id"]] ([res["status"]])", FALSE)
	return res

// 19. ia_artifice_rune ({"contract_id"?,"character_id","rune_id","item_id"?,"mana_allocation"?,"contribution_mode"?,"location"?})
/datum/agent_action/ia_artifice_rune
	name = "ia_artifice_rune"
	scope = "ia_write"
	reads_only = FALSE

/datum/agent_action/ia_artifice_rune/perform(datum/agent_api/api, datum/agent_identity/A, list/req)
	var/char_id = req["character_id"]
	if (!istext(char_id) || !length(char_id))
		agent_fail("bad_args", "character_id is required")
	var/mob/living/ia_citizen/owner = ia_citizen_get(char_id)
	if (!owner)
		agent_fail("CHARACTER_NOT_FOUND", "No citizen with id [char_id]")
	var/custom_id = istext(req["contract_id"]) && length(req["contract_id"]) ? req["contract_id"] : null
	var/datum/ia_contract/C = new(custom_id)
	var/list/spec = req.Copy()
	spec["type"] = IA_CONTRACT_ARTIFICE_RUNE
	spec["knowledge_variant"] = "artifice_rune:bind"
	C.configure_from_spec(owner, spec)
	if (istext(req["item_id"]) && length(req["item_id"]))
		for (var/obj/item/I in owner.contents)
			if (!QDELETED(I) && (I.item_id == req["item_id"] || persistent_id_of(I) == req["item_id"]))
				C.artifice_item_ref = lazy_ref(I)
				break
	var/list/res = C.validate_and_reserve()
	if (!res["ok"])
		qdel(C)
		agent_fail(res["code"] || "ARTIFICE_FAILED", res["detail"])
	var/list/snap = res["contract"]
	var/list/rdef = ia_gamedata().rune_def(C.artifice_rune_id)
	snap["rune_id"] = C.artifice_rune_id
	snap["mana_cost"] = islist(rdef) ? rdef["mana_cost"] : 10
	snap["instability_risk"] = islist(rdef) ? rdef["instability_weight"] : 1.0
	api.audit(A, "ia_artifice_rune", "[C.id] ([C.artifice_rune_id]) by [char_id]", FALSE)
	return snap

// 20. ia_teach_knowledge ({"contract_id"?,"character_id"?,"mentor_character_id"?,"mentor_char_id"?,"apprentice_character_id"?,"apprentice_char_id"?,"knowledge_variant"?,"knowledge_id"?})
/datum/agent_action/ia_teach_knowledge
	name = "ia_teach_knowledge"
	scope = "ia_write"
	reads_only = FALSE

/datum/agent_action/ia_teach_knowledge/perform(datum/agent_api/api, datum/agent_identity/A, list/req)
	var/mentor_id = req["mentor_character_id"] || req["mentor_char_id"] || req["character_id"]
	var/apprentice_id = req["apprentice_character_id"] || req["apprentice_char_id"]
	var/k_id = req["knowledge_variant"] || req["knowledge_id"]
	if (!istext(mentor_id) || !istext(apprentice_id) || !istext(k_id))
		agent_fail("bad_args", "mentor_character_id, apprentice_character_id, and knowledge_id are required")
	var/mob/living/ia_citizen/mentor = ia_citizen_get(mentor_id)
	if (!mentor)
		agent_fail("CHARACTER_NOT_FOUND", "Mentor [mentor_id] not found")
	var/custom_id = istext(req["contract_id"]) && length(req["contract_id"]) ? req["contract_id"] : null
	var/datum/ia_contract/C = new(custom_id)
	C.configure_from_spec(mentor, list(
		"type" = IA_CONTRACT_TEACH_KNOWLEDGE,
		"knowledge_variant" = "teach_knowledge:mentor",
		"target_knowledge" = k_id,
		"apprentice_character_id" = apprentice_id,
		"location" = req["location"],
	))
	var/list/res = C.validate_and_reserve()
	if (!res["ok"])
		qdel(C)
		agent_fail(res["code"] || "TEACH_FAILED", res["detail"])
	api.audit(A, "ia_teach_knowledge", "[C.id] [mentor_id] -> [apprentice_id] ([k_id])", FALSE)
	return res["contract"]

// 21. ia_consume_item ({"character_id","consumable_id"?,"item_id"?})
/datum/agent_action/ia_consume_item
	name = "ia_consume_item"
	scope = "ia_write"
	reads_only = FALSE

/datum/agent_action/ia_consume_item/perform(datum/agent_api/api, datum/agent_identity/A, list/req)
	var/char_id = req["character_id"]
	var/cid = req["consumable_id"] || req["item_id"]
	if (!istext(char_id) || !istext(cid))
		agent_fail("bad_args", "character_id and consumable_id are required")
	var/mob/living/ia_citizen/C = ia_citizen_get(char_id)
	if (!C)
		agent_fail("CHARACTER_NOT_FOUND", "No citizen with id [char_id]")
	var/list/res = C.consume_item(cid)
	if (!res["ok"])
		agent_fail(res["code"] || "CONSUME_FAILED", res["detail"])
	api.audit(A, "ia_consume_item", "[char_id] consumed [cid]", FALSE)
	return res

// 22. ia_reclaim_territory ({"contract_id"?,"character_id","zone_id"?,"target_region"?,"contribution_mode"?,"location"?})
/datum/agent_action/ia_reclaim_territory
	name = "ia_reclaim_territory"
	scope = "ia_write"
	reads_only = FALSE

/datum/agent_action/ia_reclaim_territory/perform(datum/agent_api/api, datum/agent_identity/A, list/req)
	var/char_id = req["character_id"]
	if (!istext(char_id) || !length(char_id))
		agent_fail("bad_args", "character_id is required")
	var/mob/living/ia_citizen/owner = ia_citizen_get(char_id)
	if (!owner)
		agent_fail("CHARACTER_NOT_FOUND", "No citizen with id [char_id]")
	var/custom_id = istext(req["contract_id"]) && length(req["contract_id"]) ? req["contract_id"] : null
	var/datum/ia_contract/C = new(custom_id)
	var/list/spec = req.Copy()
	spec["type"] = IA_CONTRACT_RECLAIM_TERRITORY
	spec["knowledge_variant"] = "guild_ward_pylon:basic"
	if (!spec["contribution_mode"])
		spec["contribution_mode"] = IA_CONTRIB_OPEN
	C.configure_from_spec(owner, spec)
	var/list/res = C.validate_and_reserve()
	if (!res["ok"])
		qdel(C)
		agent_fail(res["code"] || "RECLAIM_FAILED", res["detail"])
	api.audit(A, "ia_reclaim_territory", "[C.id] -> [C.target_region] by [char_id]", FALSE)
	return res["contract"]

// 23. ia_region_transfer ({"character_id","target_region"})
/datum/agent_action/ia_region_transfer
	name = "ia_region_transfer"
	scope = "ia_write"
	reads_only = FALSE

/datum/agent_action/ia_region_transfer/perform(datum/agent_api/api, datum/agent_identity/A, list/req)
	var/char_id = req["character_id"]
	var/target_reg = req["target_region"]
	if (!istext(char_id) || !istext(target_reg) || !length(target_reg))
		agent_fail("bad_args", "character_id and target_region are required")
	var/mob/living/ia_citizen/C = ia_citizen_get(char_id)
	if (!C)
		agent_fail("CHARACTER_NOT_FOUND", "No citizen with id [char_id]")
	var/list/rdef = ia_gamedata().region_def(target_reg)
	if (!islist(rdef))
		agent_fail("UNKNOWN_REGION", "Unknown target region [target_reg]")
	var/list/packed = region_travel().pack(C)
	if (istext(packed))
		agent_fail("PACK_FAILED", packed)
	var/from_reg = C.zone_id || core_hooks().world_id()
	var/tid = "xfer_[char_id]_[world.realtime]"
	C.zone_id = target_reg
	api.audit(A, "ia_region_transfer", "[char_id]: [from_reg] -> [target_reg]", FALSE)
	return list(
		"transfer_id" = tid,
		"character_id" = char_id,
		"from_region" = from_reg,
		"target_region" = target_reg,
		"packed_payload" = packed,
		"status" = "TRANSFERRED",
	)

// 24. ia_world_save ({"path"?,"reason"?})
/datum/agent_action/ia_world_save
	name = "ia_world_save"
	scope = "ia_admin"
	reads_only = FALSE

/datum/agent_action/ia_world_save/perform(datum/agent_api/api, datum/agent_identity/A, list/req)
	var/list/res = ia_persistence().save_world(req["path"], req["reason"] || "agent_api")
	if (!res["saved"])
		agent_fail("SAVE_FAILED", "World save failed")
	api.audit(A, "ia_world_save", "[res["generation"]] ([res["mode"]])", FALSE)
	return res

// 25. ia_market_deliver ({"listing_id","seller_character_id"?,"seller_id"?,"buyer_character_id"?,"buyer_id"?,"item_id"?,"item_type"?,"variant"?,"item_subtype"?,"quality"?,"quantity"})
/datum/agent_action/ia_market_deliver
	name = "ia_market_deliver"
	scope = "ia_write"
	reads_only = FALSE

/datum/agent_action/ia_market_deliver/perform(datum/agent_api/api, datum/agent_identity/A, list/req)
	var/listing_id = req["listing_id"]
	var/buyer_id = req["buyer_character_id"] || req["buyer_id"]
	var/item_id = req["item_id"] || req["item_type"]
	var/variant = req["variant"] || req["item_subtype"]
	var/quality = req["quality"] || IA_QUALITY_COMMON
	var/qty = max(1, round(text2num("[req["quantity"]]") || 1))
	if (!istext(buyer_id) || !istext(item_id))
		agent_fail("bad_args", "buyer_character_id and item_id are required")
	var/mob/living/ia_citizen/buyer = ia_citizen_get(buyer_id)
	var/datum/ia_zone/Z = ia_zone_get(buyer ? buyer.zone_id : "ironhaven")
	var/obj/structure/ia_stockpile/S = Z ? Z.get_main_stockpile() : null
	if (ia_gamedata().research_material(item_id))
		ia_spawn_research_drop(item_id, qty, buyer, S)
	else if (ia_gamedata().material(item_id))
		if (buyer)
			new /obj/item/ia_material(buyer, item_id, qty)
		else if (S)
			S.deposit_material(item_id, qty)
	else
		var/atom/movable/dest = buyer || S
		if (dest)
			new /obj/item/ia_crafted(dest, item_id, variant, quality, qty)
	api.audit(A, "ia_market_deliver", "[listing_id] -> [buyer_id] ([qty]x [item_id])", FALSE)
	return list(
		"listing_id" = listing_id,
		"delivered" = TRUE,
		"buyer_character_id" = buyer_id,
		"item_id" = item_id,
		"variant" = variant,
		"quality" = quality,
		"quantity" = qty,
	)

// --- WAVE A-D AGENT ACTIONS (26..35) ---------------------------------------

// 26. ia_standing_orders_set ({"character_id","priority_list"?,"rest_stamina_threshold"?,"miasma_retreat_threshold"?,"enabled"?,"minuteman_garrison"?})
/datum/agent_action/ia_standing_orders_set
	name = "ia_standing_orders_set"
	scope = "ia_write"
	reads_only = FALSE

/datum/agent_action/ia_standing_orders_set/perform(datum/agent_api/api, datum/agent_identity/A, list/req)
	var/char_id = req["character_id"]
	if (!istext(char_id) || !length(char_id))
		agent_fail("bad_args", "character_id is required")
	var/mob/living/ia_citizen/C = ia_citizen_get(char_id)
	if (!C)
		agent_fail("CHARACTER_NOT_FOUND", "No citizen with id [char_id]")
	var/list/so = C.set_standing_orders(req)
	api.audit(A, "ia_standing_orders_set", char_id, FALSE)
	return list("character_id" = char_id, "standing_orders" = so)

// 27. ia_equip_item ({"character_id","item_id"?,"slot"?,"unequip"?})
/datum/agent_action/ia_equip_item
	name = "ia_equip_item"
	scope = "ia_write"
	reads_only = FALSE

/datum/agent_action/ia_equip_item/perform(datum/agent_api/api, datum/agent_identity/A, list/req)
	var/char_id = req["character_id"]
	if (!istext(char_id) || !length(char_id))
		agent_fail("bad_args", "character_id is required")
	var/mob/living/ia_citizen/C = ia_citizen_get(char_id)
	if (!C)
		agent_fail("CHARACTER_NOT_FOUND", "No citizen with id [char_id]")
	if (req["unequip"] && istext(req["slot"]))
		var/list/ures = C.unequip_ia_slot(req["slot"])
		if (!ures["ok"])
			agent_fail(ures["code"] || "UNEQUIP_FAILED", ures["detail"])
		ures["character_id"] = char_id
		api.audit(A, "ia_equip_item", "[char_id] unequipped [req["slot"]]", FALSE)
		return ures
	var/item_id = req["item_id"]
	if (!istext(item_id) || !length(item_id))
		agent_fail("bad_args", "item_id is required")
	var/obj/item/found = null
	for (var/obj/item/I in C.contents)
		if (!QDELETED(I) && !I.is_reserved() && (I.item_id == item_id || persistent_id_of(I) == item_id))
			found = I
			break
	if (!found && ia_gamedata().material(item_id))
		found = new /obj/item/ia_material(C, item_id, 1)
	if (!found)
		agent_fail("ITEM_NOT_FOUND", "No equippable item [item_id] found for [char_id]")
	var/list/res = C.equip_ia_item(found, req["slot"])
	if (!res["ok"])
		agent_fail(res["code"] || "EQUIP_FAILED", res["detail"])
	res["character_id"] = char_id
	api.audit(A, "ia_equip_item", "[char_id] equipped [item_id] in [res["slot"]]", FALSE)
	return res

// 28. ia_armory_donate ({"zone_id"?,"character_id"?,"item_id"?,"item_type"?,"quantity"?,"quality"?,"defense_power"?,"minuteman_opt_in"?})
/datum/agent_action/ia_armory_donate
	name = "ia_armory_donate"
	scope = "ia_write"
	reads_only = FALSE

/datum/agent_action/ia_armory_donate/perform(datum/agent_api/api, datum/agent_identity/A, list/req)
	var/z_id = (istext(req["zone_id"]) && length(req["zone_id"])) ? req["zone_id"] : "ironhaven"
	var/datum/ia_zone/Z = ia_zone_get(z_id)
	if (!Z)
		agent_fail("ZONE_NOT_FOUND", "Unknown zone [z_id]")
	var/mob/living/ia_citizen/donor = istext(req["character_id"]) ? ia_citizen_get(req["character_id"]) : null
	var/item_id = req["item_id"] || req["item_type"] || "iron_sword"
	var/qty = isnum(req["quantity"]) ? req["quantity"] : 1
	var/qual = istext(req["quality"]) && length(req["quality"]) ? req["quality"] : IA_QUALITY_COMMON
	var/def_p = isnum(req["defense_power"]) ? req["defense_power"] : null
	var/mm = ("minuteman_opt_in" in req) ? req["minuteman_opt_in"] : null
	var/list/res = Z.donate_to_armory(donor, item_id, qty, qual, def_p, mm)
	if (!res["ok"])
		agent_fail(res["code"] || "ARMORY_FAILED", res["detail"])
	api.audit(A, "ia_armory_donate", "[z_id]: [qty]x [item_id] (rating=[res["armory_defense_rating"]])", FALSE)
	return res

// 29. ia_ruin_excavate ({"contract_id"?,"character_id","zone_id"?,"ruin_id","contribution_mode"?})
/datum/agent_action/ia_ruin_excavate
	name = "ia_ruin_excavate"
	scope = "ia_write"
	reads_only = FALSE

/datum/agent_action/ia_ruin_excavate/perform(datum/agent_api/api, datum/agent_identity/A, list/req)
	var/char_id = req["character_id"]
	var/ruin_id = req["ruin_id"]
	if (!istext(char_id) || !istext(ruin_id))
		agent_fail("bad_args", "character_id and ruin_id are required")
	var/mob/living/ia_citizen/owner = ia_citizen_get(char_id)
	if (!owner)
		agent_fail("CHARACTER_NOT_FOUND", "No citizen with id [char_id]")
	var/custom_id = istext(req["contract_id"]) && length(req["contract_id"]) ? req["contract_id"] : null
	var/datum/ia_contract/C = new(custom_id)
	var/list/spec = req.Copy()
	spec["type"] = IA_CONTRACT_EXCAVATE_RUIN
	spec["ruin_id"] = ruin_id
	C.configure_from_spec(owner, spec)
	var/list/res = C.validate_and_reserve()
	if (!res["ok"])
		qdel(C)
		agent_fail(res["code"] || "EXCAVATE_FAILED", res["detail"])
	var/list/snap = res["contract"]
	snap["ruin_id"] = ruin_id
	api.audit(A, "ia_ruin_excavate", "[C.id] ruin=[ruin_id] by [char_id]", FALSE)
	return snap

// 30. ia_anomaly_scan ({"zone_id"?,"character_id"?})
/datum/agent_action/ia_anomaly_scan
	name = "ia_anomaly_scan"
	scope = "observe"
	reads_only = TRUE

/datum/agent_action/ia_anomaly_scan/perform(datum/agent_api/api, datum/agent_identity/A, list/req)
	var/z_id = (istext(req["zone_id"]) && length(req["zone_id"])) ? req["zone_id"] : "ironhaven"
	var/mob/living/ia_citizen/scout = istext(req["character_id"]) ? ia_citizen_get(req["character_id"]) : null
	api.audit_read(A, "ia_anomaly_scan", z_id)
	return ia_scan_zone_ruins_and_anomalies(z_id, scout)

// 31. ia_transmogrify ({"contract_id"?,"character_id","target_species","ritual_id"?,"reagents"?})
/datum/agent_action/ia_transmogrify
	name = "ia_transmogrify"
	scope = "ia_write"
	reads_only = FALSE

/datum/agent_action/ia_transmogrify/perform(datum/agent_api/api, datum/agent_identity/A, list/req)
	var/char_id = req["character_id"]
	var/target_sp = req["target_species"] || req["ritual_id"]
	if (!istext(char_id) || !istext(target_sp))
		agent_fail("bad_args", "character_id and target_species are required")
	var/mob/living/ia_citizen/owner = ia_citizen_get(char_id)
	if (!owner)
		agent_fail("CHARACTER_NOT_FOUND", "No citizen with id [char_id]")
	var/custom_id = istext(req["contract_id"]) && length(req["contract_id"]) ? req["contract_id"] : null
	var/datum/ia_contract/C = new(custom_id)
	var/list/spec = req.Copy()
	spec["type"] = IA_CONTRACT_TRANSMOGRIFY
	spec["target_species"] = target_sp
	C.configure_from_spec(owner, spec)
	var/list/res = C.validate_and_reserve()
	if (!res["ok"])
		qdel(C)
		agent_fail(res["code"] || "TRANSMOGRIFY_FAILED", res["detail"])
	var/list/snap = res["contract"]
	snap["target_species"] = target_sp
	api.audit(A, "ia_transmogrify", "[C.id] [char_id] -> [target_sp]", FALSE)
	return snap

// 32. ia_great_work_contribute ({"contract_id"?,"character_id","great_work_id","zone_id"?,"stage"?,"effort"?,"materials"?})
/datum/agent_action/ia_great_work_contribute
	name = "ia_great_work_contribute"
	scope = "ia_write"
	reads_only = FALSE

/datum/agent_action/ia_great_work_contribute/perform(datum/agent_api/api, datum/agent_identity/A, list/req)
	var/char_id = req["character_id"]
	var/gw_id = req["great_work_id"]
	var/z_id = (istext(req["zone_id"]) && length(req["zone_id"])) ? req["zone_id"] : "ironhaven"
	if (!istext(gw_id) || !length(gw_id))
		agent_fail("bad_args", "great_work_id is required")
	// Direct effort contribution if effort is passed without starting a full contract, OR start a GREAT_WORK contract.
	if (isnum(req["effort"]) && req["effort"] > 0 && !req["contract_id"])
		var/list/direct = ia_great_works().contribute_effort(gw_id, req["effort"], z_id, char_id)
		if (!direct["ok"])
			agent_fail(direct["code"] || "GREAT_WORK_FAILED", direct["detail"])
		api.audit(A, "ia_great_work_contribute", "[gw_id] +[req["effort"]] effort by [char_id]", FALSE)
		return direct
	if (!istext(char_id) || !length(char_id))
		agent_fail("bad_args", "character_id is required")
	var/mob/living/ia_citizen/owner = ia_citizen_get(char_id)
	if (!owner)
		agent_fail("CHARACTER_NOT_FOUND", "No citizen with id [char_id]")
	var/custom_id = istext(req["contract_id"]) && length(req["contract_id"]) ? req["contract_id"] : null
	var/datum/ia_contract/C = new(custom_id)
	var/list/spec = req.Copy()
	spec["type"] = IA_CONTRACT_GREAT_WORK
	spec["great_work_id"] = gw_id
	C.configure_from_spec(owner, spec)
	var/list/res = C.validate_and_reserve()
	if (!res["ok"])
		qdel(C)
		agent_fail(res["code"] || "GREAT_WORK_FAILED", res["detail"])
	var/list/snap = res["contract"]
	snap["great_work_id"] = gw_id
	api.audit(A, "ia_great_work_contribute", "[C.id] gw=[gw_id] by [char_id]", FALSE)
	return snap

// 33. ia_frontier_ring_generate ({"ring_number","zone_id"?,"character_id"?})
/datum/agent_action/ia_frontier_ring_generate
	name = "ia_frontier_ring_generate"
	scope = "ia_write"
	reads_only = FALSE

/datum/agent_action/ia_frontier_ring_generate/perform(datum/agent_api/api, datum/agent_identity/A, list/req)
	var/ring_num = isnum(req["ring_number"]) ? req["ring_number"] : (text2num("[req["ring_number"]]") || 4)
	var/z_id = (istext(req["zone_id"]) && length(req["zone_id"])) ? req["zone_id"] : "ironhaven"
	var/list/ring = ia_generate_frontier_ring(ring_num, z_id)
	api.audit(A, "ia_frontier_ring_generate", "ring [ring["ring_number"]] ([ring["region_id"]])", FALSE)
	return ring

// 34. ia_office_buffs_sync ({"zone_id"?,"offices"})
/datum/agent_action/ia_office_buffs_sync
	name = "ia_office_buffs_sync"
	scope = "ia_admin"
	reads_only = FALSE

/datum/agent_action/ia_office_buffs_sync/perform(datum/agent_api/api, datum/agent_identity/A, list/req)
	var/z_id = (istext(req["zone_id"]) && length(req["zone_id"])) ? req["zone_id"] : "ironhaven"
	var/datum/ia_zone/Z = ia_zone_get(z_id)
	if (!Z)
		agent_fail("ZONE_NOT_FOUND", "Unknown zone [z_id]")
	var/list/res = Z.sync_office_buffs(req["offices"])
	api.audit(A, "ia_office_buffs_sync", "[z_id] ([length(res["active_offices"])] offices)", FALSE)
	return res

// 35. ia_chronicle_query ({"zone_id"?,"limit"?,"event_type"?})
/datum/agent_action/ia_chronicle_query
	name = "ia_chronicle_query"
	scope = "observe"
	reads_only = TRUE

/datum/agent_action/ia_chronicle_query/perform(datum/agent_api/api, datum/agent_identity/A, list/req)
	var/z_id = (istext(req["zone_id"]) && length(req["zone_id"])) ? req["zone_id"] : "ironhaven"
	var/datum/ia_zone/Z = ia_zone_get(z_id)
	var/lim = isnum(req["limit"]) ? req["limit"] : 50
	api.audit_read(A, "ia_chronicle_query", z_id)
	return list(
		"world_id" = core_hooks().world_id(),
		"world_seed" = Z ? Z.world_seed : "ironhaven_seed_v1",
		"arcane_season" = Z ? Z.arcane_season : "vernal_tide",
		"entries" = ia_chronicle().query(lim, req["event_type"]),
	)
