// Wave D: Multi-stage National Great Works applying permanent live nation bonuses
// and unlocking new historical eras in the Living Chronicle.

var/global/datum/ia_great_works/ia_great_works_instance = null

/proc/ia_great_works()
#ifdef SPACEMAN_DMM
	set SpacemanDMM_return_type = /datum/ia_great_works
#endif
	if (!ia_great_works_instance)
		ia_great_works_instance = new /datum/ia_great_works
	return ia_great_works_instance

/datum/ia_great_works
	var/list/progress = null // great_work_id -> assoc list

/datum/ia_great_works/proc/ensure_state(gw_id)
	var/list/def = ia_gamedata().great_work_def(gw_id)
	if (!islist(def))
		return null
	LAZYINITLIST(progress)
	var/list/st = progress[gw_id]
	if (!islist(st))
		st = list(
			"id" = gw_id,
			"name" = def["name"] || gw_id,
			"stage" = 0,
			"total_stages" = isnum(def["stages"]) ? def["stages"] : 3,
			"effort_invested" = 0,
			"effort_required" = isnum(def["effort_required"]) ? def["effort_required"] : 1200,
			"treasury_wu_funded" = 0,
			"treasury_wu_cost" = isnum(def["treasury_wu_cost"]) ? def["treasury_wu_cost"] : 500,
			"completed" = FALSE,
			"era_unlock" = def["era_unlock"],
			"national_bonus" = islist(def["national_bonus"]) ? def["national_bonus"].Copy() : list(),
		)
		progress[gw_id] = st
	return st

/datum/ia_great_works/proc/contribute_effort(gw_id, effort_amount, zone_id = "ironhaven", actor_id = null)
	var/list/st = ensure_state(gw_id)
	if (!islist(st))
		return list("ok" = FALSE, "code" = "UNKNOWN_GREAT_WORK", "detail" = "Unknown Great Work [gw_id].")
	if (st["completed"])
		return list("ok" = TRUE, "great_work" = st.Copy(), "already_completed" = TRUE)
	effort_amount = max(1, effort_amount)
	st["effort_invested"] = min(st["effort_required"], round(st["effort_invested"] + effort_amount, 0.1))
	var/ratio = clamp(st["effort_invested"] / max(1, st["effort_required"]), 0, 1)
	st["stage"] = min(st["total_stages"], round(ratio * st["total_stages"]))
	var/just_completed = FALSE
	if (st["effort_invested"] >= st["effort_required"] && !st["completed"])
		st["completed"] = TRUE
		st["stage"] = st["total_stages"]
		just_completed = TRUE
		var/list/ev = list(
			"great_work_id" = gw_id,
			"name" = st["name"],
			"stage" = st["stage"],
			"zone_id" = zone_id,
			"actor_id" = actor_id,
			"national_bonus" = st["national_bonus"],
			"era_unlock" = st["era_unlock"],
		)
		ia_event_bridge().emit_event("great_work.completed", "great_work:[gw_id]", ev)
		ia_record_chronicle("great_work_completed", "Great Work Completed: [st["name"]]", "[st["name"]] was completed, ushering in [st["era_unlock"]].", zone_id, actor_id, ev)
		// Apply immediate ward radius bonus if Mithril Conduit Network completed.
		if (gw_id == "mithril_conduit_network")
			var/datum/ia_zone/Z = ia_zone_get(zone_id)
			var/obj/structure/ia_chalice/Ch = Z ? Z.get_chalice() : null
			if (Ch)
				Ch.base_ward_radius += 6
				Ch.sync_ward_aura()
	return list("ok" = TRUE, "great_work" = st.Copy(), "just_completed" = just_completed ? TRUE : FALSE)

/datum/ia_great_works/proc/bonus_value(bonus_key)
	if (!islist(progress))
		return null
	for (var/gw_id in progress)
		var/list/st = progress[gw_id]
		if (islist(st) && st["completed"] && islist(st["national_bonus"]) && (bonus_key in st["national_bonus"]))
			return st["national_bonus"][bonus_key]
	return null

/datum/ia_great_works/proc/snapshot_all()
	var/list/out = list()
	var/datum/ia_gamedata/GD = ia_gamedata()
	for (var/gw_id in GD.great_works)
		var/list/st = ensure_state(gw_id)
		if (islist(st))
			out += list(st.Copy())
	return out

/// Live query for a completed National Great Work bonus, or null when not yet built.
/proc/ia_great_works_bonus(bonus_key)
	return ia_great_works().bonus_value(bonus_key)
