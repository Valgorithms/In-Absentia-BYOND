// Three-path Research Engine + Variant Discovery + Formal Teaching (TEACH_KNOWLEDGE):
// 1. Deconstruction Research (Analysis Bench -> quality & expertise scaled drops)
// 2. Experimental Trials (parameter space evaluation against hidden_solution + Research Journal)
// 3. Passive Research Material Drops on crafting completion
// 4. Variant Discovery (ENCOUNTER, RESEARCH_CLUE, EXPERTISE, CROSS_POLLINATION)
// 5. Knowledge Completion & Formal Teaching contracts updating char:<id> and account:<id>.

/mob/living/ia_citizen
	var/list/discovered_variants = null

/// Records discovery of a recipe variant for citizen C via ENCOUNTER, RESEARCH_CLUE, EXPERTISE, or CROSS_POLLINATION.
/proc/ia_discover_variant(mob/living/ia_citizen/C, variant_id, via = IA_DISCOVER_ENCOUNTER)
	if (!istype(C) || QDELETED(C) || !istext(variant_id) || !length(variant_id))
		return FALSE
	LAZYINITLIST(C.discovered_variants)
	if (variant_id in C.discovered_variants)
		return FALSE
	C.discovered_variants[variant_id] = list(
		"variant_id" = variant_id,
		"via" = via,
		"discovered_at" = world.realtime,
	)
	ia_event_bridge().emit_event("research.discovery", "discover:[C.ia_char_id]:[variant_id]", list(
		"character_id" = C.ia_char_id,
		"variant_id" = variant_id,
		"via" = via,
	))
	return TRUE

/// Checks whether citizen C's discipline expertise reveals hidden variants (EXPERTISE channel).
/proc/ia_check_expertise_discoveries(mob/living/ia_citizen/C, discipline)
	if (!istype(C) || QDELETED(C))
		return list()
	var/list/newly = list()
	var/exp = C.get_expertise(discipline)
	var/datum/ia_gamedata/GD = ia_gamedata()
	for (var/rec_id in GD.recipes)
		var/list/rec = GD.recipes[rec_id]
		if (!islist(rec) || rec["discipline"] != discipline)
			continue
		var/threshold = max(10, round((rec["difficulty"] || 20) * 0.5))
		if (exp >= threshold && ia_discover_variant(C, rec_id, IA_DISCOVER_EXPERTISE))
			newly += rec_id
	return newly

/// Cross-pollination: learning a variant reveals sibling variants under the same parent Knowledge.
/proc/ia_cross_pollinate_variants(mob/living/ia_citizen/C, learned_variant_id)
	if (!istype(C) || QDELETED(C))
		return list()
	var/datum/ia_gamedata/GD = ia_gamedata()
	var/list/rec = GD.recipe(learned_variant_id)
	if (!islist(rec) || !rec["parent_knowledge"])
		return list()
	var/list/parent = GD.parent_knowledge(rec["parent_knowledge"])
	if (!islist(parent) || !islist(parent["variants"]))
		return list()
	var/list/newly = list()
	for (var/sib in parent["variants"])
		if (sib != learned_variant_id && ia_discover_variant(C, sib, IA_DISCOVER_CROSS_POLLINATION))
			newly += sib
	return newly

/proc/ia_spawn_research_drop(res_id, qty, mob/living/ia_citizen/owner, obj/structure/ia_stockpile/S)
	qty = max(1, round(qty))
	if (istype(owner) && !QDELETED(owner))
		for (var/obj/item/ia_research_material/R in owner.contents)
			if (!R.is_reserved() && R.item_id == res_id && R.quantity + qty <= R.max_stack)
				R.quantity += qty
				return R
		var/obj/item/ia_research_material/created = new(owner, res_id, qty)
		created.ia_storey = owner.ia_storey
		return created
	if (istype(S) && !QDELETED(S))
		return S.deposit_research_material(res_id, qty)
	return null

/// Resolves a DECONSTRUCTION_RESEARCH contract, spawning tradeable physical research material items.
/proc/ia_resolve_deconstruction(datum/ia_contract/C, mob/living/ia_citizen/owner, obj/structure/ia_stockpile/S, guaranteed = FALSE)
	var/list/drops_out = list()
	var/datum/ia_gamedata/GD = ia_gamedata()
	var/list/tbl = GD.deconstruction_table(C.target_knowledge)
	if (!islist(tbl) || !islist(tbl["drops"]))
		return drops_out
	if (owner && C.target_knowledge)
		ia_discover_variant(owner, C.target_knowledge, IA_DISCOVER_ENCOUNTER)
		var/list/v_clues = tbl["variant_clues"]
		if (islist(v_clues))
			for (var/secret_var in v_clues)
				ia_unlock_secret(owner, "recipe", secret_var, IA_DISCOVER_RELIC)
				ia_discover_variant(owner, secret_var, IA_DISCOVER_RELIC)
	var/q_mult = GD.quality_multiplier(C.output_quality || IA_QUALITY_FINE)
	var/exp_val = istype(owner) ? owner.get_expertise(C.discipline) : 0
	var/exp_mult = 1.0 + clamp(exp_val * 0.02, 0, 1.5)
	var/gw_mult = ia_great_works_bonus("research_drop_mult") || 1.0
	for (var/cycle in 1 to max(1, C.quantity))
		for (var/list/entry in tbl["drops"])
			var/base_c = isnum(entry["base_chance"]) ? entry["base_chance"] : 0.25
			var/eff_chance = clamp(base_c * q_mult * exp_mult * gw_mult, 0, 1)
			if (guaranteed || prob(eff_chance * 100))
				var/res_id = entry["research_material_id"]
				var/qty = isnum(entry["min_qty"]) ? entry["min_qty"] : 1
				ia_spawn_research_drop(res_id, qty, owner, S)
				drops_out += list(list("research_material_id" = res_id, "quantity" = qty))
	return drops_out

/// Rolls passive research material drops upon crafting contract completion (Game Design §5.5).
/proc/ia_roll_passive_research_drops(datum/ia_contract/C, mob/living/ia_citizen/owner, obj/structure/ia_stockpile/S, force_drop = FALSE)
	var/list/drops_out = list()
	var/datum/ia_gamedata/GD = ia_gamedata()
	var/list/entries = GD.passive_drops_for(C.discipline)
	if (!islist(entries) || !length(entries))
		return drops_out
	var/exp_val = istype(owner) ? owner.get_expertise(C.discipline) : 0
	var/exp_factor = max(0.5, exp_val * 0.05)
	var/gw_mult = ia_great_works_bonus("research_drop_mult") || 1.0
	var/rw_bonus = 0
	if (istype(owner))
		for (var/obj/item/eq in owner.equipped_items_list())
			if (eq.active_runeword == "artisans_tempo")
				rw_bonus = 0.15
				break
	for (var/list/entry in entries)
		var/base_c = isnum(entry["base_passive_chance"]) ? entry["base_passive_chance"] : 0.01
		var/rel = isnum(entry["relevance"]) ? entry["relevance"] : 0.5
		var/chance = clamp((base_c * exp_factor * rel * gw_mult) + rw_bonus, 0, 0.65)
		if (force_drop || prob(chance * 100))
			var/res_id = entry["research_material_id"]
			ia_spawn_research_drop(res_id, 1, owner, S)
			drops_out += list(list("research_material_id" = res_id, "quantity" = 1))
			if (force_drop)
				break
	if (owner)
		ia_check_expertise_discoveries(owner, C.discipline)
	return drops_out

/// Deterministic regional/seasonal shift on regional_drift_keys (Wave C anti-spoiler drift).
/// Keeps intuitive core parameters fixed while shifting 1-2 regional keys by (world_seed, zone_id, arcane_season).
/proc/ia_effective_trial_solution(list/space, zone_id = "ironhaven", apply_drift = TRUE)
	if (!islist(space) || !islist(space["hidden_solution"]))
		return list()
	var/list/sol = space["hidden_solution"].Copy()
	if (!apply_drift)
		return sol
	var/list/drift_keys = space["regional_drift_keys"]
	var/list/opts_map = space["parameter_options"]
	if (!islist(drift_keys) || !length(drift_keys) || !islist(opts_map))
		return sol
	var/datum/ia_zone/Z = ia_zone_get(zone_id)
	var/seed_str = Z ? "[Z.world_seed]:[zone_id]:[Z.arcane_season]" : "default:[zone_id]:vernal_tide"
	// Note: Ironhaven core on default vernal_tide keeps base solution (offset 0) so starter/core trials remain intuitive,
	// while frontier regions / shifted seasons deterministically drift regional_drift_keys!
	if (zone_id == "ironhaven" && (!Z || Z.arcane_season == "vernal_tide"))
		return sol
	var/hash_hex = md5(seed_str)
	var/seed_num = text2ascii(hash_hex, 1) + text2ascii(hash_hex, 2) + text2ascii(hash_hex, 3)
	for (var/dk in drift_keys)
		var/list/choices = opts_map[dk]
		if (islist(choices) && length(choices) > 1)
			var/cur_idx = choices.Find(sol[dk]) || 1
			var/shift = (seed_num % (choices.len - 1)) + 1
			var/new_idx = ((cur_idx - 1 + shift) % choices.len) + 1
			sol[dk] = choices[new_idx]
	return sol

/// Evaluates an Experimental Research Trial against research_materials.json hidden parameter space.
/// Returns structured match tier, observation, spawned physical drops, and records in research_journal.
/proc/ia_execute_experimental_trial(datum/ia_contract/C, mob/living/ia_citizen/researcher, list/submitted_params, guaranteed_drops = FALSE, use_regional_drift = TRUE)
	if (!istype(C) || QDELETED(C))
		return list("ok" = FALSE, "code" = "CONTRACT_NOT_FOUND", "detail" = "Research contract not found.")
	if (!istype(researcher) || QDELETED(researcher) || !researcher.alive)
		return list("ok" = FALSE, "code" = "CHARACTER_NOT_FOUND", "detail" = "Researcher not found.")
	if (!islist(submitted_params))
		return list("ok" = FALSE, "code" = "BAD_PARAMETERS", "detail" = "parameters object is required.")

	var/datum/ia_gamedata/GD = ia_gamedata()
	var/list/space = GD.trial_space(C.target_knowledge)
	if (!islist(space))
		return list("ok" = FALSE, "code" = "TRIAL_SPACE_NOT_FOUND", "detail" = "No experimental trial space for [C.target_knowledge].")

	// 1. Check hidden prerequisites (minimum expertise & foundational Knowledge).
	var/min_exp = isnum(space["min_expertise"]) ? space["min_expertise"] : 0
	var/disc = space["discipline"] || C.discipline
	if (researcher.get_expertise(disc) < min_exp)
		var/clue = "Preliminary apparatus calibration failed: insufficient [disc] expertise (need at least [min_exp])."
		var/list/j_entry = list(
			"knowledge_id" = C.target_knowledge,
			"contract_id" = C.id,
			"match_tier" = "prerequisite_unmet",
			"parameters" = submitted_params.Copy(),
			"observation" = clue,
			"drops" = list(),
		)
		LAZYADD(researcher.research_journal, list(j_entry))
		return list("ok" = TRUE, "match_tier" = "prerequisite_unmet", "observation" = clue, "drops" = list(), "journal_entry" = j_entry)

	var/list/prereqs = space["prerequisite_knowledge"]
	if (islist(prereqs))
		for (var/pk in prereqs)
			if (!researcher.knows(pk))
				var/clue2 = "Trial stalled: missing foundational understanding of [pk]."
				var/list/j_entry2 = list(
					"knowledge_id" = C.target_knowledge,
					"contract_id" = C.id,
					"match_tier" = "prerequisite_unmet",
					"parameters" = submitted_params.Copy(),
					"observation" = clue2,
					"drops" = list(),
				)
				LAZYADD(researcher.research_journal, list(j_entry2))
				return list("ok" = TRUE, "match_tier" = "prerequisite_unmet", "observation" = clue2, "drops" = list(), "journal_entry" = j_entry2)

	// 2. Consume trial reagents from stockpile or researcher inventory.
	var/list/trial_mats = space["trial_materials"]
	var/datum/ia_zone/Z = C.get_zone()
	var/obj/structure/ia_stockpile/S = C.get_stockpile() || (Z ? Z.get_main_stockpile() : null)
	if (islist(trial_mats) && length(trial_mats))
		if (!S || !S.consume_unreserved(trial_mats, researcher))
			return list("ok" = FALSE, "code" = "INSUFFICIENT_MATERIALS", "detail" = "Missing trial reagents.")

	// 3. Compare submitted parameters against dynamic seeded solution (Wave C regional drift!).
	var/list/solution = ia_effective_trial_solution(space, C.zone_id, use_regional_drift)
	var/matches = 0
	var/total = 0
	if (islist(solution))
		for (var/param_key in solution)
			total++
			if ("[submitted_params[param_key]]" == "[solution[param_key]]")
				matches++

	var/list/outcomes = space["outcomes"]
	var/tier = "miss"
	if (islist(outcomes))
		var/list/close_def = outcomes["close_match"]
		var/list/partial_def = outcomes["partial_match"]
		if (islist(close_def) && matches >= (close_def["min_matches"] || total))
			tier = "close_match"
		else if (islist(partial_def) && matches >= (partial_def["min_matches"] || 2))
			tier = "partial_match"

	var/list/outcome_def = islist(outcomes) ? outcomes[tier] : null
	var/observation = islist(outcome_def) && outcome_def["observation"] ? outcome_def["observation"] : "Inconclusive readings."
	var/list/drops_out = list()
	var/list/rewards = islist(outcome_def) ? outcome_def["rewards"] : null
	if (islist(rewards))
		for (var/list/rw in rewards)
			var/chance = isnum(rw["chance"]) ? rw["chance"] : 0.5
			if (guaranteed_drops || prob(chance * 100))
				var/res_id = rw["research_material_id"]
				var/qty = isnum(rw["quantity"]) ? rw["quantity"] : 1
				ia_spawn_research_drop(res_id, qty, researcher, S)
				drops_out += list(list("research_material_id" = res_id, "quantity" = qty))

	if (tier == "close_match" || tier == "partial_match")
		ia_discover_variant(researcher, C.target_knowledge, IA_DISCOVER_RESEARCH_CLUE)

	researcher.add_expertise(disc, tier == "close_match" ? 1.5 : (tier == "partial_match" ? 0.75 : 0.25))

	var/list/journal_entry = list(
		"knowledge_id" = C.target_knowledge,
		"contract_id" = C.id,
		"character_id" = researcher.ia_char_id,
		"match_tier" = tier,
		"matches" = matches,
		"total_params" = total,
		"parameters" = submitted_params.Copy(),
		"observation" = observation,
		"drops" = drops_out,
	)
	LAZYADD(researcher.research_journal, list(journal_entry))
	ia_event_bridge().emit_event("research.trial", "trial:[C.id]:[researcher.ia_char_id]:[length(researcher.research_journal)]", journal_entry)

	return list(
		"ok" = TRUE,
		"match_tier" = tier,
		"matches" = matches,
		"total_params" = total,
		"observation" = observation,
		"drops" = drops_out,
		"journal_index" = length(researcher.research_journal),
	)
