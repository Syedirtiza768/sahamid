<?php

require_once __DIR__ . '/salesReportTrends.php';

/** Document rows for one segment, from the same sources and scope as the chart. */
function salesReportDrilldown($db, $metric, $reportFrom, $reportTo, $from, $to, $teamMap, $visible, $team, $person, &$errors, $dashboardRules = false) {
	$teamFor = salesReportTrendTeamResolver($teamMap, $visible, $person);
	$rows = [];
	$add = function ($date, $salesperson, $case, $document, $value, $quantity = 1, $debtor = '') use (&$rows, $teamFor, $team, $from, $to, $metric) {
		if ($date > $to || ($metric !== 'ar' && $date < $from)) return;
		$id = $teamFor($salesperson);
		if ($id === null || ($team !== 'all' && $id !== $team)) return;
		$rows[] = ['date' => $date, 'salesperson' => $salesperson, 'case' => (string)$case, 'document' => (string)$document,
			'value' => $value === null ? null : (float)$value, 'count' => (int)$quantity, 'debtor' => (string)$debtor, 'team' => $id];
	};
	if ($metric === 'quote') {
		$quotes = salesReportQuotationRows($db, $reportFrom, $reportTo, $errors, true);
		$positive = salesReportQuotationTotals($quotes, $teamFor);
		foreach ($quotes as $row) {
			if (isset($positive[$row['customer']])) $add($row['d'], $row['sp'], $row['c'], $row['document'], $row['v']);
		}
	} elseif (($metric === 'invoice' || $metric === 'invoiceCount') && $dashboardRules) {
		// The dashboard credits invoices to the sales case's salesperson (see sdCompute()).
		$activity = sdCompute($db, $reportFrom, $reportTo, true, 'inv', true);
		$errors = array_merge($errors, $activity['errors']);
		foreach ($activity['rows'] as $row) $add($row[0], $activity['people'][$row[1]][0], $row[6], $row[5], $row[3]);
	} elseif ($metric === 'invoice' || $metric === 'invoiceCount') {
		foreach (salesReportInvoiceRows($db, $reportFrom, $reportTo, $errors, true) as $row) {
			if ($person !== null && $row['code'] !== $person['code']) continue;
			$add($row['d'], $row['sp'], $row['c'], $row['document'], $row['v'], $row['n'], $row['debtor']);
		}
	} elseif ($metric === 'ar') {
		$nextDay = (new DateTimeImmutable($to))->modify('+1 day')->format('Y-m-d');
		foreach (salesReportReceivableTransactions($db, $to, $nextDay, $errors, true) as $row) {
			if ($row['base'] === null) continue;
			$balance = max(0, (float)$row['base'] - (float)$row['openingAlloc']) * (int)$row['copies'];
			if ($balance > 0) $add($row['posted'], $row['sp'], $row['c'], $row['document'], $balance, 1, $row['debtor']);
		}
	} else {
		// Use the report-wide date range so a DC with multiple headers gets the same date as in the chart.
		$activity = sdCompute($db, $reportFrom, $reportTo, true, $metric, $dashboardRules);
		$errors = array_merge($errors, $activity['errors']);
		foreach ($activity['rows'] as $row) {
			$add($row[0], $activity['people'][$row[1]][0], $row[6], $row[5], $row[3]);
		}
	}
	if ($errors) return [];

	$cases = $accounts = [];
	$in = function ($keys) use ($db) {
		return "'" . implode("','", array_map(function ($key) use ($db) { return poEsc($db, $key); }, $keys)) . "'";
	};
	$caseKeys = array_unique(array_filter(array_column($rows, 'case'), 'strlen'));
	$debtorKeys = array_unique(array_filter(array_column($rows, 'debtor'), 'strlen'));
	if ($caseKeys) {
		foreach (poRows($db, "SELECT sc.salescaseref, dm.name FROM salescase sc LEFT JOIN debtorsmaster dm ON dm.debtorno = sc.debtorno
			WHERE sc.salescaseref IN (" . $in($caseKeys) . ')', 'Case customers', $errors) as $row) $cases[poKey($row['salescaseref'])] = $row['name'];
	}
	if ($debtorKeys) {
		foreach (poRows($db, "SELECT debtorno, name FROM debtorsmaster WHERE debtorno IN (" . $in($debtorKeys) . ')', 'Invoice customers', $errors) as $row) $accounts[poKey($row['debtorno'])] = $row['name'];
	}
	foreach ($rows as &$row) {
		$row['customer'] = $accounts[poKey($row['debtor'])] ?? $cases[poKey($row['case'])] ?? '';
		unset($row['debtor']);
	}
	unset($row);
	usort($rows, function ($a, $b) { return strcmp($b['date'], $a['date']) ?: strnatcasecmp($a['document'], $b['document']); });
	return $rows;
}

function salesReportSendDrilldown($db, $input, $reportFrom, $reportTo, $teamMap, $scopeTeam, $person, $errors = [], $dashboardRules = false) {
	$metric = $input['drill'] ?? '';
	$from = $input['bucketFrom'] ?? '';
	$to = $input['bucketTo'] ?? '';
	$team = $input['segment'] ?? '';
	$teamList = $input['visibleTeams'] ?? '';
	$available = salesReportTrendTeams($teamMap, $scopeTeam);
	$ids = is_string($teamList) && $teamList !== '' ? explode(',', $teamList) : [];
	$visible = array_intersect_key($available, array_fill_keys($ids, true));
	if ($errors) {
		http_response_code(503);
		echo json_encode(['error' => 'Sales team assignments could not be loaded.']);
		return;
	}
	if (!in_array($metric, ['enq', 'quote', 'po', 'dc', 'invoice', 'invoiceCount', 'ar'], true) ||
		!salesReportValidCustom($from, $to) || $from < $reportFrom || $to > $reportTo || !$visible || array_diff($ids, array_keys($visible)) ||
		!is_string($team) || ($team !== 'all' && !isset($visible[$team]))) {
		http_response_code(400);
		echo json_encode(['error' => 'Choose a valid chart segment.']);
		return;
	}
	$rows = salesReportDrilldown($db, $metric, $reportFrom, $reportTo, $from, $to, $teamMap, $visible, $team, $person, $errors, $dashboardRules);
	if ($errors) {
		http_response_code(503);
		echo json_encode(['error' => 'The records behind this segment could not be read. Try again.']);
		return;
	}
	echo json_encode(['rows' => $rows], JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE);
}
