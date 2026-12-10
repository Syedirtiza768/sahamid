<?php
/**
 * OC dates and PO received dates
 * -------------------------------------------------------------------------
 * An OC's date (its order confirmation date) is the day the OC was created,
 * unless someone has set another date. Every change is kept in
 * sales_oc_date_changes, and the latest row is the OC's date. ocs.confirmeddate
 * ("Confirmed Order Date" on the OC) is kept in step so the OC shows the same date.
 *
 * A sales case's PO received date is salescase.podate. A correction is kept in
 * sales_po_date_changes.
 *
 * Rules for both: a reason is required, the date cannot be in the future, and it
 * cannot be before the sales case's enquiry date (its opening date when blank).
 */

/**
 * The OC and PO date APIs are not listed in the scripts table, and the scripts list is
 * kept in each user's session from sign-in. So they pass session.inc's page check with
 * token 0, which every security role holds, and then check the token of the page the
 * change belongs to (saveOC.php for an OC date, salescaseview.php for a PO date).
 */
function sddCanUsePage($script) {
	$tokens = $_SESSION['AllowedPageSecurityTokens'] ?? null;
	$token = $_SESSION['PageSecurityArray'][$script] ?? null;
	return is_array($tokens) && $token !== null && in_array($token, $tokens);
}

function sddTableExists($db, $table) {
	$res = mysqli_query($db, "SHOW TABLES LIKE '" . mysqli_real_escape_string($db, $table) . "'");
	return $res && mysqli_num_rows($res) > 0;
}

function sddValidDate($d) {
	if (!is_string($d) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $d)) return false;
	list($y, $m, $day) = array_map('intval', explode('-', $d));
	return checkdate($m, $day, $y);
}

function sddRow($db, $sql, $types, $params) {
	$stmt = mysqli_prepare($db, $sql);
	if (!$stmt) return null;
	mysqli_stmt_bind_param($stmt, $types, ...$params);
	if (!mysqli_stmt_execute($stmt)) return null;
	$res = mysqli_stmt_get_result($stmt);
	$row = $res ? mysqli_fetch_assoc($res) : null;
	mysqli_stmt_close($stmt);
	return $row;
}

function sddExec($db, $sql, $types, $params) {
	$stmt = mysqli_prepare($db, $sql);
	if (!$stmt) return false;
	mysqli_stmt_bind_param($stmt, $types, ...$params);
	$ok = mysqli_stmt_execute($stmt);
	mysqli_stmt_close($stmt);
	return $ok;
}

/** Earliest date a case's OC or PO may carry: the enquiry date, else the opening date. */
function sddEarliest($case) {
	foreach (['enquirydate', 'commencementdate'] as $field) {
		$d = substr((string)($case[$field] ?? ''), 0, 10);
		if (sddValidDate($d) && $d > '1900-01-01') return $d;
	}
	return null;
}

function sddToday() {
	return (new DateTimeImmutable('now', new DateTimeZone('Asia/Karachi')))->format('Y-m-d');
}

/** Shared checks; returns an error message or null. */
function sddCheck($newDate, $reason, $case) {
	if (!sddValidDate($newDate)) return 'Enter a valid date.';
	if ($newDate > sddToday()) return 'The date cannot be in the future.';
	$earliest = sddEarliest($case);
	if ($earliest !== null && $newDate < $earliest) return 'The date cannot be before the enquiry date (' . $earliest . ').';
	if (mb_strlen(trim($reason)) < 3) return 'Give a reason for the change.';
	if (mb_strlen($reason) > 500) return 'Keep the reason under 500 characters.';
	return null;
}

/** The OC's date now: the latest recorded change, else the day it was created. */
function sddOcDate($db, $orderno) {
	if (sddTableExists($db, 'sales_oc_date_changes')) {
		$row = sddRow($db, 'SELECT DATE_FORMAT(new_date, "%Y-%m-%d") d FROM sales_oc_date_changes WHERE orderno = ? ORDER BY id DESC LIMIT 1', 'i', [(int)$orderno]);
		if ($row) return $row['d'];
	}
	$row = sddRow($db, 'SELECT DATE_FORMAT(MIN(orddate), "%Y-%m-%d") d FROM ocs WHERE orderno = ?', 'i', [(int)$orderno]);
	return $row ? $row['d'] : null;
}

/** Latest change of an OC's date, for display: [date, by, at, reason] or null. */
function sddLastOcChange($db, $orderno) {
	if (!sddTableExists($db, 'sales_oc_date_changes')) return null;
	return sddRow($db, 'SELECT DATE_FORMAT(c.new_date, "%Y-%m-%d") new_date, DATE_FORMAT(c.old_date, "%Y-%m-%d") old_date, c.reason,
		DATE_FORMAT(c.changed_at, "%Y-%m-%d %H:%i") changed_at, COALESCE(u.realname, c.changed_by) changed_by
		FROM sales_oc_date_changes c LEFT JOIN www_users u ON u.userid = c.changed_by WHERE c.orderno = ? ORDER BY c.id DESC LIMIT 1', 'i', [(int)$orderno]);
}

function sddLastPoChange($db, $salescaseref) {
	if (!sddTableExists($db, 'sales_po_date_changes')) return null;
	return sddRow($db, 'SELECT DATE_FORMAT(c.new_podate, "%Y-%m-%d") new_date, DATE_FORMAT(c.old_podate, "%Y-%m-%d") old_date, c.reason,
		DATE_FORMAT(c.changed_at, "%Y-%m-%d %H:%i") changed_at, COALESCE(u.realname, c.changed_by) changed_by
		FROM sales_po_date_changes c LEFT JOIN www_users u ON u.userid = c.changed_by WHERE c.salescaseref = ? ORDER BY c.id DESC LIMIT 1', 's', [(string)$salescaseref]);
}

/**
 * Set an OC's date. Returns ['ok' => true, 'date' => ...] or ['ok' => false, 'error' => ...].
 * Only OCs on open sales cases can be changed, as only those OCs can be edited.
 */
function sddSetOcDate($db, $orderno, $salescaseref, $newDate, $reason, $userId) {
	if (!sddTableExists($db, 'sales_oc_date_changes')) return ['ok' => false, 'error' => 'OC dates cannot be changed until the database update (migrations/sales_oc_po_dates.sql) is run.'];
	$oc = sddRow($db, 'SELECT o.orderno, o.salescaseref, sc.closed, sc.enquirydate, sc.commencementdate
		FROM ocs o INNER JOIN salescase sc ON sc.salescaseref = o.salescaseref WHERE o.orderno = ? AND o.salescaseref = ? LIMIT 1', 'is', [(int)$orderno, (string)$salescaseref]);
	if (!$oc) return ['ok' => false, 'error' => 'OC not found on this sales case.'];
	if ((int)$oc['closed'] !== 0) return ['ok' => false, 'error' => 'The sales case is closed, so its OC cannot be changed.'];
	$error = sddCheck($newDate, $reason, $oc);
	if ($error) return ['ok' => false, 'error' => $error];
	$current = sddOcDate($db, $orderno);
	if ($current === $newDate) return ['ok' => true, 'date' => $newDate, 'unchanged' => true];

	mysqli_begin_transaction($db);
	$ok = sddExec($db, 'INSERT INTO sales_oc_date_changes (orderno, salescaseref, old_date, new_date, reason, changed_by, changed_at) VALUES (?, ?, ?, ?, ?, ?, NOW())',
			'isssss', [(int)$orderno, (string)$oc['salescaseref'], $current, $newDate, trim($reason), (string)$userId])
		&& sddExec($db, 'UPDATE ocs SET confirmeddate = ? WHERE orderno = ?', 'si', [$newDate, (int)$orderno]);
	if (!$ok) {
		mysqli_rollback($db);
		return ['ok' => false, 'error' => 'The OC date could not be saved. Try again.'];
	}
	mysqli_commit($db);
	return ['ok' => true, 'date' => $newDate, 'previous' => $current];
}

/** Set a sales case's PO received date (salescase.podate). */
function sddSetPoDate($db, $salescaseref, $newDate, $reason, $userId) {
	if (!sddTableExists($db, 'sales_po_date_changes')) return ['ok' => false, 'error' => 'PO dates cannot be changed until the database update (migrations/sales_oc_po_dates.sql) is run.'];
	$case = sddRow($db, 'SELECT salescaseref, closed, enquirydate, commencementdate, podate FROM salescase WHERE salescaseref = ? LIMIT 1', 's', [(string)$salescaseref]);
	if (!$case) return ['ok' => false, 'error' => 'Sales case not found.'];
	if ((int)$case['closed'] !== 0) return ['ok' => false, 'error' => 'The sales case is closed, so its PO date cannot be changed.'];
	$error = sddCheck($newDate, $reason, $case);
	if ($error) return ['ok' => false, 'error' => $error];
	$old = ($case['podate'] && substr($case['podate'], 0, 4) > '1900') ? $case['podate'] : null;
	if ($old !== null && substr($old, 0, 10) === $newDate) return ['ok' => true, 'date' => $newDate, 'unchanged' => true];
	// Keep the time of day when only the date moves; a first PO date starts at midnight.
	$newValue = $newDate . ' ' . ($old !== null ? substr($old, 11, 8) : '00:00:00');

	mysqli_begin_transaction($db);
	$ok = sddExec($db, 'INSERT INTO sales_po_date_changes (salescaseref, old_podate, new_podate, reason, changed_by, changed_at) VALUES (?, ?, ?, ?, ?, NOW())',
			'sssss', [(string)$case['salescaseref'], $old, $newValue, trim($reason), (string)$userId])
		&& sddExec($db, 'UPDATE salescase SET podate = ? WHERE salescaseref = ?', 'ss', [$newValue, (string)$case['salescaseref']]);
	if (!$ok) {
		mysqli_rollback($db);
		return ['ok' => false, 'error' => 'The PO date could not be saved. Try again.'];
	}
	mysqli_commit($db);
	return ['ok' => true, 'date' => $newDate, 'previous' => $old === null ? null : substr($old, 0, 10)];
}
