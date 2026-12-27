// Ironhaven Core world setup, playable map bootstrap, and /world lifecycle hooks.

/world
	name = "In Absentia — Ironhaven Core"
	maxx = 24
	maxy = 24
	maxz = 1
	turf = /turf/open/floor/stone
	mob = /mob/living/ia_citizen
	fps = 20

/world/New()
	core_hook_type = /datum/core_hooks/in_absentia
	agent_api_type = /datum/agent_api/in_absentia
	mfd_frame_type = /datum/mfd_frame/in_absentia
	region_travel_type = /datum/region_travel/in_absentia
	discord_voice_type = /datum/discord_voice/in_absentia
	discord_tickets_type = /datum/discord_tickets/in_absentia
	host_lifecycle_type = /datum/host_lifecycle/in_absentia
	..()
	ia_gamedata()
	round_rules().choose("in_absentia_persistent")
	round_rules().start(0, TRUE)
	ia_setup_ironhaven_core()
	if (!agent_api().load_config_file("config/agent-control.txt"))
		if (!agent_api().load_config_file("config/agent_api.txt"))
			var/env_cfg = world.GetConfig("env", "IA_AGENT_API_CONFIG")
			if (istext(env_cfg) && length(env_cfg))
				agent_api().configure(env_cfg)
	var/ev_url = world.GetConfig("env", "IA_GATEWAY_EVENTS_URL")
	var/ev_tok = world.GetConfig("env", "IA_GATEWAY_WEBHOOK_TOKEN")
	if (istext(ev_url) && length(ev_url) && istext(ev_tok) && length(ev_tok))
		ia_event_bridge().configure(ev_url, ev_tok)
	scheduler().start()
#ifdef IA_SMOKE_TEST
	spawn(2)
		try
			ia_run_smoke_suite()
		catch (var/exception/E)
			ia_smoke_check(FALSE, "uncaught exception [E] at [E.file]:[E.line]")
		del(world)
#endif

/world/Topic(T, addr)
	return world_topic_router().route(T, addr)

/// Builds the playable Ironhaven Core map:
/// - Outer perimeter: Miasma wastes & Frontier border
/// - Fortified Wall perimeter
/// - Town Hall (multi-storey 0..1) with Town Hall Chalice, Civic Ledger, and Main Stockpile
/// - Basic Forge with Iron Anvil, Bloomery Smelter, Grinding Wheel, Tempering Oven, and Forge Stockpile
/// - Advanced Forge with Master Anvil and Quench Tank
/// - Analysis Bench workshop
/// - Guild Sanctum with Reincarnation Altar and Artificing Table
/// - Housing Cottage with Citizen Rest Bunk
/proc/ia_setup_ironhaven_core()
	if (ia_zone_get("ironhaven"))
		return ia_zone_get("ironhaven")

	var/datum/ia_zone/Z = new /datum/ia_zone("ironhaven", "Ironhaven Core")

	// Paint exterior Miasma wastes (outer ring 1..2 and 23..24), frontier (3 and 22), and walls (4 and 21).
	for (var/x in 1 to world.maxx)
		for (var/y in 1 to world.maxy)
			var/turf/T = locate(x, y, 1)
			if (!T)
				continue
			if (x <= 2 || y <= 2 || x >= world.maxx - 1 || y >= world.maxy - 1)
				new /turf/open/miasma(T)
			else if (x == 3 || y == 3 || x == world.maxx - 2 || y == world.maxy - 2)
				new /turf/open/frontier(T)
			else if ((x == 4 || y == 4 || x == world.maxx - 3 || y == world.maxy - 3) && !(x == 12 && y == 4))
				new /turf/closed/wall/stone(T)
			else
				var/turf/open/floor/stone/F = new /turf/open/floor/stone(T)
				F.ia_zone_id = "ironhaven"
				// Multi-storey Town Hall footprint (center 10..14, 10..14 has ground storey 0 + Council Chamber storey 1).
				if (x >= 10 && x <= 14 && y >= 10 && y <= 14)
					F.ia_min_storey = 0
					F.ia_max_storey = 1

	// 1. Town Hall (center: 12, 12)
	var/datum/ia_building/town_hall = new /datum/ia_building("ironhaven_town_hall", "town_hall", "ironhaven")
	var/obj/structure/ia_chalice/chalice = new(locate(12, 12, 1), "ironhaven_chalice", town_hall.id, "ironhaven")
	var/obj/structure/ia_workstation/civic_ledger/ledger = new(locate(13, 12, 1), "ironhaven_civic_ledger", "civic_ledger", town_hall.id, "ironhaven")
	ledger.ia_storey = 1 // Upper Council Chamber storey
	var/obj/structure/ia_stockpile/main_stock = new(locate(11, 12, 1), "ironhaven_main_stockpile", "ironhaven", town_hall.id)
	town_hall.add_workstation(chalice)
	town_hall.add_workstation(ledger)
	town_hall.set_stockpile(main_stock)
	Z.register_building(town_hall)
	Z.set_chalice(chalice)
	Z.set_main_stockpile(main_stock)

	// 2. Basic Forge (west: 7, 12)
	var/datum/ia_building/basic_forge = new /datum/ia_building("ironhaven_basic_forge", "basic_forge", "ironhaven")
	var/obj/structure/ia_workstation/anvil/basic_anvil = new(locate(7, 12, 1), "anvil_basic_01", "anvil", basic_forge.id, "ironhaven")
	var/obj/structure/ia_workstation/smelter/basic_smelter = new(locate(7, 13, 1), "smelter_basic_01", "smelter", basic_forge.id, "ironhaven")
	var/obj/structure/ia_workstation/grinding_wheel/basic_wheel = new(locate(8, 12, 1), "wheel_basic_01", "grinding_wheel", basic_forge.id, "ironhaven")
	var/obj/structure/ia_workstation/tempering_oven/basic_oven = new(locate(8, 13, 1), "oven_basic_01", "tempering_oven", basic_forge.id, "ironhaven")
	var/obj/structure/ia_stockpile/forge_stock = new(locate(7, 11, 1), "forge_stockpile_01", "ironhaven", basic_forge.id)
	basic_forge.add_workstation(basic_anvil)
	basic_forge.add_workstation(basic_smelter)
	basic_forge.add_workstation(basic_wheel)
	basic_forge.add_workstation(basic_oven)
	basic_forge.set_stockpile(forge_stock)
	Z.register_building(basic_forge)

	// 3. Advanced Forge (southwest: 7, 8)
	var/datum/ia_building/adv_forge = new /datum/ia_building("ironhaven_advanced_forge", "advanced_forge", "ironhaven")
	var/obj/structure/ia_workstation/anvil/master_anvil = new(locate(7, 8, 1), "anvil_master_01", "anvil", adv_forge.id, "ironhaven")
	var/obj/structure/ia_workstation/quench_tank/master_quench = new(locate(8, 8, 1), "quench_master_01", "quench_tank", adv_forge.id, "ironhaven")
	adv_forge.add_workstation(master_anvil)
	adv_forge.add_workstation(master_quench)
	adv_forge.set_stockpile(forge_stock)
	Z.register_building(adv_forge)

	// 4. Analysis Bench (east: 17, 12)
	var/datum/ia_building/analysis = new /datum/ia_building("ironhaven_analysis_bench", "analysis_bench", "ironhaven")
	var/obj/structure/ia_workstation/analysis_bench/bench = new(locate(17, 12, 1), "analysis_bench_01", "analysis_bench", analysis.id, "ironhaven")
	analysis.add_workstation(bench)
	analysis.set_stockpile(main_stock)
	Z.register_building(analysis)

	// 5. Guild Sanctum (north: 12, 17)
	var/datum/ia_building/sanctum = new /datum/ia_building("ironhaven_guild_sanctum", "guild_sanctum", "ironhaven")
	var/obj/structure/ia_workstation/reincarnation_altar/altar = new(locate(12, 17, 1), "reincarnation_altar_01", "reincarnation_altar", sanctum.id, "ironhaven")
	var/obj/structure/ia_workstation/artificing_table/artificer = new(locate(13, 17, 1), "artificing_table_01", "artificing_table", sanctum.id, "ironhaven")
	sanctum.add_workstation(altar)
	sanctum.add_workstation(artificer)
	sanctum.set_stockpile(main_stock)
	Z.register_building(sanctum)

	// 6. Housing Cottage (south: 12, 7)
	var/datum/ia_building/housing = new /datum/ia_building("ironhaven_housing_cottage", "housing_cottage", "ironhaven")
	var/obj/structure/ia_workstation/rest_bunk/bunk = new(locate(12, 7, 1), "rest_bunk_01", "rest_bunk", housing.id, "ironhaven")
	housing.add_workstation(bunk)
	Z.register_building(housing)

	// 7. Fortified Wall Segment (north gate defense: 12, 20)
	var/datum/ia_building/wall_seg = new /datum/ia_building("ironhaven_north_wall", "wall_segment", "ironhaven")
	wall_seg.set_stockpile(main_stock)
	Z.register_building(wall_seg)

	// 8. Multi-storey Town Hall levels (-1 Vault Cellar, 0 Atrium, +1 Council Hall) & Supply Wagon
	ia_setup_storey_levels(Z)
	new /obj/vehicle/ia_wagon(locate(11, 10, 1), "ironhaven_wagon_01")

	// Seed starter materials into stockpiles so Ironhaven Core is immediately playable.
	forge_stock.deposit_material("iron_ingot", 40)
	forge_stock.deposit_material("iron_ore", 30)
	forge_stock.deposit_material("mithril_ingot", 10)
	forge_stock.deposit_material("coal", 40)
	forge_stock.deposit_material("flux", 15)
	forge_stock.deposit_material("refined_flux", 10)
	forge_stock.deposit_material("leather_strip", 20)
	forge_stock.deposit_material("wood_handle", 15)
	forge_stock.deposit_material("oil", 15)
	forge_stock.deposit_material("oak", 20)
	forge_stock.deposit_material("ash", 15)

	main_stock.deposit_material("iron_ingot", 25)
	main_stock.deposit_material("coal", 25)
	main_stock.deposit_material("flux", 10)
	main_stock.deposit_material("mana_crystal", 20)
	main_stock.deposit_material("stone_block", 30)
	main_stock.deposit_material("copper", 25)
	main_stock.deposit_material("oak", 20)
	main_stock.deposit_material("mithril_ore", 5)
	main_stock.deposit_material("refined_flux", 10)
	main_stock.deposit_material("grain", 15)
	main_stock.deposit_material("wild_herbs", 15)
	main_stock.deposit_material("arcane_essence", 10)

	return Z
