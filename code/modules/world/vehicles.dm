// Fuel-burning Supply Wagons (integrated with core/modules/vehicles/turn_swing.dm)
// and Playable Mount Species riding helpers (ironhoof_strider halving rider weight).

/obj/vehicle
	icon = 'icons/ia_structures.dmi'
	icon_state = "stockpile"
	density = TRUE
	var/anchored = FALSE

/obj/vehicle/ia_wagon
	name = "Ironhaven Supply Wagon"
	icon_state = "stockpile"
	var/wagon_id = null
	var/fuel_units = 20
	var/fuel_per_move = 1
	var/cargo_capacity = 400
	LAZY_VAR(/mob/living/ia_citizen, driver)

/obj/vehicle/ia_wagon/New(loc, p_id = null)
	..()
	wagon_id = p_id || "wagon_[persistent_id_of(src)]"

/obj/vehicle/ia_wagon/Destroy(force = FALSE)
	SET_LAZY(driver, null)
	return ..()

/// Marks the wagon hull as turning cleanly under core/modules/vehicles/turn_swing.dm.
/obj/vehicle/ia_wagon/turn_swing_turns()
	return TRUE

/obj/vehicle/ia_wagon/proc/cargo_weight()
	var/total = 0
	for (var/obj/item/I in contents)
		if (!QDELETED(I))
			total += I.total_weight()
	return round(total, 0.1)

/obj/vehicle/ia_wagon/proc/load_cargo(obj/item/I)
	if (!istype(I) || QDELETED(I) || I.is_reserved())
		return FALSE
	if (cargo_weight() + I.total_weight() > cargo_capacity)
		return FALSE
	I.loc = src
	I.ia_storey = ia_storey
	return TRUE

/obj/vehicle/ia_wagon/proc/board_driver(mob/living/ia_citizen/C)
	if (!istype(C) || QDELETED(C) || !C.alive)
		return FALSE
	SET_LAZY(driver, C)
	C.loc = loc
	C.ia_storey = ia_storey
	return TRUE

/obj/vehicle/ia_wagon/proc/leave_driver()
	SET_LAZY(driver, null)
	return TRUE

/// Turns the wagon by angle (90 or -90) using civ13-core turn_swing() and burns 1 fuel unit.
/obj/vehicle/ia_wagon/proc/turn_wagon(angle = 90)
	if (fuel_units < fuel_per_move)
		return FALSE
	fuel_units -= fuel_per_move
	dir = turn(dir, angle)
	var/turf/T = turf_of(src)
	if (T)
		turn_swing(src, T.x, T.y, angle, turn_swing_time(2), TRUE, 2)
		if (driver && !QDELETED(driver))
			driver.dir = dir
			turn_swing(driver, T.x, T.y, angle, turn_swing_time(2), FALSE, 2)
	return TRUE

/obj/vehicle/ia_wagon/proc/refuel(units)
	if (!isnum(units) || units <= 0)
		return fuel_units
	fuel_units += round(units)
	return fuel_units

// --- Rideable Mount Species Helpers (zero raw persistent refs via LAZY_VAR) ---

/mob/living/ia_citizen
	LAZY_VAR(/mob/living/ia_citizen, mounted_on)

/mob/living/ia_citizen/proc/mount_citizen(mob/living/ia_citizen/mount)
	if (!istype(mount) || QDELETED(mount) || mount == src || !mount.alive || !mount.can_be_mounted())
		return FALSE
	var/added_weight = mount.rider_weight_for(src)
	if (mount.carried_weight() + added_weight > mount.carry_capacity())
		return FALSE
	SET_LAZY(mounted_on, mount)
	loc = mount.loc
	ia_storey = mount.ia_storey
	return TRUE

/mob/living/ia_citizen/proc/dismount_citizen()
	SET_LAZY(mounted_on, null)
	return TRUE
