<?php
/**
 * Metrics/after/Metrics_webhook
 *
 * Handles events dispatched by SafeServer's ClientMetrics when running
 * in --app mode. ClientMetrics already calls Metrics_Hit::registerUrl()
 * for page-level events and updates hit.finalState/extra for engagement
 * events, so this handler focuses on:
 *
 *   1. Recording goal conversions as Metrics_Conversion rows.
 *   2. Enriching the visit with tracker traits when a trackerId is present.
 *   3. Updating the visit's lastTime on engagement events (media, scroll)
 *      so the visit doesn't appear stale while the user is active.
 *
 * @param {array} $params from ClientMetrics::dispatchEvents()
 */
function Metrics_after_Metrics_webhook($params)
{
	$event     = $params['event'] ?? '';
	$base      = $params['base'] ?? '';
	$trackerId = $params['trackerId'] ?? '';
	$visitorId = $params['visitorId'] ?? '';
	$path      = $params['path'] ?? '';
	$dataArr   = $params['dataArr'] ?? array();

	if (!$event) return;

	// ── Goal conversions ──
	if ($base === 'goal') {
		$goalName = substr($event, 5); // strip "goal:"
		if ($goalName) {
			try {
				$visit = Metrics_Visit::current($trackerId ?: null);
				$conversion = new Metrics_Conversion();
				$conversion->visitId = $visit->id;
				$conversion->name = substr($goalName, 0, 63);
				$conversion->trackerId = $trackerId ?: null;
				$conversion->save(true);
			} catch (\Exception $e) {}
		}
	}

	// ── Keep visit alive on engagement events ──
	// Media checkpoints, scroll, dwell, and foreground events mean
	// the user is still active. Touch the visit's lastTime so session
	// timeout logic doesn't prematurely end it.
	$engagementBases = array(
		'media-checkpoint', 'media-play', 'media-pause', 'media-ended',
		'section', 'depth', 'dwell', 'foreground', 'click'
	);
	if (in_array($base, $engagementBases, true)) {
		try {
			$visit = Metrics_Visit::current($trackerId ?: null);
			if ($visit) {
				$visit->lastTime = Db::now();
				$visit->save(true);
			}
		} catch (\Exception $e) {}
	}

	// ── Tracker traits ──
	if ($trackerId) {
		try {
			$tracker = new Metrics_Tracker();
			$tracker->id = $trackerId;
			if (!$tracker->retrieve()) {
				$slash = strpos($trackerId, '/');
				$tracker->publisherId = $slash !== false
					? substr($trackerId, 0, $slash) : '';
				$tracker->save(true);
			}
		} catch (\Exception $e) {}

		// Attach content-type trait for server-side hits (PDF, download)
		$serverSide = !empty($dataArr['server']);
		if ($serverSide) {
			try {
				$type = $dataArr['type'] ?? '';
				if ($type) {
					$traitId = 'type_' . preg_replace('/[^a-z0-9]/', '_', strtolower($type));
					$trait = new Metrics_Trait();
					$trait->id = $traitId;
					$trait->name = 'content_type';
					$trait->content = $type;
					$trait->save(true);

					$tt = new Metrics_TrackerTrait();
					$tt->trackerId = $trackerId;
					$tt->traitId = $traitId;
					$tt->save(true);
				}
			} catch (\Exception $e) {}
		}

		// Attach medium trait from Communications email campaigns
		if (strpos($trackerId, '/') !== false) {
			try {
				$traitId = 'medium_email';
				$trait = new Metrics_Trait();
				$trait->id = $traitId;
				if (!$trait->retrieve()) {
					$trait->name = 'medium';
					$trait->content = 'email';
					$trait->save(true);
				}
				$tt = new Metrics_TrackerTrait();
				$tt->trackerId = $trackerId;
				$tt->traitId = $traitId;
				$tt->save(true);
			} catch (\Exception $e) {}
		}
	}
}
