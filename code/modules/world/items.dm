// Physical items: raw materials, crafted items (with quality/variant metadata), and tradeable research materials.

/obj/item
	icon = 'icons/ia_items.dmi'
	icon_state = "material"
	var/item_id = null
	var/item_kind = "material"
	var/quantity = 1
	var/max_stack = 50
	var/unit_weight = 1.0
	var/quality = IA_QUALITY_COMMON
	var/variant = null
	var/recipe_id = null
	var/mana_capacity = 10
	// Persistent contract ID reserving this physical item stack (plain text, zero raw object refs).
	var/reserved_contract_id = null

/obj/item/proc/total_weight()
	return max(0, unit_weight) * max(1, quantity)

/obj/item/proc/is_reserved()
	return istext(reserved_contract_id) && length(reserved_contract_id) ? TRUE : FALSE

/obj/item/proc/reserve_for(contract_id)
	if (!istext(contract_id) || !length(contract_id))
		return FALSE
	if (is_reserved() && reserved_contract_id != contract_id)
		return FALSE
	reserved_contract_id = contract_id
	return TRUE

/obj/item/proc/release_reservation(contract_id)
	if (!is_reserved())
		return TRUE
	if (contract_id && reserved_contract_id != contract_id)
		return FALSE
	reserved_contract_id = null
	return TRUE

/// Blocks pickup/extraction when reserved by an active or paused contract, or when a signal cancels it.
/obj/item/proc/can_pickup(mob/user)
	if (is_reserved())
		return FALSE
	if (SEND_SIGNAL(src, COMSIG_ITEM_PRE_PICKUP, user) & COMPONENT_CANCEL_PICKUP)
		return FALSE
	return TRUE

/obj/item/proc/split_stack(take_qty)
	take_qty = round(take_qty)
	if (take_qty <= 0 || take_qty >= quantity)
		return null
	quantity -= take_qty
	var/obj/item/copy = new type(loc)
	copy.name = name
	copy.icon = icon
	copy.icon_state = icon_state
	copy.item_id = item_id
	copy.item_kind = item_kind
	copy.quantity = take_qty
	copy.max_stack = max_stack
	copy.unit_weight = unit_weight
	copy.quality = quality
	copy.variant = variant
	copy.recipe_id = recipe_id
	copy.mana_capacity = mana_capacity
	copy.ia_storey = ia_storey
	return copy

/obj/item/proc/snapshot()
	return list(
		"persistent_id" = persistent_id_of(src),
		"item_id" = item_id,
		"name" = name,
		"item_kind" = item_kind,
		"quantity" = quantity,
		"weight" = total_weight(),
		"quality" = quality,
		"variant" = variant,
		"recipe_id" = recipe_id,
		"reserved_by" = reserved_contract_id,
	)

/obj/item/ia_material
	item_kind = "material"

/obj/item/ia_material/New(loc, mat_id = null, qty = 1)
	..()
	if (istext(mat_id) && length(mat_id))
		configure_material(mat_id, qty)

/obj/item/ia_material/proc/configure_material(mat_id, qty = 1)
	item_id = mat_id
	quantity = max(1, round(qty))
	var/list/def = ia_gamedata().material(mat_id)
	if (islist(def))
		name = def["name"] || mat_id
		unit_weight = isnum(def["weight"]) ? def["weight"] : 1.0
		max_stack = isnum(def["max_stack"]) ? def["max_stack"] : 50
		mana_capacity = isnum(def["mana_capacity"]) ? def["mana_capacity"] : 10
	else
		name = mat_id
	if (mat_id == "iron_ingot")
		icon_state = "ingot"
	else if (mat_id == "mana_crystal")
		icon_state = "mana_crystal"
	else
		icon_state = "material"

/obj/item/ia_crafted
	item_kind = "crafted"
	icon_state = "sword"
	max_stack = 10

/obj/item/ia_crafted/New(loc, p_item_id = null, p_variant = null, p_quality = IA_QUALITY_COMMON, qty = 1, p_recipe_id = null)
	..()
	item_id = p_item_id
	variant = p_variant
	quality = p_quality || IA_QUALITY_COMMON
	quantity = max(1, round(qty))
	recipe_id = p_recipe_id || (p_variant ? "[p_item_id]:[p_variant]" : p_item_id)
	if (p_item_id)
		name = "[quality] [p_item_id][p_variant ? " ([p_variant])" : ""]"
	if (p_item_id == "iron_ingot")
		icon_state = "ingot"
		unit_weight = 4.5
		max_stack = 50
	else
		icon_state = "sword"
		unit_weight = 3.5

/obj/item/ia_research_material
	item_kind = "research_material"
	icon_state = "research_note"
	unit_weight = 0.1
	max_stack = 100

/obj/item/ia_research_material/New(loc, res_id = null, qty = 1)
	..()
	if (istext(res_id) && length(res_id))
		configure_research(res_id, qty)

/obj/item/ia_research_material/proc/configure_research(res_id, qty = 1)
	item_id = res_id
	quantity = max(1, round(qty))
	var/list/def = ia_gamedata().research_material(res_id)
	if (islist(def))
		name = def["name"] || res_id
		unit_weight = isnum(def["weight"]) ? def["weight"] : 0.1
		max_stack = isnum(def["max_stack"]) ? def["max_stack"] : 100
	else
		name = res_id
