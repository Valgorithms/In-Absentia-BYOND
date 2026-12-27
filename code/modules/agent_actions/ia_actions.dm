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
