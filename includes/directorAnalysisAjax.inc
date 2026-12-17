<?php
/**
 * Shared start for the director-analysis JSON endpoints (closed cases, anomaly cases,
 * brand/customer/salesperson-wise sales, opportunity/PO/quotation pipelines).
 *
 * Include it from the endpoint after this setup:
 *     $PageSecurity = 0;               // the endpoint has no scripts row; token 0 is held by every role
 *     include('includes/session.inc'); // normal login check: no session means the login page, never data
 *     include('includes/directorAnalysisAjax.inc');
 *     $f = directorAjaxStart($db, 'brandwisesalesdirector.php', 'brandwisesalesdirector', 580);
 *
 * directorAjaxStart() applies the same gates as the page that calls the endpoint (that page's
 * security token and its permission), validates the dates and turns the filter-form values into
 * escaped SQL conditions. It answers with an empty JSON list and stops when a gate or a date fails.
 *
 * Filter values: salesperson and customer type are comma lists; an empty value, "0" (what the
 * form sends when nothing is chosen) or "All" (its "Choose All" option) means no filter.
 */

/** Sends an empty JSON list with the given status and stops. */
function directorAjaxEmpty($status) {
	if (!headers_sent()) {
		http_response_code($status);
	}
	echo json_encode(array());
	exit;
}

/** A comma list as an escaped SQL IN list (without brackets); null means no filter. */
function directorAjaxInList($db, $raw) {
	$raw = trim((string)$raw);
	if ($raw === '' || $raw === '0') {
		return null;
	}
	$out = array();
	foreach (explode(',', $raw) as $v) {
		$v = trim($v);
		if (strcasecmp($v, 'All') === 0) {
			return null; // "Choose All"
		}
		if ($v !== '') {
			$out[] = '"' . mysqli_real_escape_string($db, $v) . '"';
		}
	}
	return $out ? implode(',', $out) : null;
}

/**
 * Gates the request and returns the filters:
 * start, end (Y-m-d), salesPerson (on salescase.salesman), salesman (on salesman.salesmanname),
 * customertype (on debtortype.typename) as SQL conditions, and customer escaped for LIKE "%...%".
 */
function directorAjaxStart($db, $pageScript, $permission, $maxSeconds) {
	header('Content-Type: application/json; charset=utf-8');
	// Notices must never corrupt the JSON; they still go to the server log.
	ini_set('display_errors', '0');

	$token = isset($_SESSION['PageSecurityArray'][$pageScript]) ? $_SESSION['PageSecurityArray'][$pageScript] : null;
	$tokens = isset($_SESSION['AllowedPageSecurityTokens']) && is_array($_SESSION['AllowedPageSecurityTokens']) ? $_SESSION['AllowedPageSecurityTokens'] : array();
	if ($token === null || !in_array($token, $tokens) || !userHasPermission($db, $permission)) {
		directorAjaxEmpty(403);
	}

	$validDate = function ($d) {
		$t = DateTime::createFromFormat('Y-m-d', (string)$d);
		return $t && $t->format('Y-m-d') === $d;
	};
	if (!isset($_GET['start'], $_GET['end']) || !$validDate($_GET['start']) || !$validDate($_GET['end'])) {
		directorAjaxEmpty(200);
	}
	ini_set('max_execution_time', $maxSeconds);
	// These endpoints used to open their own connection with the server's default character set
	// (latin1) and utf8_encode() what they read; keep that, so their text comes out exactly as before.
	mysqli_set_charset($db, 'latin1');

	$salesmen = directorAjaxInList($db, isset($_GET['slps']) ? $_GET['slps'] : '');
	$types = directorAjaxInList($db, isset($_GET['customertype']) ? $_GET['customertype'] : '');
	$customer = isset($_GET['cus']) ? trim((string)$_GET['cus']) : '';
	if ($customer === '0') {
		$customer = '';
	}

	return array(
		'start' => $_GET['start'],
		'end' => $_GET['end'],
		'salesPerson' => $salesmen === null ? '1=1' : 'salescase.salesman IN (' . $salesmen . ')',
		'salesman' => $salesmen === null ? '1=1' : 'salesman.salesmanname IN (' . $salesmen . ')',
		'customertype' => $types === null ? '1=1' : 'debtortype.typename IN (' . $types . ')',
		// Used inside LIKE "%...%": quotes escaped, and % and _ matched literally.
		'customer' => addcslashes(mysqli_real_escape_string($db, $customer), '%_'),
	);
}
