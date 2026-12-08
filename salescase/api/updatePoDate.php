<?php
/**
 * Correct a sales case's PO received date (salescase.podate). A reason is required
 * and every change is logged; see includes/salesDocumentDates.php.
 *
 * POST: salescaseref, podate (YYYY-MM-DD), reason, FormID.
 */

$PathPrefix = '../../';
include('../../includes/session.inc'); // signs the user in and checks FormID on POST
require_once __DIR__ . '/../../includes/salesDocumentDates.php';

header('Content-Type: application/json; charset=utf-8');

if (empty($_SESSION['UserID'])) {
	http_response_code(401);
	echo json_encode(['status' => 'error', 'message' => 'Sign in again.']);
	exit;
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !isset($_POST['salescaseref'], $_POST['podate'], $_POST['reason'])) {
	http_response_code(400);
	echo json_encode(['status' => 'error', 'message' => 'Missing details.']);
	exit;
}

$result = sddSetPoDate($db, trim((string)$_POST['salescaseref']), trim((string)$_POST['podate']), (string)$_POST['reason'], $_SESSION['UserID']);
if (!$result['ok']) {
	http_response_code(422);
	echo json_encode(['status' => 'error', 'message' => $result['error']]);
	exit;
}
echo json_encode(['status' => 'success', 'date' => $result['date'], 'unchanged' => !empty($result['unchanged'])]);
