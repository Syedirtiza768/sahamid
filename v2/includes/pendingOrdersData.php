<?php
/**
 * Pending Orders Dashboard: data layer
 * -------------------------------------------------------------------------
 * Builds the list of order lines still waiting for delivery, using the same rules
 * as the existing Pending Orders report (reports/pending/pendingorders.php), so the
 * two agree line for line:
 *
 *   - Sales cases that are still open (salescase.closed = 0).
 *   - Ordered qty  = OC quantity x option quantity, all OCs on the case, per item.
 *   - Delivered qty = DC quantity x option quantity, all DCs on the case, per item.
 *   - Pending qty  = ordered - delivered; only lines with pending qty > 0 are kept.
 *   - Unit price   = average OC unit price x (1 - average OC discount) for the case and item.
 *   - Pending value = pending qty x unit price.
 *   - Age          = days since the customer PO date on the case (salescase.podate).
 *   - Location     = Model Town for MT customers, Show Room for SR customers.
 *
 * Two fixes over the old report, which only matter when the data is unusual:
 *   - ocs and dcs hold one row per (order, PO number); they are reduced to one row
 *     per order first, so an order with two PO numbers is not counted twice.
 *   - Items whose brand is missing from the brand list are kept as "No brand"
 *     instead of disappearing from the report.
 *
 * Team = the sales team the salesperson belongs to in Sales Team Groups
 * (salesteam.members, else salesteam.lead). Someone in no team, or in more than
 * one, is shown under "Unassigned" and listed in the data notes.
 *
 * Cost and margin (only for users with director_special) use the same landed-cost
 * rule as the old report's purchase price column.
 */

function poEsc($db, $v) { return mysqli_real_escape_string($db, (string)$v); }

function poRows($db, $sql, $label, &$errors) {
	$r = @mysqli_query($db, $sql);
	if (!$r) {
		$errors[] = ['figure' => $label, 'error' => mysqli_error($db)];
		return [];
	}
	$out = [];
	while ($row = mysqli_fetch_assoc($r)) $out[] = $row;
	mysqli_free_result($r);
	return $out;
}

/** Salesperson name => team name, plus notes for people in no team or several. */
function poTeamMap($db, &$errors) {
	$memberOf = [];
	$leadOf = [];
	$teams = [];
	foreach (poRows($db, "SELECT id, name, lead, members FROM salesteam ORDER BY id", 'Sales teams', $errors) as $t) {
		$name = trim((string)$t['name']);
		if ($name === '') $name = 'Team ' . $t['id'];
		$teams[(int)$t['id']] = $name;
		foreach (array_filter(array_map('trim', explode(',', (string)$t['members'])), 'strlen') as $m) {
			$memberOf[$m][(int)$t['id']] = $name;
		}
		$lead = trim((string)$t['lead']);
		if ($lead !== '') $leadOf[$lead][(int)$t['id']] = $name;
	}
	return ['memberOf' => $memberOf, 'leadOf' => $leadOf, 'teams' => $teams];
}

/** Resolves one salesperson; returns [team, note or null]. */
function poTeamFor($map, $salesman) {
	$m = $map['memberOf'][$salesman] ?? [];
	if (count($m) === 1) return [reset($m), null];
	if (count($m) > 1) return ['Unassigned', 'is a member of ' . count($m) . ' teams (' . implode(', ', $m) . ')'];
	$l = $map['leadOf'][$salesman] ?? [];
	if (count($l) === 1) return [reset($l), null];
	if (count($l) > 1) return ['Unassigned', 'leads ' . count($l) . ' teams (' . implode(', ', $l) . ') and is a member of none'];
	return ['Unassigned', 'is not in any sales team'];
}

/**
 * Landed unit cost per item, exactly as the old report's "Unit Purchase Price":
 * current stock valued from the newest IGP cost lots, else the latest adjusted
 * price x landing factor. Returns stockid => cost (null when unknown).
 */
function poUnitCosts($db, array $stockIds, &$errors) {
	$costs = [];
	if (!$stockIds) return $costs;
	require_once __DIR__ . '/../../itemsReport/report_helpers.php';
	$in = "'" . implode("','", array_map(function ($id) use ($db) { return poEsc($db, $id); }, $stockIds)) . "'";

	$lots = [];
	foreach (poRows($db, "SELECT stockid, quantity, price, adjust_unit_price, landing_factor
			FROM igp_parchi WHERE stockid IN ($in) ORDER BY stockid, pdate DESC, id DESC", 'Item cost lots', $errors) as $r) {
		$lots[$r['stockid']][] = [
			'quantity' => (float)$r['quantity'],
			'price' => (float)$r['price'],
			'adjust_unit_price' => (float)($r['adjust_unit_price'] ?? 0),
			'landing_factor' => (float)($r['landing_factor'] ?? 1),
		];
	}
	$onHand = [];
	foreach (poRows($db, "SELECT stockid, SUM(quantity) q FROM locstock WHERE stockid IN ($in) GROUP BY stockid", 'Stock on hand', $errors) as $r) {
		$onHand[$r['stockid']] = (float)$r['q'];
	}
	try {
		$fallback = getReportFallbackPrices($db, $in);
	} catch (Exception $e) {
		$errors[] = ['figure' => 'Fallback item prices', 'error' => $e->getMessage()];
		$fallback = [];
	}

	foreach ($stockIds as $sid) {
		$qty = $onHand[$sid] ?? 0;
		$p = calculatePriceForStock($lots[$sid] ?? [], $qty, $fallback[$sid]['price'] ?? 0);
		$landed = ($qty > 0 && (float)$p['total_quantity'] > 0) ? (float)$p['total_bpitems_price'] / $qty : 0;

		$adjust = 0;
		$factor = 1;
		if (!empty($lots[$sid])) {
			$adjust = (float)($lots[$sid][0]['adjust_unit_price'] ?? 0);
			$factor = (float)($lots[$sid][0]['landing_factor'] ?? 1);
		}
		if ($factor <= 0) {
			$factor = 0;
			foreach ($lots[$sid] ?? [] as $lot) {
				if ((float)$lot['landing_factor'] > 0) { $factor = (float)$lot['landing_factor']; break; }
			}
			if ($factor <= 0) $factor = 1;
		}
		$unit = $landed > 0 ? $landed : $adjust * $factor;
		$costs[$sid] = $unit > 0 ? round($unit, 2) : null;
	}
	return $costs;
}

/**
 * All pending order lines. Returns
 *   ['cols' => [...], 'rows' => [[...], ...], 'notes' => [...], 'errors' => [...], 'withCost' => bool]
 * Rows are value arrays in 'cols' order, to keep the JSON small.
 */
function poCompute($db, $withCost) {
	$errors = [];
	$open = "SELECT salescaseref FROM salescase WHERE closed = 0";

	// Ordered quantity per case and item, with the details shown on each line.
	$ordered = poRows($db, "SELECT o.salescaseref, od.stkcode,
			SUM(od.quantity * oo.quantity) AS qty_po,
			AVG(od.unitprice) AS avg_price, AVG(od.discountpercent) AS avg_disc
		FROM (SELECT orderno, MIN(salescaseref) salescaseref FROM ocs GROUP BY orderno) o
		INNER JOIN ocdetails od ON od.orderno = o.orderno
		INNER JOIN ocoptions oo ON oo.orderno = od.orderno AND oo.lineno = od.orderlineno
		WHERE o.salescaseref IN ($open)
		GROUP BY o.salescaseref, od.stkcode", 'Ordered quantities (OC)', $errors);

	$delivered = [];
	foreach (poRows($db, "SELECT d.salescaseref, dd.stkcode, SUM(dd.quantity * dop.quantity) AS qty_dc
		FROM (SELECT orderno, MIN(salescaseref) salescaseref FROM dcs GROUP BY orderno) d
		INNER JOIN dcdetails dd ON dd.orderno = d.orderno
		INNER JOIN dcoptions dop ON dop.orderno = dd.orderno AND dop.lineno = dd.orderlineno
		WHERE d.salescaseref IN ($open)
		GROUP BY d.salescaseref, dd.stkcode", 'Delivered quantities (DC)', $errors) as $r) {
		$delivered[$r['salescaseref']][$r['stkcode']] = (float)$r['qty_dc'];
	}

	$pending = [];
	$cases = [];
	$items = [];
	foreach ($ordered as $r) {
		$dc = $delivered[$r['salescaseref']][$r['stkcode']] ?? 0.0;
		$left = (float)$r['qty_po'] - $dc;
		if ($left <= 0) continue;
		$r['qty_dc'] = $dc;
		$r['pending'] = $left;
		$pending[] = $r;
		$cases[$r['salescaseref']] = true;
		$items[$r['stkcode']] = true;
	}

	$notes = [];
	$rowsOut = [];
	if ($pending) {
		$caseIn = "'" . implode("','", array_map(function ($v) use ($db) { return poEsc($db, $v); }, array_keys($cases))) . "'";
		$itemIn = "'" . implode("','", array_map(function ($v) use ($db) { return poEsc($db, $v); }, array_keys($items))) . "'";

		$caseInfo = [];
		foreach (poRows($db, "SELECT sc.salescaseref, sc.salesman, sc.debtorno,
				IF(sc.podate IS NULL OR sc.podate < '1971-01-01', NULL, DATE(sc.podate)) AS podate,
				dm.name AS customer
			FROM salescase sc LEFT JOIN debtorsmaster dm ON dm.debtorno = sc.debtorno
			WHERE sc.salescaseref IN ($caseIn)", 'Sales cases', $errors) as $r) {
			$caseInfo[$r['salescaseref']] = $r;
		}
		$itemInfo = [];
		foreach (poRows($db, "SELECT sm.stockid, sm.mnfpno, sm.description, m.manufacturers_name AS brand
			FROM stockmaster sm LEFT JOIN manufacturers m ON m.manufacturers_id = sm.brand
			WHERE sm.stockid IN ($itemIn)", 'Items', $errors) as $r) {
			$itemInfo[$r['stockid']] = $r;
		}
		$quoted = [];
		foreach (poRows($db, "SELECT so.salescaseref, sd.stkcode, SUM(sd.quantity * sop.quantity) AS qty_q
			FROM salesorders so
			INNER JOIN salesorderdetails sd ON sd.orderno = so.orderno
			INNER JOIN salesorderoptions sop ON sop.orderno = sd.orderno AND sop.lineno = sd.orderlineno
			WHERE so.salescaseref IN ($caseIn)
			GROUP BY so.salescaseref, sd.stkcode", 'Quoted quantities', $errors) as $r) {
			$quoted[$r['salescaseref']][$r['stkcode']] = (float)$r['qty_q'];
		}

		$teamMap = poTeamMap($db, $errors);
		$teamNotes = [];
		$costs = $withCost ? poUnitCosts($db, array_keys($items), $errors) : [];
		$today = new DateTime(date('Y-m-d'));
		$missingPrice = 0;
		$missingPo = 0;

		foreach ($pending as $r) {
			$c = $caseInfo[$r['salescaseref']] ?? ['salesman' => '', 'debtorno' => '', 'podate' => null, 'customer' => ''];
			$it = $itemInfo[$r['stkcode']] ?? ['mnfpno' => '', 'description' => '', 'brand' => null];
			$sm = trim((string)$c['salesman']);
			list($team, $teamNote) = poTeamFor($teamMap, $sm);
			if ($teamNote !== null && $sm !== '') $teamNotes[$sm] = $sm . ' ' . $teamNote;
			if ($sm === '') $teamNotes['(blank)'] = 'Some sales cases have no salesperson';

			$deb = strtoupper((string)$c['debtorno']);
			$loc = strpos($deb, 'MT') === 0 ? 'Model Town' : (strpos($deb, 'SR') === 0 ? 'Show Room' : 'Other');
			$age = null;
			if ($c['podate']) {
				$age = (int)(new DateTime($c['podate']))->diff($today)->format('%r%a');
			} else {
				$missingPo++;
			}
			// The old report multiplies by the unrounded price and rounds only the total; so does this.
			$rawUnit = $r['avg_price'] === null ? null : (float)$r['avg_price'] * (1 - (float)$r['avg_disc']);
			$unit = $rawUnit === null ? null : round($rawUnit, 2);
			if ($unit === null || $unit <= 0) $missingPrice++;
			$value = $rawUnit === null ? 0 : round($r['pending'] * $rawUnit, 2);

			$row = [
				$r['salescaseref'], $c['podate'], $age,
				$it['brand'] === null || $it['brand'] === '' ? 'No brand' : $it['brand'],
				$r['stkcode'], (string)$it['mnfpno'], (string)$it['description'],
				(string)$c['customer'], $loc, $sm === '' ? '(none)' : $sm, $team,
				$quoted[$r['salescaseref']][$r['stkcode']] ?? 0.0,
				(float)$r['qty_po'], (float)$r['qty_dc'], (float)$r['pending'],
				$unit, $value,
			];
			if ($withCost) {
				$uc = $costs[$r['stkcode']] ?? null;
				$row[] = $uc;
				$row[] = $uc === null ? null : round($r['pending'] * $uc, 2);
			}
			$rowsOut[] = $row;
		}

		foreach ($teamNotes as $n) $notes[] = $n . '; their orders are shown under Unassigned.';
		if ($missingPo) $notes[] = $missingPo . ' pending line' . ($missingPo === 1 ? ' is' : 's are') . ' on sales cases with no PO date, so their age is not known.';
		if ($missingPrice) $notes[] = $missingPrice === 1
			? '1 pending line has a zero OC price, so it adds quantity but no value.'
			: $missingPrice . ' pending lines have a zero OC price, so they add quantity but no value.';
	}

	$cols = ['case', 'poDate', 'age', 'brand', 'stockid', 'partNo', 'description', 'customer', 'location',
		'salesperson', 'team', 'qtyQuoted', 'qtyPo', 'qtyDc', 'qtyPending', 'unitPrice', 'value'];
	if ($withCost) { $cols[] = 'unitCost'; $cols[] = 'cost'; }

	return ['cols' => $cols, 'rows' => $rowsOut, 'notes' => $notes, 'errors' => $errors, 'withCost' => (bool)$withCost];
}
