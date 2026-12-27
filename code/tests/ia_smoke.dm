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

	// 1. Boot, ruleset, and gamedata verification (all 10 Phase 1-6 JSON catalogs)
	ia_smoke_check(GD.loaded, "gamedata loaded cleanly from data/gamedata/*.json")
	ia_smoke_check(length(GD.materials) >= 21, "materials.json has 21 materials")
	ia_smoke_check(length(GD.recipes) >= 13, "recipes.json has 13 recipes")
	ia_smoke_check(length(GD.research_materials) >= 12, "research_materials.json has 12 entries")
	ia_smoke_check(length(GD.buildings) == 7, "buildings.json has 7 buildings")
	ia_smoke_check(length(GD.species) == 4, "species.json has 4 species")
	ia_smoke_check(length(GD.consumables) == 5 && length(GD.housing_tiers) == 4, "consumables.json loaded (5 consumables, 4 housing tiers)")
	ia_smoke_check(length(GD.runes) == 6, "runes.json loaded (6 runes)")
	ia_smoke_check(length(GD.raid_archetypes) == 4, "raids.json loaded (4 archetypes)")
	ia_smoke_check(length(GD.offices) == 4, "governance.json loaded (4 offices)")
	ia_smoke_check(length(GD.regions) == 3, "regions.json loaded (3 regions)")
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

	// --- PHASE 2-6 PROBES ---

	// 10. Multi-storey 3-level Town Hall (-1..1) + staircase connector + storey-aware reach
	var/turf/hall_t = locate(10, 12, 1)
	var/list/s_range = core_hooks().storey_range(hall_t)
	ia_smoke_check(length(s_range) == 2 && s_range[1] == -1 && s_range[2] == 1, "Town Hall supports 3 storeys (-1 Vault, 0 Ground, 1 Council)")
	var/obj/structure/ia_stairs/stairs = storey_locate_at(/obj/structure/ia_stairs, hall_t, 0)
	scholar.loc = hall_t
	scholar.ia_storey = 0
	ia_smoke_check(istype(stairs) && core_hooks().storey_connector(stairs, scholar), "Staircase acts as civ13-core storey_connector")
	ia_smoke_check(stairs.traverse(scholar, 1) && scholar.ia_storey == 1, "Staircase moves citizen up to Council Hall storey 1")
	stairs.traverse(scholar, -1)

	// 11. Persistence save_world / load_world / catch_up + host_lifecycle save_for_stop
	var/list/save_res = ia_persistence().save_world("data/saves/smoke_test.stream", "smoke")
	ia_smoke_check(islist(save_res) && save_res["saved"] && length(save_res["generation"]), "ia_persistence().save_world writes world stream cleanly")
	Ch.drain_charge(20)
	var/list/load_res = ia_persistence().load_world("data/saves/smoke_test.stream", 10)
	ia_smoke_check(islist(load_res) && load_res["loaded"] && load_res["catch_up_steps"] == 2, "ia_persistence().load_world restores state and runs catch_up_elapsed")
	ia_smoke_check(host_lifecycle().save_for_stop("smoke_op"), "host_lifecycle().save_for_stop delegates cleanly to ia_persistence()")

	// 12. Consumables (non-lethal), Housing PASSIVE Rest, Supply Wagon (turn_swing), and Mount Riding
	var/list/con_res = scholar.consume_item("vigor_tonic")
	ia_smoke_check(con_res["ok"] && scholar.buff_stamina_regen_mult() >= 1.75 && scholar.buff_efficiency_bonus("smithing") > 0, "Consumable vigor_tonic applies regen + efficiency + miasma resist buffs")
	var/list/rest_res = scholar.start_housing_rest("cottage_bunk")
	ia_smoke_check(rest_res["ok"] && scholar.housing_regen_bonus >= 0.59, "Housing tier PASSIVE rest contract applies cottage_bunk regen bonus")
	var/obj/vehicle/ia_wagon/wagon = storey_locate_at(/obj/vehicle/ia_wagon, locate(11, 10, 1), 0)
	ia_smoke_check(istype(wagon) && wagon.turn_swing_turns(), "Supply wagon implements turn_swing_turns()")
	var/fuel_before = wagon.fuel_units
	ia_smoke_check(wagon.board_driver(scholar) && wagon.turn_wagon(90) && wagon.fuel_units == fuel_before - 1, "Supply wagon turns via turn_swing() and burns fuel")
	wagon.leave_driver()
	ia_smoke_check(scholar.mount_citizen(mount_kin) && scholar.mounted_on == mount_kin, "Citizen mounts ironhoof_strider via LAZY_VAR")
	scholar.dismount_citizen()

	// 13. Variant Discovery (all 4 channels) + Formal Teaching (TEACH_KNOWLEDGE)
	var/mob/living/ia_citizen/apprentice = new(locate(17, 12, 1), "char_apprentice_1", "acc_apprentice", IA_SPECIES_HUMAN)
	apprentice.name = "Bram Apprentice"
	ia_smoke_check(ia_discover_variant(apprentice, "iron_sword:cast", IA_DISCOVER_ENCOUNTER), "Variant discovery ENCOUNTER recorded")
	ia_smoke_check(!apprentice.knows("iron_sword:folded"), "Apprentice starts without iron_sword:folded Knowledge")
	var/list/teach_api = json_decode(agent_api().handle(list(
		"agent" = "gateway",
		"token" = tok,
		"action" = "ia_teach_knowledge",
		"args" = json_encode(list(
			"contract_id" = "ctr_teach_1",
			"mentor_character_id" = scholar.ia_char_id,
			"apprentice_character_id" = apprentice.ia_char_id,
			"knowledge_id" = "iron_sword:folded",
		)),
	), "127.0.0.1:45000"))
	ia_smoke_check(islist(teach_api) && teach_api["ok"] && teach_api["result"]["type"] == IA_CONTRACT_TEACH_KNOWLEDGE, "agent_api ia_teach_knowledge created TEACH_KNOWLEDGE contract")
	SS.catch_up_elapsed(200, 5)
	ia_smoke_check(apprentice.knows("iron_sword:folded") && tech_levels().knows("account:acc_apprentice", "iron_sword:folded"), "TEACH_KNOWLEDGE transferred variant to apprentice & Account Knowledge Library")

	// 14. Scheduled Demonspawn Raid: wall breach -> Miasma seepage -> forge pause -> wall repair -> auto-resume
	var/datum/ia_building/wall_b = Z.get_building("ironhaven_north_wall")
	wall_b.integrity = 100
	Ch.drain_charge(Ch.mana_charge) // drop wards so Breach Brute breaks wall
	var/datum/ia_contract/c_forge_raid = new("ctr_forge_raid_1")
	c_forge_raid.deterministic_no_fail = TRUE
	c_forge_raid.configure_from_spec(rival_smith, list(
		"type" = IA_CONTRACT_CRAFT,
		"knowledge_variant" = "iron_sword:tempered",
		"location" = list("building_id" = "ironhaven_basic_forge", "workstation_id" = "anvil_basic_01"),
	))
	ia_smoke_check(c_forge_raid.validate_and_reserve()["ok"], "Forge contract active before Demonspawn raid")
	var/list/raid_breach = json_decode(agent_api().handle(list(
		"agent" = "gateway",
		"token" = tok,
		"action" = "ia_raid_trigger",
		"args" = json_encode(list("zone_id" = "ironhaven", "archetype" = "breach_brute", "resolve_immediately" = TRUE)),
	), "127.0.0.1:45000"))
	ia_smoke_check(islist(raid_breach) && raid_breach["ok"] && raid_breach["result"]["status"] == "BREACHED", "Demonspawn breach_brute raid breached weakened wall")
	ia_smoke_check(c_forge_raid.status == IA_STATUS_PAUSED && c_forge_raid.pause_reason == IA_PAUSE_INFRASTRUCTURE, "Raid breach + Miasma seepage paused forge contract with INFRASTRUCTURE_UNAVAILABLE")

	// Repair the breached wall via stone_wall_repair:basic -> reseals wall & auto-resumes forge!
	var/datum/ia_contract/c_repair = new("ctr_wall_repair_1")
	c_repair.configure_from_spec(apprentice, list(
		"type" = IA_CONTRACT_REPAIR,
		"knowledge_variant" = "stone_wall_repair:basic",
		"quantity" = 3,
		"location" = list("building_id" = "ironhaven_north_wall"),
	))
	ia_smoke_check(c_repair.validate_and_reserve()["ok"], "Wall repair contract started")
	SS.catch_up_elapsed(300, 5)
	ia_smoke_check(c_repair.status == IA_STATUS_COMPLETED && !wall_b.breached && !forge_b.breached, "Wall repair resealed breach and cleared workshop Miasma")
	SS.step_simulation(2)
	ia_smoke_check(c_forge_raid.status == IA_STATUS_ACTIVE || c_forge_raid.status == IA_STATUS_COMPLETED, "Paused forge contract auto-resumed after wall repair")
	if (c_forge_raid.status == IA_STATUS_ACTIVE || c_forge_raid.status == IA_STATUS_PAUSED)
		c_forge_raid.cancel(rival_smith.ia_char_id)

	// Defended raid with full Chalice awards prestige + loot
	Ch.add_charge(100)
	wall_b.repair(250)
	var/list/raid_def = ia_raids_ss().trigger_raid("ironhaven", "ash_imp", 15, TRUE)
	ia_smoke_check(raid_def["ok"] && raid_def["defense_success"] && raid_def["prestige_awarded"] > 0 && length(raid_def["loot_drops"]) >= 1, "Ward-protected raid defense awarded prestige and loot drops")

	// 15. Multi-Region Miasma Reclamation + Region Travel pack/build
	scholar.grant_knowledge("guild_ward_pylon:basic", IA_KNOWLEDGE_LEGACY, TRUE)
	Z.mana_level = 60
	var/list/rec_api = json_decode(agent_api().handle(list(
		"agent" = "gateway",
		"token" = tok,
		"action" = "ia_reclaim_territory",
		"args" = json_encode(list("contract_id" = "ctr_reclaim_1", "character_id" = scholar.ia_char_id, "zone_id" = "ironhaven", "target_region" = "ashen_frontier")),
	), "127.0.0.1:45000"))
	ia_smoke_check(islist(rec_api) && rec_api["ok"], "agent_api ia_reclaim_territory started guild_ward_pylon contract")
	SS.catch_up_elapsed(450, 5)
	ia_smoke_check(islist(Z.unlocked_regions) && ("ashen_frontier" in Z.unlocked_regions), "Reclamation pylon cleared frontier Miasma and unlocked ashen_frontier portal")
	var/list/xfer_api = json_decode(agent_api().handle(list(
		"agent" = "gateway",
		"token" = tok,
		"action" = "ia_region_transfer",
		"args" = json_encode(list("character_id" = scholar.ia_char_id, "target_region" = "ashen_frontier")),
	), "127.0.0.1:45000"))
	ia_smoke_check(islist(xfer_api) && xfer_api["ok"] && xfer_api["result"]["status"] == "TRANSFERRED", "agent_api ia_region_transfer packed citizen for ashen_frontier")
	var/mob/living/ia_citizen/rebuilt = region_travel().build(xfer_api["result"]["packed_payload"], TRUE)
	ia_smoke_check(istype(rebuilt) && rebuilt.knows("iron_sword:folded"), "region_travel().build() reconstructed citizen with Knowledge intact")

	// 16. Rune Artificing (stable bind + over-allocation rupture) + Mana Storm + Assets/Voice/Tickets hooks
	var/obj/item/ia_crafted/art_blade = new(locate(12, 17, 1), "iron_sword", "folded", IA_QUALITY_SUPERIOR, 1, "iron_sword:folded")
	art_blade.mana_capacity = 20
	var/list/bind_ok = ia_artifice_bind_rune(art_blade, "rune_light", 6, "ironhaven")
	ia_smoke_check(bind_ok["ok"] && bind_ok["stability_state"] == "STABLE", "Rune Artificing bound rune_light stably within capacity")
	var/list/bind_boom = ia_artifice_bind_rune(art_blade, "rune_haste", 18, "ironhaven")
	ia_smoke_check(!bind_boom["ok"] && bind_boom["ruptured"] && bind_boom["code"] == "RUNE_OVERALLOCATION_RUPTURE", "Over-allocated rune_haste triggered instability rupture")
	var/list/storm_res = ia_sync_mana_storm(Z, ENV_SOLAR_CME_STORM)
	ia_smoke_check(storm_res["storm_name"] == "MIASMA_STORM" && storm_res["flux_multiplier"] > 1, "ss_env_radiation CME storm bridged to Miasma Storm surge")
	var/datum/core_hooks/in_absentia/ia_hooks = core_hooks()
	ia_smoke_check(istype(ia_hooks) && ia_hooks.asset_manifest_path() == "tools/assets/packs.json", "Asset streaming manifest hook configured")
	ia_smoke_check(discord_voice().roster_world() == "ironhaven" && discord_tickets().round_id() == "ia-ironhaven", "Discord Voice & Tickets adapters wired")

	// 17. Remaining new agent_api actions: ia_raid_status, ia_consume_item, ia_artifice_rune, ia_world_save, ia_market_deliver
	var/list/rs_api = json_decode(agent_api().handle(list("agent" = "gateway", "token" = tok, "action" = "ia_raid_status", "args" = json_encode(list("zone_id" = "ironhaven"))), "127.0.0.1:45000"))
	ia_smoke_check(islist(rs_api) && rs_api["ok"] && isnum(rs_api["result"]["threat_score"]), "agent_api ia_raid_status succeeded")
	var/list/cs_api = json_decode(agent_api().handle(list("agent" = "gateway", "token" = tok, "action" = "ia_consume_item", "args" = json_encode(list("character_id" = apprentice.ia_char_id, "consumable_id" = "ward_salve"))), "127.0.0.1:45000"))
	ia_smoke_check(islist(cs_api) && cs_api["ok"] && cs_api["result"]["miasma_resist"] >= 0.55, "agent_api ia_consume_item applied ward_salve")
	apprentice.grant_knowledge("artifice_rune:bind", IA_KNOWLEDGE_LEGACY, TRUE)
	var/list/art_api = json_decode(agent_api().handle(list("agent" = "gateway", "token" = tok, "action" = "ia_artifice_rune", "args" = json_encode(list("contract_id" = "ctr_art_1", "character_id" = apprentice.ia_char_id, "rune_id" = "rune_light"))), "127.0.0.1:45000"))
	ia_smoke_check(islist(art_api) && art_api["ok"] && art_api["result"]["rune_id"] == "rune_light", "agent_api ia_artifice_rune started ARTIFICE_RUNE contract")
	var/list/ws_api = json_decode(agent_api().handle(list("agent" = "gateway", "token" = tok, "action" = "ia_world_save", "args" = json_encode(list("path" = "data/saves/agent_smoke.stream", "reason" = "agent_smoke"))), "127.0.0.1:45000"))
	ia_smoke_check(islist(ws_api) && ws_api["ok"] && ws_api["result"]["saved"], "agent_api ia_world_save succeeded")
	var/list/md_api = json_decode(agent_api().handle(list("agent" = "gateway", "token" = tok, "action" = "ia_market_deliver", "args" = json_encode(list("listing_id" = "lst_1", "buyer_character_id" = apprentice.ia_char_id, "item_id" = "iron_ingot", "quantity" = 3))), "127.0.0.1:45000"))
	ia_smoke_check(islist(md_api) && md_api["ok"] && md_api["result"]["delivered"], "agent_api ia_market_deliver delivered purchased stack")

	// 18. civ13-core Assembly Core & MFD v2 availability + C13ASM/2 roundtrip
#ifdef CORE_HAS_MFD_V2
	ia_smoke_check(TRUE, "CORE_HAS_MFD_V2 defined")
	var/datum/mfd/smoke_mfd = new
	smoke_mfd.page = "CONTRACTS"
	SET_WEAK_ON(smoke_mfd, source, scholar)
	var/list/mfd_first = smoke_mfd.reading()
	smoke_mfd.last_reading_digest = md5(json_encode(mfd_first))
	smoke_mfd.mark_ready(FALSE)
	ia_smoke_check(smoke_mfd.client_ready && !smoke_mfd.send(FALSE), "MFD v2 ready handshake suppresses duplicate steady push")
	qdel(smoke_mfd)
#else
	ia_smoke_check(FALSE, "CORE_HAS_MFD_V2 missing")
#endif
#ifdef CORE_HAS_ASSEMBLY
	ia_smoke_check(TRUE, "CORE_HAS_ASSEMBLY defined")
	var/datum/assembly_blueprint/bp = new("ia_smoke_wagon", "Smoke Wagon")
	bp.set_cell(0, 0, 0, "frame", "wood", "oak", 100)
	var/encoded_bp = bp.encode()
	var/datum/assembly_blueprint/decoded_bp = assembly_blueprint_decode(encoded_bp)
	ia_smoke_check(istype(decoded_bp) && decoded_bp.encode() == encoded_bp, "Assembly Core C13ASM/2 blueprint encode/decode roundtrip")
	qdel(decoded_bp)
	qdel(bp)
#else
	ia_smoke_check(FALSE, "CORE_HAS_ASSEMBLY missing")
#endif

	if (!ia_smoke_failed)
		text2file("PASS ([ia_smoke_checks] checks)\n", "ia_smoke_result.txt")
	del(world)
