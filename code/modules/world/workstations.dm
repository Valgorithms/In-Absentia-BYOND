// Physical workstations that contracts atomically occupy and check continuously.

/obj/structure/ia_workstation
	name = "Workstation"
	icon_state = "anvil"
	var/workstation_id = null
	var/workstation_type = "anvil"
	var/building_id = null
	var/zone_id = "ironhaven"
	var/condition = "functional"
	var/contributor_slots = 2
	var/min_contributors = 1
	// Contract ID occupying this workstation (plain string ID -> zero raw persistent refs).
	var/occupied_by_contract_id = null

/obj/structure/ia_workstation/New(loc, p_id = null, p_type = null, p_building = null, p_zone = "ironhaven")
	..()
	if (p_type)
		workstation_type = p_type
	workstation_id = p_id || "[workstation_type]_[persistent_id_of(src)]"
	building_id = p_building
	zone_id = p_zone

/obj/structure/ia_workstation/proc/is_functional()
	return condition == "functional"

/obj/structure/ia_workstation/proc/is_occupied()
	return istext(occupied_by_contract_id) && length(occupied_by_contract_id) ? TRUE : FALSE

/// Atomically claims this workstation for contract_id. Returns FALSE if already held by another contract.
/obj/structure/ia_workstation/proc/occupy(contract_id)
	if (!istext(contract_id) || !length(contract_id))
		return FALSE
	if (occupied_by_contract_id && occupied_by_contract_id != contract_id)
		return FALSE
	occupied_by_contract_id = contract_id
	return TRUE

/obj/structure/ia_workstation/proc/vacate(contract_id)
	if (!occupied_by_contract_id)
		return TRUE
	if (contract_id && occupied_by_contract_id != contract_id)
		return FALSE
	occupied_by_contract_id = null
	return TRUE

/obj/structure/ia_workstation/proc/set_condition(new_condition)
	condition = new_condition

/obj/structure/ia_workstation/proc/snapshot()
	return list(
		"persistent_id" = persistent_id_of(src),
		"workstation_id" = workstation_id,
		"workstation_type" = workstation_type,
		"name" = name,
		"building_id" = building_id,
		"zone_id" = zone_id,
		"condition" = condition,
		"contributor_slots" = contributor_slots,
		"min_contributors" = min_contributors,
		"occupied_by" = occupied_by_contract_id,
		"x" = x,
		"y" = y,
		"z" = z,
		"storey" = ia_storey,
	)

/obj/structure/ia_workstation/anvil
	name = "Iron Anvil"
	icon_state = "anvil"
	workstation_type = "anvil"
	contributor_slots = 2

/obj/structure/ia_workstation/smelter
	name = "Bloomery Smelter"
	icon_state = "smelter"
	workstation_type = "smelter"
	contributor_slots = 2

/obj/structure/ia_workstation/grinding_wheel
	name = "Grinding Wheel"
	icon_state = "grinding_wheel"
	workstation_type = "grinding_wheel"
	contributor_slots = 1

/obj/structure/ia_workstation/tempering_oven
	name = "Tempering Oven"
	icon_state = "tempering_oven"
	workstation_type = "tempering_oven"
	contributor_slots = 1

/obj/structure/ia_workstation/quench_tank
	name = "Oil & Brine Quench Tank"
	icon_state = "quench_tank"
	workstation_type = "quench_tank"
	contributor_slots = 2

/obj/structure/ia_workstation/analysis_bench
	name = "Deconstruction & Trial Bench"
	icon_state = "analysis_bench"
	workstation_type = "analysis_bench"
	contributor_slots = 3

/obj/structure/ia_workstation/reincarnation_altar
	name = "Guild Mage Reincarnation Altar"
	icon_state = "reincarnation_altar"
	workstation_type = "reincarnation_altar"
	contributor_slots = 1

/obj/structure/ia_workstation/artificing_table
	name = "Rune Artificing Table"
	icon_state = "artificing_table"
	workstation_type = "artificing_table"
	contributor_slots = 2

/obj/structure/ia_workstation/rest_bunk
	name = "Citizen Rest Bunk"
	icon_state = "rest_bunk"
	workstation_type = "rest_bunk"
	contributor_slots = 4

/obj/structure/ia_workstation/civic_ledger
	name = "Civic Ledger & Election Desk"
	icon_state = "civic_ledger"
	workstation_type = "civic_ledger"
	contributor_slots = 2
