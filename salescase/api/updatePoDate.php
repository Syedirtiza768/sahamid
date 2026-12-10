<?php
/**
 * Correct a sales case's PO received date (salescase.podate). A reason is required
 * and every change is logged; see includes/salesDocumentDates.php.
 *
 * POST: salescaseref, podate (YYYY-MM-DD), reason, FormID.
 */

$PathPrefix = '../../';
// session.inc escapes every POST value for SQL; these values go through prepared statements.
$post = $_POST;
// Not in the scripts table: pass session.inc's page check with token 0 and check
// salescaseview.php's permission below (see sddCanUsePage).
$PageSecurity = 0;
include('../../includes/session.inc'); // signs the user in and checks FormID on POST
require_once __DIR__ . '/../../includes/salesDocumentDates.php';

header('Content-Type: application/json; charset=utf-8');

if (empty($_SESSION['UserID'])) {
	http_response_code(401);
	echo json_encode(['status' => 'error', 'message' => 'Sign in again.']);
	exit;
}
if (!sddCanUsePage('salescaseview.php')) {
	http_response_code(403);
	echo json_encode(['status' => 'error', 'message' => 'Your account cannot edit sales cases.']);
	exit;
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !isset($post['salescaseref'], $post['podate'], $post['reason'])) {
	http_response_code(400);
	echo json_encode(['status' => 'error', 'message' => 'Missing details.']);
	exit;
}

$result = sddSetPoDate($db, trim((string)$post['salescaseref']), trim((string)$post['podate']), (string)$post['reason'], $_SESSION['UserID']);
if (!$result['ok']) {
	http_response_code(422);
	echo json_encode(['status' => 'error', 'message' => $result['error']]);
	exit;
}
echo json_encode(['status' => 'success', 'date' => $result['date'], 'unchanged' => !empty($result['unchanged'])]);
