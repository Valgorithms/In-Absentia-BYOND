// Town Hall Chalice (ward aura via env_rad_source + resurrection stability),
// Miasma containment checks, and Mana Infusion / Rune Artificing component.

/obj/structure/ia_chalice
	name = "Town Hall Chalice"
	icon_state = "chalice"
	// Subtyped from /obj/structure/ia_workstation so contracts can target it cleanly.
	parent_type = /obj/structure/ia_workstation
	workstation_type = "town_hall_chalice"
	contributor_slots = 8
	var/mana_charge = IA_CHALICE_DEFAULT_CHARGE
	var/mana_capacity = IA_CHALICE_DEFAULT_CAPACITY
	var/base_ward_radius = IA_CHALICE_BASE_RADIUS
	var/base_ward_intensity = IA_CHALICE_BASE_INTENSITY
	var/datum/env_rad_source/ward_source = null
	var/low_warning_sent = FALSE

/obj/structure/ia_chalice/New(loc, p_id = "ironhaven_chalice", p_building = null, p_zone = "ironhaven")
	..()
	workstation_id = p_id
	workstation_type = "town_hall_chalice"
	building_id = p_building
	zone_id = p_zone
	var/turf/T = turf_of(src)
	if (T)
		ward_source = new /datum/env_rad_source(T.x, T.y, T.z, base_ward_intensity, base_ward_radius, ia_storey)
		env_rad_register_source(ward_source)
	sync_ward_aura()

/obj/structure/ia_chalice/Destroy(force = FALSE)
	if (ward_source)
		qdel(ward_source)
		ward_source = null
	return ..()

/obj/structure/ia_chalice/proc/charge_ratio()
	return clamp(mana_charge / max(1, mana_capacity), 0, 1)

/// Resurrection stability (0.25 .. 1.0) queried by Guild Mage Reincarnation Altar.
/obj/structure/ia_chalice/proc/resurrection_stability()
	return clamp(0.25 + 0.75 * charge_ratio(), 0, 1)

/obj/structure/ia_chalice/proc/sync_ward_aura()
	var/ratio = charge_ratio()
	icon_state = ratio >= IA_CHALICE_LOW_WARNING_RATIO ? "chalice" : "chalice_dim"
	if (ward_source && !QDELETED(ward_source))
		var/turf/T = turf_of(src)
		if (T)
			ward_source.set_pos(T.x, T.y, T.z, ia_storey)
		ward_source.intensity = base_ward_intensity * ratio
		ward_source.radius = max(1, round(base_ward_radius * ratio))
		ward_source.active = (mana_charge > 0 && is_functional()) ? TRUE : FALSE
	var/datum/ia_zone/Z = ia_zone_get(zone_id)
	if (Z)
		// Higher Chalice charge suppresses ambient zone Miasma pressure.
		Z.miasma_pressure = clamp(0.85 - 0.70 * ratio, 0.10, 0.90)
	if (ratio < IA_CHALICE_LOW_WARNING_RATIO && !low_warning_sent)
		low_warning_sent = TRUE
		ia_event_bridge().emit_event("zone.sync", "chalice_low:[zone_id]:[world.time]", list(
			"zone_id" = zone_id,
			"alert" = "chalice_low",
			"mana_charge" = mana_charge,
			"mana_capacity" = mana_capacity,
			"resurrection_stability" = resurrection_stability(),
		))
	else if (ratio >= IA_CHALICE_LOW_WARNING_RATIO)
		low_warning_sent = FALSE

/obj/structure/ia_chalice/proc/add_charge(amount)
	if (!isnum(amount) || amount <= 0)
		return mana_charge
	mana_charge = clamp(mana_charge + amount, 0, mana_capacity)
	sync_ward_aura()
	return mana_charge

/obj/structure/ia_chalice/proc/drain_charge(amount)
	if (!isnum(amount) || amount <= 0)
		return mana_charge
	mana_charge = clamp(mana_charge - amount, 0, mana_capacity)
	sync_ward_aura()
	return mana_charge

/obj/structure/ia_chalice/proc/chalice_snapshot()
	return list(
		"workstation_id" = workstation_id,
		"zone_id" = zone_id,
		"mana_charge" = mana_charge,
		"mana_capacity" = mana_capacity,
		"charge_ratio" = charge_ratio(),
		"ward_radius" = ward_source ? ward_source.radius : 0,
		"ward_intensity" = ward_source ? ward_source.intensity : 0,
		"resurrection_stability" = resurrection_stability(),
		"condition" = condition,
	)

// ---------------------------------------------------------------------------
// Mana Infusion & Rune Artificing Component

/datum/component/mana_infused
	dupe_mode = COMPONENT_DUPE_UNIQUE
	var/stored_mana = 0
	var/max_mana_capacity = 20
	var/list/runes = null
	var/ruptured = FALSE

/datum/component/mana_infused/Initialize(capacity = null)
	if (!istype(parent, /obj/item))
		return COMPONENT_INCOMPATIBLE
	var/obj/item/I = parent
	max_mana_capacity = isnum(capacity) && capacity > 0 ? capacity : max(1, I.mana_capacity)
	runes = list()

/datum/component/mana_infused/proc/rune_capacity_used()
	var/used = 0
	for (var/rune_id in runes)
		used += runes[rune_id]
	return used

/datum/component/mana_infused/proc/effective_capacity()
	return max(0, max_mana_capacity - rune_capacity_used())

/// Infuses mana into the parent item. Over-infusion triggers structural rupture,
/// releasing stored mana back into the zone's mana pool and emitting a local ward/mana pulse.
/datum/component/mana_infused/proc/infuse(amount, zone_id = "ironhaven")
	if (ruptured || !isnum(amount) || amount <= 0)
		return list("ok" = FALSE, "ruptured" = ruptured)
	stored_mana += amount
	if (stored_mana > effective_capacity() * IA_INFUSION_OVERCHARGE_RATIO)
		return rupture(zone_id)
	return list(
		"ok" = TRUE,
		"ruptured" = FALSE,
		"stored_mana" = stored_mana,
		"effective_capacity" = effective_capacity(),
	)

/// Applies a rune consuming mana capacity. Unbalanced runes trigger rupture.
/datum/component/mana_infused/proc/apply_rune(rune_id, mana_cost, zone_id = "ironhaven")
	if (ruptured || !istext(rune_id) || !isnum(mana_cost) || mana_cost <= 0)
		return list("ok" = FALSE, "ruptured" = ruptured)
	LAZYSET(runes, rune_id, mana_cost)
	if (rune_capacity_used() > max_mana_capacity || stored_mana > effective_capacity())
		return rupture(zone_id)
	return list(
		"ok" = TRUE,
		"ruptured" = FALSE,
		"rune_id" = rune_id,
		"remaining_capacity" = effective_capacity(),
	)

/datum/component/mana_infused/proc/rupture(zone_id = "ironhaven")
	ruptured = TRUE
	var/released = stored_mana
	stored_mana = 0
	var/datum/ia_zone/Z = ia_zone_get(zone_id)
	if (Z && released > 0)
		Z.add_mana(released)
	var/atom/A = parent
	var/turf/T = isturf(A) ? A : turf_of(A)
	if (T)
		var/datum/env_rad_source/pulse = new /datum/env_rad_source(
			T.x, T.y, T.z,
			IA_INFUSION_RUPTURE_PULSE_INTENSITY,
			IA_INFUSION_RUPTURE_PULSE_RADIUS,
			ismovable(A) ? storey_of(A) : 0,
		)
		env_rad_register_source(pulse)
		addtimer(CALLBACK(GLOBAL_PROC, GLOBAL_PROC_REF(ia_clear_rad_pulse), pulse), 30)
	if (istype(parent, /obj/item) && !QDELETED(parent))
		qdel(parent)
	return list("ok" = FALSE, "ruptured" = TRUE, "released_mana" = released)

/proc/ia_clear_rad_pulse(datum/env_rad_source/pulse)
	if (istype(pulse) && !QDELETED(pulse))
		qdel(pulse)
