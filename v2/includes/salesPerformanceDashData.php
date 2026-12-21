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
 *   PO received ........ One row per OC (the confirmation of one customer PO), dated by its OC date:
 *                        the latest date set in sales_oc_date_changes, else the day the OC was created.
 *                        Value = the OC's current value (first option), so an edited OC keeps its
 *                        original date. OCs with no priced lines are left out. An OC the ERP made
 *                        by itself for a direct DC counts only when the case has a PO file. A PO
 *                        with no OC yet is counted once its OC is made (data notes give both numbers).
 *   Posted invoice ..... Sales Executive rule: posted, unreversed invoices by invoice date, amount
 *                        without GST; credited to the sales case's salesperson.
 *   Delivery challan ... Commercial Performance Report: one row per DC, first option only,
 *                        less any approved value exclusion (for example a pass-through order). GST is
 *                        taken out of DCs whose prices include it (dcs.GSTAdd).
 *   Outstanding ........ Outstanding Invoices report: open balance of unsettled, unreversed invoices,
 *                        less GST/WHT withheld. See sdOutstanding().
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
require_once __DIR__ . '/salesReportInvoiceSource.php'; // salesReportPostedInvoiceHeaders(), GST divisors
require_once __DIR__ . '/salesReportReceivables.php'; // salesReportReceivableBase()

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

/**
 * $dashboardRules: the Sales Performance Dashboard's rules, which date POs received by OC date and add
 * posted invoices. Without it (the Sales Executive Report), POs received follow the approved PO-date rule
 * and invoices are left out, as that report reads them itself.
 */
function sdCompute($db, $from, $to, $chartsOnly = false, $activityMetric = null, $dashboardRules = false) {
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
	$hasOcDates = $wantOrders && $dashboardRules && sdHasTable($db, 'sales_oc_date_changes');
	$wantInvoices = $dashboardRules && ($activityMetric === null || $activityMetric === 'inv');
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

		/* ------------------------------------------------------------ PO received: approved PO-date rule (Executive) */
		if ($wantOrders && !$dashboardRules) {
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

		/* ------------------------------------------------------------ PO received, by OC date (dashboard) */
		if ($wantOrders && $dashboardRules) {
			// One row per OC (each OC is the confirmation of one customer PO), dated by its OC date and valued
			// at the OC's current first-option value, so later edits show on the original date.
			$ocDate = $hasOcDates ? "COALESCE(oc_set.new_date, DATE(o.created))" : "DATE(o.created)";
			$ocDateJoin = $hasOcDates ? " LEFT JOIN (SELECT c.orderno, c.new_date FROM sales_oc_date_changes c
					INNER JOIN (SELECT orderno, MAX(id) id FROM sales_oc_date_changes GROUP BY orderno) l ON l.id = c.id) oc_set ON oc_set.orderno = o.orderno" : '';
			// An OC the ERP made by itself when a DC was saved on a case with no quotation (a direct sale) counts
			// only when the case has a PO file (salescase.podate). It is the OC with no source quotation made on
			// the same date as the case's automatic quotation (see QuotationSource::autoMadeFromDcSet()).
			$autoQuotes = \SAHamid\BI\Commercial\Source\QuotationSource::autoMadeFromDcSet();
			$poSql = "SELECT $ocDate d, sc.salesman sp, o.orderno k, o.salescaseref c, ov.v,
					(dc_made.salescaseref IS NOT NULL AND NOT (sc.podate > '1900-01-02')) direct_no_po
				FROM (SELECT orderno, MIN(salescaseref) salescaseref, MIN(orddate) created, MIN(quotationno) quotationno FROM ocs GROUP BY orderno) o
				$ocDateJoin
				INNER JOIN salescase sc ON sc.salescaseref = o.salescaseref
				INNER JOIN (SELECT od.orderno, SUM(od.unitprice * (1 - od.discountpercent) * od.quantity * oo.quantity) v
					FROM ocdetails od
					INNER JOIN ocoptions oo ON oo.orderno = od.orderno AND oo.lineno = od.orderlineno
					WHERE od.lineoptionno = 0 AND oo.optionno = 0 GROUP BY od.orderno) ov ON ov.orderno = o.orderno
				LEFT JOIN (SELECT DISTINCT aq.salescaseref, aq.orddate FROM salesorders aq INNER JOIN $autoQuotes auto_q ON auto_q.orderno = aq.orderno) dc_made
					ON dc_made.salescaseref = o.salescaseref AND dc_made.orddate = o.created AND o.quotationno = 0
				WHERE $ocDate BETWEEN '$f' AND '$t'";
			$directNoPo = 0;
			foreach (poRows($db, $poSql, 'PO received', $errors) as $r) {
				if ((int)$r['direct_no_po'] === 1) { $directNoPo++; continue; }
				$add($r['d'], $r['sp'], 'po', $r['v'], $r['v'], $r['k'], $r['c']);
			}
			if ($directNoPo > 0 && !$chartsOnly) {
				$notes[] = $directNoPo . ' OC' . ($directNoPo === 1 ? ' was' : 's were') . ' made automatically by a direct DC on a case with no PO file, so '
					. ($directNoPo === 1 ? 'it is' : 'they are') . ' not counted as a PO received. Upload the PO file (or set the PO date) on the sales case to count one.';
			}

			// A PO with no OC yet is counted once its OC exists, on the OC date. Say how many are waiting.
			if (!$chartsOnly) {
				$poJoin = $hasRc ? " LEFT JOIN (SELECT salescaseref, MIN(received_at) first_received FROM sales_performance_po_receipts
						WHERE receipt_status = 'active' GROUP BY salescaseref) rc ON rc.salescaseref = sc.salescaseref" : '';
				$poExpr = $hasRc ? "COALESCE(NULLIF(sc.podate, '" . SD_ZERO_DT . "'), rc.first_received)" : "NULLIF(sc.podate, '" . SD_ZERO_DT . "')";
				$waiting = poRows($db, "SELECT COUNT(*) n FROM salescase sc $poJoin
					WHERE $poExpr >= '$f' AND $poExpr < DATE_ADD('$t', INTERVAL 1 DAY)
					AND NOT EXISTS (SELECT 1 FROM ocs o INNER JOIN ocdetails od ON od.orderno = o.orderno AND od.lineoptionno = 0
						INNER JOIN ocoptions oo ON oo.orderno = od.orderno AND oo.lineno = od.orderlineno AND oo.optionno = 0
						WHERE o.salescaseref = sc.salescaseref)", 'POs without an OC', $errors);
				$waitingCount = (int)($waiting[0]['n'] ?? 0);
				if ($waitingCount > 0) {
					$notes[] = $waitingCount . ' sales case' . ($waitingCount === 1 ? ' has' : 's have') . ' a PO received in this period but no OC yet. '
						. 'POs are counted on their OC date, so ' . ($waitingCount === 1 ? 'it is' : 'they are') . ' not in the PO figures until the OC is made.';
				}
			}
		}

		/* ------------------------------------------------------------ delivery challans */
		if ($wantDeliveries) {
			$dcAdj = $hasAdj ? "LEFT JOIN (SELECT source_key, SUM(excluded_amount) x FROM sales_performance_adjustments
					WHERE metric_key = 'delivery_challan' AND status = 'approved' AND adjustment_type = 'value_exclusion' GROUP BY source_key) adj
					ON adj.source_key = CAST(d.orderno AS CHAR)" : '';
			$dcGst = salesReportDcGstDivisor('dcs'); // value without GST
			$dcSql = "SELECT DATE(d.orddate) d, sc.salesman sp, d.orderno k, d.salescaseref c, dv.v raw, d.gst_mode, d.gst_divisor, " . ($hasAdj ? "COALESCE(adj.x, 0)" : "0") . " x
				FROM (SELECT orderno, MIN(salescaseref) salescaseref, MIN(orddate) orddate, MIN(GSTAdd) gst_mode, MIN($dcGst) gst_divisor FROM dcs
					WHERE orddate >= '$f' AND orddate < DATE_ADD('$t', INTERVAL 1 DAY) GROUP BY orderno) d
				INNER JOIN salescase sc ON sc.salescaseref = d.salescaseref
				LEFT JOIN (SELECT dd.orderno, SUM(dd.unitprice * (1 - dd.discountpercent) * dd.quantity * dop.quantity) v
					FROM dcdetails dd
					INNER JOIN dcoptions dop ON dop.orderno = dd.orderno AND dop.lineno = dd.orderlineno AND dop.optionno = 0 AND dop.dispatchid = dd.dispatchid
					INNER JOIN (SELECT DISTINCT orderno FROM dcs WHERE orddate >= '$f' AND orddate < DATE_ADD('$t', INTERVAL 1 DAY)) dh ON dh.orderno = dd.orderno
					WHERE dd.lineoptionno = 0 GROUP BY dd.orderno) dv ON dv.orderno = d.orderno
				$dcAdj";
			$dcNoGst = 0;
			$dcNoGstValue = 0.0;
			foreach (poRows($db, $dcSql, 'Delivery challans', $errors) as $r) {
				$raw = $r['raw'] === null ? null : (float)$r['raw'];
				$net = $raw === null ? null : max($raw - (float)$r['x'], 0) / (float)$r['gst_divisor'];
				if ($raw && trim((string)$r['gst_mode']) === '') { $dcNoGst++; $dcNoGstValue += $net; }
				$add($r['d'], $r['sp'], 'dc', $net, $raw, $r['k'], $r['c']);
			}
			if ($dashboardRules && !$chartsOnly && $dcNoGst > 0) {
				$notes[] = $dcNoGst . ' DC' . ($dcNoGst === 1 ? ' has' : 's have') . ' no GST setting (PKR ' . number_format($dcNoGstValue / 1e6, 2) . 'M). '
					. ($dcNoGst === 1 ? 'Its value is' : 'Their values are') . ' taken as entered, as if without GST.';
			}
		}

		/* ------------------------------------------------------------ posted invoices */
		if ($wantInvoices) {
			// Posted, unreversed invoices by invoice date (the Executive rule), amount without GST, credited to the
			// sales case's salesperson like every other figure here; the customer branch's salesperson only when
			// an invoice has no sales case.
			$invGst = salesReportPostedGstDivisor('i');
			$invSql = "SELECT DATE(i.invoicesdate) d, COALESCE(NULLIF(TRIM(sc.salesman), ''), sm.salesmanname) sp, i.invoiceno k, i.salescaseref c, SUM(dt.ovamount / $invGst) v
				FROM " . salesReportPostedInvoiceHeaders($f, $t, true) . " i
				INNER JOIN debtortrans dt ON dt.type = 10 AND dt.transno = i.invoiceno AND dt.reversed = 0
				LEFT JOIN salescase sc ON sc.salescaseref = i.salescaseref
				LEFT JOIN custbranch cb ON cb.branchcode = i.branchcode AND cb.debtorno = i.debtorno
				LEFT JOIN salesman sm ON sm.salesmancode = cb.salesman
				GROUP BY i.invoiceno, DATE(i.invoicesdate), sp, i.salescaseref";
			foreach (poRows($db, $invSql, 'Posted invoices', $errors) as $r) $add($r['d'], $r['sp'], 'inv', $r['v'], $r['v'], $r['k'], $r['c']);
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

	/* ------------------------------------------------------------ brand split, customers, pending DC (dashboard) */
	$brandMix = null;
	$customers = null;
	$pendingDc = null;
	$outstanding = null;
	if ($dashboardRules) {
		$outstanding = sdOutstanding($db, $from, $asOf, $personIx, $errors);
		$keysByKind = ['q' => [], 'po' => [], 'dc' => [], 'inv' => []];
		$caseRefs = [];
		foreach ($rows as $r) {
			if ($r[2] === 'q' || $r[2] === 'rq') $keysByKind['q'][(int)preg_replace('/#.*$/', '', $r[5])] = true;
			elseif (isset($keysByKind[$r[2]])) $keysByKind[$r[2]][(int)$r[5]] = true; // po = OC, dc = DC, inv = invoice number
			if ($r[2] !== 'enq' && $r[2] !== 'fu' && $r[6] !== '') $caseRefs[$r[6]] = true;
		}
		foreach ($outstanding['openNos'] as $no) $keysByKind['inv'][$no] = true; // outstanding is split by the invoice's brands
		unset($outstanding['openNos']);
		$brandMix = [];
		foreach ($keysByKind as $kind => $keys) $brandMix[$kind] = sdBrandMix($db, array_keys($keys), $errors, $kind);
		$customers = sdCaseCustomers($db, array_keys($caseRefs), $errors);
		$pendingDc = sdPendingDc($db, $from, $to, $errors);
	}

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
		'brandMix' => $brandMix,
		'customers' => $customers,
		'pendingDc' => $pendingDc,
		'outstanding' => $outstanding,
	];
}

/**
 * Pending DCs, by the Pending DC List report (v2/pendingDCs.php): DCs not couriered, not invoiced, not
 * returned (GRB), not in an invoice group and not listed in a DC group, first option only, dated in the period
 * (DC date). Values are without GST (dcs.GSTAdd, as for DC value). One row per DC line:
 * [case, customer, brand, team, salesperson, stockid, description, qty, value without GST, PO date,
 *  days since the DC, DC number, DC date, value as entered, DBA].
 */
function sdPendingDc($db, $from, $to, array &$errors) {
	$teamMap = poTeamMap($db, $errors);
	$grouped = sxGroupedDcNumbers($db) ?: [];
	$when = poDateCond($db, 'd.orddate', $from, $to);
	$today = new DateTime(date('Y-m-d'));
	$gst = salesReportDcGstDivisor('d');
	$lines = poRows($db, "SELECT d.orderno, d.orddate, d.salescaseref, dd.stkcode,
			sm.description, m.manufacturers_name brand, deb.name customer, deb.dba, sc.salesman,
			CASE WHEN sc.podate > '1900-01-02' THEN DATE(sc.podate) END podate,
			dd.quantity * dop.quantity qty, $gst gst_divisor,
			dd.unitprice * (1 - dd.discountpercent) * dd.quantity * dop.quantity value
		FROM dcdetails dd
		INNER JOIN dcoptions dop ON dop.orderno = dd.orderno AND dop.lineno = dd.orderlineno
		INNER JOIN dcs d ON d.orderno = dd.orderno
		LEFT JOIN salescase sc ON sc.salescaseref = d.salescaseref
		LEFT JOIN debtorsmaster deb ON deb.debtorno = sc.debtorno
		LEFT JOIN stockmaster sm ON sm.stockid = dd.stkcode
		LEFT JOIN manufacturers m ON m.manufacturers_id = sm.brand
		WHERE dd.lineoptionno = 0 AND dop.optionno = 0
		AND d.courierslipdate = '0000-00-00 00:00:00' AND d.invoicedate = '0000-00-00 00:00:00'
		AND d.grbdate = '0000-00-00 00:00:00' AND d.invoicegroupid IS NULL
		$when", 'Pending DC lines', $errors);
	$text = function ($v) { return trim(html_entity_decode((string)$v, ENT_QUOTES, 'UTF-8')); };
	$rows = [];
	foreach ($lines as $r) {
		if (isset($grouped[(string)$r['orderno']])) continue;
		$sm = trim((string)$r['salesman']);
		list($team) = poTeamFor($teamMap, $sm);
		$value = (float)$r['value'];
		$rows[] = [
			$r['salescaseref'], $text($r['customer']),
			($r['brand'] === null || $r['brand'] === '') ? 'No brand' : $text($r['brand']),
			$team, $sm === '' ? '(none)' : $sm,
			(string)$r['stkcode'], (string)$r['description'],
			(float)$r['qty'], round($value / (float)$r['gst_divisor'], 2), $r['podate'],
			(int)(new DateTime($r['orddate']))->diff($today)->format('%r%a'),
			(string)$r['orderno'], $r['orddate'], round($value, 2), $text($r['dba']),
		];
	}
	return ['rows' => $rows, 'asOf' => date('Y-m-d'), 'from' => $from, 'to' => $to];
}

/**
 * Outstanding invoices, by the Outstanding Invoices report (v2/outstanding.php): posted, unreversed invoices on a
 * sales case and an invoice group, not returned; amount less GST/WHT withheld, less what has been allocated. An
 * invoice marked settled owes nothing. Amounts include GST, because that is what the customer owes.
 *
 * The balance on a past date is today's balance plus whatever was allocated after that date, so the page can show
 * the outstanding at each week's end and today's figure still equals the report. (For an invoice marked settled
 * with a remainder, the remainder is left out of earlier weeks too: the ERP keeps no date for the write-off.)
 *
 * 'rows': [invoice, posted date, person, case, customer index, balance today, [date, amount, ...] allocated after $from]
 * for every invoice open at some point from $from to $to. 'openNos': invoice numbers still open at $to.
 */
function sdOutstanding($db, $from, $to, $personIx, array &$errors) {
	$f = sdEsc($db, $from);
	$t = sdEsc($db, $to);
	$eligible = salesReportReceivableEligible('dt');
	$later = [];
	foreach (poRows($db, "SELECT a.transid_allocto id, a.datealloc d, SUM(a.amt) v
		FROM custallocns a INNER JOIN debtortrans dt ON dt.id = a.transid_allocto
		WHERE $eligible AND a.datealloc > '$f' GROUP BY a.transid_allocto, a.datealloc ORDER BY a.datealloc", 'Outstanding receivables', $errors) as $a) {
		$later[(int)$a['id']][] = [$a['d'], (float)$a['v']];
	}
	$rows = $customers = $openNos = [];
	foreach (poRows($db, "SELECT dt.id, dt.transno k, DATE(dt.trandate) d, sc.salesman sp, i.salescaseref c, dt.debtorno, dm.name,
			CASE WHEN dt.settled = 1 THEN 0 ELSE " . salesReportReceivableBase('dt') . " - dt.alloc END remaining
		FROM debtortrans dt
		INNER JOIN (SELECT invoiceno, MIN(salescaseref) salescaseref, MIN(groupid) groupid FROM invoice WHERE returned = 0 GROUP BY invoiceno) i ON i.invoiceno = dt.transno
		INNER JOIN salescase sc ON sc.salescaseref = i.salescaseref
		INNER JOIN dcgroups g ON g.id = i.groupid
		LEFT JOIN debtorsmaster dm ON dm.debtorno = dt.debtorno
		WHERE $eligible AND dt.trandate < DATE_ADD('$t', INTERVAL 1 DAY)", 'Outstanding receivables', $errors) as $r) {
		$balance = $atEnd = (float)$r['remaining'];
		$moves = [];
		foreach ($later[(int)$r['id']] ?? [] as $a) {
			$balance += $a[1];
			if ($a[0] > $to) $atEnd += $a[1];
			$moves[] = $a[0];
			$moves[] = round($a[1], 2);
		}
		if ($balance < 0.005) continue;
		if ($atEnd >= 0.005) $openNos[] = (int)$r['k'];
		$debtor = (string)$r['debtorno'];
		if (!isset($customers[$debtor])) $customers[$debtor] = [count($customers), trim(html_entity_decode((string)$r['name'], ENT_QUOTES, 'UTF-8'))];
		$rows[] = [(string)$r['k'], $r['d'], $personIx($r['sp']), (string)$r['c'], $customers[$debtor][0], round((float)$r['remaining'], 2), $moves];
	}
	return ['rows' => $rows, 'customers' => array_column(array_values($customers), 1), 'asOf' => $to, 'openNos' => $openNos];
}

/**
 * A document's first-option line value split by brand (stockmaster.brand -> manufacturers, the brand the
 * Brandwise Sales Director report uses), sent as shares of the document's line total. The page multiplies the
 * document's dashboard value (valuation filter, exclusions) by these shares, so the brands add up to its value.
 * $kind says which document: 'q' quotation (salesorders), 'po' OC (ocdetails), 'dc' DC (dcdetails), 'inv' invoice
 * (invoicedetails, by invoice number; its lines carry no options). A document with no item lines has no split.
 * Returns ['names' => [id => name], 'mix' => [docNo => [brandId, share, brandId, share, ...]]]; brand 0 = none.
 */
function sdBrandMix($db, array $orderNos, array &$errors, $kind = 'q') {
	$value = "CAST(d.unitprice AS DECIMAL(24,6)) * (1 - CAST(d.discountpercent AS DECIMAL(30,8))) * CAST(d.quantity AS DECIMAL(24,6))";
	$byKind = [
		'q' => "SELECT d.orderno o, COALESCE(sm.brand, 0) b, SUM($value * CAST(op.quantity AS DECIMAL(24,6))) v
			FROM salesorderdetails d
			INNER JOIN salesorderoptions op ON op.orderno = d.orderno AND op.lineno = d.orderlineno AND op.optionno = 0
			LEFT JOIN stockmaster sm ON sm.stockid = d.stkcode
			WHERE d.lineoptionno = 0 AND d.orderno IN (%s) GROUP BY d.orderno, COALESCE(sm.brand, 0)",
		'po' => "SELECT d.orderno o, COALESCE(sm.brand, 0) b, SUM($value * CAST(op.quantity AS DECIMAL(24,6))) v
			FROM ocdetails d
			INNER JOIN ocoptions op ON op.orderno = d.orderno AND op.lineno = d.orderlineno AND op.optionno = 0
			LEFT JOIN stockmaster sm ON sm.stockid = d.stkcode
			WHERE d.lineoptionno = 0 AND d.orderno IN (%s) GROUP BY d.orderno, COALESCE(sm.brand, 0)",
		'dc' => "SELECT d.orderno o, COALESCE(sm.brand, 0) b, SUM($value * CAST(op.quantity AS DECIMAL(24,6))) v
			FROM dcdetails d
			INNER JOIN dcoptions op ON op.orderno = d.orderno AND op.lineno = d.orderlineno AND op.optionno = 0 AND op.dispatchid = d.dispatchid
			LEFT JOIN stockmaster sm ON sm.stockid = d.stkcode
			WHERE d.lineoptionno = 0 AND d.orderno IN (%s) GROUP BY d.orderno, COALESCE(sm.brand, 0)",
		'inv' => "SELECT d.invoiceno o, COALESCE(sm.brand, 0) b, SUM($value) v
			FROM invoicedetails d
			LEFT JOIN stockmaster sm ON sm.stockid = d.stkcode
			WHERE d.lineoptionno = 0 AND d.invoiceno IN (%s) GROUP BY d.invoiceno, COALESCE(sm.brand, 0)",
	];
	$label = ['q' => 'Quotation value by brand', 'po' => 'PO value by brand', 'dc' => 'DC value by brand', 'inv' => 'Invoice value by brand'][$kind] ?? 'Value by brand';
	$mix = [];
	$used = [];
	$orderNos = array_values(array_filter(array_map('intval', $orderNos)));
	foreach (array_chunk($orderNos, 1000) as $chunk) {
		$byOrder = [];
		foreach (poRows($db, sprintf($byKind[$kind], implode(',', $chunk)), $label, $errors) as $r) {
			if ((float)$r['v'] > 0) $byOrder[(int)$r['o']][(int)$r['b']] = (float)$r['v'];
		}
		foreach ($byOrder as $o => $parts) {
			$total = array_sum($parts);
			if ($total <= 0) continue;
			arsort($parts);
			$flat = [];
			foreach ($parts as $b => $v) {
				$flat[] = $b;
				$flat[] = round($v / $total, 5);
				$used[$b] = true;
			}
			$mix[(string)$o] = $flat;
		}
	}
	$names = [];
	$ids = array_filter(array_keys($used));
	if ($ids) {
		foreach (poRows($db, "SELECT manufacturers_id id, manufacturers_name n FROM manufacturers WHERE manufacturers_id IN (" . implode(',', array_map('intval', $ids)) . ")", 'Brand names', $errors) as $r) {
			$names[(string)$r['id']] = trim(html_entity_decode((string)$r['n'], ENT_QUOTES, 'UTF-8'));
		}
	}
	return ['names' => (object)$names, 'mix' => (object)$mix];
}

/** Customer name of each sales case, so document lists can say who the document is for. */
function sdCaseCustomers($db, array $refs, array &$errors) {
	$out = [];
	foreach (array_chunk($refs, 1000) as $chunk) {
		$in = implode(',', array_map(function ($ref) use ($db) { return "'" . sdEsc($db, $ref) . "'"; }, $chunk));
		foreach (poRows($db, "SELECT sc.salescaseref c, dm.name n FROM salescase sc INNER JOIN debtorsmaster dm ON dm.debtorno = sc.debtorno
			WHERE sc.salescaseref IN ($in)", 'Customer names', $errors) as $r) {
			$out[(string)$r['c']] = trim(html_entity_decode((string)$r['n'], ENT_QUOTES, 'UTF-8'));
		}
	}
	return (object)$out;
}
