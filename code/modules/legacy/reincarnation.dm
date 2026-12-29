// Generational Legacy, Mortal Aging Arc, Anti-Exploit Retirement, and Ancestral Soul Echoes.

/mob/living/ia_citizen
	var/age_seconds = 0
	var/life_stage = IA_LIFE_YOUTH
	var/longevity_extension_seconds = 0
	var/attuned_echo_id = null

/// Advances mortal aging and updates life_stage (YOUTH -> PRIME -> VETERAN -> ELDER -> natural passing).
/mob/living/ia_citizen/proc/advance_age(delta_seconds)
	if (!alive || !isnum(delta_seconds) || delta_seconds <= 0)
		return life_stage
	age_seconds += delta_seconds
	var/passing_at = IA_AGE_PASSING_SEC + max(0, longevity_extension_seconds)
	if (age_seconds >= passing_at)
		ia_process_character_end(src, FALSE, "natural_old_age")
		return life_stage
	if (age_seconds >= IA_AGE_ELDER_SEC)
		life_stage = IA_LIFE_ELDER
	else if (age_seconds >= IA_AGE_VETERAN_SEC)
		life_stage = IA_LIFE_VETERAN
	else if (age_seconds >= IA_AGE_PRIME_SEC)
		life_stage = IA_LIFE_PRIME
	else
		life_stage = IA_LIFE_YOUTH
	return life_stage

/// Elders gain +20% bonus to INT, WIS, and formal Mentorship.
/mob/living/ia_citizen/proc/elder_mental_multiplier()
	return life_stage == IA_LIFE_ELDER ? 1.2 : 1.0

/// Applies elixir_of_longevity:distilled to extend an Elder's mortal lifespan.
/mob/living/ia_citizen/proc/extend_longevity(extra_seconds = 28800)
	if (!alive || !isnum(extra_seconds) || extra_seconds <= 0)
		return longevity_extension_seconds
	longevity_extension_seconds += extra_seconds
	return longevity_extension_seconds

/// Returns list("discipline", "expertise") for the citizen's highest discipline expertise.
/mob/living/ia_citizen/proc/peak_expertise()
	var/best_disc = "smithing"
	var/best_val = 0
	if (islist(expertise))
		for (var/d in expertise)
			if (isnum(expertise[d]) && expertise[d] > best_val)
				best_val = expertise[d]
				best_disc = d
	return list("discipline" = best_disc, "expertise" = best_val)

/// Processes permanent death or voluntary retirement for citizen C.
/// Wave A exploit fix: requires wu_earned_total >= IA_RETIRE_MIN_WU (120) or Elder age before granting
/// retirement prestige / bonus SP; 0-work retirement refunds invested SP only (0 prestige, 0 bonus SP).
/proc/ia_process_character_end(mob/living/ia_citizen/C, is_retirement = TRUE, reason = null)
	if (!istype(C) || QDELETED(C))
		return list("ok" = FALSE, "code" = "CHARACTER_NOT_FOUND", "detail" = "Character not found.")
	if (!C.alive)
		return list("ok" = FALSE, "code" = "ALREADY_ENDED", "detail" = "Character has already died or retired.")

	// 1. Preserve all character Knowledge permanently in the Account Knowledge Library.
	var/list/known = C.known_knowledge_list()
	if (C.account_id)
		var/acc_scope = C.account_tech_scope()
		for (var/k in known)
			tech_levels().unlock(acc_scope, k, IA_KNOWLEDGE_LEGACY)

	// 2. Cancel any active/paused contracts owned by C, and withdraw from others.
	for (var/datum/ia_contract/ctr in ia_contracts_repo().all())
		if (ctr.status in list(IA_STATUS_COMPLETED, IA_STATUS_FAILED, IA_STATUS_CANCELLED))
			continue
		if (ctr.owner_char_id == C.ia_char_id)
			ctr.cancel(C.ia_char_id, is_retirement ? "owner_retired" : "owner_died")
		else if (C.ia_char_id in ctr.contributors)
			ctr.withdraw_contributor(C.ia_char_id)

	// 3. Query Town Hall Chalice resurrection stability (0.25 .. 1.0) + Eternal Hearth national bonus.
	var/datum/ia_zone/Z = ia_zone_get(C.zone_id)
	var/obj/structure/ia_chalice/Ch = Z ? Z.get_chalice() : null
	var/stability = Ch ? Ch.resurrection_stability() : 0.5
	var/gw_stab = ia_great_works_bonus("resurrection_stability_bonus")
	if (isnum(gw_stab) && gw_stab > 0)
		stability = clamp(stability + gw_stab, 0, 1)

	// 4. Anti-exploit Skillpoint refund & progressive prestige conversion (Wave A).
	var/refund = max(0, C.skillpoints_invested)
	var/eligible_retirement = (C.wu_earned_total >= IA_RETIRE_MIN_WU) || (C.life_stage == IA_LIFE_ELDER)
	var/prestige_gained = 0
	var/bonus_skillpoints = 0

	if (is_retirement)
		if (eligible_retirement)
			var/prestige_from_xp = round(C.xp_total * 0.25 * stability, 0.1)
			var/retirement_bonus = round(50 * stability, 0.1)
			prestige_gained = round(prestige_from_xp + retirement_bonus, 0.1)
			// Progressive sqrt curve prevents linear alt-cycling inflation.
			bonus_skillpoints = prestige_gained > 0 ? round(sqrt(prestige_gained / 25)) : 0
		else
			// 0-work / below-threshold retirement: refund invested SP only, zero prestige / zero bonus SP.
			prestige_gained = 0
			bonus_skillpoints = 0
	else
		if (C.xp_total > 0 && C.wu_earned_total > 0)
			prestige_gained = round(C.xp_total * 0.10 * stability, 0.1)
			bonus_skillpoints = prestige_gained > 0 ? round(sqrt(prestige_gained / 25)) : 0

	C.alive = FALSE
	C.retired = is_retirement ? TRUE : FALSE

	// 5. Wave C: Record an Ancestral Soul Echo for veteran masters (expertise >= 60) or raid defense heroes!
	var/list/peak = C.peak_expertise()
	var/list/soul_echo = null
	if (peak["expertise"] >= 60 || reason == "raid_defense_death" || reason == "natural_old_age")
		var/echo_id = "echo_[C.ia_char_id]_[world.realtime]"
		soul_echo = list(
			"echo_id" = echo_id,
			"account_id" = C.account_id,
			"character_id" = C.ia_char_id,
			"name" = C.name,
			"life_stage" = C.life_stage,
			"discipline" = peak["discipline"],
			"expertise" = peak["expertise"],
			"reason" = reason || (is_retirement ? "veteran_retirement" : "heroic_end"),
			"bonus" = list(
				"discipline" = peak["discipline"],
				"efficiency_bonus" = round(clamp(0.05 + peak["expertise"] * 0.001, 0.05, 0.15), 0.01),
				"expertise_gain_mult" = 1.15,
			),
		)
		ia_event_bridge().emit_event("soul_echo.recorded", "soul_echo:[C.ia_char_id]", soul_echo)
		ia_record_chronicle("soul_echo", "Ancestral Echo of [C.name]", "[C.name] ([C.life_stage]) left a resonant [peak["discipline"]] echo upon passing.", C.zone_id, C.ia_char_id, soul_echo)

	var/event_name = is_retirement ? "character.retired" : "character.died"
	var/idem_key = "legacy:[C.ia_char_id]:[is_retirement ? "retire" : "death"]"
	var/list/receipt = list(
		"character_id" = C.ia_char_id,
		"account_id" = C.account_id,
		"zone_id" = C.zone_id,
		"kind" = is_retirement ? "retirement" : "death",
		"reason" = reason || (is_retirement ? "voluntary_retirement" : "mortal_death"),
		"life_stage" = C.life_stage,
		"eligible_for_prestige" = eligible_retirement ? TRUE : FALSE,
		"resurrection_stability" = stability,
		"skillpoints_refunded" = refund,
		"prestige_gained" = prestige_gained,
		"bonus_skillpoints" = bonus_skillpoints,
		"wu_earned_total" = C.wu_earned_total,
		"xp_total" = C.xp_total,
		"knowledge_archived" = known,
		"soul_echo" = soul_echo,
	)
	ia_event_bridge().emit_event(event_name, idem_key, receipt)
	return list("ok" = TRUE, "receipt" = receipt)
