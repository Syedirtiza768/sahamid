<?php

require_once __DIR__ . '/salesPerformanceDashData.php';
require_once __DIR__ . '/salesReportInvoiceSource.php';
require_once __DIR__ . '/salesReportReceivables.php';

function salesReportToday() {
	return (new DateTimeImmutable('now', new DateTimeZone('Asia/Karachi')))->format('Y-m-d');
}

function salesReportValidCustom($from, $to) {
	return sdValidDate($from) && sdValidDate($to) && $from <= $to && $to <= salesReportToday();
}

function salesReportBuckets($from, $to, $weekly) {
	$periods = [];
	$start = new DateTimeImmutable($weekly ? sdWeekStart($from) : substr($from, 0, 7) . '-01');
	while ($start->format('Y-m-d') <= $to) {
		$next = $start->modify($weekly ? '+7 days' : '+1 month');
		$first = $start->format('Y-m-d');
		$last = $next->modify('-1 day')->format('Y-m-d');
		$periods[] = ['from' => max($from, $first), 'to' => min($to, $last),
			'label' => $start->format($weekly ? 'j M Y' : 'M Y'), 'partial' => $first < $from || $last > $to];
		$start = $next;
	}
	return $periods;
}

function salesReportTeamScope($db, $map, $team, &$errors) {
	if ($team === 'all') return null;
	$codes = $names = $assignedCodes = $assignedNames = [];
	foreach (poRows($db, 'SELECT salesmancode, salesmanname FROM salesman', 'Salesperson assignments', $errors) as $person) {
		$id = poTeamIdFor($map, $person['salesmanname']);
		if ($id === $team) {
			$codes[] = $person['salesmancode'];
			$names[] = $person['salesmanname'];
		}
		if ($id !== 'unassigned') {
			$assignedCodes[] = $person['salesmancode'];
			$assignedNames[] = $person['salesmanname'];
		}
	}
	// Legacy records may still refer to a configured team member whose salesman row was removed.
	foreach (array_keys($map['memberOf'] + $map['leadOf']) as $name) {
		$id = poTeamIdFor($map, $name);
		if ($id === $team) $names[] = $name;
		if ($id !== 'unassigned') $assignedNames[] = $name;
	}
	return ['label' => $map['teams'][$team] ?? 'Unassigned', 'unassigned' => $team === 'unassigned',
		'codes' => array_unique($codes), 'names' => array_unique($names),
		'assignedCodes' => $assignedCodes, 'assignedNames' => array_unique($assignedNames)];
}

/** Latest-order, first-option valuation used by Customerwise Sales Director. */
function salesReportQuotationRows($db, $from, $to, &$errors, $documents = false) {
	$select = $documents ? ', so.orderno document, sc.salescaseref c' : '';
	$group = $documents ? ', so.orderno, sc.salescaseref' : '';
	return poRows($db, "SELECT DATE(so.orddate) d, sc.salesman sp, HEX(WEIGHT_STRING(RTRIM(dm.name))) customer $select,
		SUM(od.unitprice * (1 - od.discountpercent) * od.quantity * oo.quantity) v
		FROM salesorderdetails od
		INNER JOIN salesorderoptions oo ON oo.orderno = od.orderno AND oo.lineno = od.orderlineno
		INNER JOIN salesorders so ON so.orderno = od.orderno
		INNER JOIN (SELECT MAX(orderno) orderno FROM salesorders GROUP BY salescaseref) latest ON latest.orderno = so.orderno
		INNER JOIN salescase sc ON sc.salescaseref = so.salescaseref
		INNER JOIN stockmaster st ON st.stockid = od.stkcode
		INNER JOIN manufacturers m ON m.manufacturers_id = st.brand
		INNER JOIN debtorsmaster dm ON dm.debtorno = sc.debtorno
		INNER JOIN debtortype dt ON dt.typeid = dm.typeid
		WHERE od.lineoptionno = 0 AND oo.optionno = 0 AND sc.salesman IS NOT NULL AND dt.typename IS NOT NULL
		AND so.orddate BETWEEN '$from' AND '$to'
		GROUP BY DATE(so.orddate), sc.salesman, customer $group", 'Customerwise quotations', $errors);
}

function salesReportInvoiceRows($db, $from, $to, &$errors, $documents = false) {
	$headers = salesReportPostedInvoiceHeaders($from, $to, $documents);
	$select = $documents ? ', i.invoiceno document, i.salescaseref c, i.debtorno debtor' : '';
	$group = $documents ? ', i.invoiceno, i.salescaseref, i.debtorno' : '';
	return poRows($db, "SELECT DATE(i.invoicesdate) d, sm.salesmanname sp, cb.salesman code, COUNT(*) n, SUM(dt.ovamount / (CASE WHEN i.gst LIKE '%inclusive%' OR i.gst LIKE '%exclusive%' THEN (CASE WHEN i.services = 1 THEN 1.16 ELSE 1.17 END) ELSE 1 END)) v $select
		FROM $headers i INNER JOIN debtortrans dt ON dt.type = 10 AND dt.transno = i.invoiceno AND dt.reversed = 0
		LEFT JOIN custbranch cb ON cb.branchcode = i.branchcode AND cb.debtorno = i.debtorno
		LEFT JOIN salesman sm ON sm.salesmancode = cb.salesman
		GROUP BY DATE(i.invoicesdate), sm.salesmanname, cb.salesman $group", 'Posted invoices', $errors);
}

/** Cross-Section invoice postings and their allocations before a given date. */
function salesReportReceivableTransactions($db, $to, $allocationBefore, &$errors, $documents = false) {
	$base = salesReportReceivableBase('dt');
	$eligible = salesReportReceivableEligible('dt');
	$select = $documents ? ', i.invoiceno document, i.salescaseref c, dt.debtorno debtor' : '';
	return poRows($db, "SELECT dt.id, DATE(dt.trandate) posted, $base base, sc.salesman sp, i.copies $select,
		COALESCE(a.alloc, 0) openingAlloc
		FROM debtortrans dt
		INNER JOIN (SELECT invoiceno, MIN(salescaseref) salescaseref, COUNT(*) copies FROM invoice
			GROUP BY invoiceno) i ON i.invoiceno = dt.transno
		LEFT JOIN salescase sc ON sc.salescaseref = i.salescaseref
		LEFT JOIN (SELECT transid_allocto, SUM(amt) alloc FROM custallocns WHERE datealloc < '$allocationBefore'
			GROUP BY transid_allocto) a ON a.transid_allocto = dt.id
		WHERE $eligible AND dt.trandate < DATE_ADD('$to', INTERVAL 1 DAY)", 'Outstanding receivables', $errors);
}

/** Return a dated movement stream for Cross-Section open-invoice balances. */
function salesReportReceivableMovements($db, $from, $to, &$errors) {
	$transactions = salesReportReceivableTransactions($db, $to, $from, $errors);
	$eligible = salesReportReceivableEligible('dt');
	$allocations = poRows($db, "SELECT a.transid_allocto id, DATE(a.datealloc) d, SUM(a.amt) v
		FROM custallocns a INNER JOIN debtortrans dt ON dt.id = a.transid_allocto
		WHERE $eligible AND a.datealloc >= '$from' AND a.datealloc < DATE_ADD('$to', INTERVAL 1 DAY)
		GROUP BY a.transid_allocto, DATE(a.datealloc) ORDER BY DATE(a.datealloc)", 'Outstanding receivables', $errors);
	$byTransaction = [];
	foreach ($allocations as $row) $byTransaction[$row['id']][] = $row;
	$movements = [];
	foreach ($transactions as $row) {
		if ($row['base'] === null) continue;
		// Cross-Section joins each invoice header. Keep that total basis even when legacy headers repeat.
		$copies = (int)$row['copies'];
		$posted = max($from, $row['posted']);
		$balance = (float)$row['base'] - (float)$row['openingAlloc'];
		$movements[] = [$posted, $row['sp'], max(0, $balance) * $copies];
		foreach ($byTransaction[$row['id']] ?? [] as $allocation) {
			$change = - (float)$allocation['v'];
			$delta = max(0, $balance + $change) - max(0, $balance);
			$balance += $change;
			$movements[] = [max($posted, $allocation['d']), $row['sp'], $delta * $copies];
		}
	}
	return $movements;
}

/**
 * Dated enquiry episodes with qualifying responses, closures and reopens.
 *
 * $stillUnanswered (Sales Performance Dashboard): an enquiry is unanswered only if it has not been
 * answered since, up to today; one answered after the period is not unanswered in it. Only those
 * episodes are returned, with 'closed' = the sales case is closed today. Without it (Executive
 * Report), each episode carries the date it ended as known at $to, for "open at each cutoff".
 */
function salesReportEnquiryEpisodes($db, $from, $to, &$errors, $stillUnanswered = false) {
	if (!sdHasTable($db, 'sales_performance_enquiry_events')) return null;
	$upTo = $stillUnanswered ? '' : "e.business_at < DATE_ADD('$to', INTERVAL 1 DAY) AND ";
	$rows = poRows($db, "SELECT e.salescaseref c, e.episode_no episode, e.event_type type, DATE(e.business_at) d,
		COALESCE(sm.salesmanname, sc.salesman) sp, dm.name customer, sc.closed
		FROM sales_performance_enquiry_events e
		INNER JOIN salescase sc ON sc.salescaseref = e.salescaseref
		LEFT JOIN salesman sm ON sm.salesmancode = e.credited_salesman_code
		LEFT JOIN debtorsmaster dm ON dm.debtorno = sc.debtorno
		WHERE $upTo e.voids_event_id IS NULL
		AND NOT EXISTS (SELECT 1 FROM sales_performance_enquiry_events v WHERE v.voids_event_id = e.id)
		AND NOT EXISTS (SELECT 1 FROM sales_performance_enquiry_events k WHERE k.corrects_event_id = e.id
			AND k.voids_event_id IS NULL AND NOT EXISTS (SELECT 1 FROM sales_performance_enquiry_events v WHERE v.voids_event_id = k.id))
		ORDER BY e.salescaseref, e.episode_no, e.business_at, e.id", 'Unanswered enquiries', $errors);
	$episodes = $openByCase = [];
	foreach ($rows as $row) {
		$key = $row['c'] . '|' . $row['episode'];
		if (in_array($row['type'], ['received', 'reopen'], true)) {
			$previous = $openByCase[$row['c']] ?? null;
			if ($previous !== null && $previous !== $key && $episodes[$previous]['end'] === null) $episodes[$previous]['end'] = $row['d'];
			if (!isset($episodes[$key])) $episodes[$key] = $row + ['end' => null];
			$openByCase[$row['c']] = $key;
		} elseif (isset($episodes[$key]) && $episodes[$key]['end'] === null &&
			in_array($row['type'], ['response', 'company_decline', 'customer_rejection', 'cancellation', 'duplicate', 'success'], true)) {
			// The ERP automatically records a quotation save as a response. Keep that established proxy visible.
			$episodes[$key]['end'] = $row['d'];
		}
	}
	if ($stillUnanswered) {
		return array_values(array_filter($episodes, function ($row) use ($to) { return $row['end'] === null && $row['d'] <= $to; }));
	}
	return array_values(array_filter($episodes, function ($row) use ($from) { return $row['end'] === null || $row['end'] > $from; }));
}

function salesReportTrendTeams($teamMap, $team) {
	$labels = $teamMap['teams'] + ['unassigned' => 'Unassigned'];
	return $team === 'all' ? $labels : array_intersect_key($labels, [$team => true]);
}

function salesReportTrendTeamResolver($teamMap, $labels, $person) {
	return function ($name) use ($teamMap, $labels, $person) {
		if ($person !== null && trim((string)$name) !== trim($person['name'])) return null;
		$id = poTeamIdFor($teamMap, $name);
		return isset($labels[$id]) ? $id : null;
	};
}

/** Customerwise includes a customer only when that customer's scoped total is positive. */
function salesReportQuotationTotals($quotes, $teamFor) {
	$customerTotals = [];
	foreach ($quotes as $row) {
		if ($teamFor($row['sp']) === null) continue;
		$customer = $row['customer'];
		$customerTotals[$customer] = ($customerTotals[$customer] ?? 0) + (float)$row['v'];
	}
	return array_filter($customerTotals, function ($total) { return round($total, 8) > 0; });
}

/**
 * $dashboardRules (Sales Performance Dashboard): invoices come from the dashboard's own rows (credited to the
 * sales case's salesperson), and unanswered enquiries are those still unanswered today, with enquiries on
 * closed sales cases counted separately ('closed'). See salesReportEnquiryEpisodes().
 */
function salesReportTrends($db, $from, $to, $activity, $teamMap, $team = 'all', $person = null, $clientTeamFilter = false, $dashboardRules = false) {
	$errors = [];
	$from = poEsc($db, $from);
	$to = poEsc($db, $to);
	$labels = salesReportTrendTeams($teamMap, $team);
	$teamFor = salesReportTrendTeamResolver($teamMap, $labels, $person);
	$daily = [];
	$add = function ($date, $name, $metric, $value) use (&$daily, $teamFor) {
		$id = $teamFor($name);
		if ($id !== null) $daily[$date][$metric][$id] = ($daily[$date][$metric][$id] ?? 0) + $value;
	};
	foreach ($activity['rows'] as $row) {
		$metric = $row[2];
		if (in_array($metric, ['enq', 'po', 'dc'], true)) $add($row[0], $activity['people'][$row[1]][0], $metric, $metric === 'enq' ? 1 : (float)$row[3]);
		if ($metric === 'inv' && $dashboardRules) {
			$add($row[0], $activity['people'][$row[1]][0], 'invoice', (float)$row[3]);
			$add($row[0], $activity['people'][$row[1]][0], 'invoiceCount', 1);
		}
	}
	$quotes = salesReportQuotationRows($db, $from, $to, $errors);
	$positiveCustomers = salesReportQuotationTotals($quotes, $teamFor);
	$customerKeys = $quotationFacts = [];
	foreach ($quotes as $row) {
		$id = $teamFor($row['sp']);
		if ($id === null) continue;
		$customer = $row['customer'];
		if (isset($positiveCustomers[$customer])) $add($row['d'], $row['sp'], 'quote', (float)$row['v']);
		if ($clientTeamFilter) {
			if (!isset($customerKeys[$customer])) $customerKeys[$customer] = count($customerKeys);
			$quotationFacts[] = [$row['d'], $customerKeys[$customer], $id, (float)$row['v']];
		}
	}
	if (!$dashboardRules) {
		foreach (salesReportInvoiceRows($db, $from, $to, $errors) as $row) {
			if ($person !== null && $row['code'] !== $person['code']) continue;
			$add($row['d'], $row['sp'], 'invoice', (float)$row['v']);
			$add($row['d'], $row['sp'], 'invoiceCount', (int)$row['n']);
		}
	}
	foreach (salesReportReceivableMovements($db, $from, $to, $errors) as $row) $add($row[0], $row[1], 'ar', $row[2]);
	$episodes = salesReportEnquiryEpisodes($db, $from, $to, $errors, $dashboardRules);
	$unanswered = [];
	foreach ($episodes ?? [] as $row) {
		$id = $teamFor($row['sp']);
		if ($id !== null) $unanswered[] = [$row['c'], $row['customer'], $row['d'], $row['end'], $row['sp'], $id, (int)$row['episode'], $row['type'],
			$dashboardRules && (int)$row['closed'] === 1 ? 1 : 0];
	}
	ksort($daily);
	$enquiryMetrics = $dashboardRules ? ['open', 'new', 'closed'] : ['open', 'new'];
	$metricByFigure = ['Enquiries' => ['enq'], 'Enquiry corrections' => ['enq'], 'PO received' => ['po'], 'Delivery challans' => ['dc'],
		'Customerwise quotations' => ['quote'], 'Posted invoices' => ['invoice', 'invoiceCount'], 'Outstanding receivables' => ['ar'],
		'Unanswered enquiries' => $enquiryMetrics];
	$unavailable = $episodes === null ? $enquiryMetrics : [];
	foreach (array_merge($activity['errors'], $errors) as $error) $unavailable = array_merge($unavailable, $metricByFigure[$error['figure']] ?? []);
	$series = [];
	foreach (['week' => true, 'month' => false] as $grain => $weekly) {
		$closing = [];
		$dates = array_keys($daily);
		$cursor = 0;
		foreach (salesReportBuckets($from, $to, $weekly) as $bucket) {
			$totals = [];
			while (isset($dates[$cursor]) && $dates[$cursor] <= $bucket['to']) {
				foreach ($daily[$dates[$cursor++]] as $metric => $values) foreach ($values as $key => $value) {
					if ($metric === 'ar') $closing[$key] = ($closing[$key] ?? 0) + $value;
					else $totals[$metric][$key] = ($totals[$metric][$key] ?? 0) + $value;
				}
			}
			$totals['ar'] = $closing;
			foreach ($unanswered as $row) {
				if ($row[2] > $bucket['to'] || ($row[3] !== null && $row[3] <= $bucket['to'])) continue;
				$key = $row[5];
				if ($row[8]) {
					// Unanswered, and the sales case is closed: counted apart, by the period it was received in.
					if ($row[2] >= $bucket['from']) $totals['closed'][$key] = ($totals['closed'][$key] ?? 0) + 1;
					continue;
				}
				$totals['open'][$key] = ($totals['open'][$key] ?? 0) + 1;
				if ($row[2] >= $bucket['from'] && $row[7] === 'received') $totals['new'][$key] = ($totals['new'][$key] ?? 0) + 1;
			}
			foreach ($totals as $metric => $values) {
				$precision = $metric === 'ar' ? 4 : 2;
				$totals[$metric] = (object)array_map(function ($value) use ($precision) { return round($value, $precision); }, $values);
			}
			$series[$grain][] = $bucket + ['values' => $totals];
		}
	}
	return ['teams' => (object)$labels, 'series' => $series, 'unanswered' => $unanswered, 'quotationFacts' => $quotationFacts,
		'enquiryRule' => $dashboardRules ? 'stillUnanswered' : 'atCutoff', 'poBasis' => $dashboardRules ? 'ocDate' : 'poDate',
		'period' => ['from' => $from, 'to' => $to, 'team' => $team, 'sp' => $person['code'] ?? 'all'],
		'unavailable' => array_values(array_unique($unavailable)), 'errors' => $errors];
}
