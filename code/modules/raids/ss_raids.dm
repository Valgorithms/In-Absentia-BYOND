// Scheduled Demonspawn Raids & Defense Subsystem (SSia_raids).
// Scales threat from data/gamedata/raids.json, weakens waves via Town Hall Chalice ward aura,
// damages perimeter walls/buildings (triggering INFRASTRUCTURE_UNAVAILABLE + Miasma seepage),
// and awards prestige & rare drops on defense success.

/mob/living/ia_demonspawn
	name = "Demonspawn"
	icon = 'icons/ia_mobs.dmi'
	icon_state = "orc"
	var/archetype_id = "ash_imp"
	var/hp = 35
	var/max_hp = 35
	var/wall_damage = 12
	var/threat_weight = 4
	var/miasma_aura = 0.15
	var/ward_vulnerability = 1.0
	var/raid_id = null

/mob/living/ia_demonspawn/New(loc, p_archetype = "ash_imp", p_raid_id = null)
	..()
	archetype_id = p_archetype || "ash_imp"
	raid_id = p_raid_id
	var/list/def = ia_gamedata().raid_archetype(archetype_id)
	if (islist(def))
		name = def["name"] || archetype_id
		max_hp = isnum(def["hp"]) ? def["hp"] : 35
		hp = max_hp
		wall_damage = isnum(def["wall_damage"]) ? def["wall_damage"] : 12
		threat_weight = isnum(def["threat_weight"]) ? def["threat_weight"] : 4
		miasma_aura = isnum(def["miasma_aura"]) ? def["miasma_aura"] : 0.15
		ward_vulnerability = isnum(def["ward_vulnerability"]) ? def["ward_vulnerability"] : 1.0

var/global/datum/subsystem/ia_raids/SSia_raids = null

/proc/ia_raids_ss()
#ifdef SPACEMAN_DMM
	set SpacemanDMM_return_type = /datum/subsystem/ia_raids
#endif
	if (SSia_raids && !QDELETED(SSia_raids))
		return SSia_raids
	var/datum/scheduler/M = scheduler()
	if (M && M.subsystems)
		var/datum/subsystem/ia_raids/found = M.get(/datum/subsystem/ia_raids)
		if (found && !QDELETED(found))
			SSia_raids = found
			return SSia_raids
	SSia_raids = new /datum/subsystem/ia_raids
	SSia_raids.Initialize()
	SSia_raids.initialized = TRUE
	return SSia_raids

/datum/subsystem/ia_raids
	name = "IA Raids"
	wait = 300
	priority = 25
	init_order = 15
	var/raid_serial = 0
	var/list/active_raids = null // zone_id -> raid record list
	var/list/recent_raids = null

/datum/subsystem/ia_raids/Initialize()
	SSia_raids = src
	active_raids = list()
	recent_raids = list()
	var/list/scaling = ia_gamedata().raid_scaling
	var/interval = (islist(scaling) && isnum(scaling["schedule_interval_sec"])) ? scaling["schedule_interval_sec"] : 14400
	for (var/datum/ia_zone/Z in ia_zones_repo().all())
		if (!Z.next_raid_epoch)
			Z.next_raid_epoch = world.realtime + interval * 10
	return SS_INIT_SUCCESS

/datum/subsystem/ia_raids/fire(resumed = FALSE)
	SHOULD_NOT_SLEEP(TRUE)
	if (!round_rules().rule("raids"))
		return
	if (core_hooks().save_in_progress() || core_hooks().load_in_progress())
		return
	var/list/scaling = ia_gamedata().raid_scaling
	var/lead = (islist(scaling) && isnum(scaling["warning_lead_sec"])) ? scaling["warning_lead_sec"] * 10 : 9000
	for (var/datum/ia_zone/Z in ia_zones_repo().all())
		if (QDELETED(Z) || !Z.next_raid_epoch)
			continue
		if (world.realtime >= Z.next_raid_epoch)
			trigger_raid(Z.zone_id, null, null, TRUE)
		else if (world.realtime >= Z.next_raid_epoch - lead && !(Z.zone_id in active_raids))
			ia_event_bridge().emit_event("raid.warning", "raid_warn:[Z.zone_id]:[Z.next_raid_epoch]", list(
				"zone_id" = Z.zone_id,
				"next_raid_epoch" = Z.next_raid_epoch,
				"threat_score" = calculate_threat_score(Z),
			))

/// Computes raid threat score from raids.json weights (prosperity, infrastructure, avg_expertise, stored_mana).
/datum/subsystem/ia_raids/proc/calculate_threat_score(datum/ia_zone/Z)
	if (!istype(Z))
		return 20
	var/list/scaling = ia_gamedata().raid_scaling
	var/base_t = (islist(scaling) && isnum(scaling["base_threat_budget"])) ? scaling["base_threat_budget"] : 20
	var/list/w = islist(scaling) && islist(scaling["weights"]) ? scaling["weights"] : list()
	var/w_prosp = isnum(w["prosperity"]) ? w["prosperity"] : 0.25
	var/w_infra = isnum(w["infrastructure"]) ? w["infrastructure"] : 0.30
	var/w_exp = isnum(w["avg_expertise"]) ? w["avg_expertise"] : 0.20
	var/w_mana = isnum(w["stored_mana"]) ? w["stored_mana"] : 0.25

	var/prosperity = Z.civic_treasury_wu
	var/infra = length(Z.building_ids) * 10
	var/exp_sum = 0
	var/char_count = 0
	for (var/mob/living/ia_citizen/C in repository("characters").all())
		if (C.zone_id == Z.zone_id && C.alive)
			char_count++
			for (var/d in C.expertise)
				exp_sum += C.expertise[d]
	var/avg_exp = char_count > 0 ? (exp_sum / char_count) : 0
	var/stored_mana = Z.mana_level
	return round(base_t + prosperity * w_prosp + infra * w_infra + avg_exp * w_exp + stored_mana * w_mana, 0.1)

/// Chalice ward mitigation factor (0.0 .. chalice_mitigation_max).
/datum/subsystem/ia_raids/proc/chalice_ward_factor(datum/ia_zone/Z)
	if (!istype(Z))
		return 0
	var/list/scaling = ia_gamedata().raid_scaling
	var/max_mit = (islist(scaling) && isnum(scaling["chalice_mitigation_max"])) ? scaling["chalice_mitigation_max"] : 0.5
	var/obj/structure/ia_chalice/Ch = Z.get_chalice()
	if (!Ch)
		return 0
	return round(Ch.charge_ratio() * max_mit, 0.02)

/// Triggers a Demonspawn raid against zone_id: spawns archetype wave, applies ward-mitigated wall & workshop
/// damage (triggering Miasma seepage & INFRASTRUCTURE_UNAVAILABLE pauses), and resolves defense prestige/loot.
/datum/subsystem/ia_raids/proc/trigger_raid(zone_id = "ironhaven", archetype = null, threat_override = null, resolve_immediately = TRUE)
	var/datum/ia_zone/Z = ia_zone_get(zone_id)
	if (!Z)
		return list("ok" = FALSE, "code" = "ZONE_NOT_FOUND", "detail" = "Zone [zone_id] not found.")

	raid_serial++
	var/rid = "raid_[zone_id]_[world.realtime]_[raid_serial]"
	var/threat = isnum(threat_override) && threat_override > 0 ? threat_override : calculate_threat_score(Z)
	var/ward_mit = chalice_ward_factor(Z)
	var/effective_threat = max(4, round(threat * (1 - ward_mit), 0.1))

	// Pick archetype by threat if not specified.
	var/arch = archetype
	if (!istext(arch) || !length(arch))
		if (effective_threat >= 60)
			arch = "dread_warden"
		else if (effective_threat >= 35)
			arch = "breach_brute"
		else if (effective_threat >= 20)
			arch = "miasma_hound"
		else
			arch = "ash_imp"

	var/turf/spawn_t = locate(12, 22, 1) || locate(12, 20, 1)
	var/mob/living/ia_demonspawn/D = new(spawn_t, arch, rid)
	var/office_mit = Z.office_raid_wall_mitigation()
	var/armory_mit = Z.armory_raid_mitigation()
	var/total_wall_mit = clamp(ward_mit * D.ward_vulnerability + office_mit + armory_mit, 0, 0.85)
	var/effective_wall_dmg = max(1, round(D.wall_damage * (1 - total_wall_mit), 1))
	var/list/breached = list()

	// Emit raid.warning and raid.started events.
	ia_event_bridge().emit_event("raid.warning", "raid_warning:[rid]", list(
		"raid_id" = rid,
		"zone_id" = zone_id,
		"threat_score" = threat,
		"archetype" = arch,
	))
	ia_event_bridge().emit_event("raid.started", "raid_started:[rid]", list(
		"raid_id" = rid,
		"zone_id" = zone_id,
		"threat_score" = threat,
		"effective_threat" = effective_threat,
		"ward_mitigation" = ward_mit,
		"armory_mitigation" = armory_mit,
		"office_mitigation" = office_mit,
		"archetype" = arch,
	))

	// Damage perimeter wall segment; if wall breaches, Miasma seeps into nearby workshops!
	var/datum/ia_building/wall = Z.get_building_by_type("wall_segment")
	if (wall)
		wall.take_damage(effective_wall_dmg)
		if (wall.breached)
			breached += wall.id
			var/datum/ia_building/forge = Z.get_building_by_type("basic_forge")
			if (forge)
				forge.set_breached(TRUE)
				breached += forge.id

	// Immediately tick active contracts so breached workshops transition to INFRASTRUCTURE_UNAVAILABLE.
	var/list/paused_ids = list()
	for (var/datum/ia_contract/ctr in ia_contracts_repo().all())
		if (ctr.zone_id == zone_id && ctr.status == IA_STATUS_ACTIVE && !ctr.check_infrastructure_ok())
			ctr.status = IA_STATUS_PAUSED
			ctr.pause_reason = IA_PAUSE_INFRASTRUCTURE
			ctr.pause_elapsed_seconds = 0
			paused_ids += ctr.id
			ia_event_bridge().emit_event("contract.paused", "raid_pause:[rid]:[ctr.id]", ctr.snapshot())

	var/defense_success = length(breached) == 0 ? TRUE : FALSE
	var/list/armory_eng = Z.apply_raid_armory_engagement(threat, !defense_success)
	var/list/overexp = ia_evaluate_frontier_overexpansion(zone_id, !defense_success)

	// Wave C: Surviving breached raids while carrying demon_ichor builds toward secret Cinderborn lineage!
	if (!defense_success)
		for (var/mob/living/ia_citizen/cit in repository("characters").all())
			if (cit.alive && cit.zone_id == zone_id)
				for (var/obj/item/it in cit.contents)
					if (it.item_id == "demon_ichor")
						ia_record_deed(cit, "breached_raids_with_ichor", 1)
						break

	var/list/loot_out = list()
	var/prestige = 0
	var/list/scaling = ia_gamedata().raid_scaling
	if (resolve_immediately)
		var/obj/structure/ia_stockpile/S = Z.get_main_stockpile()
		if (defense_success)
			prestige = (islist(scaling) && isnum(scaling["defense_prestige_base"])) ? scaling["defense_prestige_base"] : 25
			var/list/adef = ia_gamedata().raid_archetype(arch)
			var/list/drops = islist(adef) && islist(adef["loot_drops"]) ? adef["loot_drops"] : null
			if (islist(drops) && S)
				for (var/list/ld in drops)
					var/mat_id = ld["material_id"]
					var/qty = isnum(ld["min_qty"]) ? ld["min_qty"] : 1
					if (armory_mit >= 0.25)
						qty += 1
					S.deposit_material(mat_id, qty)
					loot_out += list(list("material_id" = mat_id, "quantity" = qty))
			ia_record_chronicle("raid_defended", "Repelled [arch] Raid", "Ironhaven defenders repelled a [arch] wave (Armory mitigation [round(armory_mit * 100)]%).", zone_id)
		else
			var/pen = (islist(scaling) && isnum(scaling["failure_morale_penalty"])) ? scaling["failure_morale_penalty"] : 0.2
			Z.morale = clamp(Z.morale - pen, 0.2, 1.5)
		qdel(D)

	var/interval = (islist(scaling) && isnum(scaling["schedule_interval_sec"])) ? scaling["schedule_interval_sec"] : 14400
	Z.next_raid_epoch = world.realtime + interval * 10

	var/list/record = list(
		"ok" = TRUE,
		"raid_id" = rid,
		"zone_id" = zone_id,
		"status" = resolve_immediately ? (defense_success ? "DEFENDED" : "BREACHED") : "ACTIVE",
		"archetype" = arch,
		"threat_score" = threat,
		"effective_threat" = effective_threat,
		"ward_mitigation" = ward_mit,
		"armory_mitigation" = armory_mit,
		"office_mitigation" = office_mit,
		"wall_damage" = effective_wall_dmg,
		"breached_buildings" = breached,
		"paused_contracts" = paused_ids,
		"armory_engagement" = armory_eng,
		"frontier_overexpansion" = overexp,
		"defense_success" = defense_success ? TRUE : FALSE,
		"prestige_awarded" = prestige,
		"loot_drops" = loot_out,
	)
	LAZYINITLIST(recent_raids)
	recent_raids += list(record)
	if (recent_raids.len > 20)
		recent_raids.Cut(1, 2)
	if (resolve_immediately)
		ia_event_bridge().emit_event("raid.resolved", "raid_resolved:[rid]", record)
	else
		LAZYSET(active_raids, zone_id, record)
	return record

/datum/subsystem/ia_raids/proc/status_for_zone(zone_id = "ironhaven")
	var/datum/ia_zone/Z = ia_zone_get(zone_id)
	return list(
		"zone_id" = zone_id,
		"active_raid" = islist(active_raids) ? active_raids[zone_id] : null,
		"next_raid_epoch" = Z ? Z.next_raid_epoch : 0,
		"threat_score" = calculate_threat_score(Z),
		"chalice_ward_factor" = chalice_ward_factor(Z),
		"recent_raids" = islist(recent_raids) ? recent_raids.Copy() : list(),
	)
