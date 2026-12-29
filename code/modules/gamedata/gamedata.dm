// Shared JSON gamedata loader for all 10 data/gamedata/*.json catalogs.
// Zero eager global list initializers: everything is built lazily on first use.

var/global/datum/ia_gamedata/ia_gamedata_instance = null

/// Returns the shared gamedata registry, loading data/gamedata/*.json on first use.
/proc/ia_gamedata()
#ifdef SPACEMAN_DMM
	set SpacemanDMM_return_type = /datum/ia_gamedata
#endif
	if (!ia_gamedata_instance)
		ia_gamedata_instance = new /datum/ia_gamedata
		ia_gamedata_instance.load_all()
	return ia_gamedata_instance

/datum/ia_gamedata
	var/base_dir = "data/gamedata"
	var/loaded = FALSE
	// Phase 1 catalogs
	var/list/materials = null
	var/list/recipes = null
	var/list/parents = null
	var/list/quality_tiers = null
	var/list/quality_multipliers = null
	var/list/research_materials = null
	var/list/deconstruction_drop_tables = null
	var/list/passive_drop_relevance = null
	var/list/experimental_trial_spaces = null
	var/list/buildings = null
	var/list/species = null
	// Phase 2-6 catalogs
	var/list/consumables = null
	var/list/housing_tiers = null
	var/list/runes = null
	var/list/runewords = null
	var/list/instability_thresholds = null
	var/list/raid_scaling = null
	var/list/raid_archetypes = null
	var/list/raid_templates = null
	var/list/election_rules = null
	var/list/offices = null
	var/list/governance_policies = null
	var/list/regions = null
	var/list/procedural_frontier_rings = null
	// Wave A-D catalogs
	var/list/transmogrification_rituals = null
	var/list/ruins = null
	var/list/miasma_anomalies = null
	var/list/great_works = null

/datum/ia_gamedata/proc/read_json_file(filename)
	var/path = "[base_dir]/[filename]"
	if (!fexists(path))
		core_hooks().log_core("ia_gamedata: missing file [path]")
		return null
	var/raw = file2text(path)
	if (!istext(raw) || !length(raw))
		core_hooks().log_core("ia_gamedata: empty file [path]")
		return null
	var/list/decoded = null
	try
		decoded = json_decode(raw)
	catch (var/exception/E)
		core_hooks().log_core("ia_gamedata: failed to decode [path]: [E]")
		return null
	return islist(decoded) ? decoded : null

/datum/ia_gamedata/proc/load_all(custom_dir = null)
	if (istext(custom_dir) && length(custom_dir))
		base_dir = custom_dir
	materials = list()
	recipes = list()
	parents = list()
	quality_tiers = list(
		IA_QUALITY_CRUDE,
		IA_QUALITY_COMMON,
		IA_QUALITY_FINE,
		IA_QUALITY_SUPERIOR,
		IA_QUALITY_EXCEPTIONAL,
		IA_QUALITY_MASTERWORK,
	)
	quality_multipliers = list(
		IA_QUALITY_CRUDE = 0.5,
		IA_QUALITY_COMMON = 0.75,
		IA_QUALITY_FINE = 1.0,
		IA_QUALITY_SUPERIOR = 1.35,
		IA_QUALITY_EXCEPTIONAL = 1.7,
		IA_QUALITY_MASTERWORK = 2.0,
	)
	research_materials = list()
	deconstruction_drop_tables = list()
	passive_drop_relevance = list()
	experimental_trial_spaces = list()
	buildings = list()
	species = list()
	consumables = list()
	housing_tiers = list()
	runes = list()
	runewords = list()
	instability_thresholds = list()
	raid_scaling = list()
	raid_archetypes = list()
	raid_templates = list()
	election_rules = list()
	offices = list()
	governance_policies = list()
	regions = list()
	procedural_frontier_rings = list()
	transmogrification_rituals = list()
	ruins = list()
	miasma_anomalies = list()
	great_works = list()

	var/list/mat_doc = read_json_file("materials.json")
	if (islist(mat_doc) && islist(mat_doc["materials"]))
		materials = mat_doc["materials"]

	var/list/rec_doc = read_json_file("recipes.json")
	if (islist(rec_doc))
		if (islist(rec_doc["quality_tiers"]) && length(rec_doc["quality_tiers"]))
			quality_tiers = rec_doc["quality_tiers"]
		if (islist(rec_doc["parents"]))
			parents = rec_doc["parents"]
		if (islist(rec_doc["recipes"]))
			recipes = rec_doc["recipes"]

	var/list/res_doc = read_json_file("research_materials.json")
	if (islist(res_doc))
		if (islist(res_doc["quality_multipliers"]))
			quality_multipliers = res_doc["quality_multipliers"]
		if (islist(res_doc["research_materials"]))
			research_materials = res_doc["research_materials"]
		if (islist(res_doc["deconstruction_drop_tables"]))
			deconstruction_drop_tables = res_doc["deconstruction_drop_tables"]
		if (islist(res_doc["passive_drop_relevance"]))
			passive_drop_relevance = res_doc["passive_drop_relevance"]
		if (islist(res_doc["experimental_trial_spaces"]))
			experimental_trial_spaces = res_doc["experimental_trial_spaces"]

	var/list/bld_doc = read_json_file("buildings.json")
	if (islist(bld_doc) && islist(bld_doc["buildings"]))
		buildings = bld_doc["buildings"]

	var/list/sp_doc = read_json_file("species.json")
	if (islist(sp_doc))
		if (islist(sp_doc["species"]))
			species = sp_doc["species"]
		if (islist(sp_doc["transmogrification_rituals"]))
			transmogrification_rituals = sp_doc["transmogrification_rituals"]

	var/list/con_doc = read_json_file("consumables.json")
	if (islist(con_doc))
		if (islist(con_doc["consumables"]))
			consumables = con_doc["consumables"]
		if (islist(con_doc["housing_tiers"]))
			housing_tiers = con_doc["housing_tiers"]

	var/list/rune_doc = read_json_file("runes.json")
	if (islist(rune_doc))
		if (islist(rune_doc["runes"]))
			runes = rune_doc["runes"]
		if (islist(rune_doc["runewords"]))
			runewords = rune_doc["runewords"]
		if (islist(rune_doc["instability_thresholds"]))
			instability_thresholds = rune_doc["instability_thresholds"]

	var/list/raid_doc = read_json_file("raids.json")
	if (islist(raid_doc))
		if (islist(raid_doc["scaling"]))
			raid_scaling = raid_doc["scaling"]
		if (islist(raid_doc["archetypes"]))
			raid_archetypes = raid_doc["archetypes"]
		if (islist(raid_doc["prep_and_repair_templates"]))
			raid_templates = raid_doc["prep_and_repair_templates"]

	var/list/gov_doc = read_json_file("governance.json")
	if (islist(gov_doc))
		if (islist(gov_doc["election_rules"]))
			election_rules = gov_doc["election_rules"]
		if (islist(gov_doc["offices"]))
			offices = gov_doc["offices"]
		if (islist(gov_doc["policies"]))
			governance_policies = gov_doc["policies"]

	var/list/reg_doc = read_json_file("regions.json")
	if (islist(reg_doc))
		if (islist(reg_doc["regions"]))
			regions = reg_doc["regions"]
		if (islist(reg_doc["procedural_frontier_rings"]))
			procedural_frontier_rings = reg_doc["procedural_frontier_rings"]

	var/list/ruin_doc = read_json_file("ruins.json")
	if (islist(ruin_doc))
		if (islist(ruin_doc["ruins"]))
			ruins = ruin_doc["ruins"]
		if (islist(ruin_doc["miasma_anomalies"]))
			miasma_anomalies = ruin_doc["miasma_anomalies"]

	var/list/gw_doc = read_json_file("great_works.json")
	if (islist(gw_doc) && islist(gw_doc["great_works"]))
		great_works = gw_doc["great_works"]

	loaded = (length(materials) > 0 && length(recipes) > 0 && length(buildings) > 0 && length(species) > 0)
	return loaded

/datum/ia_gamedata/proc/material(id)
	return islist(materials) ? materials[id] : null

/datum/ia_gamedata/proc/recipe(id)
	return islist(recipes) ? recipes[id] : null

/datum/ia_gamedata/proc/parent_knowledge(id)
	return islist(parents) ? parents[id] : null

/datum/ia_gamedata/proc/research_material(id)
	return islist(research_materials) ? research_materials[id] : null

/datum/ia_gamedata/proc/deconstruction_table(item_variant_id)
	return islist(deconstruction_drop_tables) ? deconstruction_drop_tables[item_variant_id] : null

/datum/ia_gamedata/proc/passive_drops_for(discipline)
	return islist(passive_drop_relevance) ? passive_drop_relevance[discipline] : null

/datum/ia_gamedata/proc/trial_space(target_id)
	return islist(experimental_trial_spaces) ? experimental_trial_spaces[target_id] : null

/datum/ia_gamedata/proc/building(id)
	return islist(buildings) ? buildings[id] : null

/datum/ia_gamedata/proc/species_def(id)
	return islist(species) ? species[id] : null

/datum/ia_gamedata/proc/consumable(id)
	return islist(consumables) ? consumables[id] : null

/datum/ia_gamedata/proc/housing_tier(id)
	return islist(housing_tiers) ? housing_tiers[id] : null

/datum/ia_gamedata/proc/rune_def(id)
	return islist(runes) ? runes[id] : null

/datum/ia_gamedata/proc/raid_archetype(id)
	return islist(raid_archetypes) ? raid_archetypes[id] : null

/datum/ia_gamedata/proc/office_def(id)
	return islist(offices) ? offices[id] : null

/datum/ia_gamedata/proc/region_def(id)
	return islist(regions) ? regions[id] : null

/datum/ia_gamedata/proc/runeword_def(id)
	return islist(runewords) ? runewords[id] : null

/datum/ia_gamedata/proc/transmog_ritual(target_species)
	return islist(transmogrification_rituals) ? transmogrification_rituals[target_species] : null

/datum/ia_gamedata/proc/ruin_def(id)
	return islist(ruins) ? ruins[id] : null

/datum/ia_gamedata/proc/anomaly_def(id)
	return islist(miasma_anomalies) ? miasma_anomalies[id] : null

/datum/ia_gamedata/proc/great_work_def(id)
	return islist(great_works) ? great_works[id] : null

/datum/ia_gamedata/proc/is_secret_entry(list/entry)
	return islist(entry) && entry["visibility"] == "secret" ? TRUE : FALSE

/datum/ia_gamedata/proc/quality_rank(tier)
	if (!islist(quality_tiers))
		return 1
	var/idx = quality_tiers.Find(tier)
	return idx ? idx : 1

/datum/ia_gamedata/proc/quality_name(rank)
	if (!islist(quality_tiers) || !length(quality_tiers))
		return IA_QUALITY_COMMON
	var/clamped = clamp(round(rank), 1, quality_tiers.len)
	return quality_tiers[clamped]

/datum/ia_gamedata/proc/quality_multiplier(tier)
	if (islist(quality_multipliers) && !isnull(quality_multipliers[tier]))
		return quality_multipliers[tier]
	return 1.0
