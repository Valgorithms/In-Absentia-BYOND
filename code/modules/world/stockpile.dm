// Physical stockpiles holding materials, crafted goods, and tradeable research materials
// with atomic all-or-nothing reservation for contracts.

/obj/structure
	icon = 'icons/ia_structures.dmi'
	density = TRUE
	var/anchored = TRUE

/obj/structure/ia_stockpile
	name = "Settlement Stockpile"
	icon_state = "stockpile"
	var/stockpile_id = null
	var/zone_id = "ironhaven"
	var/building_id = null

/obj/structure/ia_stockpile/New(loc, p_id = null, p_zone = "ironhaven", p_building = null)
	..()
	stockpile_id = p_id || "stockpile_[persistent_id_of(src)]"
	zone_id = p_zone
	building_id = p_building

/obj/structure/ia_stockpile/proc/deposit_material(mat_id, qty = 1)
	qty = round(qty)
	if (!istext(mat_id) || qty <= 0)
		return null
	for (var/obj/item/ia_material/M in contents)
		if (!M.is_reserved() && M.item_id == mat_id && M.quantity + qty <= M.max_stack)
			M.quantity += qty
			return M
	var/obj/item/ia_material/created = new(src, mat_id, qty)
	created.ia_storey = ia_storey
	return created

/obj/structure/ia_stockpile/proc/deposit_research_material(res_id, qty = 1)
	qty = round(qty)
	if (!istext(res_id) || qty <= 0)
		return null
	for (var/obj/item/ia_research_material/R in contents)
		if (!R.is_reserved() && R.item_id == res_id && R.quantity + qty <= R.max_stack)
			R.quantity += qty
			return R
	var/obj/item/ia_research_material/created = new(src, res_id, qty)
	created.ia_storey = ia_storey
	return created

/obj/structure/ia_stockpile/proc/deposit_item(obj/item/I)
	if (!istype(I) || QDELETED(I))
		return FALSE
	I.loc = src
	I.ia_storey = ia_storey
	return TRUE

/obj/structure/ia_stockpile/proc/available_count(target_item_id)
	var/total = 0
	for (var/obj/item/I in contents)
		if (QDELETED(I) || I.is_reserved())
			continue
		if (I.item_id == target_item_id || I.recipe_id == target_item_id)
			total += I.quantity
	return total

/// Checks whether every key -> qty in requirements is currently unreserved in this stockpile (and optional mob).
/obj/structure/ia_stockpile/proc/has_all_available(list/requirements, mob/holder = null)
	if (!islist(requirements) || !length(requirements))
		return TRUE
	for (var/req_id in requirements)
		var/need = requirements[req_id]
		if (!isnum(need) || need <= 0)
			continue
		var/have = available_count(req_id)
		if (holder && !QDELETED(holder))
			for (var/obj/item/I in holder.contents)
				if (!QDELETED(I) && !I.is_reserved() && (I.item_id == req_id || I.recipe_id == req_id))
					have += I.quantity
		if (have < need)
			return FALSE
	return TRUE

/// Atomically reserves all requested materials across stockpile (and optional mob).
/// Returns a list of /datum/lazy_ref to the reserved physical items, or null if insufficient.
/obj/structure/ia_stockpile/proc/reserve_items(list/requirements, contract_id, mob/holder = null)
	if (!islist(requirements) || !length(requirements))
		return list()
	if (!has_all_available(requirements, holder))
		return null
	var/list/reserved_refs = list()
	for (var/req_id in requirements)
		var/remaining = round(requirements[req_id])
		if (remaining <= 0)
			continue
		var/list/containers = list(src)
		if (holder && !QDELETED(holder))
			containers += holder
		for (var/atom/C in containers)
			if (remaining <= 0)
				break
			for (var/obj/item/I in C.contents.Copy())
				if (remaining <= 0)
					break
				if (QDELETED(I) || I.is_reserved())
					continue
				if (I.item_id != req_id && I.recipe_id != req_id)
					continue
				if (I.quantity <= remaining)
					I.reserve_for(contract_id)
					remaining -= I.quantity
					reserved_refs += lazy_ref(I)
				else
					var/obj/item/slice = I.split_stack(remaining)
					if (slice)
						slice.reserve_for(contract_id)
						remaining = 0
						reserved_refs += lazy_ref(slice)
	return reserved_refs

/// Immediately consumes non-refundable startup or continuation items. Returns TRUE if paid.
/obj/structure/ia_stockpile/proc/consume_unreserved(list/requirements, mob/holder = null)
	if (!islist(requirements) || !length(requirements))
		return TRUE
	if (!has_all_available(requirements, holder))
		return FALSE
	var/list/refs = reserve_items(requirements, "instant_[world.realtime]_[rand(1, 99999)]", holder)
	if (isnull(refs))
		return FALSE
	consume_reserved(refs, null)
	return TRUE

/// Consumes previously reserved items when a contract resolves or fails.
/obj/structure/ia_stockpile/proc/consume_reserved(list/reserved_refs, contract_id)
	if (!islist(reserved_refs))
		return
	for (var/datum/lazy_ref/R in reserved_refs)
		var/obj/item/I = R.resolve()
		if (istype(I) && !QDELETED(I))
			if (!contract_id || I.reserved_contract_id == contract_id)
				qdel(I)

/// Releases reserved items on cancellation, applying progress-scaled recovery (0.0 .. 1.0).
/// Returns an assoc list of item_id -> recovered_quantity.
/obj/structure/ia_stockpile/proc/release_reserved(list/reserved_refs, contract_id, recover_fraction = 1.0)
	var/list/recovered = list()
	if (!islist(reserved_refs))
		return recovered
	recover_fraction = clamp(recover_fraction, 0, 1)
	for (var/datum/lazy_ref/R in reserved_refs)
		var/obj/item/I = R.resolve()
		if (!istype(I) || QDELETED(I))
			continue
		if (contract_id && I.reserved_contract_id != contract_id)
			continue
		var/keep_qty = round(I.quantity * recover_fraction)
		if (keep_qty <= 0)
			qdel(I)
		else
			I.quantity = keep_qty
			I.release_reservation(contract_id)
			recovered[I.item_id] = (recovered[I.item_id] || 0) + keep_qty
	return recovered

/obj/structure/ia_stockpile/proc/snapshot()
	var/list/avail = list()
	var/list/res = list()
	for (var/obj/item/I in contents)
		if (QDELETED(I))
			continue
		var/key = I.item_id || I.name
		if (I.is_reserved())
			res[key] = (res[key] || 0) + I.quantity
		else
			avail[key] = (avail[key] || 0) + I.quantity
	return list(
		"stockpile_id" = stockpile_id,
		"zone_id" = zone_id,
		"building_id" = building_id,
		"available" = avail,
		"reserved" = res,
	)
