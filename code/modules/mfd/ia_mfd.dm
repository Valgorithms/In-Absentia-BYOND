// In Absentia MFD pages (CONTRACTS, CRAFT, RESEARCH, CIVIC, LEGACY) on core/modules/mfd/mfd.dm.
// Works identically in Dream Seeker pop-out windows and Discord Activity virtual windows.

/datum/mfd_frame/in_absentia
	window_prefix = "ia_mfd"
	slots = 2
	size = "920x640"

/datum/mfd_frame/in_absentia/page_html()
	return {"<!DOCTYPE html>
<html>
<head>
<meta charset="utf-8">
<title>In Absentia Console</title>
<style>
body { background:#181b20; color:#e6e8ec; font-family:Segoe UI,sans-serif; margin:12px; }
h2 { margin:0 0 8px 0; color:#e6b85c; }
pre { background:#111418; padding:10px; border:1px solid #303640; overflow:auto; }
#say { color:#7cd992; min-height:20px; margin-bottom:8px; }
</style>
</head>
<body>
<h2 id="title">In Absentia</h2>
<div id="say"></div>
<pre id="d"></pre>
<script>
var INIT = @@DATA@@;
function mfdData(json) {
  var d = (typeof json === "string") ? JSON.parse(json) : json;
  document.getElementById("title").textContent = (d.title || "In Absentia") + " — " + (d.page || "");
  document.getElementById("d").textContent = JSON.stringify(d.d || {}, null, 2);
}
function mfdSay(text) {
  document.getElementById("say").textContent = text || "";
}
if (INIT && INIT.FIRST) { mfdData(INIT.FIRST); }
if (INIT && INIT.REF) { location.href = "byond://?src=" + INIT.REF + ";mfd=mfd_ready"; }
</script>
</body>
</html>"}

// Personal citizen MFD offering CONTRACTS, CRAFT, RESEARCH, CIVIC, LEGACY pages.
/mob/living/ia_citizen/mfd_pages(mob/user)
	return list("CONTRACTS", "CRAFT", "RESEARCH", "CIVIC", "LEGACY")

/mob/living/ia_citizen/mfd_kind()
	return "in_absentia_ledger"

/mob/living/ia_citizen/mfd_title(mob/user)
	return "[name] — Citizen Ledger"

/mob/living/ia_citizen/mfd_usable(mob/user)
	return user == src && alive && !QDELETED(src)

/mob/living/ia_citizen/mfd_reading(page, mob/user, datum/mfd/view)
	switch (page)
		if ("CONTRACTS")
			var/list/rows = list()
			for (var/datum/ia_contract/C in ia_contracts_repo().all())
				if (C.owner_char_id == ia_char_id || (ia_char_id in C.contributors))
					rows += list(C.snapshot())
			return list(
				"character_id" = ia_char_id,
				"stamina" = current_stamina,
				"max_stamina" = max_stamina,
				"contracts" = rows,
			)
		if ("CRAFT")
			var/list/known_variants = list()
			var/datum/ia_gamedata/GD = ia_gamedata()
			for (var/rec_id in GD.recipes)
				if (knows(rec_id))
					var/list/rec = GD.recipes[rec_id]
					known_variants += list(list(
						"id" = rec_id,
						"name" = rec["name"],
						"discipline" = rec["discipline"],
						"quality_ceiling" = rec["quality_ceiling"],
						"difficulty" = rec["difficulty"],
						"materials" = rec["materials"],
					))
			return list("known_recipes" = known_variants, "expertise" = islist(expertise) ? expertise.Copy() : list())
		if ("RESEARCH")
			return list(
				"journal" = islist(research_journal) ? research_journal.Copy() : list(),
				"known_count" = length(known_knowledge_list()),
			)
		if ("CIVIC")
			var/datum/ia_zone/Z = ia_zone_get(zone_id)
			var/list/open_contracts = list()
			for (var/datum/ia_contract/C in ia_contracts_repo().all())
				if (C.zone_id == zone_id && C.contribution_mode == IA_CONTRIB_OPEN && (C.status == IA_STATUS_ACTIVE || C.status == IA_STATUS_PAUSED))
					open_contracts += list(C.snapshot())
			return list(
				"zone" = Z ? Z.snapshot() : null,
				"open_contracts" = open_contracts,
			)
		if ("LEGACY")
			var/datum/ia_zone/Z = ia_zone_get(zone_id)
			var/obj/structure/ia_chalice/Ch = Z ? Z.get_chalice() : null
			var/datum/tech_scope/acc = tech_levels().scope(account_tech_scope())
			var/lib_count = (acc && islist(acc._traits)) ? length(acc._traits) : 0
			return list(
				"character_id" = ia_char_id,
				"account_id" = account_id,
				"skillpoints_invested" = skillpoints_invested,
				"xp_total" = xp_total,
				"wu_earned_total" = wu_earned_total,
				"account_knowledge_count" = lib_count,
				"resurrection_stability" = Ch ? Ch.resurrection_stability() : 0.5,
			)
	return list()

/mob/living/ia_citizen/mfd_order(page, order, value, mob/user, datum/mfd/view)
	if (user != src || !alive)
		return "Access denied."
	switch (page)
		if ("CONTRACTS")
			var/datum/ia_contract/C = ia_contract_get(value)
			if (!C)
				return "Contract not found."
			if (order == "pause")
				var/list/res = C.pause_by_player(ia_char_id)
				return res["ok"] ? null : res["detail"]
			if (order == "resume")
				var/list/res = C.resume_by_player(ia_char_id)
				return res["ok"] ? null : res["detail"]
			if (order == "cancel")
				var/list/res = C.cancel(ia_char_id)
				return res["ok"] ? null : res["detail"]
		if ("CRAFT")
			if (order == "declare" && istext(value) && length(value))
				var/datum/ia_contract/C = new
				C.configure_from_spec(src, list("type" = IA_CONTRACT_CRAFT, "knowledge_variant" = value))
				var/list/res = C.validate_and_reserve()
				if (!res["ok"])
					qdel(C)
					return res["detail"]
				return null
		if ("CIVIC")
			if (order == "contribute" && istext(value) && length(value))
				var/datum/ia_contract/C = ia_contract_get(value)
				if (!C)
					return "Contract not found."
				var/list/res = C.add_contributor(src)
				return res["ok"] ? null : res["detail"]
		if ("LEGACY")
			if (order == "retire" && value == "confirm")
				var/list/res = ia_process_character_end(src, TRUE, "mfd_voluntary_retirement")
				return res["ok"] ? null : res["detail"]
	return "Unknown order."

// Workstations also expose MFD consoles directly to nearby citizens.
/obj/structure/ia_workstation/mfd_pages(mob/user)
	return list("CRAFT", "CONTRACTS", "RESEARCH", "CIVIC")

/obj/structure/ia_workstation/mfd_kind()
	return "in_absentia_workstation"

/obj/structure/ia_workstation/mfd_usable(mob/user)
	return istype(user, /mob/living/ia_citizen) && in_reach(user, src)

/obj/structure/ia_workstation/mfd_reading(page, mob/user, datum/mfd/view)
	var/mob/living/ia_citizen/C = user
	var/list/data = istype(C) ? C.mfd_reading(page, user, view) : list()
	data["workstation"] = snapshot()
	return data

/obj/structure/ia_workstation/mfd_order(page, order, value, mob/user, datum/mfd/view)
	var/mob/living/ia_citizen/C = user
	if (!istype(C))
		return "Only citizens can operate this workstation."
	return C.mfd_order(page, order, value, user, view)
