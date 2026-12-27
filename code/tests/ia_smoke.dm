// Offline DreamDaemon smoke probe suite for In Absentia.
// Triggered automatically when compiled with -DIA_SMOKE_TEST (via tools/run_smoke.py).

var/global/ia_smoke_failed = FALSE
var/global/ia_smoke_checks = 0

/proc/ia_smoke_check(condition, message)
	ia_smoke_checks++
	if (!condition && !ia_smoke_failed)
		ia_smoke_failed = TRUE
		text2file("FAIL: [message]\n", "ia_smoke_result.txt")
		core_hooks().log_core("IA_SMOKE FAIL: [message]")

#ifdef IA_SMOKE_TEST
/world/Error(exception/e, datum/e_src)
	ia_smoke_check(FALSE, "runtime [e] at [e.file]:[e.line]")
#endif

/proc/ia_run_smoke_suite()
	var/datum/ia_gamedata/GD = ia_gamedata()
	var/datum/ia_zone/Z = ia_zone_get("ironhaven")
	var/datum/subsystem/ia_contracts/SS = ia_contracts_ss()

	// 1. Boot, ruleset, and gamedata verification
	ia_smoke_check(GD.loaded, "gamedata loaded cleanly from data/gamedata/*.json")
	ia_smoke_check(length(GD.materials) == 16, "materials.json has 16 materials")
	ia_smoke_check(length(GD.recipes) == 7, "recipes.json has 7 recipes")
	ia_smoke_check(length(GD.research_materials) == 8, "research_materials.json has 8 entries")
	ia_smoke_check(length(GD.buildings) == 7, "buildings.json has 7 buildings")
	ia_smoke_check(length(GD.species) == 4, "species.json has 4 species")
	ia_smoke_check(round_rules().current && round_rules().current.id == "in_absentia_persistent", "persistent ruleset active")
	ia_smoke_check(istype(Z) && istype(Z.get_chalice(), /obj/structure/ia_chalice), "Ironhaven Core zone & Chalice initialized")

	// 2. Three-layer character model, encumbrance, mounts, and Discord/BYOND identity resolution
	var/mob/living/ia_citizen/orc_smith = new(locate(7, 12, 1), "char_orc_1", "acc_orc", IA_SPECIES_ORC)
	orc_smith.name = "Grom Forgehand"
	orc_smith.discord_id = "123456789012345678"
	orc_smith.skillpoints_invested = 5
	ia_smoke_check(orc_smith.effective_stat(IA_STAT_STR) == 12, "Orc STR modifier 1.2x applied (10 -> 12)")
	ia_smoke_check(orc_smith.effective_stat(IA_STAT_INT) == 8, "Orc INT modifier 0.8x applied (10 -> 8)")
	ia_smoke_check(orc_smith.get_expertise("smithing") == 0, "Expertise starts at 0.0")
	ia_smoke_check(orc_smith.carry_capacity() == 207, "Orc carry capacity = 12 * 15 * 1.15 = 207")
	ia_smoke_check(orc_smith.resolved_account_key() == "d:123456789012345678", "Discord-only d:<snowflake> identity resolves cleanly")
	discord_link().set_links(list("gromplayer" = "123456789012345678"))
	ia_smoke_check(orc_smith.resolved_account_key() == "gromplayer", "Linked Discord snowflake resolves to BYOND ckey")

	var/mob/living/ia_citizen/mount_kin = new(locate(10, 10, 1), "char_strider_1", "acc_strider", IA_SPECIES_STRIDER)
	ia_smoke_check(mount_kin.can_be_mounted() && mount_kin.rider_weight_for(orc_smith) == 35, "Mount-adapted species halves rider weight (70 * 0.5 = 35)")

	// Grant starter smithing variant to two smiths for contention test
	orc_smith.grant_knowledge("iron_sword:tempered", IA_KNOWLEDGE_STARTER, TRUE)
	var/mob/living/ia_citizen/rival_smith = new(locate(7, 12, 1), "char_human_2", "acc_human", IA_SPECIES_HUMAN)
	rival_smith.name = "Alden Smith"
	rival_smith.grant_knowledge("iron_sword:tempered", IA_KNOWLEDGE_STARTER, TRUE)
	ia_smoke_check(tech_levels().knows("account:acc_orc", "iron_sword:tempered"), "Account tech_levels scope synced")

	// 3. Atomic reservation contention: 2 claims on 1 Basic Forge anvil -> 1 succeeds, 1 fails with WORKSTATION_OCCUPIED
	var/datum/ia_contract/c1 = new("ctr_anvil_1")
	c1.configure_from_spec(orc_smith, list(
		"type" = IA_CONTRACT_CRAFT,
		"knowledge_variant" = "iron_sword:tempered",
		"location" = list("building_id" = "ironhaven_basic_forge", "workstation_id" = "anvil_basic_01"),
	))
	var/list/r1 = c1.validate_and_reserve()
	ia_smoke_check(r1["ok"] && c1.status == IA_STATUS_ACTIVE, "First anvil contract validates & reserves atomically")
	var/obj/item/first_res_item = length(c1.reserved_item_refs) ? c1.reserved_item_refs[1].resolve() : null
	ia_smoke_check(istype(first_res_item) && !first_res_item.can_pickup(rival_smith), "Reserved physical item blocks pickup")

	var/datum/ia_contract/c2 = new("ctr_anvil_2")
	c2.configure_from_spec(rival_smith, list(
		"type" = IA_CONTRACT_CRAFT,
		"knowledge_variant" = "iron_sword:tempered",
		"location" = list("building_id" = "ironhaven_basic_forge", "workstation_id" = "anvil_basic_01"),
	))
	var/list/r2 = c2.validate_and_reserve()
	ia_smoke_check(!r2["ok"] && r2["code"] == "WORKSTATION_OCCUPIED", "Second concurrent claim on same anvil fails with WORKSTATION_OCCUPIED")
	qdel(c2)

	// 4. Stamina drain -> STAMINA_DEPLETED pause -> rest -> regen -> auto-resume -> completion -> quality + WU + passive drops
	c1.deterministic_no_fail = TRUE
	orc_smith.current_stamina = 1
	SS.step_simulation(5)
	ia_smoke_check(c1.status == IA_STATUS_PAUSED && c1.pause_reason == IA_PAUSE_STAMINA, "Contract auto-pauses with STAMINA_DEPLETED when contributor runs dry")
	ia_smoke_check(orc_smith.resting && orc_smith.icon_state == "resting", "In-absentia worker enters resting state while SPENT")

	// Fast-forward lazily until contract auto-resumes and completes!
	SS.catch_up_elapsed(600, 5)
	ia_smoke_check(c1.status == IA_STATUS_COMPLETED, "Contract auto-resumed on stamina recovery and completed via catch_up_elapsed")
	ia_smoke_check(c1.output_quality != null, "Completed craft rolled quality tier ([c1.output_quality])")
	ia_smoke_check(orc_smith.wu_earned_total > 0 && Z.civic_treasury_wu > 0, "WU minted and split with civic treasury")
	ia_smoke_check(length(ia_event_bridge().events_of_type("wu.mint")) >= 1, "Signed wu.mint event emitted")
	var/list/forced_passive = ia_roll_passive_research_drops(c1, orc_smith, c1.get_stockpile(), TRUE)
	ia_smoke_check(length(forced_passive) >= 1, "Passive research drop roll spawns physical research material")

	// 5. Cancellation with progress-scaled material recovery
	var/datum/ia_contract/c_cancel = new("ctr_cancel_1")
	c_cancel.configure_from_spec(rival_smith, list(
		"type" = IA_CONTRACT_CRAFT,
		"knowledge_variant" = "iron_sword:tempered",
		"location" = list("building_id" = "ironhaven_basic_forge", "workstation_id" = "anvil_basic_01"),
	))
	var/list/rc_start = c_cancel.validate_and_reserve()
	ia_smoke_check(rc_start["ok"], "Cancel-test contract reserved cleanly on freed anvil")
	SS.step_simulation(10)
	var/list/rc_done = c_cancel.cancel(rival_smith.ia_char_id)
	ia_smoke_check(rc_done["ok"] && c_cancel.status == IA_STATUS_CANCELLED, "Cancellation succeeds and frees anvil")

	// 6. Chalice ward refill & Miasma breach auto-pause + repair auto-resume
	var/obj/structure/ia_chalice/Ch = Z.get_chalice()
	Ch.drain_charge(40)
	var/before_charge = Ch.mana_charge
	var/datum/ia_contract/c_chalice = new("ctr_chalice_1")
	c_chalice.configure_from_spec(rival_smith, list(
		"type" = IA_CONTRACT_CHANNEL_CHALICE,
		"knowledge_variant" = "chalice_refill:channel",
		"contribution_mode" = IA_CONTRIB_OPEN,
	))
	var/list/rch = c_chalice.validate_and_reserve()
	ia_smoke_check(rch["ok"], "Open CHANNEL_CHALICE contract started")
	var/list/rjoin = c_chalice.add_contributor(orc_smith)
	ia_smoke_check(rjoin["ok"], "Second citizen joined OPEN Chalice contract cooperatively")
	SS.catch_up_elapsed(120, 5)
	ia_smoke_check(c_chalice.status == IA_STATUS_COMPLETED && Ch.mana_charge > before_charge, "Chalice contract refilled ward charge ([before_charge] -> [Ch.mana_charge])")
	var/turf/chalice_turf = turf_of(Ch)
	ia_smoke_check(env_rad_local_rate_at(chalice_turf, 0) > 0, "Chalice env_rad_source emits live ward aura")

	// Miasma breach auto-pauses an active forge contract and auto-resumes on repair
	var/datum/ia_building/forge_b = Z.get_building("ironhaven_basic_forge")
	var/datum/ia_contract/c_miasma = new("ctr_miasma_1")
	c_miasma.configure_from_spec(rival_smith, list(
		"type" = IA_CONTRACT_CRAFT,
		"knowledge_variant" = "iron_sword:tempered",
		"location" = list("building_id" = "ironhaven_basic_forge", "workstation_id" = "anvil_basic_01"),
	))
	ia_smoke_check(c_miasma.validate_and_reserve()["ok"], "Forge contract active prior to Miasma breach")
	forge_b.set_breached(TRUE)
	SS.step_simulation(2)
	ia_smoke_check(c_miasma.status == IA_STATUS_PAUSED && c_miasma.pause_reason == IA_PAUSE_INFRASTRUCTURE, "Miasma breach auto-paused forge contract with INFRASTRUCTURE_UNAVAILABLE")
	forge_b.set_breached(FALSE)
	SS.step_simulation(2)
	ia_smoke_check(c_miasma.status == IA_STATUS_ACTIVE, "Forge contract auto-resumed after Miasma breach repaired")
	c_miasma.cancel(rival_smith.ia_char_id)

	// 7. Mana Infusion over-infusion rupture releases stored mana into zone pool
	var/obj/item/ia_material/test_ingot = new(locate(12, 12, 1), "iron_ingot", 1)
	var/datum/component/mana_infused/MI = test_ingot.AddComponent(/datum/component/mana_infused, 20)
	Z.mana_level = 50
	var/list/inf1 = MI.infuse(15, "ironhaven")
	ia_smoke_check(inf1["ok"] && !inf1["ruptured"], "Safe mana infusion succeeds under capacity")
	var/list/inf2 = MI.infuse(10, "ironhaven")
	ia_smoke_check(!inf2["ok"] && inf2["ruptured"] && Z.mana_level > 50, "Over-infusion ruptures item and releases mana back to zone pool")

	// 8. Research Engine: Experimental trial + Knowledge Completion updating char:<id> and account:<id>
	var/mob/living/ia_citizen/scholar = new(locate(17, 12, 1), "char_scholar_1", "acc_scholar", IA_SPECIES_HUMAN)
	scholar.name = "Lyra Scholar"
	scholar.add_expertise("smithing", 15)
	var/datum/ia_contract/c_exp = new("ctr_exp_1")
	c_exp.configure_from_spec(scholar, list(
		"type" = IA_CONTRACT_EXPERIMENTAL_RESEARCH,
		"target_knowledge" = "iron_sword:folded",
	))
	ia_smoke_check(c_exp.validate_and_reserve()["ok"], "Experimental research contract started at Analysis Bench")
	var/list/trial_res = ia_execute_experimental_trial(c_exp, scholar, list(
		"temperature" = "white_hot",
		"technique" = "fold_weld",
		"quench_medium" = "oil",
		"flux_ratio" = "balanced",
	), TRUE)
	ia_smoke_check(trial_res["ok"] && trial_res["match_tier"] == "close_match" && length(trial_res["drops"]) >= 1, "Experimental trial close_match yielded observation & physical drops")
	ia_smoke_check(length(scholar.research_journal) == 1, "Experimental trial recorded in character research_journal")
	c_exp.cancel(scholar.ia_char_id)

	// Deposit exact required research materials for iron_sword:folded and run Knowledge Completion
	var/obj/structure/ia_stockpile/main_s = Z.get_main_stockpile()
	main_s.deposit_research_material("material_research:iron_metallurgy", 5)
	main_s.deposit_research_material("technique_research:fold_forging", 4)
	main_s.deposit_research_material("technique_research:edge_geometry", 3)
	main_s.deposit_research_material("technique_research:hilting", 1)
	main_s.deposit_research_material("technique_research:quenching", 2)
	var/datum/ia_contract/c_kc = new("ctr_kc_1")
	c_kc.configure_from_spec(scholar, list(
		"type" = IA_CONTRACT_KNOWLEDGE_COMPLETION,
		"target_knowledge" = "iron_sword:folded",
	))
	ia_smoke_check(c_kc.validate_and_reserve()["ok"], "Knowledge Completion contract reserved all physical research materials")
	SS.catch_up_elapsed(200, 5)
	ia_smoke_check(c_kc.status == IA_STATUS_COMPLETED, "Knowledge Completion contract completed")
	ia_smoke_check(scholar.knows("iron_sword:folded") && tech_levels().knows("account:acc_scholar", "iron_sword:folded"), "Knowledge Completion unlocked iron_sword:folded on BOTH char:<id> and account:<id>")

	// 9. agent_api swift=1 round-trip (ia_contract_create, ia_contract_get, ia_governance_apply, ia_character_retire) + MFD reading
	var/tok = "0123456789abcdef0123456789abcdef"
	agent_api().configure("agent gateway [tok] observe,ia_write,ia_admin")
	var/raw_create = agent_api().handle(list(
		"agent" = "gateway",
		"token" = tok,
		"action" = "ia_contract_create",
		"swift" = "1",
		"request_id" = "req_smoke_1",
		"args" = json_encode(list(
			"contract_id" = "ctr_agent_1",
			"character_id" = scholar.ia_char_id,
			"type" = IA_CONTRACT_CRAFT,
			"knowledge_variant" = "iron_ingot:smelt",
			"contribution_mode" = IA_CONTRIB_OPEN,
		)),
	), "127.0.0.1:45000")
	ia_smoke_check(length(raw_create) >= 4200, "agent_api swift=1 padded short reply to >= 4200 bytes")
	var/list/dec_create = json_decode(raw_create)
	ia_smoke_check(islist(dec_create) && dec_create["ok"] && dec_create["result"]["contract_id"] == "ctr_agent_1" && dec_create["result"]["id"] == "ctr_agent_1" && dec_create["result"]["owner_id"] == scholar.ia_char_id, "agent_api ia_contract_create round-trip succeeded with canonical id/owner_id keys")
	ia_smoke_check(length(dec_create["result"]["contributors"]) == 1 && dec_create["result"]["contributors"][1]["character_id"] == scholar.ia_char_id, "contract snapshot contributor rows include character_id")

	var/list/dec_gov = json_decode(agent_api().handle(list(
		"agent" = "gateway",
		"token" = tok,
		"action" = "ia_governance_apply",
		"args" = json_encode(list(
			"zone_id" = "ironhaven",
			"policy_type" = "set_tax_rate",
			"payload" = list("tax_rate" = 0.12),
		)),
	), "127.0.0.1:45000"))
	ia_smoke_check(islist(dec_gov) && dec_gov["ok"] && Z.tax_rate == 0.12, "agent_api ia_governance_apply handles set_tax_rate alias")

	var/list/mfd_snap = scholar.mfd_reading("CONTRACTS", scholar, null)
	ia_smoke_check(islist(mfd_snap) && length(mfd_snap["contracts"]) >= 1, "MFD CONTRACTS page returned active contracts")

	var/list/dec_retire = json_decode(agent_api().handle(list(
		"agent" = "gateway",
		"token" = tok,
		"action" = "ia_character_retire",
		"args" = json_encode(list(
			"character_id" = orc_smith.ia_char_id,
			"reason" = "smoke_retirement",
		)),
	), "127.0.0.1:45000"))
	ia_smoke_check(islist(dec_retire) && dec_retire["ok"] && !orc_smith.alive && dec_retire["result"]["skillpoints_refunded"] == 5, "agent_api ia_character_retire emitted legacy receipt & refunded skillpoints")

	if (!ia_smoke_failed)
		text2file("PASS ([ia_smoke_checks] checks)\n", "ia_smoke_result.txt")
	del(world)
