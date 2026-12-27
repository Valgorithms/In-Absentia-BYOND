// Generational Legacy & Guild Mage Reincarnation:
// Permanent death & voluntary retirement conversion emitting signed receipts to the sidecar/bridge.

/// Processes permanent death or voluntary retirement for citizen C.
/// Syncs all character Knowledge into account:<id> tech_levels(), cancels active contracts,
/// computes Skillpoint refund + prestige XP conversion scaled by Chalice resurrection stability,
/// and emits a signed character.retired or character.died receipt.
/proc/ia_process_character_end(mob/living/ia_citizen/C, is_retirement = TRUE, reason = null)
	if (!istype(C) || QDELETED(C))
		return list("ok" = FALSE, "code" = "CHARACTER_NOT_FOUND", "detail" = "Character not found.")
	if (!C.alive)
		return list("ok" = FALSE, "code" = "ALREADY_ENDED", "detail" = "Character has already died or retired.")

	// 1. Ensure all character Knowledge is preserved permanently in the Account Knowledge Library.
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

	// 3. Query Town Hall Chalice resurrection stability (0.25 .. 1.0).
	var/datum/ia_zone/Z = ia_zone_get(C.zone_id)
	var/obj/structure/ia_chalice/Ch = Z ? Z.get_chalice() : null
	var/stability = Ch ? Ch.resurrection_stability() : 0.5

	// 4. Compute Skillpoint refund & prestige conversion (Game Design §7.6).
	var/refund = max(0, C.skillpoints_invested)
	var/prestige_from_xp = is_retirement ? round(C.xp_total * 0.25 * stability, 0.1) : round(C.xp_total * 0.10 * stability, 0.1)
	var/retirement_bonus = is_retirement ? round(50 * stability, 0.1) : 0
	var/prestige_gained = round(prestige_from_xp + retirement_bonus, 0.1)
	var/bonus_skillpoints = round(prestige_gained / 50)

	C.alive = FALSE
	C.retired = is_retirement ? TRUE : FALSE

	var/event_name = is_retirement ? "character.retired" : "character.died"
	var/idem_key = "legacy:[C.ia_char_id]:[is_retirement ? "retire" : "death"]"
	var/list/receipt = list(
		"character_id" = C.ia_char_id,
		"account_id" = C.account_id,
		"zone_id" = C.zone_id,
		"kind" = is_retirement ? "retirement" : "death",
		"reason" = reason || (is_retirement ? "voluntary_retirement" : "mortal_death"),
		"resurrection_stability" = stability,
		"skillpoints_refunded" = refund,
		"prestige_gained" = prestige_gained,
		"bonus_skillpoints" = bonus_skillpoints,
		"wu_earned_total" = C.wu_earned_total,
		"xp_total" = C.xp_total,
		"knowledge_archived" = known,
	)
	ia_event_bridge().emit_event(event_name, idem_key, receipt)
	return list("ok" = TRUE, "receipt" = receipt)
