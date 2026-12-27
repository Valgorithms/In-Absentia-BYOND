// Outbound HTTP & signed World -> ReactPHP Sidecar event bridge (/internal/world-events).

var/global/datum/ia_event_bridge/ia_event_bridge_instance = null

/// Returns the world event bridge singleton, made on first use.
/proc/ia_event_bridge()
#ifdef SPACEMAN_DMM
	set SpacemanDMM_return_type = /datum/ia_event_bridge
#endif
	if (!ia_event_bridge_instance)
		ia_event_bridge_instance = new /datum/ia_event_bridge
	return ia_event_bridge_instance

/// Routes HTTP requests through civ13-core's proc-http sidecar when ready, failing closed otherwise.
/proc/ia_sidecar_http(method, url, body = "", list/headers = null)
	var/datum/sidecar_http/S = core_sidecar_http()
	if (S && S.is_ready() && S.should_route_url(url))
		var/list/res = S.send_request(method, url, body, headers)
		if (islist(res) && res["ok"])
			return res["body"]
		return null
	return null

/datum/ia_event_bridge
	var/gateway_events_url = null
	var/tmp/webhook_token = null
	var/tmp/list/recent_events = null
	var/max_recent = 200
	var/serial = 0

/datum/ia_event_bridge/proc/configure(url, token)
	gateway_events_url = istext(url) && length(url) ? url : null
	webhook_token = istext(token) && length(token) ? token : null
	return enabled()

/datum/ia_event_bridge/proc/enabled()
	return gateway_events_url && webhook_token ? TRUE : FALSE

/// Emits a structured World -> Sidecar event matching POST /internal/world-events.
/// Always records the envelope in recent_events for audit/smoke inspection.
/datum/ia_event_bridge/proc/emit_event(event_name, idempotency_key, list/payload)
	if (!istext(event_name) || !length(event_name))
		return null
	serial++
	var/idem = (istext(idempotency_key) && length(idempotency_key)) ? idempotency_key : "[event_name]:[world.realtime]:[serial]"
	var/list/envelope = list(
		"event" = event_name,
		"idempotency_key" = idem,
		"payload" = islist(payload) ? payload : list(),
	)
	LAZYINITLIST(recent_events)
	recent_events += list(envelope)
	if (recent_events.len > max_recent)
		recent_events.Cut(1, 2)
	if (enabled())
		var/list/headers = list(
			"Content-Type" = "application/json",
			"X-Webhook-Token" = webhook_token,
		)
		ia_sidecar_http("POST", gateway_events_url, json_encode(envelope), headers)
	if (discord_bridge().enabled())
		var/method_name = replacetext(event_name, ".", "_")
		if (discord_bridge().valid_method(method_name))
			discord_bridge().send(method_name, envelope)
	return envelope

/datum/ia_event_bridge/proc/events_of_type(event_name)
	. = list()
	if (!islist(recent_events))
		return
	for (var/list/E in recent_events)
		if (E["event"] == event_name)
			. += list(E)
