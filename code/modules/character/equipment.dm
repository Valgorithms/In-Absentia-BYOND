// Wave B & C: Citizen Equipment Slots (LAZY_VAR, zero raw refs), Tool Durability,
// and Fabled Heirlooms (history tracking on SUPERIOR+ items awakening permanent bonuses).

/obj/item
	var/equip_slot = null // "tool" | "weapon" | "ward" | "focus" | "pack"
	var/durability = 100
	var/max_durability = 100
	var/efficiency_bonus = 0
	var/defense_power = 0
	var/forged_by = null
	var/list/heirloom_owners = null
	var/heirloom_contracts = 0
	var/heirloom_raids = 0
	var/heirloom_awakened = FALSE
	var/active_runeword = null

/obj/item/ia_material/configure_material(mat_id, qty = 1)
	..()
	var/list/def = ia_gamedata().material(mat_id)
	if (islist(def))
		if (istext(def["equip_slot"]))
			equip_slot = def["equip_slot"]
		if (isnum(def["max_durability"]) && def["max_durability"] > 0)
			max_durability = def["max_durability"]
			durability = max_durability
		if (isnum(def["efficiency_bonus"]))
			efficiency_bonus = def["efficiency_bonus"]
		if (isnum(def["defense_power"]))
			defense_power = def["defense_power"]

/obj/item/proc/is_broken()
	return max_durability > 0 && durability <= 0

/obj/item/proc/apply_wear(amount = 1, in_mana_storm = FALSE)
	if (max_durability <= 0 || amount <= 0)
		return durability
	// Artisan's Tempo runeword self-mends during Mana Storms!
	if (in_mana_storm && active_runeword == "artisans_tempo")
		durability = min(max_durability, durability + 5)
		return durability
	var/wear = amount
	var/datum/component/mana_infused/MI = GetComponent(/datum/component/mana_infused)
	if (MI && islist(MI.runes) && ("rune_durability" in MI.runes))
		wear = max(0.25, wear * 0.75)
	durability = max(0, round(durability - wear, 0.1))
	return durability

/// Records a milestone deed on a SUPERIOR+ item; awakens Fabled Heirloom bonus after 5 contracts or 2 raids!
/proc/ia_record_heirloom_deed(obj/item/I, deed_kind = "contract", actor_id = null, zone_id = "ironhaven")
	if (!istype(I) || QDELETED(I))
		return FALSE
	var/rank = ia_gamedata().quality_rank(I.quality)
	if (rank < 4) // SUPERIOR = rank 4, EXCEPTIONAL = 5, MASTERWORK = 6
		return FALSE
	if (actor_id)
		LAZYINITLIST(I.heirloom_owners)
		I.heirloom_owners |= actor_id
	if (deed_kind == "raid")
		I.heirloom_raids++
	else
		I.heirloom_contracts++
	if (!I.heirloom_awakened && (I.heirloom_contracts >= 5 || I.heirloom_raids >= 2))
		I.heirloom_awakened = TRUE
		I.efficiency_bonus = round(I.efficiency_bonus + 0.08, 0.01)
		I.defense_power += 8
		var/list/payload = list(
			"persistent_id" = persistent_id_of(I),
			"item_id" = I.item_id,
			"name" = I.name,
			"quality" = I.quality,
			"forged_by" = I.forged_by || actor_id,
			"owners" = islist(I.heirloom_owners) ? I.heirloom_owners.Copy() : list(),
			"contracts_completed" = I.heirloom_contracts,
			"raids_defended" = I.heirloom_raids,
			"bonus" = list("efficiency_bonus" = 0.08, "defense_power" = 8),
		)
		ia_event_bridge().emit_event("heirloom.awakened", "heirloom:[persistent_id_of(I)]", payload)
		ia_record_chronicle("heirloom", "Fabled Heirloom Awakened: [I.name]", "[I.name] ([I.quality]) awakened after [I.heirloom_contracts] contracts and [I.heirloom_raids] raids.", zone_id, actor_id, payload)
		return TRUE
	return FALSE

// --- Citizen Equipment Slots (LAZY_VAR -> zero raw persistent refs!) -------

/mob/living/ia_citizen
	LAZY_VAR(/obj/item, equip_tool)
	LAZY_VAR(/obj/item, equip_weapon)
	LAZY_VAR(/obj/item, equip_ward)
	LAZY_VAR(/obj/item, equip_focus)
	LAZY_VAR(/obj/item, equip_pack)

/mob/living/ia_citizen/proc/equip_ia_item(obj/item/I, forced_slot = null)
	if (!istype(I) || QDELETED(I) || I.is_reserved())
		return list("ok" = FALSE, "code" = "INVALID_ITEM", "detail" = "Item is missing or reserved.")
	var/slot = forced_slot || I.equip_slot
	if (!istext(slot) || !(slot in list("tool", "weapon", "ward", "focus", "pack")))
		// Infer sensible default slot from item_id when not explicit.
		if (findtext("[I.item_id]", "sword") || findtext("[I.item_id]", "blade"))
			slot = "weapon"
		else if (findtext("[I.item_id]", "lantern") || findtext("[I.item_id]", "ward"))
			slot = "ward"
		else if (findtext("[I.item_id]", "focus"))
			slot = "focus"
		else
			slot = "tool"
	I.loc = src
	I.ia_storey = ia_storey
	switch (slot)
		if ("tool")
			SET_LAZY(equip_tool, I)
		if ("weapon")
			SET_LAZY(equip_weapon, I)
		if ("ward")
			SET_LAZY(equip_ward, I)
		if ("focus")
			SET_LAZY(equip_focus, I)
		if ("pack")
			SET_LAZY(equip_pack, I)
	return list("ok" = TRUE, "slot" = slot, "equipped" = I.snapshot(), "equipment" = equipment_snapshot())

/mob/living/ia_citizen/proc/unequip_ia_slot(slot)
	switch (slot)
		if ("tool")
			SET_LAZY(equip_tool, null)
		if ("weapon")
			SET_LAZY(equip_weapon, null)
		if ("ward")
			SET_LAZY(equip_ward, null)
		if ("focus")
			SET_LAZY(equip_focus, null)
		if ("pack")
			SET_LAZY(equip_pack, null)
		else
			return list("ok" = FALSE, "code" = "INVALID_SLOT", "detail" = "Unknown equipment slot [slot].")
	return list("ok" = TRUE, "slot" = slot, "equipped" = null, "equipment" = equipment_snapshot())

/mob/living/ia_citizen/proc/equipped_items_list()
	var/list/out = list()
	for (var/obj/item/I in list(equip_tool, equip_weapon, equip_ward, equip_focus, equip_pack))
		if (istype(I) && !QDELETED(I))
			out += I
	return out

/mob/living/ia_citizen/proc/equipped_efficiency_bonus()
	var/bonus = 0
	for (var/obj/item/I in equipped_items_list())
		if (!I.is_broken())
			bonus += I.efficiency_bonus
			if (I.active_runeword == "artisans_tempo")
				bonus += 0.10
	return round(clamp(bonus, 0, 0.5), 0.02)

/mob/living/ia_citizen/proc/equipped_defense_power()
	var/def = 0
	for (var/obj/item/I in equipped_items_list())
		if (!I.is_broken())
			def += I.defense_power
			if (I.active_runeword == "abyssal_siphon")
				def += 18
	return def

/mob/living/ia_citizen/proc/equipped_miasma_resist()
	var/resist = 0
	for (var/obj/item/I in equipped_items_list())
		if (!I.is_broken() && I.active_runeword == "beacon_of_the_watch")
			resist = max(resist, 0.5)
	return resist

/mob/living/ia_citizen/proc/apply_equipped_tool_wear(amount = 1)
	var/in_storm = (env_radiation_ss().solar_state == ENV_SOLAR_CME_STORM)
	if (istype(equip_tool) && !QDELETED(equip_tool))
		equip_tool.apply_wear(amount, in_storm)
		ia_record_heirloom_deed(equip_tool, "contract", ia_char_id, zone_id)
	if (istype(equip_focus) && !QDELETED(equip_focus))
		equip_focus.apply_wear(amount * 0.5, in_storm)
		ia_record_heirloom_deed(equip_focus, "contract", ia_char_id, zone_id)

/mob/living/ia_citizen/proc/equipment_snapshot()
	return list(
		"tool" = istype(equip_tool) && !QDELETED(equip_tool) ? equip_tool.snapshot() : null,
		"weapon" = istype(equip_weapon) && !QDELETED(equip_weapon) ? equip_weapon.snapshot() : null,
		"ward" = istype(equip_ward) && !QDELETED(equip_ward) ? equip_ward.snapshot() : null,
		"focus" = istype(equip_focus) && !QDELETED(equip_focus) ? equip_focus.snapshot() : null,
		"pack" = istype(equip_pack) && !QDELETED(equip_pack) ? equip_pack.snapshot() : null,
		"total_efficiency_bonus" = equipped_efficiency_bonus(),
		"total_defense_power" = equipped_defense_power(),
	)
