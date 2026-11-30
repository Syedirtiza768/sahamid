<?php
/**
 * Sales Performance Dashboard: data layer
 * -------------------------------------------------------------------------
 * Returns one row per ERP document or event for the chosen weeks. The page groups
 * these rows into weeks, teams, weekdays and months in the browser, so filters and
 * views change without another trip to the server.
 *
 * Every figure uses a rule the ERP already uses elsewhere, so the numbers agree:
 *
 *   Enquiry ............ Commercial Performance Report: a captured "received" enquiry event,
 *                        else the case's enquiry date (commencement date as fallback).
 *   Quotation .......... Commercial Performance Report (bi/Commercial ReportingService): one row
 *                        per saved quotation, first option only, value without GST, less any
 *                        approved value exclusion. A revision is counted separately.
 *   PO received ........ Sales Executive Report / My Sales Activity: PO file on the case
 *                        (salescase.podate), else the first active recorded PO receipt.
 *                        Value = the case's OC value (first option).
 *   Delivery challan ... Commercial Performance Report: one row per DC, first option only,
 *                        less any approved value exclusion (for example a pass-through order).
 *   Follow-up .......... My Sales Activity entries that have not been voided.
 *
 * Team = the salesperson's team in Sales Team Groups today (same rule as the Pending Orders
 * Dashboard); anyone in no team or several is "Unassigned".
 *
 * A query that fails is listed in 'errors' and its rows are left out, so the page can say
 * which figures are incomplete instead of showing a misleading zero.
 */

require_once __DIR__ . '/pendingOrdersData.php'; // poTeamMap(), poTeamFor(), poRows()
require_once __DIR__ . '/../../bi/bootstrap.php';

const SD_ZERO_DT = '0000-00-00 00:00:00';

function sdEsc($db, $v) { return mysqli_real_escape_string($db, (string)$v); }

function sdValidDate($d) {
	if (!is_string($d) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $d)) return false;
	list($y, $m, $day) = array_map('intval', explode('-', $d));
	return checkdate($m, $day, $y);
}

/** Monday of the week that contains $date (weeks run Monday to Sunday, as in the ERP's weekly reports). */
function sdWeekStart($date) {
	$n = (int)date('N', strtotime($date));
	return date('Y-m-d', strtotime($date . ' -' . ($n - 1) . ' days'));
}

/**
 * Weeks to show: $weeks whole weeks ending with the week that contains $endDate.
 * The default end is the last week that has finished before today.
 */
function sdPeriod($endDate, $weeks, $today = null) {
	$weeks = max(2, min(52, (int)$weeks));
	$today = $today ?? date('Y-m-d');
	if (!sdValidDate($endDate)) $endDate = date('Y-m-d', strtotime(sdWeekStart($today) . ' -1 day'));
	$lastWeek = sdWeekStart($endDate);
	$from = date('Y-m-d', strtotime($lastWeek . ' -' . (7 * ($weeks - 1)) . ' days'));
	$to = date('Y-m-d', strtotime($lastWeek . ' +6 days'));
	return ['from' => $from, 'to' => $to, 'weeks' => $weeks, 'asOf' => min($to, $today), 'today' => $today];
}

function sdHasTable($db, $table) {
	$r = @mysqli_query($db, "SHOW TABLES LIKE '" . sdEsc($db, $table) . "'");
	return $r && mysqli_num_rows($r) > 0;
}

/** A plain number for JSON: null stays null, everything else rounded to paisa. */
function sdNum($v) { return $v === null || $v === '' ? null : round((float)$v, 2); }

function sdCompute($db, $from, $to, $chartsOnly = false, $activityMetric = null) {
	$errors = [];
	$notes = [];
	$asOf = $to;
	$f = sdEsc($db, $from);
	$t = sdEsc($db, $asOf);
	$wantEnquiries = $activityMetric === null || $activityMetric === 'enq';
	$wantOrders = $activityMetric === null || $activityMetric === 'po';
	$wantDeliveries = $activityMetric === null || $activityMetric === 'dc';
	$hasSp = $wantEnquiries && sdHasTable($db, 'sales_performance_enquiry_events');
	$hasAdj = ($wantDeliveries || !$chartsOnly) && sdHasTable($db, 'sales_performance_adjustments');
	$hasRc = $wantOrders && sdHasTable($db, 'sales_performance_po_receipts');
	$hasFu = !$chartsOnly && sdHasTable($db, 'sales_performance_followups');

	// People are sent once; each row points at its salesperson by position.
	$people = [];
	$personIx = function ($name) use (&$people) {
		$name = trim((string)$name);
		if (!isset($people[$name])) $people[$name] = count($people);
		return $people[$name];
	};
	$rows = [];
	$add = function ($date, $person, $metric, $value, $raw, $key, $case) use (&$rows, $personIx) {
		$rows[] = [substr((string)$date, 0, 10), $personIx($person), $metric, sdNum($value), sdNum($raw), (string)$key, (string)$case];
	};

	if ($from <= $asOf) {
		/* ------------------------------------------------------------ enquiries */
		if ($wantEnquiries) {
			$excluded = [];
			if ($hasSp) {
				// An event stops counting when it is voided or replaced by a correction that is itself still standing.
				$voided = [];
				foreach (poRows($db, "SELECT DISTINCT voids_event_id id FROM sales_performance_enquiry_events WHERE voids_event_id IS NOT NULL", 'Enquiry corrections', $errors) as $r) $voided[(int)$r['id']] = true;
				$excluded = array_keys($voided);
				foreach (poRows($db, "SELECT id, corrects_event_id FROM sales_performance_enquiry_events WHERE corrects_event_id IS NOT NULL AND voids_event_id IS NULL", 'Enquiry corrections', $errors) as $r) {
					if (!isset($voided[(int)$r['id']])) $excluded[] = (int)$r['corrects_event_id'];
				}
			}
			$effective = "e.voids_event_id IS NULL" . ($excluded ? " AND e.id NOT IN (" . implode(',', array_map('intval', array_unique($excluded))) . ")" : '');
			$enqDate = "CASE WHEN YEAR(sc.enquirydate) > 1900 THEN DATE(sc.enquirydate) ELSE DATE(sc.commencementdate) END";
			$enqSql = ($hasSp ? "SELECT DATE(e.business_at) d, COALESCE(esm.salesmanname, sc.salesman) sp, sc.salescaseref c
					FROM sales_performance_enquiry_events e
					INNER JOIN salescase sc ON sc.salescaseref = e.salescaseref
					LEFT JOIN salesman esm ON esm.salesmancode = e.credited_salesman_code
					WHERE e.event_type = 'received' AND $effective AND e.business_at >= '$f' AND e.business_at < DATE_ADD('$t', INTERVAL 1 DAY)
				UNION ALL " : '')
				. "SELECT $enqDate d, sc.salesman sp, sc.salescaseref c FROM salescase sc
					WHERE $enqDate BETWEEN '$f' AND '$t'"
				. ($hasSp ? " AND NOT EXISTS (SELECT 1 FROM sales_performance_enquiry_events e WHERE e.salescaseref = sc.salescaseref AND e.event_type = 'received' AND $effective)" : '');
			foreach (poRows($db, $enqSql, 'Enquiries', $errors) as $r) $add($r['d'], $r['sp'], 'enq', null, null, $r['c'], $r['c']);
		}

		/* ------------------------------------------------------------ quotations (shared engine) */
		if (!$chartsOnly) try {
			$service = new \SAHamid\BI\Commercial\ReportingService();
			$request = \SAHamid\BI\Commercial\ReportingRequest::fromArray(['from' => $from, 'through' => $asOf], null);
			foreach ($service->quotationFacts($db, $request) as $q) {
				// Value without GST after approved exclusions; null when it cannot be worked out (for
				// example a foreign-currency quotation or one without priced first-option lines).
				$add($q['business_at'], $q['credited_salesperson'], $q['is_revision'] ? 'rq' : 'q',
					$q['normalized_amount'], $q['reporting_raw_amount'] ?? $q['raw_amount'], $q['source_key'], $q['salescaseref']);
			}
		} catch (\Exception $e) {
			$errors[] = ['figure' => 'Quotations', 'error' => $e->getMessage()];
		}

		/* ------------------------------------------------------------ PO received (approved rule) */
		if ($wantOrders) {
			$poJoin = $hasRc ? " LEFT JOIN (SELECT salescaseref, MIN(received_at) first_received FROM sales_performance_po_receipts
					WHERE receipt_status = 'active' GROUP BY salescaseref) rc ON rc.salescaseref = sc.salescaseref" : '';
			$poExpr = $hasRc ? "COALESCE(NULLIF(sc.podate, '" . SD_ZERO_DT . "'), rc.first_received)" : "NULLIF(sc.podate, '" . SD_ZERO_DT . "')";
			$poSql = "SELECT DATE($poExpr) d, sc.salesman sp, sc.salescaseref c, COALESCE(ov.v, 0) v
				FROM salescase sc $poJoin
				LEFT JOIN (SELECT o.salescaseref, SUM(od.unitprice * (1 - od.discountpercent) * od.quantity * oo.quantity) v
					FROM (SELECT orderno, MIN(salescaseref) salescaseref FROM ocs GROUP BY orderno) o
					INNER JOIN ocdetails od ON od.orderno = o.orderno
					INNER JOIN ocoptions oo ON oo.orderno = od.orderno AND oo.lineno = od.orderlineno
					WHERE od.lineoptionno = 0 AND oo.optionno = 0 GROUP BY o.salescaseref) ov ON ov.salescaseref = sc.salescaseref
				WHERE $poExpr >= '$f' AND $poExpr < DATE_ADD('$t', INTERVAL 1 DAY)";
			foreach (poRows($db, $poSql, 'PO received', $errors) as $r) $add($r['d'], $r['sp'], 'po', $r['v'], $r['v'], $r['c'], $r['c']);
		}

		/* ------------------------------------------------------------ delivery challans */
		if ($wantDeliveries) {
			$dcAdj = $hasAdj ? "LEFT JOIN (SELECT source_key, SUM(excluded_amount) x FROM sales_performance_adjustments
					WHERE metric_key = 'delivery_challan' AND status = 'approved' AND adjustment_type = 'value_exclusion' GROUP BY source_key) adj
					ON adj.source_key = CAST(d.orderno AS CHAR)" : '';
			$dcSql = "SELECT DATE(d.orddate) d, sc.salesman sp, d.orderno k, d.salescaseref c, dv.v raw, " . ($hasAdj ? "COALESCE(adj.x, 0)" : "0") . " x
				FROM (SELECT orderno, MIN(salescaseref) salescaseref, MIN(orddate) orddate FROM dcs
					WHERE orddate >= '$f' AND orddate < DATE_ADD('$t', INTERVAL 1 DAY) GROUP BY orderno) d
				INNER JOIN salescase sc ON sc.salescaseref = d.salescaseref
				LEFT JOIN (SELECT dd.orderno, SUM(dd.unitprice * (1 - dd.discountpercent) * dd.quantity * dop.quantity) v
					FROM dcdetails dd
					INNER JOIN dcoptions dop ON dop.orderno = dd.orderno AND dop.lineno = dd.orderlineno AND dop.optionno = 0 AND dop.dispatchid = dd.dispatchid
					INNER JOIN (SELECT DISTINCT orderno FROM dcs WHERE orddate >= '$f' AND orddate < DATE_ADD('$t', INTERVAL 1 DAY)) dh ON dh.orderno = dd.orderno
					WHERE dd.lineoptionno = 0 GROUP BY dd.orderno) dv ON dv.orderno = d.orderno
				$dcAdj";
			foreach (poRows($db, $dcSql, 'Delivery challans', $errors) as $r) {
				$raw = $r['raw'] === null ? null : (float)$r['raw'];
				$net = $raw === null ? null : max($raw - (float)$r['x'], 0);
				$add($r['d'], $r['sp'], 'dc', $net, $raw, $r['k'], $r['c']);
			}
		}

		/* ------------------------------------------------------------ follow-ups */
		if ($hasFu) {
			$fuDate = "DATE(COALESCE(f.actual_activity_at, CONCAT(f.activity_date, ' 00:00:00')))";
			foreach (poRows($db, "SELECT $fuDate d, f.salesman sp, f.id k, f.salescaseref c FROM sales_performance_followups f
				WHERE f.voided_at IS NULL AND $fuDate BETWEEN '$f' AND '$t'", 'Follow-ups', $errors) as $r) {
				$add($r['d'], $r['sp'], 'fu', null, null, $r['k'], $r['c']);
			}
		}
	}

	if ($chartsOnly) return ['rows' => $rows, 'people' => array_map(function ($name) { return [(string)$name]; }, array_keys($people)), 'errors' => $errors];

	/* ------------------------------------------------------------ teams */
	$teamMap = poTeamMap($db, $errors);
	$teams = array_values($teamMap['teams']);
	$peopleOut = [];
	$unassigned = [];
	foreach ($people as $name => $i) {
		list($team, $note) = poTeamFor($teamMap, $name);
		$peopleOut[$i] = [$name === '' ? '(no salesperson)' : $name, $team];
		if ($team === 'Unassigned') $unassigned[] = ($name === '' ? 'Documents with no salesperson' : $name) . ' ' . ($name === '' ? '' : $note);
	}
	ksort($peopleOut);

	/* ------------------------------------------------------------ settings, calendar, adjustments */
	$followupStart = null;
	$calendarVersion = 'weekday-mon-sat-v1';
	if (sdHasTable($db, 'sales_performance_settings')) {
		foreach (poRows($db, "SELECT setting_key, setting_value FROM sales_performance_settings
			WHERE setting_key IN ('followup_start_date', 'report_calendar_version')", 'Report settings', $errors) as $r) {
			if ($r['setting_key'] === 'followup_start_date' && sdValidDate($r['setting_value'])) $followupStart = $r['setting_value'];
			if ($r['setting_key'] === 'report_calendar_version' && $r['setting_value'] !== '') $calendarVersion = $r['setting_value'];
		}
	}
	$calendar = [];
	if (sdHasTable($db, 'sales_performance_calendar_days')) {
		foreach (poRows($db, "SELECT DATE_FORMAT(business_date, '%Y-%m-%d') d, planned_workday w, override_reason r FROM sales_performance_calendar_days
			WHERE calendar_version = '" . sdEsc($db, $calendarVersion) . "' AND business_date BETWEEN '" . sdEsc($db, date('Y-m-01', strtotime($from))) . "' AND '" . sdEsc($db, date('Y-m-t', strtotime($to))) . "'",
			'Reporting calendar', $errors) as $r) {
			$calendar[$r['d']] = ['workday' => (int)$r['w'] === 1, 'reason' => (string)$r['r']];
		}
	}
	$adjustments = [];
	if ($hasAdj) {
		foreach (poRows($db, "SELECT metric_key, source_key, excluded_amount, reason, DATE_FORMAT(reviewed_at, '%Y-%m-%d') reviewed
			FROM sales_performance_adjustments WHERE status = 'approved' AND adjustment_type = 'value_exclusion'
			ORDER BY reviewed_at", 'Approved adjustments', $errors) as $r) {
			$m = ['quotation' => 'q', 'delivery_challan' => 'dc'][$r['metric_key']] ?? null;
			if ($m === null) continue; // other measures are not on this dashboard
			$adjustments[] = ['m' => $m, 'k' => (string)$r['source_key'], 'v' => sdNum($r['excluded_amount']), 'reason' => (string)$r['reason'], 'reviewed' => $r['reviewed']];
		}
	}

	if ($unassigned) {
		$notes[] = count($unassigned) . ' salesperson' . (count($unassigned) === 1 ? ' is' : 's are')
			. ' not in exactly one sales team, so their documents are under "Unassigned": ' . implode('; ', array_map('trim', $unassigned)) . '.';
	}
	if ($followupStart && $followupStart > $from) {
		$notes[] = 'Follow-ups have been recorded in My Sales Activity since ' . date('j M Y', strtotime($followupStart)) . '. Earlier weeks show no follow-up figure rather than zero.';
	}

	return [
		'cols' => ['date', 'person', 'metric', 'value', 'raw', 'doc', 'case'],
		'rows' => $rows,
		'people' => array_values($peopleOut),
		'teams' => $teams,
		'followupStart' => $followupStart,
		'calendar' => $calendar,
		'adjustments' => $adjustments,
		'notes' => $notes,
		'errors' => $errors,
	];
}
