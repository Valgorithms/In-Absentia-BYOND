// Contract & World Simulation Subsystem (SScontracts):
// Fast tick (20ds = 2s), slow tick (600ds = 60s), and deterministic lazy catch-up on region wake.

var/global/datum/subsystem/ia_contracts/SSia_contracts = null

/proc/ia_contracts_ss()
#ifdef SPACEMAN_DMM
	set SpacemanDMM_return_type = /datum/subsystem/ia_contracts
#endif
	if (SSia_contracts && !QDELETED(SSia_contracts))
		return SSia_contracts
	var/datum/scheduler/M = scheduler()
	if (M && M.subsystems)
		var/datum/subsystem/ia_contracts/found = M.get(/datum/subsystem/ia_contracts)
		if (found && !QDELETED(found))
			SSia_contracts = found
			return SSia_contracts
	SSia_contracts = new /datum/subsystem/ia_contracts
	SSia_contracts.Initialize()
	SSia_contracts.initialized = TRUE
	return SSia_contracts

/datum/subsystem/ia_contracts
	name = "IA Contracts"
	wait = IA_CONTRACT_FAST_WAIT_DS
	priority = 40
	init_order = 20
	var/last_tick_time = 0
	var/last_tick_epoch_ms = 0
	var/slow_accumulator_seconds = 0
	var/total_simulated_seconds = 0

/datum/subsystem/ia_contracts/Initialize()
	SSia_contracts = src
	last_tick_time = world.time
	last_tick_epoch_ms = world.realtime * 100
	return SS_INIT_SUCCESS

/datum/subsystem/ia_contracts/fire(resumed = FALSE)
	SHOULD_NOT_SLEEP(TRUE)
	if (core_hooks().save_in_progress() || core_hooks().load_in_progress())
		return
	var/elapsed_ds = max(wait, world.time - last_tick_time)
	last_tick_time = world.time
	last_tick_epoch_ms = world.realtime * 100
	step_simulation(elapsed_ds / 10)

/// Advances stamina regeneration, active/paused contracts, and slow-tick world maintenance by delta_seconds.
/datum/subsystem/ia_contracts/proc/step_simulation(delta_seconds)
	if (!isnum(delta_seconds) || delta_seconds <= 0)
		return
	var/scale = round_rules().setting("time_scale", 1.0)
	if (!isnum(scale) || scale <= 0)
		scale = 1.0
	var/dt = delta_seconds * scale
	total_simulated_seconds += dt

	// 1. Regenerate stamina, tick buffs, advance mortal aging, and evaluate standing orders for idle citizens.
	for (var/mob/living/ia_citizen/C in repository("characters").all())
		if (QDELETED(C) || !C.alive)
			continue
		C.tick_buffs(dt)
		C.regen_stamina(dt)
		C.advance_age(dt)
		if (C.alive && islist(C.standing_orders) && C.standing_orders["enabled"])
			C.tick_standing_orders()

	// 2. Tick all active and paused contracts.
	for (var/datum/ia_contract/ctr in ia_contracts_repo().all())
		if (QDELETED(ctr))
			continue
		if (ctr.status == IA_STATUS_ACTIVE || ctr.status == IA_STATUS_PAUSED)
			ctr.tick_contract(dt)

	// 3. Slow tick every 60 simulated seconds (600ds equivalent).
	slow_accumulator_seconds += dt
	var/slow_interval = IA_CONTRACT_SLOW_WAIT_DS / 10
	while (slow_accumulator_seconds >= slow_interval)
		slow_accumulator_seconds -= slow_interval
		run_slow_tick(slow_interval)

/datum/subsystem/ia_contracts/proc/run_slow_tick(interval_seconds = 60)
	var/minutes = interval_seconds / 60
	for (var/datum/ia_zone/Z in ia_zones_repo().all())
		if (QDELETED(Z))
			continue
		var/obj/structure/ia_chalice/Ch = Z.get_chalice()
		if (Ch && !QDELETED(Ch))
			Ch.drain_charge(IA_CHALICE_DRAIN_PER_MIN * minutes * Z.office_chalice_decay_mult())
		Z.add_mana(0.5 * minutes)
		ia_event_bridge().emit_event("zone.sync", "zone_sync:[Z.zone_id]:[round(total_simulated_seconds)]", Z.snapshot())

/// Deterministic lazy catch-up after region sleep (Doorman) or server restart.
/// Steps in bounded 5-second slices so stamina depletion, regen, auto-resume, and completion stay exact.
/datum/subsystem/ia_contracts/proc/catch_up_elapsed(delta_seconds, step_size = 5)
	if (!isnum(delta_seconds) || delta_seconds <= 0)
		return 0
	var/remaining = delta_seconds
	var/slice = max(1, step_size)
	var/steps = 0
	while (remaining > 0)
		var/dt = min(slice, remaining)
		step_simulation(dt)
		remaining -= dt
		steps++
	return steps
