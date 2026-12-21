<?php
/**
 * Sales Performance Dashboard
 * -------------------------------------------------------------------------
 * Management view of enquiries, quotations, POs received, delivery challans, posted
 * invoices and follow-ups, week by week, team by team and weekday by weekday, with the weekly
 * statistics (mean, median, standard deviation, z-score), calendar months and data
 * checks laid out like the weekly commercial performance infographic.
 *
 * The server sends one row per document for the chosen weeks (?data=1, see
 * includes/salesPerformanceDashData.php); every view and filter is worked out in the
 * browser from those rows.
 */

$active = 'sales_performance_dashboard';
$title = 'Sales Performance Dashboard';
include_once('config.php'); // -> ../includes/session.inc : $db, $_SESSION, $NewRootPath
require_once __DIR__ . '/includes/salesExecutiveData.php';
require_once __DIR__ . '/includes/salesReportTrends.php';
$isDrilldown = isset($_GET['drill']);

// Company-wide figures: the Sales Dashboard, director reports or the all-teams sales performance view.
// userHasPermission() also passes '*' (admins).
$allowed = userHasPermission($db, 'sales_dashboard') || userHasPermission($db, 'directorreports')
	|| userHasPermission($db, 'sales_performance_view_all');
if (!$allowed) {
	if (isset($_GET['data']) || $isDrilldown) {
		header('Content-Type: application/json; charset=utf-8');
		http_response_code(403);
		echo json_encode(['error' => 'forbidden']);
	} else {
		header('Location: ' . $NewRootPath . 'v2/reportLinks.php');
	}
	exit;
}

$today = salesReportToday();
$range = $_GET['range'] ?? 'mtd';
$from = $_GET['from'] ?? '';
$to = $_GET['to'] ?? '';
if (!isset($_GET['range']) && (isset($_GET['end']) || isset($_GET['weeks']))) {
	$legacyEnd = $_GET['end'] ?? '';
	$legacy = sdPeriod(sdValidDate($legacyEnd) ? min($legacyEnd, $today) : '', (int)($_GET['weeks'] ?? 8), $today);
	$range = 'custom';
	$from = $legacy['from'];
	$to = $legacy['asOf'];
}
$validPeriod = in_array($range, ['mtd', 'qtd', 'ytd', 'custom'], true) && ($range !== 'custom' || salesReportValidCustom($from, $to));
$dates = sxPeriod($validPeriod ? $range : 'mtd', $from, $to, $today);
$P = ['range' => $dates['preset'], 'from' => $dates['start'], 'to' => $dates['end'], 'asOf' => $dates['end'], 'today' => $today];

if (isset($_GET['data']) || $isDrilldown) {
	header('Content-Type: application/json; charset=utf-8');
	header('Cache-Control: no-store');
	if (!$validPeriod) {
		http_response_code(400);
		echo json_encode(['error' => 'Choose a valid date range ending today or earlier.']);
		exit;
	}
	$teamErrors = [];
	$teamMap = poTeamMap($db, $teamErrors);
	if ($isDrilldown) {
		require_once __DIR__ . '/includes/salesReportDrilldown.php';
		salesReportSendDrilldown($db, $_GET, $P['from'], $P['to'], $teamMap, 'all', null, $teamErrors, true);
		exit;
	}
	// Dashboard rules: POs received by OC date, posted invoices, unanswered = still unanswered today.
	$payload = sdCompute($db, $P['from'], $P['to'], false, null, true);
	$payload['salesTrends'] = salesReportTrends($db, $P['from'], $P['to'], $payload, $teamMap, 'all', null, true, true);
	$payload['errors'] = array_merge($payload['errors'], $teamErrors, $payload['salesTrends']['errors']);
	$payload['period'] = $P;
	$payload['generatedAt'] = date('Y-m-d H:i:s');
	$json = json_encode($payload, JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE);
	if ($json === false) {
		http_response_code(500);
		echo json_encode(['error' => 'The dashboard data could not be encoded.']);
		exit;
	}
	echo $json;
	exit;
}

include_once('../v3/includes/header.php');
include_once('../v3/includes/sidebar.php');

/** A folding section (shared kit .uk-fold): its title and summary show; the detail opens on demand. */
function sdFoldOpen($key, $title, $open = false, $titleId = '') {
	echo '<section class="uk-fold" data-uk-fold="' . $key . '"' . ($open ? ' data-uk-fold-open="1"' : '') . '>'
		. '<button type="button" class="uk-fold-head"><span class="uk-fold-title"' . ($titleId ? ' id="' . $titleId . '"' : '') . '>' . $title . '</span>'
		. '<span class="uk-fold-sum" id="' . $key . '-sum"></span></button><div class="uk-fold-body">';
}
function sdFoldClose() { echo '</div></section>'; }
?>
<link rel="stylesheet" href="<?php echo $NewRootPath; ?>v3/assets/salesPerformanceReport.css">
<?php include __DIR__ . '/includes/uiKit.php'; ?>
<style>
	#sd-app { --sd-navy: #12253f; --sd-navy-2: #1d3a5f; --sd-ink: #1b2a3a; --sd-ink-2: #4f5f70; --sd-muted: #7a8896; --sd-line: #e3e8ee; --sd-bg: #f3f6f9;
		--sd-q: #1976d2; --sd-po: #13a073; --sd-dc: #e9a82a; --sd-focus: #7b5cc9; --sd-enq: #22a6c8; --sd-fu: #d0587e; --sd-inv: #5c6bc0; --sd-warn: #b8382b; }
	#sd-app .content { padding-top: 0; }
	.sd-hero { background: var(--sd-navy); color: #fff; border-radius: 0 0 10px 10px; padding: 16px 20px; margin: 0 -15px 14px; display: flex; flex-wrap: wrap; gap: 12px 22px; align-items: center; }
	.sd-hero-title { flex: 1 1 320px; min-width: 0; }
	.sd-eyebrow { color: #34c3e6; font-size: 12px; font-weight: 700; letter-spacing: .6px; text-transform: uppercase; }
	.sd-hero h1 { margin: 2px 0 0; font-size: 26px; font-weight: 700; color: #fff; }
	.sd-hero-sub { color: #c4d2e2; font-size: 13px; margin-top: 2px; }
	.sd-hero-actions { display: flex; gap: 8px; flex-wrap: wrap; }
	.sd-hero-actions .btn { background: rgba(255,255,255,.1); border: 1px solid rgba(255,255,255,.25); color: #fff; }
	.sd-hero-actions .btn:hover, .sd-hero-actions .btn:focus { background: rgba(255,255,255,.2); color: #fff; }

	.sd-filters { display: grid; grid-template-columns: repeat(3, minmax(137px, 1fr)) minmax(0, 1.7fr); gap: 12px; align-items: end; }
	.sd-custom-submit[hidden] { display: none; }
	.sd-filters label, .sd-filter-label { font-size: 11.5px; font-weight: 600; color: var(--sd-ink-2); margin-bottom: 3px; display: block; }
	.sd-filters .form-control { height: 34px; padding: 6px 9px; }
	.sd-teams { display: flex; flex-wrap: wrap; gap: 6px; }
	.sd-team-chip { border: 1px solid #cdd6df; background: #fff; color: var(--sd-ink-2); border-radius: 15px; padding: 4px 11px 4px 8px; font-size: 12px; font-weight: 600; cursor: pointer; display: inline-flex; align-items: center; gap: 6px; }
	.sd-team-chip .sd-dot { width: 10px; height: 10px; border-radius: 50%; display: inline-block; }
	.sd-team-chip[aria-pressed="false"] { opacity: .45; text-decoration: line-through; }
	.sd-filter-hint { font-size: 11.5px; color: var(--sd-muted); margin-top: 8px; }

	.sd-tabs { display: flex; flex-wrap: wrap; gap: 4px; border-bottom: 2px solid var(--sd-line); margin: 4px 0 16px; }
	.sd-tab { border: 0; background: none; padding: 9px 14px; font-size: 13px; font-weight: 600; color: var(--sd-ink-2); border-bottom: 3px solid transparent; margin-bottom: -2px; cursor: pointer; }
	.sd-tab:hover { color: var(--sd-ink); }
	.sd-tab[aria-selected="true"] { color: var(--sd-q); border-bottom-color: var(--sd-q); }
	.sd-tab .sd-badge { background: #fbe4e2; color: var(--sd-warn); border-radius: 9px; padding: 0 6px; font-size: 11px; margin-left: 4px; }

	.sd-kpis { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 14px; margin-bottom: 16px; }
	.sd-kpis.sd-kpis-4 { grid-template-columns: repeat(4, minmax(0, 1fr)); }
	.sd-kpis.sd-kpis-5 { grid-template-columns: repeat(5, minmax(0, 1fr)); }
	.sd-kpi { background: #fff; border: 1px solid var(--sd-line); border-radius: 12px; padding: 14px 16px 0; box-shadow: 0 2px 8px rgba(20,40,60,.04); min-width: 0; display: flex; flex-direction: column; }
	.sd-kpi-label { font-size: 11.5px; font-weight: 700; color: var(--sd-ink-2); text-transform: uppercase; letter-spacing: .4px; }
	.sd-kpi-value { font-size: 27px; font-weight: 700; color: var(--sd-ink); line-height: 1.2; margin-top: 6px; font-variant-numeric: tabular-nums; white-space: nowrap; }
	.sd-kpi-sub { font-size: 12px; color: var(--sd-muted); margin: 2px 0 12px; flex: 1; }
	.sd-kpi-bar { height: 5px; border-radius: 3px; margin: 0 -16px; }
	.sd-kpi-change { font-weight: 700; }
	.sd-up { color: #12845c; } .sd-down { color: var(--sd-warn); }

	.sd-grid { display: grid; gap: 16px; margin-bottom: 16px; }
	.sd-grid-3 { grid-template-columns: repeat(3, minmax(0, 1fr)); }
	.sd-grid-2 { grid-template-columns: repeat(2, minmax(0, 1fr)); }
	.sd-card { background: #fff; border: 1px solid var(--sd-line); border-radius: 12px; box-shadow: 0 2px 8px rgba(20,40,60,.04); min-width: 0; padding: 14px 16px; }
	.sd-card h3 { margin: 0; font-size: 16px; font-weight: 700; color: var(--sd-ink); }
	.sd-card-sub { font-size: 12px; color: var(--sd-muted); margin: 2px 0 6px; }
	.sd-card-foot { font-size: 12.5px; font-weight: 700; margin-top: 4px; }
	.sd-card-foot.sd-muted { font-weight: 500; color: var(--sd-muted); }
	.sd-chart { height: 240px; }
	.sd-chart-sm { height: 200px; }
	.sd-donut { height: 300px; } .sd-donut[id^="brand-"] { height: 320px; }
	.sd-note { background: var(--sd-navy); color: #e8eef5; border-radius: 12px; padding: 14px 18px; font-size: 13.5px; line-height: 1.55; margin-bottom: 16px; }
	.sd-note strong { color: #fff; }
	.sd-section-title { font-size: 13px; font-weight: 700; color: var(--sd-ink-2); text-transform: uppercase; letter-spacing: .5px; margin: 6px 0 10px; }

	.sd-table { width: 100%; border-collapse: collapse; font-size: 12.5px; }
	.sd-table th { background: var(--sd-navy); color: #fff; font-weight: 600; padding: 8px 9px; white-space: nowrap; text-align: right; }
	.sd-table th:first-child, .sd-table td:first-child { text-align: left; }
	.sd-table td { padding: 7px 9px; border-bottom: 1px solid #edf0f3; color: var(--sd-ink); text-align: right; font-variant-numeric: tabular-nums; white-space: nowrap; }
	.sd-table tbody tr:nth-child(even) td { background: #f5f8fb; }
	.sd-table tr.sd-focus-row td { background: #efeafb !important; font-weight: 700; }
	.sd-table tfoot td { font-weight: 700; border-top: 2px solid var(--sd-line); background: #f7f9fb; }
	.sd-table td.sd-left, .sd-table th.sd-left { text-align: left; white-space: normal; }
	.sd-table .sd-flag { color: var(--sd-warn); font-weight: 700; cursor: help; }
	.sd-swatch { display: inline-block; width: 10px; height: 10px; border-radius: 2px; margin-right: 6px; vertical-align: -1px; }

	.sd-heat { border-collapse: separate; border-spacing: 4px; width: 100%; font-size: 12px; }
	.sd-heat th { color: var(--sd-muted); font-weight: 700; font-size: 11.5px; text-align: center; padding: 2px; }
	.sd-heat th.sd-rowhead { text-align: right; padding-right: 8px; }
	.sd-heat td { text-align: center; border-radius: 6px; padding: 10px 4px; font-weight: 700; color: var(--sd-ink); font-variant-numeric: tabular-nums; min-width: 52px; }
	.sd-heat td.sd-na { color: #b2bcc6; font-weight: 500; background: repeating-linear-gradient(45deg, #f6f8fa, #f6f8fa 4px, #eef2f5 4px, #eef2f5 8px); }

	.sd-pills { display: flex; flex-wrap: wrap; gap: 6px; margin-bottom: 14px; }
	.sd-pill { border: 1px solid #cdd6df; background: #fff; border-radius: 16px; padding: 5px 13px; font-size: 12.5px; font-weight: 600; color: var(--sd-ink-2); cursor: pointer; }
	.sd-pill[aria-pressed="true"] { background: var(--sd-navy); border-color: var(--sd-navy); color: #fff; }
	.sd-inline-select { display: inline-block; width: auto; height: 30px; padding: 3px 8px; font-size: 12.5px; margin-left: 6px; }

	.sd-checks li { margin-bottom: 10px; }
	.sd-check-head { font-weight: 700; color: var(--sd-ink); }
	.sd-check-ok { color: #12845c; }
	.sd-err { background: #fdf3f2; border: 1px solid #f1c7c2; color: #8f2a1d; border-radius: 8px; padding: 10px 13px; margin-bottom: 14px; font-size: 13px; }
	.sd-notes { background: #fffbea; border: 1px solid #f3e2a6; border-radius: 8px; padding: 9px 13px; margin-bottom: 14px; font-size: 12.5px; color: #6b5300; }
	.sd-notes summary { cursor: pointer; font-weight: 600; }
	.sd-notes ul { margin: 7px 0 2px 18px; padding: 0; }
	.sd-loading { text-align: center; padding: 60px 0; color: var(--sd-muted); font-size: 14px; }
	.sd-empty { color: var(--sd-muted); text-align: center; padding: 26px 10px; font-size: 13px; }
	.sd-foot { font-size: 11.5px; color: var(--sd-muted); margin: 4px 2px 24px; }

	/* Overview: six headline figures; selecting one opens only its detail panel. */
	.sd-tiles { display: grid; grid-template-columns: repeat(6, minmax(0, 1fr)); gap: 14px; margin-bottom: 8px; }
	.sd-tile { position: relative; display: flex; flex-direction: column; align-items: stretch; min-width: 0; text-align: left; font-family: inherit; cursor: pointer;
		background: #fff; border: 1px solid var(--sd-line); border-bottom: 4px solid var(--c); border-radius: 12px; padding: 14px 16px 11px; box-shadow: 0 2px 8px rgba(20,40,60,.04); transition: box-shadow .15s; }
	.sd-tile:hover { box-shadow: 0 6px 18px rgba(20,40,60,.11); }
	.sd-tile:focus-visible { outline: 2px solid #9cc3ea; outline-offset: 2px; }
	.sd-tile-label { font-size: 11.5px; font-weight: 700; color: var(--sd-ink-2); text-transform: uppercase; letter-spacing: .4px; }
	.sd-tile-value { font-size: 27px; font-weight: 700; color: var(--sd-ink); line-height: 1.2; margin-top: 6px; font-variant-numeric: tabular-nums; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
	.sd-tile-sub { font-size: 12px; color: var(--sd-muted); margin-top: 2px; flex: 1; }
	.sd-tile-more { margin-top: 10px; font-size: 12px; font-weight: 700; color: var(--c); }
	.sd-tile-more .fa { font-size: 10px; margin-left: 2px; transition: transform .15s; }
	.sd-tile.sd-tile-on { border-color: var(--c); box-shadow: 0 0 0 1px var(--c), 0 6px 18px rgba(20,40,60,.11); }
	.sd-tile.sd-tile-on .sd-tile-more .fa { transform: rotate(180deg); }
	.sd-tile.sd-tile-on::after { content: ''; position: absolute; left: 50%; bottom: -17px; margin-left: -9px; border: 9px solid transparent; border-top-color: var(--c); }
	.sd-ov-line { font-size: 13px; color: var(--sd-ink-2); margin: 6px 2px 8px; }
	.sd-ov-line:empty { display: none; }
	.sd-ov-hint { font-size: 12.5px; color: var(--sd-muted); margin: 6px 2px 16px; }
	.sd-ov-hint[hidden] { display: none; }
	.sd-ov-panel { background: var(--sd-bg); border: 1px solid var(--sd-line); border-top: 4px solid var(--c); border-radius: 12px; padding: 12px 14px 4px; margin: 14px 0 18px; }
	.sd-ov-head { display: flex; align-items: center; flex-wrap: wrap; gap: 10px 14px; margin-bottom: 12px; }
	.sd-ov-titles { flex: 1 1 280px; min-width: 0; }
	.sd-ov-head h2 { margin: 0; font-size: 18px; font-weight: 700; color: var(--sd-ink); }
	.sd-ov-head p { margin: 2px 0 0; font-size: 12.5px; color: var(--sd-ink-2); }
	.sd-ov-tools > div { display: flex; align-items: center; gap: 6px; }
	.sd-ov-tools label { margin: 0; font-size: 12px; font-weight: 600; color: var(--sd-ink-2); white-space: nowrap; }
	.sd-ov-tools select { height: 30px; padding: 3px 8px; font-size: 12.5px; width: auto; min-width: 0 !important; }
	.sd-ov-close { flex: 0 0 auto; width: 32px; height: 32px; border: 1px solid #cdd6df; border-radius: 8px; background: #fff; color: var(--sd-ink-2); font-size: 20px; line-height: 1; cursor: pointer; }
	.sd-ov-close:hover { color: var(--sd-ink); border-color: #9fb0c1; }
	.sd-slot { display: grid; grid-template-columns: minmax(0, 1fr); gap: 14px; margin-bottom: 10px; }
	.sd-slot.sd-slot-2 { grid-template-columns: repeat(2, minmax(0, 1fr)); }
	.sd-slot:empty { display: none; }
	.sd-quick { display: flex; align-items: center; flex-wrap: wrap; gap: 8px 12px; background: #fff; border: 1px dashed #c3ceda; border-radius: 10px; padding: 9px 12px; margin: 4px 0 8px; font-size: 12.5px; color: var(--sd-ink-2); }
	.sd-quick:empty { display: none; }
	.sd-quick .btn { margin-left: auto; }
	.sd-enq-actions { margin: 0 0 10px; }
	.sd-docs-more { margin: 2px 0 10px; }
	.sd-scroll { max-height: 460px; overflow: auto; margin-bottom: 10px; }
	.sd-scroll .sd-table thead th { position: sticky; top: 0; z-index: 1; }
	.sd-fine { font-size: 12px; color: var(--sd-muted); margin: 6px 0 10px; }
	#sd-app.sd-printing .sd-ov-panel[hidden], #sd-app.sd-printing .uk-fold-body[hidden] { display: block !important; }

	@media (max-width: 1280px) { .sd-filters { grid-template-columns: 150px 120px 1fr 1fr; } .sd-filters > :last-child { grid-column: 1 / -1; } }
	@media (max-width: 1500px) { .sd-tiles { grid-template-columns: repeat(3, minmax(0, 1fr)); } .sd-tile.sd-tile-on::after { display: none; } }
	@media (max-width: 1100px) { .sd-tile-value { font-size: 23px; } }
	@media (max-width: 991px) {
		.sd-kpis, .sd-kpis.sd-kpis-4, .sd-kpis.sd-kpis-5, .sd-tiles { grid-template-columns: repeat(2, minmax(0, 1fr)); }
		.sd-slot.sd-slot-2 { grid-template-columns: minmax(0, 1fr); }
		.sd-tile.sd-tile-on::after { display: none; }
		.sd-grid-3, .sd-grid-2 { grid-template-columns: 1fr; }
		.sd-filters { grid-template-columns: 1fr 1fr; } .sd-filters > div:nth-child(n+3) { grid-column: 1 / -1; }
	}
	@media (max-width: 520px) { .sd-kpis, .sd-kpis.sd-kpis-4, .sd-kpis.sd-kpis-5, .sd-tiles { grid-template-columns: 1fr; } .sd-kpi-value { font-size: 23px; } .sd-hero h1 { font-size: 22px; } }
	@media print {
		.main-sidebar, .main-header, .main-footer, .sd-hero-actions, .sd-filter-card, .sd-tabs, .sd-ov-hint, .sd-ov-close, .sd-ov-tools, .sd-tile-more, .sd-docs-more { display: none !important; }
		.sd-ov-panel[hidden] { display: block !important; break-before: page; }
		.sd-tile.sd-tile-on::after { display: none; }
		.content-wrapper { margin-left: 0 !important; }
		.sd-view { display: block !important; break-before: page; }
		.sd-scroll { max-height: none; overflow: visible; }
		.sd-card, .sd-kpi, .sd-note { break-inside: avoid; box-shadow: none; }
		.sd-hero, .sd-note, .sd-table th, .sd-heat td, .sd-kpi-bar { -webkit-print-color-adjust: exact; print-color-adjust: exact; }
	}
</style>

<div class="content-wrapper sp-page uk-page" id="sd-app">
	<section class="content">
		<div class="sd-hero uk-hero">
			<div class="sd-hero-title">
				<div class="sd-eyebrow">S.A. Hamid &amp; Co. · live ERP data</div>
				<h1>Sales Performance Dashboard</h1>
				<div class="sd-hero-sub" id="sd-hero-sub">Weekly, team, weekday and monthly view</div>
			</div>
			<div class="sd-hero-actions">
				<button type="button" class="btn btn-sm" id="sd-refresh" title="Read the ERP again"><i class="fa fa-refresh"></i> Refresh</button>
				<button type="button" class="btn btn-sm" id="sd-csv" title="Download every document behind these figures"><i class="fa fa-download"></i> CSV</button>
				<button type="button" class="btn btn-sm" id="sd-print" title="Print every view"><i class="fa fa-print"></i> Print</button>
				<a class="btn btn-sm" href="<?php echo $NewRootPath; ?>v3/salesPerformanceReport.php" title="Detailed Commercial Performance Report"><i class="fa fa-table"></i> Detailed report</a>
			</div>
		</div>

		<div class="sp-filter-card sd-filter-card" data-uk-filters="Filters" data-uk-chips="#sd-applied">
			<div class="sd-filters">
				<div><label for="f-range">Period</label>
					<select id="f-range" class="form-control"><?php foreach (['mtd' => 'This month', 'qtd' => 'This quarter', 'ytd' => 'This year', 'custom' => 'Custom dates'] as $key => $label) { ?>
						<option value="<?php echo $key; ?>"<?php echo $key === $P['range'] ? ' selected' : ''; ?>><?php echo $label; ?></option>
					<?php } ?></select></div>
				<div><label for="f-from">From</label><input type="date" id="f-from" class="form-control" value="<?php echo $P['from']; ?>" max="<?php echo $today; ?>"></div>
				<div><label for="f-to">To</label><input type="date" id="f-to" class="form-control" value="<?php echo $P['to']; ?>" max="<?php echo $today; ?>"></div>
				<div class="sd-custom-submit" id="f-custom-submit" hidden><button type="button" class="btn btn-primary" id="f-apply">Apply dates</button></div>
				<div><span class="sd-filter-label">Teams (click to include or leave out)</span><div class="sd-teams" id="f-teams"></div></div>
				<div><label for="f-basis">Quotation activity valuation</label>
					<select id="f-basis" class="form-control">
						<option value="mixed">Without GST; line value where GST is not set</option>
						<option value="net">Without GST only; leave out unclassified quotations</option>
						<option value="raw">As entered on the quotation</option>
					</select></div>
				<div><label for="f-rev">Revised quotations</label>
					<select id="f-rev" class="form-control"><option value="0">Shown separately</option><option value="1">Counted as quotations</option></select></div>
			</div>
			<div class="sd-filter-hint">Weeks run Monday to Sunday. The last week in the range is the <strong>focus week</strong> compared against the rest. Per-day rates count Monday to Saturday reporting days.</div>
		</div>
		<div class="uk-applied" id="sd-applied"></div>

		<div id="sd-errors"></div>
		<div id="sd-loading" class="sd-loading"><i class="fa fa-circle-o-notch fa-spin"></i> Reading enquiries, quotations, POs, DCs, invoices and follow-ups from the ERP…</div>

		<div id="sd-content" style="display:none">
			<div id="sd-notes"></div>
			<div class="sd-tabs" role="tablist" id="sd-tabs">
				<button type="button" class="sd-tab" role="tab" data-view="overview">Overview</button>
				<button type="button" class="sd-tab" role="tab" data-view="weekly">Weekly</button>
				<button type="button" class="sd-tab" role="tab" data-view="teams">Teams</button>
				<button type="button" class="sd-tab" role="tab" data-view="weekdays">Weekdays</button>
				<button type="button" class="sd-tab" role="tab" data-view="stats">Statistics</button>
				<button type="button" class="sd-tab" role="tab" data-view="monthly">Monthly</button>
				<button type="button" class="sd-tab" role="tab" data-view="people">Salespeople</button>
				<button type="button" class="sd-tab" role="tab" data-view="checks">Data checks <span class="sd-badge" id="sd-check-count" style="display:none"></span></button>
				<button type="button" class="sd-tab" role="tab" data-view="methods">Methods</button>
			</div>

			<!-- Overview: six headline figures; each opens only its own detail -->
			<div class="sd-view" data-view="overview">
				<div class="sd-tiles" id="ov-tiles" role="group" aria-label="Headline figures for the period"></div>
				<div class="sd-ov-line" id="ov-note"></div>
				<div class="sd-ov-hint" id="ov-hint"><i class="fa fa-hand-pointer-o" aria-hidden="true"></i> Select a figure to see its weekly trend, teams and documents.</div>
				<?php
				// Shared pieces of a measure's panel: its brand donut and its customer ranking (both drawn by the script).
				$brandBody = function ($m, $text, $quick = false) {
					return ($quick ? '<div class="sd-quick" id="brand-quick-' . $m . '"></div>' : '')
						. '<div id="brand-' . $m . '" class="sd-donut"></div><p class="sd-enq-actions"><button type="button" class="btn btn-default btn-sm" data-brand-inline="' . $m . '"><i class="fa fa-list" aria-hidden="true"></i> Show all brands</button> <button type="button" class="btn btn-default btn-sm" data-brand-all="' . $m . '"><i class="fa fa-external-link" aria-hidden="true"></i> Open full list</button></p><div class="sd-all-host" id="brand-inline-' . $m . '" hidden></div><p class="sd-fine">' . $text . '</p>';
				};
				$custBody = function ($m, $what) {
					return '<div id="cust-' . $m . '" class="sd-chart"></div>'
						. '<p class="sd-enq-actions"><button type="button" class="btn btn-default btn-sm" data-cust-inline="' . $m . '"><i class="fa fa-list" aria-hidden="true"></i> Show all customers</button> <button type="button" class="btn btn-default btn-sm" data-cust-all="' . $m . '"><i class="fa fa-external-link" aria-hidden="true"></i> Open full list</button></p><div class="sd-all-host" id="cust-inline-' . $m . '" hidden></div>'
						. '<p class="sd-fine">The top ten customers by ' . $what . '. The dashed line is the mean and the dotted line the median across all customers. Click a bar to see that customer’s documents, split by brand.</p>';
				};
				$statNote = '<p class="sd-fine">Dashed line: mean across the weeks or months shown (per the Group by choice) · dotted line: median · shaded band: one standard deviation either side of the mean.</p>';
				// Each panel: title, colour and its folding sections [key, title, open the first time, body].
				$ovPanels = [
					'q' => ['Quotations', '#1976d2', [
						['ov-q-trend', 'Quotation value by week', true, '<div id="ov-c-q" class="sd-chart"></div>' . $statNote],
						['ov-q-team', 'Quotation value by team', false, '<div id="ov-q-team-c" class="sd-chart"></div><p class="sd-fine">The same quotations and values as the Quotation value figure, by the salesperson’s team. Click a bar to see its quotations.</p>'],
						['ov-q-brand', 'Quotation value by brand', true, $brandBody('q', 'The split of value quoted with stock items, by each item’s brand in the item master (first option). Quick quotations are typed without stock items, so they have no brand and are shown separately above. Click a slice to see the quotations behind it.', true)],
						['ov-q-cust', 'Quotation value by customer', false, $custBody('q', 'quotation value')],
						['ov-q-enq', 'Enquiries received and not yet answered', true, '<div class="sd-slot sd-slot-2" data-sr-slot="enq new"></div>'
							. '<p class="sd-enq-actions"><button type="button" class="btn btn-default btn-sm" id="ov-enq-open"><i class="fa fa-list" aria-hidden="true"></i> Unanswered enquiry cases <span id="ov-enq-count"></span></button></p>'
							. '<section class="uk-fold" data-uk-fold="ov-q-enq-more"><button type="button" class="uk-fold-head"><span class="uk-fold-title">More enquiry measures</span><span class="uk-fold-sum" id="ov-q-enq-more-sum">Unanswered including earlier enquiries · on closed cases</span></button>'
							. '<div class="uk-fold-body"><div class="sd-slot sd-slot-2" data-sr-slot="open closed"></div></div></section>'],
						['ov-q-docs', 'Quotations, largest first', false, '<div id="ov-docs-q"></div>'],
					]],
					'po' => ['Purchase orders received', '#13a073', [
						['ov-po-trend', 'PO value by week', true, '<div id="ov-c-po" class="sd-chart"></div>' . $statNote],
						['ov-po-team', 'PO value by team', false, '<div class="sd-slot" data-sr-slot="po"></div>'],
						['ov-po-brand', 'PO value by brand', true, $brandBody('po', 'Each OC’s value (first option, without GST) split across brands in proportion to its item lines, using each item’s brand in the item master. Click a slice to see the POs behind it.')],
						['ov-po-cust', 'PO value by customer', false, $custBody('po', 'PO value')],
						['ov-po-docs', 'Purchase orders received, largest first', true, '<div id="ov-docs-po"></div>'],
					]],
					'dc' => ['Delivery challans', '#e9a82a', [
						['ov-dc-trend', 'DC value by week', true, '<div id="ov-c-dc" class="sd-chart"></div>' . $statNote],
						['ov-dc-team', 'DC value by team', false, '<div class="sd-slot" data-sr-slot="dc"></div>'],
						['ov-dc-brand', 'DC value by brand', true, $brandBody('dc', 'Each DC’s value (first option, without GST, after approved exclusions) split across brands in proportion to its item lines. Click a slice to see the DCs behind it.')],
						['ov-dc-cust', 'DC value by customer', false, $custBody('dc', 'DC value')],
						['ov-dc-docs', 'Delivery challans, largest first', true, '<div id="ov-docs-dc"></div>'],
					]],
					'inv' => ['Posted invoices', '#5c6bc0', [
						['ov-inv-trend', 'Invoiced value by week', true, '<div id="ov-c-inv" class="sd-chart"></div>' . $statNote],
						['ov-inv-team', 'Invoiced value by team', false, '<div class="sd-slot sd-slot-2" data-sr-slot="invoice invoiceCount"></div>'],
						['ov-inv-brand', 'Invoiced value by brand', true, $brandBody('inv', 'Each posted invoice’s value (without GST) split across brands in proportion to its item lines. Click a slice to see the invoices behind it.')],
						['ov-inv-cust', 'Invoiced value by customer', false, $custBody('inv', 'invoiced value')],
						['ov-inv-docs', 'Invoices posted, largest first', true, '<div id="ov-docs-inv"></div>'],
					]],
					'ar' => ['Total outstanding', '#c2571a', [
						['ov-ar-trend', 'Total outstanding by week', true, '<div id="ov-c-ar" class="sd-chart"></div><p class="sd-fine">What customers still owed at the end of each week, so the last point is the Total outstanding figure. Dashed line: mean · dotted line: median · shaded band: one standard deviation either side of the mean.</p>'],
						['ov-ar-brand', 'Outstanding by brand', true, $brandBody('ar', 'Each invoice’s open balance split across brands in proportion to the invoice’s item lines. Click a slice to see the invoices behind it.')],
						['ov-ar-cust', 'Outstanding by customer', true, $custBody('ar', 'outstanding balance')],
						['ov-ar-team', 'Outstanding by team', true, '<div id="ov-ar-team-c" class="sd-chart"></div><p class="sd-fine">The balance at the end of each week or month shown (per the Group by choice), by the salesperson’s team. Click a bar to see its open invoices.</p>'],
						['ov-ar-docs', 'Outstanding invoices, largest first', false, '<div id="ov-docs-ar"></div>'],
					]],
					'pd' => ['Pending DC value', '#7b5cc9', [
						['ov-pd-dcs', 'List of pending DCs', true, '<div id="ov-docs-pd"></div>'],
						['ov-pd-team', 'Pending DC value by team', false, '<div id="pd-team-c" class="sd-chart"></div>'],
						['ov-pd-brand', 'Pending DC value by brand', true, $brandBody('pd', 'Items on DCs not yet couriered, invoiced or returned, without GST, split by each item’s brand. Click a slice to see the lines behind it.')],
						['ov-pd-cust', 'Pending DC value by customer', true, $custBody('pd', 'pending DC value')],
					]],
				];
				foreach ($ovPanels as $m => $panel) { ?>
				<section class="sd-ov-panel" id="ov-panel-<?php echo $m; ?>" data-metric="<?php echo $m; ?>" style="--c:<?php echo $panel[1]; ?>" aria-labelledby="ov-h-<?php echo $m; ?>" hidden>
					<header class="sd-ov-head">
						<div class="sd-ov-titles"><h2 id="ov-h-<?php echo $m; ?>"><?php echo $panel[0]; ?></h2><p id="ov-sub-<?php echo $m; ?>"></p></div>
						<div class="sd-ov-tools"></div>
						<button type="button" class="sd-ov-close" data-close aria-label="Close <?php echo strtolower($panel[0]); ?> details" title="Close">&times;</button>
					</header>
					<?php if ($m === 'po') { ?><div class="sd-po-teams"><span class="sd-filter-label">Teams (click to include or leave out)</span><div class="sd-teams" id="po-teams"></div></div><?php }
					foreach ($panel[2] as $fold) { sdFoldOpen($fold[0], $fold[1], $fold[2]); echo $fold[3]; sdFoldClose(); } ?>
				</section>
				<?php } ?>
				<div id="sd-sr-src" hidden><?php include __DIR__ . '/includes/salesReportCharts.php'; ?></div>
			</div>

			<!-- Weekly -->
			<div class="sd-view" data-view="weekly">
				<?php sdFoldOpen('wk-score', 'Weekly management scorecard', true); ?>
					<div class="table-responsive"><table class="sd-table" id="wk-table"></table></div>
				<?php sdFoldClose(); sdFoldOpen('wk-change', 'Change versus the previous week', true); ?>
					<div class="sd-kpis sd-kpis-4" id="wk-changes"></div>
					<div class="sd-note" id="wk-note"></div>
				<?php sdFoldClose(); sdFoldOpen('wk-trend', 'Quotation, PO, DC and invoice value trends'); ?>
					<div class="sd-grid sd-grid-2">
						<div class="sd-card"><h3>Quotation value</h3><div class="sd-card-sub">PKR millions</div><div id="wk-c-q" class="sd-chart"></div><div class="sd-card-foot sd-muted" id="wk-s-q"></div></div>
						<div class="sd-card"><h3>Purchase-order value</h3><div class="sd-card-sub">PKR millions</div><div id="wk-c-po" class="sd-chart"></div><div class="sd-card-foot sd-muted" id="wk-s-po"></div></div>
						<div class="sd-card"><h3>Delivery-challan value</h3><div class="sd-card-sub">PKR millions</div><div id="wk-c-dc" class="sd-chart"></div><div class="sd-card-foot sd-muted" id="wk-s-dc"></div></div>
						<div class="sd-card"><h3>Invoiced value</h3><div class="sd-card-sub">Posted invoices, PKR millions</div><div id="wk-c-inv" class="sd-chart"></div><div class="sd-card-foot sd-muted" id="wk-s-inv"></div></div>
					</div>
					<div class="sd-note" id="wk-trend-note"></div>
				<?php sdFoldClose(); sdFoldOpen('wk-cum', 'Running commercial value'); ?>
					<div class="sd-grid sd-grid-2">
						<div class="sd-card"><h3>Cumulative quote value</h3><div class="sd-card-foot" id="cu-f-q" style="color:var(--sd-q)"></div><div id="cu-c-q" class="sd-chart"></div></div>
						<div class="sd-card"><h3>Cumulative PO value</h3><div class="sd-card-foot" id="cu-f-po" style="color:var(--sd-po)"></div><div id="cu-c-po" class="sd-chart"></div></div>
						<div class="sd-card"><h3>Cumulative DC value</h3><div class="sd-card-foot" id="cu-f-dc" style="color:var(--sd-dc)"></div><div id="cu-c-dc" class="sd-chart"></div></div>
						<div class="sd-card"><h3>Cumulative invoiced value</h3><div class="sd-card-foot" id="cu-f-inv" style="color:var(--sd-inv)"></div><div id="cu-c-inv" class="sd-chart"></div></div>
					</div>
					<div class="sd-note">Cumulative curves show scale, not conversion. A week's POs and DCs mostly come from quotations made in earlier weeks, so same-week ratios are only a rough guide.</div>
				<?php sdFoldClose(); ?>
			</div>

			<!-- Teams -->
			<div class="sd-view" data-view="teams">
				<?php sdFoldOpen('tm-all', 'Performance by team', true, 'tm-title-all'); ?>
					<div class="table-responsive"><table class="sd-table" id="tm-table"></table></div>
				<?php sdFoldClose(); sdFoldOpen('tm-share', 'Value share by team'); ?>
					<div class="sd-pills" id="tm-share-pills"></div>
					<div class="sd-grid sd-grid-2">
						<div class="sd-card uk-skin-card"><h3 class="uk-skin-title" id="tm-d-all-h">Team share</h3><div class="sd-card-sub" id="tm-d-all-sub"></div><div id="tm-d-all" class="sd-donut"></div></div>
						<div class="sd-card uk-skin-card"><h3 class="uk-skin-title" id="tm-d-focus-h">Focus week team share</h3><div class="sd-card-sub" id="tm-d-focus-sub"></div><div id="tm-d-focus" class="sd-donut"></div></div>
					</div>
				<?php sdFoldClose(); sdFoldOpen('tm-value', 'Value by team'); ?>
					<div class="sd-grid sd-grid-2">
						<div class="sd-card"><h3>Quotation value</h3><div class="sd-card-sub">PKR millions</div><div id="tm-c-q" class="sd-chart-sm"></div></div>
						<div class="sd-card"><h3>PO value</h3><div class="sd-card-sub">PKR millions</div><div id="tm-c-po" class="sd-chart-sm"></div></div>
						<div class="sd-card"><h3>DC value</h3><div class="sd-card-sub">PKR millions</div><div id="tm-c-dc" class="sd-chart-sm"></div></div>
						<div class="sd-card"><h3>Invoiced value</h3><div class="sd-card-sub">PKR millions</div><div id="tm-c-inv" class="sd-chart-sm"></div></div>
					</div>
					<div class="sd-note" id="tm-note"></div>
				<?php sdFoldClose(); sdFoldOpen('tm-focus', 'Focus week by team', false, 'tm-title-focus'); ?>
					<div class="table-responsive" style="margin-bottom:14px"><table class="sd-table" id="tf-table"></table></div>
					<div class="sd-kpis sd-kpis-4" id="tf-leaders"></div>
					<div class="sd-note" id="tf-note"></div>
				<?php sdFoldClose(); sdFoldOpen('tm-trend', 'Team weekly trend'); ?>
					<div class="sd-pills" id="tt-pills"></div>
					<div class="sd-kpis sd-kpis-5" id="tt-kpis"></div>
					<div class="sd-grid sd-grid-2">
						<div class="sd-card"><h3>Quotation value</h3><div class="sd-card-sub">PKR millions</div><div id="tt-c-q" class="sd-chart-sm"></div></div>
						<div class="sd-card"><h3>PO value</h3><div class="sd-card-sub">PKR millions</div><div id="tt-c-po" class="sd-chart-sm"></div></div>
						<div class="sd-card"><h3>DC value</h3><div class="sd-card-sub">PKR millions</div><div id="tt-c-dc" class="sd-chart-sm"></div></div>
						<div class="sd-card"><h3>Invoiced value</h3><div class="sd-card-sub">PKR millions</div><div id="tt-c-inv" class="sd-chart-sm"></div></div>
					</div>
					<div class="sd-note" id="tt-note"></div>
				<?php sdFoldClose(); ?>
			</div>

			<!-- Weekdays -->
			<div class="sd-view" data-view="weekdays">
				<div class="sd-pills" id="wd-pills"></div>
				<?php sdFoldOpen('wd-heat', 'Count and value by weekday', true); ?>
					<div class="sd-grid sd-grid-2">
						<div class="sd-card"><h3 id="wd-h-count">Count</h3><div class="table-responsive"><table class="sd-heat" id="wd-count"></table></div></div>
						<div class="sd-card"><h3 id="wd-h-value">Value</h3><div class="table-responsive"><table class="sd-heat" id="wd-value"></table></div></div>
					</div>
					<div class="sd-note" id="wd-note"></div>
				<?php sdFoldClose(); sdFoldOpen('wd-base', 'Weekday baseline versus focus week', false, 'wd-base-title'); ?>
					<div class="table-responsive" style="margin-bottom:14px"><table class="sd-table" id="wd-base"></table></div>
					<div class="sd-note">Reading rule: z is how many standard deviations the focus week sits above (+) or below (−) that weekday's mean across the weeks shown. Beyond ±2 is extraordinary.</div>
				<?php sdFoldClose(); ?>
			</div>

			<!-- Statistics -->
			<div class="sd-view" data-view="stats">
				<div class="sd-section-title" id="st-title">Weekly distribution and focus-week position</div>
				<div class="sd-card" style="margin-bottom:16px"><div class="table-responsive"><table class="sd-table" id="st-table"></table></div></div>
				<div class="sd-note" id="st-note"></div>
			</div>

			<!-- Monthly -->
			<div class="sd-view" data-view="monthly">
				<?php sdFoldOpen('mo-value', 'Value by month', true); ?>
					<div class="sd-kpis" id="mo-kpis"></div>
					<div class="sd-grid sd-grid-2">
						<div class="sd-card"><h3>Quotation value</h3><div class="sd-card-sub">PKR millions</div><div id="mo-c-q" class="sd-chart-sm"></div><div class="sd-card-foot sd-muted" id="mo-r-q"></div></div>
						<div class="sd-card"><h3>PO value</h3><div class="sd-card-sub">PKR millions</div><div id="mo-c-po" class="sd-chart-sm"></div><div class="sd-card-foot sd-muted" id="mo-r-po"></div></div>
						<div class="sd-card"><h3>DC value</h3><div class="sd-card-sub">PKR millions</div><div id="mo-c-dc" class="sd-chart-sm"></div><div class="sd-card-foot sd-muted" id="mo-r-dc"></div></div>
						<div class="sd-card"><h3>Invoiced value</h3><div class="sd-card-sub">PKR millions</div><div id="mo-c-inv" class="sd-chart-sm"></div><div class="sd-card-foot sd-muted" id="mo-r-inv"></div></div>
					</div>
					<div class="sd-note" id="mo-note"></div>
				<?php sdFoldClose(); sdFoldOpen('mo-team', 'Team performance by month'); ?>
					<div class="sd-pills" id="mo-pills"></div>
					<div class="table-responsive" style="margin-bottom:14px"><table class="sd-table" id="mo-table"></table></div>
				<?php sdFoldClose(); ?>
			</div>

			<!-- Salespeople -->
			<div class="sd-view" data-view="people">
				<div class="sd-pills" id="pp-pills"></div>
				<?php sdFoldOpen('pp-table-fold', 'Salesperson figures', true); ?>
					<div class="table-responsive" style="margin-bottom:14px"><table class="sd-table" id="pp-table"></table></div>
				<?php sdFoldClose(); sdFoldOpen('pp-share', 'Salesperson share'); ?>
					<div class="sd-pills" id="pp-share-pills"></div>
					<div class="sd-card uk-skin-card" style="margin-bottom:16px"><h3 class="uk-skin-title" id="pp-d-h">Salesperson share</h3><div class="sd-card-sub" id="pp-d-sub"></div><div id="pp-d" class="sd-donut"></div></div>
				<?php sdFoldClose(); ?>
			</div>

			<!-- Data checks -->
			<div class="sd-view" data-view="checks">
				<?php sdFoldOpen('ck-checks', 'Source and exception checks', true); ?>
					<ul class="sd-checks" id="ck-list" style="padding-left:18px;margin:4px 0 10px"></ul>
				<?php sdFoldClose(); sdFoldOpen('ck-dup', 'Possible duplicate quotations'); ?>
					<div class="table-responsive" style="margin-bottom:14px"><table class="sd-table" id="ck-dups"></table></div>
				<?php sdFoldClose(); sdFoldOpen('ck-heavy', 'Single documents that drive a large share of a week'); ?>
					<div class="table-responsive" style="margin-bottom:14px"><table class="sd-table" id="ck-big"></table></div>
				<?php sdFoldClose(); ?>
				<div class="sd-note">Principle: figures are the ERP documents as saved. Nothing is changed here; anything unusual is listed so it can be reviewed, and excluded only through an approved adjustment in the Commercial Performance Report.</div>
			</div>

			<!-- Methods -->
			<div class="sd-view" data-view="methods">
				<?php sdFoldOpen('me-rules', 'Formulas and classification rules', true); ?>
				<div class="table-responsive" style="margin-bottom:14px"><table class="sd-table">
					<thead><tr><th class="sd-left">Measure</th><th class="sd-left">Formula</th><th class="sd-left">Control</th></tr></thead>
					<tbody>
						<tr><td class="sd-left">Period total</td><td class="sd-left">Sum of document values in the period</td><td class="sd-left">Value exclusions only through approved adjustments; counts are kept</td></tr>
						<tr><td class="sd-left">Daily rate</td><td class="sd-left">Period total ÷ reporting days</td><td class="sd-left">Reporting days are Monday to Saturday plus approved calendar changes, never calendar days</td></tr>
						<tr><td class="sd-left">Mean</td><td class="sd-left">Σx ÷ n</td><td class="sd-left">Uses every week shown, the focus week included</td></tr>
						<tr><td class="sd-left">Median</td><td class="sd-left">Middle value after sorting</td><td class="sd-left">For an even number of weeks, the average of the two middle values</td></tr>
						<tr><td class="sd-left">Population SD</td><td class="sd-left">√(Σ(x − mean)² ÷ n)</td><td class="sd-left">Population, not sample, standard deviation</td></tr>
						<tr><td class="sd-left">Z-score</td><td class="sd-left">(focus week − mean) ÷ SD</td><td class="sd-left">Shown as n/a when SD is 0</td></tr>
						<tr><td class="sd-left">Extraordinary</td><td class="sd-left">|z| &gt; 2</td><td class="sd-left">Above: z &gt; 2; below: z &lt; −2</td></tr>
						<tr><td class="sd-left">Value share</td><td class="sd-left">Team value ÷ value of the teams shown</td><td class="sd-left">Changes with the team selection</td></tr>
						<tr><td class="sd-left">Week-on-week change</td><td class="sd-left">(focus week − previous week) ÷ previous week</td><td class="sd-left">Shown as n/a when the previous week is 0</td></tr>
					</tbody></table></div>
				<?php sdFoldClose(); sdFoldOpen('me-sources', 'Where each figure comes from'); ?>
				<div class="table-responsive" style="margin-bottom:14px"><table class="sd-table">
					<thead><tr><th class="sd-left">Figure</th><th class="sd-left">ERP rule</th><th class="sd-left">Same as</th></tr></thead>
					<tbody>
						<tr><td class="sd-left">Enquiry</td><td class="sd-left">A recorded “enquiry received” event, else the sales case’s enquiry date (opening date when blank)</td><td class="sd-left">Commercial Performance Report</td></tr>
						<tr><td class="sd-left">Quotation</td><td class="sd-left">Each saved quotation by its date, first option only. The quotation the ERP makes by itself when a DC is saved on a case with no quotation is not counted. Value without GST by the quotation’s GST setting (the value-basis filter decides what to do when it is not set), less any approved exclusion. A revision is counted separately unless the filter says otherwise.</td><td class="sd-left">Commercial Performance Report</td></tr>
						<tr><td class="sd-left">Quotation value by brand</td><td class="sd-left">Each quotation’s value (as above) split across brands in proportion to its first-option item lines, using each item’s brand in the item master. Lines whose item has no brand are shown as “Items with no brand”. Quick quotations are typed without stock items, so they have no brand: they are left out of the split and shown separately with their value and count. The brands plus the quick quotations add up to the quotation value.</td><td class="sd-left">Brandwise Sales Director (brand of each item)</td></tr>
						<tr><td class="sd-left">PO received</td><td class="sd-left">Each order confirmation (OC), one per customer PO, by its OC date: the day the OC was made, or the date set on it (for example a backdated OC; every change is logged with a reason). Value = the OC’s current value (first option, without GST), so an edited OC stays on its original date. OCs with no priced lines are left out. An OC the ERP made by itself for a direct DC (a DC saved on a case with no quotation) counts only when the case has a PO file. A PO with no OC yet is counted once its OC is made.</td><td class="sd-left">OC documents on the sales case</td></tr>
						<tr><td class="sd-left">Posted invoice</td><td class="sd-left">Posted, unreversed invoices by invoice date, credited to the sales case’s salesperson. Amount without GST: the posted amount less 18% GST on goods (17% before 14 Feb 2023) or 16% on services when the invoice is GST inclusive or exclusive</td><td class="sd-left">Sales Executive Report (which credits the customer branch’s salesperson)</td></tr>
						<tr><td class="sd-left">Unanswered enquiry</td><td class="sd-left">A recorded enquiry with no response up to today. An enquiry answered after the period is not unanswered in it. Enquiries on sales cases that are closed today are shown separately as “Unanswered enquiries on closed cases”.</td><td class="sd-left">Enquiry events in My Sales Activity</td></tr>
						<tr><td class="sd-left">Delivery challan</td><td class="sd-left">Each DC by its date, first option only, less any approved exclusion (for example a pass-through order). Value without GST: a DC set to GST inclusive has 18% taken out on goods (17% before 14 Feb 2023) or 16% on services; one set to exclusive is already without GST, and one with no GST setting is taken as entered</td><td class="sd-left">Commercial Performance Report, with GST taken out</td></tr>
						<tr><td class="sd-left">Total outstanding</td><td class="sd-left">Open balance of posted, unreversed, unsettled invoices at the end of the period, whenever they were posted: invoice amount less GST and income tax withheld, less payments allocated. It includes GST, because that is what the customer owes. An earlier week’s balance adds back payments allocated after that week. Brands follow the invoice’s item lines; the team is the sales case salesperson’s.</td><td class="sd-left">Outstanding Invoices report</td></tr>
						<tr><td class="sd-left">Follow-up</td><td class="sd-left">Follow-ups recorded in My Sales Activity and not voided</td><td class="sd-left">Commercial Performance Report</td></tr>
						<tr><td class="sd-left">Brand split (PO, DC, invoice)</td><td class="sd-left">Each document’s value (as above) split across brands in proportion to its first-option item lines, using each item’s brand in the item master, the same rule as quotations. Items with no brand are shown as “Items with no brand”. A document with no item lines is shown as “No item lines to split”.</td><td class="sd-left">Brandwise Sales Director (brand of each item)</td></tr><tr><td class="sd-left">Customer</td><td class="sd-left">The sales case’s customer on each document, value totalled per customer. The chart shows the top ten; “Show all customers” lists every customer. The dashed line is the mean and the dotted line the median across all customers.</td><td class="sd-left">Sales case customer</td></tr><tr><td class="sd-left">Pending DC value</td><td class="sd-left">DCs dated in the period that are not couriered, not invoiced, not returned (GRB) and not in an invoice or DC group, first option only, without GST (as for a delivery challan). The team filter also applies. Brand, customer and team come from the item, sales case and salesperson.</td><td class="sd-left">Pending DC List (same DCs and amounts)</td></tr><tr><td class="sd-left">Mean, median and standard deviation on charts</td><td class="sd-left">Charts of weekly value mark the mean (dashed), the median (dotted) and a shaded band one standard deviation either side of the mean, over every week shown. The same figures appear in each chart’s caption.</td><td class="sd-left">Statistics tab</td></tr><tr><td class="sd-left">Team</td><td class="sd-left">The salesperson’s team in Sales Team Groups today; people in no team or several are “Unassigned”</td><td class="sd-left">Pending Orders Dashboard</td></tr>
					</tbody></table></div>
				<?php sdFoldClose(); ?>
			</div>
			<div class="sd-foot" id="sd-foot"></div>
		</div>
	</section>
</div>

<script>
(function () {
	'use strict';
	var ROOT = <?php echo json_encode($NewRootPath); ?>;
	var C = { q: '#1976d2', po: '#13a073', dc: '#e9a82a', focus: '#7b5cc9', enq: '#22a6c8', fu: '#d0587e', inv: '#5c6bc0', ar: '#c2571a', grey: '#9aa5b1' };
	var TEAM_SERIES = ['#1976d2', '#13a073', '#22b2d6', '#e9a82a', '#7b5cc9', '#d0587e', '#eb6834', '#008300'];
	var DAYS = ['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'];
	var MONTHS = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
	var VIEWS = ['overview', 'weekly', 'teams', 'weekdays', 'stats', 'monthly', 'people', 'checks', 'methods'];

	var D = null, ROWS = [], TEAMS = [], TEAM_COLOR = {}, WEEKS = [], charts = {};
	var S = { view: 'overview', ov: '', off: Object.create(null), basis: 'mixed', rev: false, team: null, wdMetric: 'q', month: null, ppScope: 'all', share: 'q' };

	function el(id) { return document.getElementById(id); }
	function esc(s) { return (s == null ? '' : String(s)).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); }
	function num(n, d) { return n == null ? '—' : Number(n).toLocaleString('en-US', { maximumFractionDigits: d || 0, minimumFractionDigits: d || 0 }); }
	function m2(v) { return v == null ? '—' : (v / 1e6).toFixed(2); }
	function m3(v) { return v == null ? '—' : (v / 1e6).toFixed(3); }
	function pkrM(v, d) { return v == null ? '—' : 'PKR ' + (v / 1e6).toFixed(d == null ? 2 : d) + 'M'; }
	function pct(v, signed) { if (v == null || !isFinite(v)) return 'n/a'; var s = Math.round(v * 100); return (signed && s > 0 ? '+' : '') + s + '%'; }
	function iso(d) { return d.getFullYear() + '-' + ('0' + (d.getMonth() + 1)).slice(-2) + '-' + ('0' + d.getDate()).slice(-2); }
	function parse(s) { var p = s.split('-'); return new Date(+p[0], +p[1] - 1, +p[2]); }
	function addDays(s, n) { var d = parse(s); d.setDate(d.getDate() + n); return iso(d); }
	function weekStart(s) { var d = parse(s), n = (d.getDay() + 6) % 7; d.setDate(d.getDate() - n); return iso(d); }
	function isoWeek(s) { var d = parse(s); d.setDate(d.getDate() + 3 - (d.getDay() + 6) % 7); var y = new Date(d.getFullYear(), 0, 4); return 1 + Math.round(((d - y) / 864e5 - 3 + (y.getDay() + 6) % 7) / 7); }
	function dm(s) { var d = parse(s); return d.getDate() + ' ' + MONTHS[d.getMonth()]; }
	function teamShort(t) {
		var s = String(t).replace(/^Team\s+/i, '');
		return s === s.toUpperCase() && /[A-Z]{3}/.test(s) ? s.toLowerCase().replace(/\b\w/g, function (c) { return c.toUpperCase(); }) : s;
	}
	function plural(n, word) { return num(n) + ' ' + word + (n === 1 ? '' : 's'); }
	var LOWER = { enq: 'enquiry', q: 'quotation', rq: 'revised quotation', po: 'PO', dc: 'DC', inv: 'invoice', fu: 'follow-up' };
	function customerOf(r) { return r.cust || (D && D.customers && r.case && D.customers[r.case]) || ''; }
	function caseLink(ref) { return ref ? '<a href="' + ROOT + 'salescase/salescaseview.php?salescaseref=' + encodeURIComponent(ref) + '" target="_blank" rel="noopener">' + esc(ref) + '</a>' : ''; }
	function rgb(hex) { var h = hex.replace('#', ''); return [parseInt(h.substr(0, 2), 16), parseInt(h.substr(2, 2), 16), parseInt(h.substr(4, 2), 16)]; }
	function alpha(hex, a) { var c = rgb(hex); return 'rgba(' + c[0] + ',' + c[1] + ',' + c[2] + ',' + a + ')'; }
	function darker(hex) { return '#' + rgb(hex).map(function (v) { return ('0' + Math.round(v * 0.82).toString(16)).slice(-2); }).join(''); }
	function list(names) { return names.length < 2 ? names.join('') : names.slice(0, -1).join(', ') + ' and ' + names[names.length - 1]; }

	/* ------------------------------------------------------------ measures */
	// Each measure: how to pick its rows, and whether it has a value.
	var MEASURES = {
		enq: { label: 'Enquiries', short: 'Enq.', color: C.enq, value: false },
		q: { label: 'Quotations', short: 'Quotes', color: C.q, value: true },
		rq: { label: 'Revised quotations', short: 'Revised', color: '#5c9ee3', value: true },
		po: { label: 'POs received', short: 'POs', color: C.po, value: true },
		dc: { label: 'Delivery challans', short: 'DCs', color: C.dc, value: true },
		inv: { label: 'Invoices posted', short: 'Invoices', color: C.inv, value: true },
		fu: { label: 'Follow-ups', short: 'Follow-ups', color: C.fu, value: false }
	};
	function metricOf(r) { return (S.rev && r.metric === 'rq') ? 'q' : r.metric; }
	function valueOf(r) {
		if (r.metric === 'q' || r.metric === 'rq') {
			if (S.basis === 'raw') return r.raw;
			if (S.basis === 'net') return r.value;
			return r.value != null ? r.value : r.raw;
		}
		return r.value;
	}
	function blank() { return { enq: { n: 0, v: 0 }, q: { n: 0, v: 0 }, rq: { n: 0, v: 0 }, po: { n: 0, v: 0 }, dc: { n: 0, v: 0 }, inv: { n: 0, v: 0 }, fu: { n: 0, v: 0 } }; }
	function add(b, r) { var m = metricOf(r), v = valueOf(r); b[m].n++; if (v != null) b[m].v += v; }
	function visible() { return ROWS.filter(function (r) { return !S.off[r.team]; }); }
	function shownTeams() { return TEAMS.filter(function (t) { return !S.off[t]; }); }

	/** Follow-ups exist only from the capture start; weeks before it have no figure rather than zero. */
	function fuKnown(wk) { return !D.followupStart || addDays(wk, 6) >= D.followupStart; }
	function fuPartial(wk) { return D.followupStart && wk < D.followupStart && addDays(wk, 6) >= D.followupStart; }

	function byWeek(rows) {
		var m = {};
		WEEKS.forEach(function (w) { m[w.start] = blank(); });
		rows.forEach(function (r) { if (m[r.wk]) add(m[r.wk], r); });
		return m;
	}
	function byTeam(rows) {
		var m = {};
		shownTeams().forEach(function (t) { m[t] = blank(); });
		rows.forEach(function (r) { if (m[r.team]) add(m[r.team], r); });
		return m;
	}
	function series(wm, metric, field) { return WEEKS.map(function (w) { return wm[w.start][metric][field || 'v']; }); }

	/* ------------------------------------------------------------ statistics */
	function mean(a) { return a.length ? a.reduce(function (s, x) { return s + x; }, 0) / a.length : null; }
	function median(a) { if (!a.length) return null; var s = a.slice().sort(function (x, y) { return x - y; }), h = s.length >> 1; return s.length % 2 ? s[h] : (s[h - 1] + s[h]) / 2; }
	function sd(a) { var m = mean(a); return a.length ? Math.sqrt(a.reduce(function (s, x) { return s + (x - m) * (x - m); }, 0) / a.length) : null; }
	function zOf(x, a) { var s = sd(a); return (s == null || s === 0 || x == null) ? null : (x - mean(a)) / s; }
	function position(z) {
		if (z == null) return 'n/a';
		if (z > 2) return 'Extraordinary, above';
		if (z < -2) return 'Extraordinary, below';
		if (Math.abs(z) < 0.005) return 'At mean';
		return z > 0 ? 'Above mean' : 'Below mean';
	}
	function zText(z) { return z == null ? 'n/a' : (z > 0 ? '+' : z < 0 ? '−' : '') + Math.abs(z).toFixed(2); }
	function change(cur, prev) { return prev ? (cur - prev) / prev : null; }

	/* ------------------------------------------------------------ calendar */
	function isWorkday(s) {
		var o = D.calendar && D.calendar[s];
		if (o) return o.workday;
		return parse(s).getDay() !== 0;
	}
	function reportingDays(from, to) {
		var n = 0, d = from;
		while (d <= to) { if (isWorkday(d)) n++; d = addDays(d, 1); }
		return n;
	}

	/* ------------------------------------------------------------ charts */
	function chart(id, cfg) {
		if (charts[id]) { try { charts[id].destroy(); } catch (e) {} charts[id] = null; }
		if (!window.Highcharts) { el(id).innerHTML = '<div class="sd-empty">Charts are not available on this page.</div>'; return; }
		cfg.credits = { enabled: false };
		cfg.title = { text: null };
		cfg.legend = cfg.legend || { enabled: false };
		cfg.chart = Object.assign({ style: { fontFamily: 'inherit' }, spacing: [14, 6, 4, 2], backgroundColor: 'transparent' }, cfg.chart || {});
		charts[id] = Highcharts.chart(id, cfg);
	}
	var XAXIS = { lineColor: '#d5dbe1', tickLength: 0, labels: { autoRotation: false, style: { color: '#6b7a89', fontSize: '11px', fontWeight: '700', textOverflow: 'none' } } };
	function yAxis(extra) { return Object.assign({ title: { text: null }, gridLineColor: '#e8edf2', labels: { enabled: false }, min: 0 }, extra || {}); }
	function weekCats() { return WEEKS.map(function (w) { return w.label; }); }
	function weekTip(metricLabel) {
		return function () {
			var w = WEEKS[this.point.index] || {};
			return '<b>' + esc(w.label || this.x) + '</b> · ' + esc(w.range || '') + (w.partial ? ' (to date)' : '') + '<br>' + esc(metricLabel) + ': <b>' + pkrM(this.y * 1e6, 2) + '</b>';
		};
	}
/** Mean, median and one standard deviation drawn on a chart (millions, the unit the charts plot in). */
function statMarks(st) {
	var lines = [], bands = [], d = 1e6;
	if (!st || st.mean == null) return { lines: lines, bands: bands };
	if (st.sd > 0) bands.push({ from: Math.max(0, st.mean - st.sd) / d, to: (st.mean + st.sd) / d, color: 'rgba(18,37,63,0.07)', zIndex: 0 });
	lines.push({ value: st.mean / d, color: '#12253f', dashStyle: 'Dash', width: 1.5, zIndex: 5, label: { text: 'Mean ' + (st.mean / d).toFixed(1), align: 'right', style: { fontSize: '10.5px', color: '#12253f', fontWeight: '700' } } });
	if (st.median != null) lines.push({ value: st.median / d, color: '#8a97a5', dashStyle: 'ShortDot', width: 1.5, zIndex: 5, label: { text: 'Median ' + (st.median / d).toFixed(1), align: 'left', style: { fontSize: '10.5px', color: '#6b7a89' } } });
	return { lines: lines, bands: bands };
}
	/** Tooltip for a trend point on a week or month bucket. */
	function bucketTip(metricLabel, buckets) {
		return function () {
			var b = buckets[this.point.index] || {};
			return '<b>' + esc((b.label || '').replace('*', '')) + '</b> · ' + esc(b.range || '') + ((b.label || '').indexOf('*') >= 0 ? ' (part of the month)' : '') + '<br>' + esc(metricLabel) + ': <b>' + pkrM(this.y * 1e6, 2) + '</b>';
		};
	}
	/** Value per bucket (week or month) for one measure, summed from the rows the way the trend charts plot it. */
	function bucketSeries(buckets, rows, m) {
		var out = buckets.map(function () { return 0; });
		rows.forEach(function (r) {
			if (metricOf(r) !== m) return;
			var v = valueOf(r);
			if (v == null) return;
			for (var i = 0; i < buckets.length; i++) if (r.date >= buckets[i].from && r.date <= buckets[i].to) { out[i] += v; break; }
		});
		return out;
	}
	function lineChart(id, values, color, label, stats, buckets) {
		var marks = statMarks(stats);
		chart(id, {
			chart: { type: 'line' }, xAxis: Object.assign({ categories: buckets ? buckets.map(function (b) { return b.label; }) : weekCats() }, XAXIS), yAxis: yAxis({ plotLines: marks.lines, plotBands: marks.bands }),
			tooltip: { useHTML: true, formatter: buckets ? bucketTip(label, buckets) : weekTip(label) },
			plotOptions: { series: { color: color, lineWidth: 3, marker: { radius: 5, symbol: 'circle' }, dataLabels: { enabled: true, format: '{y:.1f}', style: { color: color, fontWeight: '700', fontSize: '11px', textOutline: '2px #fff' } } } },
			series: [{ name: label, data: values.map(function (v) { return Math.round(v / 1e4) / 100; }) }]
		});
	}
	function barChart(id, cats, values, colors, label, extra) {
		var marks = statMarks(extra && extra.stats);
		chart(id, {
			chart: { type: 'column' }, xAxis: Object.assign({ categories: cats }, XAXIS),
			yAxis: yAxis({ plotLines: marks.lines, plotBands: marks.bands }),
			tooltip: { useHTML: true, formatter: extra && extra.tip ? extra.tip : function () { return '<b>' + esc(this.x) + '</b><br>' + esc(label) + ': <b>' + pkrM(this.y * 1e6, 2) + '</b>'; } },
			plotOptions: { column: { borderRadius: 4, borderWidth: 0, maxPointWidth: 34, pointPadding: .08, groupPadding: .1, minPointLength: 2,
				dataLabels: { enabled: true, format: '{y:.1f}', style: { color: '#1b2a3a', fontWeight: '700', fontSize: '11px', textOutline: 'none' } } } },
			series: [{ name: label, data: values.map(function (v, i) { return { y: Math.round(v / 1e4) / 100, color: Array.isArray(colors) ? colors[i] : colors }; }) }]
		});
	}
	/** A ranking drawn as horizontal bars, first category at the top. onPick(index) runs when a bar is clicked. */
	function rankChart(id, cats, values, colors, label, stats, onPick) {
		// The chart is drawn taller than the default chart box: size the box to match so the text and buttons below sit under it.
		var host = el(id); if (host) host.style.height = Math.max(200, 34 * cats.length + 60) + 'px';
		var marks = statMarks(stats);
		chart(id, {
			chart: { type: 'bar', height: Math.max(200, 34 * cats.length + 60) },
			xAxis: Object.assign({ categories: cats }, XAXIS),
			yAxis: yAxis({ plotLines: marks.lines, plotBands: marks.bands }),
			tooltip: { useHTML: true, formatter: function () { return '<b>' + esc(this.x) + '</b><br>' + esc(label) + ': <b>' + pkrM(this.y * 1e6, 2) + '</b>'; } },
			plotOptions: { series: { cursor: onPick ? 'pointer' : 'default', borderRadius: 3, borderWidth: 0, maxPointWidth: 22, pointPadding: .12, groupPadding: .06,
				dataLabels: { enabled: true, format: '{y:.2f}M', style: { color: '#1b2a3a', fontWeight: '700', fontSize: '11px', textOutline: 'none' } },
				point: { events: { click: function () { if (onPick) onPick(this.index); } } } } },
			series: [{ name: label, data: values.map(function (v, i) { return { y: Math.round(v / 1e4) / 100, color: Array.isArray(colors) ? colors[i] : colors }; }) }]
		});
	}
	function clearChart(id) { if (charts[id]) { try { charts[id].destroy(); } catch (e) {} charts[id] = null; } }
	/* ------------------------------------------------------------ shared pieces */
	function kpi(label, value, sub, color, title, period) {
		return '<div class="sd-kpi"' + (title ? ' title="' + esc(title) + '"' : '') + '><div class="sd-kpi-label">' + esc(label) + '</div><div class="sd-kpi-value">' + value + '</div>' +
			'<div class="sd-kpi-sub">' + sub + (period ? '<span class="uk-kpi-period">' + esc(period) + '</span>' : '') + '</div><div class="sd-kpi-bar" style="background:' + color + '"></div></div>';
	}
	function periodText() { return D ? dm(D.period.from) + ' ' + D.period.from.substr(0, 4) + ' – ' + dm(D.period.asOf) + ' ' + D.period.asOf.substr(0, 4) : ''; }
	// The leading team for a measure. "Unassigned" is not a team, so it only leads when it is all that is shown.
	function leaderOf(tm, metric) {
		var best = null, keys = Object.keys(tm);
		if (keys.length > 1) keys = keys.filter(function (t) { return t !== 'Unassigned'; });
		keys.forEach(function (t) { var v = metric === 'fu' || metric === 'enq' ? tm[t][metric].n : tm[t][metric].v; if (v > 0 && (!best || v > best.v)) best = { team: t, v: v }; });
		return best;
	}
	function focus() { return WEEKS[WEEKS.length - 1]; }
	function prev() { return WEEKS.length > 1 ? WEEKS[WEEKS.length - 2] : null; }
	function weekName(w) { return w ? w.label + (w.partial ? ' (to date)' : '') : ''; }

	function qLabel() { return S.rev ? 'quotations and revisions' : 'quotations'; }

	/* ------------------------------------------------------------ 3D share donuts (shared kit) */
	// A slice is a team's (or salesperson's) part of one value measure, worked out from the same rows,
	// valuation and revision settings as the tables. Clicking a slice lists the documents behind it.
	var SHARE_METRICS = [['q', 'Quotation value'], ['po', 'PO value'], ['dc', 'DC value'], ['inv', 'Invoiced value']];
	var DOC_COLUMNS = ['Date', 'Document', 'Customer', 'Sales case', 'Salesperson', 'Team', 'Value (PKR)'];
	var donuts = {};
	function shareLabel(m) { return m === 'q' ? 'quotation activity value' + (S.rev ? ' (revisions included)' : '') : m === 'po' ? 'PO value' : m === 'dc' ? 'DC value' : 'invoiced value'; }
	function shareTitle(m) { var s = shareLabel(m); return s.charAt(0).toUpperCase() + s.substr(1); }
	function sharePills() {
		return SHARE_METRICS.map(function (o) { return '<button type="button" class="sd-pill" data-share="' + o[0] + '" aria-pressed="' + (S.share === o[0]) + '">' + esc(o[1]) + '</button>'; }).join('');
	}
	function docRows(rows, m, field, keys) {
		var set = {};
		keys.forEach(function (k) { set[k] = true; });
		return rows.filter(function (r) { return metricOf(r) === m && set[r[field]]; })
			.sort(function (a, b) { return (valueOf(b) || 0) - (valueOf(a) || 0) || b.date.localeCompare(a.date); })
			.map(function (r) { var v = valueOf(r); return [r.date, r.doc.replace(/#\d+$/, ''), customerOf(r) || '—', { html: caseLink(r.case) }, r.person, r.team, v == null ? '' : Math.round(v * 100) / 100]; });
	}
	/** Draws a share donut of measure m by field ('team' or 'person') over rows; scope says which dates. */
	function shareDonut(id, rows, m, field, scope) {
		var target = el(id);
		if (!target || !window.UIKit) return;
		var sums = {}, order = [];
		rows.forEach(function (r) {
			if (metricOf(r) !== m) return;
			var v = valueOf(r);
			if (v == null) return;
			if (!(r[field] in sums)) { sums[r[field]] = 0; order.push(r[field]); }
			sums[r[field]] += v;
		});
		var data = order.map(function (k) { return { name: field === 'team' ? teamShort(k) : k, key: k, y: sums[k], color: field === 'team' ? TEAM_COLOR[k] : null }; });
		delete donuts[id];
		if (!data.some(function (d) { return d.y > 0; })) {
			var line = target.previousElementSibling;
			if (line && line.classList.contains('uk-donut-total')) line.remove();
		}
		UIKit.donut3d(target, {
			title: (field === 'team' ? 'Team' : 'Salesperson') + ' share of ' + shareLabel(m) + ' · ' + scope,
			data: data, height: 300, maxSlices: 10,
			format: function (v) { return pkrM(v, 2); },
			empty: 'No ' + shareLabel(m) + ' for the teams selected in ' + scope + '.',
			onReady: function (c) { donuts[id] = c; },
			onSlice: function (slice) {
				var keys = slice.members ? slice.members.map(function (x) { return x.key != null ? x.key : x.name; }) : [slice.key];
				var list = docRows(rows, m, field, keys);
				var blankN = list.filter(function (x) { return x[6] === ''; }).length;
				UIKit.sliceDrawer(slice, {
					title: shareTitle(m), subtitle: scope, columns: DOC_COLUMNS, numeric: [6],
					rowsFor: function () { return list; },
					note: blankN ? plural(blankN, 'document') + ' listed here ' + (blankN === 1 ? 'has' : 'have') + ' no value on this basis (for example no priced lines, or no value without GST on the chosen valuation), so ' + (blankN === 1 ? 'it adds' : 'they add') + ' nothing to the slice.' : null
				});
			}
		});
	}
	function reflowDonuts() {
		Object.keys(donuts).forEach(function (k) { if (donuts[k] && el(k) && el(k).offsetParent) { try { donuts[k].reflow(); } catch (e) {} } });
	}

	/* ------------------------------------------------------------ views */
	/* ------------------------------------------------------------ overview: four figures, each opens its own detail */
	var OV = [
		{ m: 'q', label: 'Quotation value', color: C.q, doc: 'Quotation', docs: 'quotations', pdf: 'PDFQuotation.php?QuotationNo=' },
		{ m: 'po', label: 'PO value', color: C.po, doc: 'OC', docs: 'purchase orders', pdf: 'PDFOC.php?OrderConfirmationNo=' },
		{ m: 'dc', label: 'DC value', color: C.dc, doc: 'DC', docs: 'delivery challans', pdf: 'PDFDCh.php?DCNo=' },
		{ m: 'inv', label: 'Invoiced value', color: C.inv, doc: 'Invoice', docs: 'invoices', pdf: 'PDFInvoice.php?InvoiceNo=' }
	];
	// Outstanding is a balance, not a total of the period's documents, so it has its own rows (OUT) and is drawn apart.
	var AR = { m: 'ar', label: 'Total outstanding', color: C.ar, doc: 'Invoice', docs: 'open invoices', pdf: 'PDFInvoice.php?InvoiceNo=' };
	function ovOf(m) { return m === 'ar' ? AR : OV.filter(function (o) { return o.m === m; })[0]; }
	/** The dates a measure's figures cover: a balance is at the end of the period, everything else is over it. */
	function whenText(m) { return m === 'ar' ? 'as of ' + dm(D.period.asOf) + ' ' + D.period.asOf.substr(0, 4) : periodText(); }
	/** Writes the one-line summary shown in a folding section's header (id = its data-uk-fold key + '-sum'). */
	function foldSum(key, html) { var s = el(key + '-sum'); if (s) s.innerHTML = html || ''; }
	function docNo(r) { return r.doc.replace(/#\d+$/, ''); }
	function docLink(o, r) { var n = docNo(r); return '<a href="' + ROOT + o.pdf + encodeURIComponent(n) + '" target="_blank" rel="noopener">' + esc(n) + '</a>'; }
	function docsOf(rows, m) {
		return rows.filter(function (r) { return metricOf(r) === m; })
			.sort(function (a, b) { return (valueOf(b) || 0) - (valueOf(a) || 0) || b.date.localeCompare(a.date); });
	}
function trendSum(vals, buckets) {
	var best = -1, bi = -1;
	vals.forEach(function (v, i) { if (v > best) { best = v; bi = i; } });
	if (bi < 0 || best <= 0) return 'No value in this period';
	var st = statsOf(vals);
	return '<strong>Mean ' + pkrM(st.mean) + '</strong> · median ' + pkrM(st.median) + ' · std dev ' + pkrM(st.sd) + ' · best ' + esc(buckets[bi].label.replace('*', '')) + ' ' + pkrM(best);
}
	function tile(o, tot, sub) {
		return '<button type="button" class="sd-tile" data-metric="' + o.m + '" aria-controls="ov-panel-' + o.m + '" aria-expanded="false" style="--c:' + o.color + '" title="' + esc(o.label + ': ' + pkrM(tot[o.m].v, 3) + ' · ' + whenText(o.m)) + '">' +
			'<span class="sd-tile-label">' + esc(o.label) + '</span><span class="sd-tile-value">' + pkrM(tot[o.m].v) + '</span><span class="sd-tile-sub">' + sub + '</span>' +
			'<span class="sd-tile-more"><span class="sd-tile-act">Show details</span> <i class="fa fa-chevron-down" aria-hidden="true"></i></span></button>';
	}
	function renderDocs(o, rows) {
		var host = el('ov-docs-' + o.m), list = docsOf(rows, o.m), top = list.slice(0, 8);
		if (!list.length) {
			foldSum('ov-' + o.m + '-docs', 'None in this period');
			host.innerHTML = '<div class="sd-empty">No ' + o.docs + ' for the teams selected in this period.</div>';
			return;
		}
		var big = list[0], bv = valueOf(big);
		foldSum('ov-' + o.m + '-docs', '<strong>' + num(list.length) + '</strong> ' + o.docs + (bv ? ' · largest ' + pkrM(bv) + (customerOf(big) ? ', ' + esc(customerOf(big)) : '') : ''));
		host.innerHTML = '<div class="table-responsive" data-uk-no-tools><table class="sd-table"><thead><tr><th class="sd-left">Date</th><th class="sd-left">' + esc(o.doc) + '</th><th class="sd-left">Customer</th><th class="sd-left">Salesperson</th><th>Value (PKR M)</th></tr></thead><tbody>' +
			top.map(function (r) {
				return '<tr><td class="sd-left">' + dm(r.date) + '</td><td class="sd-left">' + docLink(o, r) + '</td><td class="sd-left">' + esc(customerOf(r) || '—') + '</td><td class="sd-left">' + esc(r.person) + '</td><td>' + m3(valueOf(r)) + '</td></tr>';
			}).join('') + '</tbody></table></div>' +
			'<button type="button" class="btn btn-default btn-sm sd-docs-more" data-docs="' + o.m + '"><i class="fa fa-list" aria-hidden="true"></i> ' + (list.length > top.length ? 'All ' + num(list.length) + ' ' + o.docs : 'Open as a list') + '</button>';
	}
	/** Documents in the shared records panel (it has its own download). */
	function docDrawer(o, list, title, subtitle) {
		var total = 0;
		list.forEach(function (r) { total += valueOf(r) || 0; });
		UIKit.drawer({
			title: title, subtitle: subtitle, total: pkrM(total, 2), columns: DOC_COLUMNS, numeric: [6],
			rows: list.map(function (r) { var v = valueOf(r); return [r.date, { html: docLink(o, r) }, customerOf(r) || '—', { html: caseLink(r.case) || '—' }, r.person, r.team, v == null ? '' : Math.round(v * 100) / 100]; }),
			empty: 'No ' + o.docs + ' for the teams selected here.'
		});
	}
	/** Every document behind a figure, largest first. */
	function openDocs(m) {
	if (m === 'pd') { pendingDrawer(); return; }
	if (m === 'ar') { docDrawer(AR, docsOf(outstandingVisible(), 'ar'), 'Outstanding invoices', whenText('ar') + ' · largest first'); return; }
		var o = ovOf(m);
		docDrawer(o, docsOf(visible(), m), o.label.replace(/ value$/i, '') + ' documents', periodText() + ' · largest first');
	}
	
	/* Brand split and customer ranking for each measure (see Methods). A document's value is shared out by the
	   brands of its item lines, so the brands add up to the figure on its tile. Pending DC follows the
	   Pending DC List rule (DC lines not yet invoiced, couriered, returned or grouped) and the dashboard's period. */
	var BRAND_NONE = '0', BRAND_QUICK = 'quick', BRAND_UNSPLIT = 'unsplit';
	var BRAND_TITLE = { q: 'Quotation value', po: 'PO value', dc: 'DC value', inv: 'Invoiced value', ar: 'Outstanding', pd: 'Pending DC value' };
	var BRAND_SUFFIX = { q: 'quoted with stock items', po: 'PO value', dc: 'DC value', inv: 'invoiced', ar: 'outstanding', pd: 'pending DC' };
	var PEND = [], OUT = [], CUSTOMERS = {}, BRANDS = {};
	var PEND_COLUMNS = ['DC', 'DC date', 'Sales case', 'Customer', 'Brand', 'Item', 'Description', 'Qty', 'Value without GST (PKR)', 'Salesperson', 'Team', 'PO date', 'Days pending'];
	var PEND_NUMERIC = [7, 8, 12];

	/** Mean, median and standard deviation of a list (population SD, as in the Statistics tab). */
	function statsOf(a) { return { mean: mean(a), median: median(a), sd: sd(a) }; }
	function brandName(m, k) {
		if (m === 'pd') return k;
		if (m === 'ar') m = 'inv'; // an open balance is split by its invoice's brands
		if (k === BRAND_QUICK) return 'Quick quotations (no stock items)';
		if (k === BRAND_NONE) return 'Items with no brand';
		if (k === BRAND_UNSPLIT) return 'No item lines to split';
		var bm = D.brandMix && D.brandMix[m];
		return (bm && bm.names && bm.names[k]) || 'Brand ' + k;
	}
	/** The brands of one document as [key, share] pairs; the shares add up to 1. */
	function brandShares(m, r) {
		if (m === 'ar') m = 'inv';
		var bm = D.brandMix && D.brandMix[m], parts = bm && bm.mix ? bm.mix[docNo(r)] : null;
		if (!parts) return [[m === 'q' ? BRAND_QUICK : BRAND_UNSPLIT, 1]];
		var whole = 0, out = [], i;
		for (i = 1; i < parts.length; i += 2) whole += parts[i];
		for (i = 0; i < parts.length; i += 2) out.push([String(parts[i]), parts[i + 1] / whole]);
		return out;
	}
	/** Brand sums of measure m, and the document parts behind each brand. */
	function brandSplit(m, rows) {
		var sums = {}, parts = {};
		rows.forEach(function (r) {
			if (metricOf(r) !== m) return;
			var v = valueOf(r);
			if (v == null) return;
			brandShares(m, r).forEach(function (p) {
				sums[p[0]] = (sums[p[0]] || 0) + v * p[1];
				(parts[p[0]] = parts[p[0]] || []).push([r, v * p[1]]);
			});
		});
		return { sums: sums, parts: parts };
	}
	/** Drawer rows for the chosen brand slices: one row per document and brand, largest brand value first. */
	function brandRows(m, keys, parts) {
		var out = [];
		keys.forEach(function (k) { (parts[k] || []).forEach(function (x) { out.push([x[0], k, x[1]]); }); });
		return out.sort(function (a, b) { return b[2] - a[2]; }).map(function (x) {
			var r = x[0], v = valueOf(r);
			return [r.date, { html: docLink(ovOf(m), r) }, customerOf(r) || '—', { html: caseLink(r.case) || '—' }, r.person, r.team, brandName(m, x[1]), Math.round(x[2] * 100) / 100, v == null ? '' : Math.round(v * 100) / 100];
		});
	}
	/** A 3D donut whose slice click opens the drawer described by drawer (columns, numeric, rowsFor(keys)). */
	function drawSliceDonut(id, title, data, empty, drawer) {
		var target = el(id);
		if (!target || !window.UIKit) return;
		delete donuts[id];
		if (!data.some(function (d) { return d.y > 0; })) {
			var line = target.previousElementSibling;
			if (line && line.classList.contains('uk-donut-total')) line.remove();
		}
		UIKit.donut3d(target, {
			title: title, data: data, height: 320, maxSlices: 10,
			format: function (v) { return pkrM(v, 2); },
			empty: empty,
			onReady: function (c) { donuts[id] = c; },
			onSlice: function (slice) { UIKit.sliceDrawer(slice, drawer); }
		});
	}
	/** The brand donut of a measure; the quick-quotation line is shown above it for quotations only. */
	function renderBrandSplit(m, rows) {
		var bs = brandSplit(m, rows), sums = bs.sums;
		var named = Object.keys(sums).filter(function (k) { return k !== BRAND_QUICK && sums[k] > 0; })
			.map(function (k) { return { name: brandName(m, k), key: k, y: sums[k] }; })
			.sort(function (a, b) { return b.y - a.y; });
		var total = named.reduce(function (s, d) { return s + d.y; }, 0);
		BRANDS[m] = { named: named, total: total };
		refreshInline('brand', m);
		var quick = bs.parts[BRAND_QUICK] || [], quickV = sums[BRAND_QUICK] || 0;
		var qk = el('brand-quick-' + m);
		if (qk) {
			var allV = quickV + total;
			qk.innerHTML = quick.length ? '<span><strong>Quick quotations</strong> (typed without stock items, so no brand): <strong>' + pkrM(quickV) + '</strong> · ' + plural(quick.length, 'quotation') +
				(allV ? ' · ' + pct(quickV / allV) + ' of quotation value' : '') + '</span><button type="button" class="btn btn-default btn-sm" data-quick><i class="fa fa-list" aria-hidden="true"></i> View them</button>' : '';
		}
		var real = named.filter(function (d) { return d.key !== BRAND_NONE && d.key !== BRAND_UNSPLIT; });
		foldSum('ov-' + m + '-brand', real.length ? '<strong>' + num(real.length) + '</strong> brand' + (real.length === 1 ? '' : 's') + ' · top: ' + esc(real[0].name) + ' ' + pct(real[0].y / total) + ' of ' + pkrM(total) + ' ' + BRAND_SUFFIX[m]
			: (named.length ? 'Not split by brand' : 'No value in this period'));
		var o = ovOf(m);
		drawSliceDonut('brand-' + m, BRAND_TITLE[m] + ' by brand · ' + whenText(m), named, 'No ' + BRAND_SUFFIX[m] + ' for the teams selected in this period.', {
			title: BRAND_TITLE[m] + ' by brand', subtitle: whenText(m),
			columns: ['Date', o.doc, 'Customer', 'Sales case', 'Salesperson', 'Team', 'Brand', 'Brand value (PKR)', 'Document value (PKR)'], numeric: [7, 8],
			rowsFor: function (keys) { return brandRows(m, keys, bs.parts); }
		});
	}

	/** Groups list items by a key, largest total first. */
	function groupRows(list, keyOf, valOf) {
		var by = {}, out = [];
		list.forEach(function (x) {
			var k = keyOf(x), g = by[k];
			if (!g) { g = by[k] = { name: k, v: 0, n: 0, items: [] }; out.push(g); }
			g.v += valOf(x) || 0; g.n++; g.items.push(x);
		});
		return out.sort(function (a, b) { return b.v - a.v || a.name.localeCompare(b.name); });
	}
	function customerName(r) { return customerOf(r) || '(no customer)'; }
	function customerGroups(m, rows) {
		return groupRows(rows.filter(function (r) { return metricOf(r) === m && valueOf(r) != null; }), customerName, valueOf);
	}
	/** Customer ranking: the top ten as bars (click one for its documents by brand); mean and median marked. */
	function renderCustomers(m, groups, color) {
		CUSTOMERS[m] = groups;
		refreshInline('cust', m);
		var total = groups.reduce(function (s, g) { return s + g.v; }, 0);
		var top = groups.slice(0, 10);
		foldSum('ov-' + m + '-cust', groups.length ? '<strong>' + num(groups.length) + '</strong> customer' + (groups.length === 1 ? '' : 's') + ' · top: ' + esc(top[0].name) + ' ' + pct(top[0].v / total) + ' of ' + pkrM(total) : 'No value in this period');
		clearChart('cust-' + m);
		var host = el('cust-' + m);
		if (!host) return;
		if (!groups.length) { host.innerHTML = '<div class="sd-empty">No customers for the teams selected in this period.</div>'; return; }
		host.innerHTML = '';
		rankChart('cust-' + m, top.map(function (g) { return g.name; }), top.map(function (g) { return g.v; }), color, BRAND_TITLE[m],
			statsOf(groups.map(function (g) { return g.v; })), function (i) { customerDrawer(m, top[i]); });
	}
	/** One customer's documents, split by brand (pending DC: its pending lines). */
	function customerDrawer(m, g) {
		if (!window.UIKit) return;
		if (m === 'pd') {
			UIKit.drawer({ title: g.name, subtitle: 'Pending DC lines · ' + periodText(), total: pkrM(g.v, 2), columns: PEND_COLUMNS, numeric: PEND_NUMERIC, rows: g.items.map(pendRow), empty: 'No pending lines.' });
			return;
		}
		var o = ovOf(m), rows = [];
		g.items.forEach(function (r) {
			var v = valueOf(r);
			brandShares(m, r).forEach(function (p) {
				rows.push([r.date, { html: docLink(o, r) }, brandName(m, p[0]), Math.round(v * p[1] * 100) / 100, Math.round(v * 100) / 100, { html: caseLink(r.case) || '—' }, r.person, r.team]);
			});
		});
		rows.sort(function (a, b) { return b[3] - a[3]; });
		UIKit.drawer({ title: g.name, subtitle: BRAND_TITLE[m] + ' · ' + whenText(m), total: pkrM(g.v, 2), columns: ['Date', o.doc, 'Brand', 'Brand value (PKR)', 'Document value (PKR)', 'Sales case', 'Salesperson', 'Team'], numeric: [3, 4], rows: rows, empty: 'No documents.' });
	}
		/** A plain table for the full lists shown under a chart. */
	function inlineTable(columns, numeric, rows) {
		function cls(i) { return numeric.indexOf(i) >= 0 ? '' : ' class="sd-left"'; }
		return '<div class="table-responsive"><table class="sd-table"><thead><tr>' + columns.map(function (c, i) { return '<th' + cls(i) + '>' + esc(c) + '</th>'; }).join('') +
			'</tr></thead><tbody>' + rows.map(function (r) { return '<tr>' + r.map(function (c, i) { return '<td' + cls(i) + '>' + (typeof c === 'number' ? num(c) : esc(String(c))) + '</td>'; }).join('') + '</tr>'; }).join('') + '</tbody></table></div>';
	}
	/** Fills the in-place full list under a customer or brand chart from the same data as the chart. */
	function fillInline(kind, m) {
		var host = el(kind + '-inline-' + m); if (!host) return;
		if (kind === 'cust') {
			var groups = CUSTOMERS[m] || [], total = groups.reduce(function (s, g) { return s + g.v; }, 0), pend = m === 'pd';
			host.innerHTML = groups.length ? inlineTable(['Customer', pend ? 'Lines' : 'Documents', 'Value (PKR)', 'Share'], [1, 2, 3], groups.map(function (g) { return [g.name, g.n, Math.round(g.v * 100) / 100, pct(g.v / total)]; }))
				: '<p class="sd-empty">No customers for the teams selected in this period.</p>';
		} else {
			var b = BRANDS[m] || { named: [], total: 0 };
			host.innerHTML = b.named.length ? inlineTable(['Brand', 'Value (PKR)', 'Share'], [1, 2], b.named.map(function (d) { return [d.name, Math.round(d.y * 100) / 100, pct(d.y / b.total)]; }))
				: '<p class="sd-empty">No brands for the teams selected in this period.</p>';
		}
	}
	function toggleInline(kind, m) { var host = el(kind + '-inline-' + m); if (!host) return; host.hidden = !host.hidden; if (!host.hidden) fillInline(kind, m); }
	function refreshInline(kind, m) { var host = el(kind + '-inline-' + m); if (host && !host.hidden) fillInline(kind, m); }
	/** Every brand of a measure in the period, largest first (the "Show all brands" list). */
	function brandsAll(m) {
		if (!window.UIKit) return;
		var b = BRANDS[m] || { named: [], total: 0 }, total = b.total;
		UIKit.drawer({ title: BRAND_TITLE[m].replace(/ value$/, '') + ' by brand', subtitle: whenText(m),
			total: pkrM(total, 2), columns: ['Brand', 'Value (PKR)', 'Share'], numeric: [1, 2],
			rows: b.named.map(function (d) { return [d.name, Math.round(d.y * 100) / 100, pct(d.y / total)]; }), empty: 'No brands for the teams selected in this period.' });
	}
	/** Every customer of a measure, with its totals (the "Show all customers" button). */
	function customersAll(m) {
		if (!window.UIKit) return;
		var groups = CUSTOMERS[m] || [], total = groups.reduce(function (s, g) { return s + g.v; }, 0), pend = m === 'pd';
		UIKit.drawer({ title: (pend ? 'Pending DC' : BRAND_TITLE[m].replace(/ value$/, '')) + ' by customer', subtitle: whenText(m),
			total: pkrM(total, 2), columns: ['Customer', pend ? 'Lines' : 'Documents', 'Value (PKR)', 'Share'], numeric: [1, 2],
			rows: groups.map(function (g) { return [g.name, g.n, Math.round(g.v * 100) / 100, pct(g.v / total)]; }), empty: 'No customers for the teams selected.' });
	}

	/* Pending DCs: DCs still waiting for courier slip, invoice or GRB in the period, for the teams shown (Pending DC List rule). */
	var PEND_DOC = { pdf: 'PDFDCh.php?DCNo=' };
	function pendingVisible() { return PEND.filter(function (p) { return !S.off[p.team]; }); }
	function dmy(s) { return s ? dm(s) + ' ' + s.substr(0, 4) : '—'; }
	function pendRow(p) {
		return [{ html: docLink(PEND_DOC, p) }, dmy(p.date), { html: caseLink(p.case) || '—' }, p.customer || '—', p.brand, p.stock, p.desc, p.qty, Math.round(p.value * 100) / 100, p.person, p.team, dmy(p.poDate), p.age];
	}
	/** One entry per pending DC, largest first: its lines added up. */
	function pendingDcs(pend) {
		return groupRows(pend, function (p) { return p.doc; }, function (p) { return p.value; }).map(function (g) {
			var p = g.items[0];
			return { doc: p.doc, date: p.date, case: p.case, customer: p.customer, dba: p.dba, person: p.person, team: p.team, age: p.age, value: g.v,
				gross: g.items.reduce(function (s, x) { return s + x.gross; }, 0) };
		});
	}
	/** The list of pending DCs in the records panel (it has its own download). */
	function pendingDrawer() {
		if (!window.UIKit) return;
		var list = pendingDcs(pendingVisible());
		var total = list.reduce(function (s, d) { return s + d.value; }, 0);
		UIKit.drawer({ title: 'Pending DCs', subtitle: periodText() + ' · largest first', total: pkrM(total, 2),
			columns: ['DC', 'DC date', 'Customer', 'DBA', 'Sales case', 'Salesperson', 'Team', 'Days pending', 'Amount (PKR)', 'Amount without GST (PKR)'], numeric: [7, 8, 9],
			rows: list.map(function (d) { return [{ html: docLink(PEND_DOC, d) }, d.date, d.customer || '—', d.dba || '—', { html: caseLink(d.case) || '—' }, d.person, d.team, d.age, Math.round(d.gross * 100) / 100, Math.round(d.value * 100) / 100]; }),
			empty: 'No pending DCs for the teams selected.' });
	}
	function renderPending() {
		var pend = pendingVisible(), dcs = pendingDcs(pend), total = 0;
		pend.forEach(function (p) { total += p.value || 0; });
		el('ov-sub-pd').innerHTML = '<strong>' + pkrM(total) + '</strong> without GST · ' + plural(dcs.length, 'pending DC') + ' · ' + plural(pend.length, 'line') + ' · ' + periodText();

		renderCustomers('pd', groupRows(pend, function (p) { return p.customer || '(no customer)'; }, function (p) { return p.value; }), C.focus);

		var bg = groupRows(pend, function (p) { return p.brand || 'No brand'; }, function (p) { return p.value; });
		var named = bg.filter(function (g) { return g.v > 0; }).map(function (g) { return { name: g.name, key: g.name, y: g.v }; });
		BRANDS.pd = { named: named, total: total };
		refreshInline('brand', 'pd');
		foldSum('ov-pd-brand', bg.length && total ? '<strong>' + num(bg.length) + '</strong> brand' + (bg.length === 1 ? '' : 's') + ' · top: ' + esc(bg[0].name) + ' ' + pct(bg[0].v / total) + ' of ' + pkrM(total) : 'Nothing pending');
		drawSliceDonut('brand-pd', 'Pending DC value by brand · ' + periodText(), named,
			'Nothing is pending for the teams selected.', {
				title: 'Pending DC lines by brand', subtitle: periodText(), columns: PEND_COLUMNS, numeric: PEND_NUMERIC,
				rowsFor: function (keys) { return pend.filter(function (p) { return keys.indexOf(p.brand || 'No brand') >= 0; }).sort(function (a, b) { return b.value - a.value; }).map(pendRow); }
			});

		var tg = groupRows(pend, function (p) { return p.team; }, function (p) { return p.value; });
		foldSum('ov-pd-team', tg.length > 1 && total ? '<strong>' + esc(teamShort(tg[0].name)) + '</strong> holds ' + pct(tg[0].v / total) + ' of pending value' : '');
		clearChart('pd-team-c');
		el('pd-team-c').innerHTML = '';
		if (tg.length) rankChart('pd-team-c', tg.map(function (g) { return teamShort(g.name); }), tg.map(function (g) { return g.v; }),
			tg.map(function (g) { return TEAM_COLOR[g.name] || C.grey; }), 'Pending DC value', null, null);

		foldSum('ov-pd-dcs', dcs.length ? '<strong>' + num(dcs.length) + '</strong> DC' + (dcs.length === 1 ? '' : 's') + ' · largest ' + pkrM(dcs[0].value) + (dcs[0].customer ? ', ' + esc(dcs[0].customer) : '') : 'Nothing pending');
		el('ov-docs-pd').innerHTML = dcs.length
			? '<div class="sd-scroll" data-uk-no-tools tabindex="0" role="region" aria-label="List of pending DCs"><table class="sd-table"><thead><tr><th class="sd-left">DC</th><th class="sd-left">DC date</th><th class="sd-left">Customer</th><th class="sd-left">DBA</th><th class="sd-left">Sales case</th><th class="sd-left">Salesperson</th><th class="sd-left">Team</th><th>Days pending</th><th>Amount (PKR)</th><th>Without GST (PKR)</th></tr></thead><tbody>' +
				dcs.map(function (d) {
					return '<tr>' + [docLink(PEND_DOC, d), dmy(d.date), esc(d.customer || '—'), esc(d.dba || '—'), caseLink(d.case) || '—', esc(d.person), esc(teamShort(d.team))].map(function (c) { return '<td class="sd-left">' + c + '</td>'; }).join('') +
						'<td>' + num(d.age) + '</td><td>' + num(d.gross) + '</td><td>' + num(d.value) + '</td></tr>';
				}).join('') + '</tbody></table></div><button type="button" class="btn btn-default btn-sm sd-docs-more" data-docs="pd"><i class="fa fa-list" aria-hidden="true"></i> Open as a list to search or download</button>'
			: '<div class="sd-empty">Nothing is pending for the teams selected.</div>';
	}

	/* Outstanding: each invoice's open balance on a date is today's balance plus what was allocated after that date (see Methods). */
	function balanceAt(r, date) {
		if (r.date > date) return 0;
		var v = r.remaining;
		for (var i = 0; i < r.later.length; i += 2) if (r.later[i] > date) v += r.later[i + 1];
		return v < 0.005 ? 0 : v;
	}
	/** Invoices open at the end of the period, for the teams shown. */
	function outstandingVisible() { return OUT.filter(function (r) { return !S.off[r.team] && r.value > 0; }); }
	function renderOutstanding(buckets) {
		var open = outstandingVisible(), all = OUT.filter(function (r) { return !S.off[r.team]; });
		var total = 0, fresh = 0, weeks = bucketsFor('week'); // the trend is always week by week, whatever Group by says
		open.forEach(function (r) { total += r.value; if (r.date >= D.period.from) fresh += r.value; });
		el('ov-sub-ar').innerHTML = '<strong>' + pkrM(total) + '</strong> ' + esc(whenText('ar')) + ' · ' + plural(open.length, 'open invoice') + ' · <strong>' + pkrM(fresh) + '</strong> from invoices posted in this period, <strong>' + pkrM(total - fresh) + '</strong> from earlier ones · GST included';

		var vals = weeks.map(function (b) { return all.reduce(function (s, r) { return s + balanceAt(r, b.to); }, 0); }), st = statsOf(vals);
		lineChart('ov-c-ar', vals, AR.color, AR.label, st, weeks);
		foldSum('ov-ar-trend', '<strong>Now ' + pkrM(total) + '</strong> · mean ' + pkrM(st.mean) + ' · median ' + pkrM(st.median) + ' · std dev ' + pkrM(st.sd));

		renderBrandSplit('ar', open);
		renderCustomers('ar', customerGroups('ar', open), AR.color);
		renderDocs(AR, open);

		var tg = groupRows(open, function (r) { return r.team; }, function (r) { return r.value; });
		foldSum('ov-ar-team', tg.length ? '<strong>' + esc(teamShort(tg[0].name)) + '</strong> holds ' + pkrM(tg[0].v) + ' (' + pct(tg[0].v / total) + ')' : 'Nothing outstanding');
		var sums = {};
		shownTeams().forEach(function (t) { sums[t] = buckets.map(function () { return 0; }); });
		all.forEach(function (r) { if (sums[r.team]) buckets.forEach(function (b, i) { sums[r.team][i] += balanceAt(r, b.to); }); });
		teamStack('ov-ar-team-c', buckets, sums, function (b, team) {
			var list = all.filter(function (r) { return r.team === team; }).map(function (r) { return Object.assign({}, r, { value: balanceAt(r, b.to) }); })
				.filter(function (r) { return r.value > 0; }).sort(function (x, y) { return y.value - x.value; });
			docDrawer(AR, list, 'Outstanding invoices · ' + team, 'Balance on ' + dmy(b.to));
		});
		return { n: open.length, v: total, fresh: fresh };
	}

	/** Enquiry counts for the section headers, by the same rule as the enquiry charts (still unanswered today). */
	function renderEnquirySums(rows) {
		var t = D.salesTrends || {}, list = t.unanswered || [], names = t.teams || {}, off = t.unavailable || [];
		var from = D.period.from, asOf = D.period.asOf;
		var open = list.filter(function (row) {
			var name = names[String(row[5])];
			return !(name && S.off[name]) && row[8] !== 1 && row[2] <= asOf && !(row[3] !== null && row[3] <= asOf);
		});
		var fresh = open.filter(function (row) { return row[2] >= from && row[7] === 'received'; });
		var received = rows.filter(function (r) { return r.metric === 'enq'; }).length;
		foldSum('ov-q-enq', '<strong>' + num(received) + '</strong> received' + (off.indexOf('new') < 0 ? ' · <strong>' + num(fresh.length) + '</strong> new not yet answered' : ''));
		el('ov-enq-open').hidden = off.indexOf('open') >= 0;
		el('ov-enq-count').textContent = '(' + num(open.length) + ' not yet answered, including earlier enquiries)';
	}
	/** Puts each shared sales-trend chart in its panel section (data-sr-slot lists the charts a slot takes). */
	function placeTrend(metric, card) {
		var slot = document.querySelector('[data-sr-slot~="' + metric + '"]');
		if (!slot) return false;
		slot.appendChild(card);
		return true;
	}
	function reflowWithin(node) {
		if (!window.Highcharts) return;
		setTimeout(function () {
			(Highcharts.charts || []).forEach(function (c) { if (c && c.renderTo && node.contains(c.renderTo) && c.renderTo.offsetParent) { try { c.reflow(); } catch (e) {} } });
		}, 30);
	}
	/** Shows the selected figure's panel (S.ov) and nothing else. */
function showPanel() {
	OV.concat([AR, { m: 'pd' }]).forEach(function (o) {
		var on = S.ov === o.m, tileEl = document.querySelector('.sd-tile[data-metric="' + o.m + '"]');
		el('ov-panel-' + o.m).hidden = !on;
		if (tileEl) {
			tileEl.classList.toggle('sd-tile-on', on);
			tileEl.setAttribute('aria-expanded', on ? 'true' : 'false');
			tileEl.querySelector('.sd-tile-act').textContent = on ? 'Hide details' : 'Show details';
		}
	});
	el('ov-hint').hidden = !!S.ov;
	if (!S.ov) return;
	var panel = el('ov-panel-' + S.ov);
	// One "group by" control serves whichever panel is open.
	if (el('sr-grain')) panel.querySelector('.sd-ov-tools').appendChild(el('sr-grain').parentNode);
	reflowWithin(panel);
}
	/** Drill-down results (records, enquiry cases) open in the side panel, so the page stays as it is. */
	function showTrendDetail(host, kind, title) {
		if (!window.UIKit) return false;
		host.hidden = false;
		UIKit.drawer({
			title: kind === 'enquiries' ? 'Unanswered enquiry cases' : (title || 'Records'),
			subtitle: kind === 'enquiries' ? 'Choose the measure, team and date below' : periodText(),
			content: host
		});
		return true;
	}

	/* Quotation value by team: the same quotations and values as the Quotation figure, stacked by team. */
	function grainValue() { return el('sr-grain') ? el('sr-grain').value : 'week'; }
	function bucketsFor(grain) {
		if (grain === 'month') return monthsOf().map(function (m) { return { label: m.name.replace(/ \d+$/, '') + (m.whole ? '' : '*'), from: m.from, to: m.to, range: dm(m.from) + '–' + dm(m.to) }; });
		return WEEKS.map(function (w) {
			return { label: w.label + (w.partial ? '*' : ''), from: w.start < D.period.from ? D.period.from : w.start, to: w.end > D.period.asOf ? D.period.asOf : w.end, range: w.range };
		});
	}
	/** Weekly or monthly value stacked by team; onPick(bucket, team) opens what is behind a segment. */
	function teamStack(id, buckets, sums, onPick) {
		var teams = shownTeams();
		chart(id, {
			chart: { type: 'column' }, legend: { enabled: teams.length > 1, itemStyle: { fontSize: '11.5px', fontWeight: '600' } },
			xAxis: Object.assign({ categories: buckets.map(function (b) { return b.label; }) }, XAXIS),
			yAxis: yAxis({ stackLabels: { enabled: true, formatter: function () { return this.total ? this.total.toFixed(1) : ''; }, style: { color: '#1b2a3a', fontWeight: '700', fontSize: '11px', textOutline: 'none' } } }),
			tooltip: { shared: true, useHTML: true, formatter: function () {
				var b = buckets[this.points[0].point.index], total = 0;
				this.points.forEach(function (p) { total += p.y; });
				return '<b>' + esc(b.label.replace('*', '')) + ' · ' + esc(b.range) + '</b><br>' + this.points.filter(function (p) { return p.y; }).map(function (p) { return esc(p.series.name) + ': ' + pkrM(p.y * 1e6); }).join('<br>') + '<br>Total: ' + pkrM(total * 1e6);
			} },
			plotOptions: { column: { stacking: 'normal', borderWidth: 0, borderRadius: 2, maxPointWidth: 46, cursor: 'pointer', point: { events: { click: function () { onPick(buckets[this.index], this.series.options.team); } } } } },
			series: teams.map(function (t) { return { name: teamShort(t), team: t, color: TEAM_COLOR[t], data: sums[t].map(function (v) { return Math.round(v / 1e4) / 100; }) }; })
		});
	}
	function renderQuoteTeams(rows) {
		var grain = grainValue();
		var buckets = bucketsFor(grain), teams = shownTeams(), sums = {};
		teams.forEach(function (t) { sums[t] = buckets.map(function () { return 0; }); });
		var quotes = rows.filter(function (r) { return metricOf(r) === 'q' && valueOf(r) != null && sums[r.team]; });
		quotes.forEach(function (r) {
			for (var i = 0; i < buckets.length; i++) if (r.date >= buckets[i].from && r.date <= buckets[i].to) { sums[r.team][i] += valueOf(r); break; }
		});
		var q = ovOf('q');
		teamStack('ov-q-team-c', buckets, sums, function (b, team) {
			var list = quotes.filter(function (r) { return r.team === team && r.date >= b.from && r.date <= b.to; })
				.sort(function (x, y) { return (valueOf(y) || 0) - (valueOf(x) || 0); });
			docDrawer(q, list, 'Quotations · ' + team, b.label.replace('*', '') + ' · ' + b.range);
		});
	}

	function renderOverview(rows, wm) {
		var tot = blank();
		rows.forEach(function (r) { add(tot, r); });
		var pend = pendingVisible(), pendTotal = pend.reduce(function (s, p) { return s + (p.value || 0); }, 0);
		tot.pd = { n: pend.length, v: pendTotal };
		var subs = {
			q: num(tot.q.n) + ' ' + qLabel() + (S.rev ? '' : ' · ' + num(tot.rq.n) + ' revisions not included'),
			po: plural(tot.po.n, 'purchase order') + ' received',
			dc: plural(tot.dc.n, 'delivery challan') + ' · without GST' + (excludedTotal('dc') ? ' · approved exclusions applied' : ''),
			inv: plural(tot.inv.n, 'invoice') + ' posted · without GST',
			pd: plural(pendingDcs(pend).length, 'pending DC') + ' · without GST'
		};
		var PD = { m: 'pd', label: 'Pending DC value', color: C.focus };
		var grainB = bucketsFor(grainValue());
		tot.ar = renderOutstanding(grainB);
		subs.ar = plural(tot.ar.n, 'open invoice') + ' · ' + pkrM(tot.ar.fresh) + ' posted in this period';
		el('ov-tiles').innerHTML = OV.map(function (o) { return tile(o, tot, subs[o.m]); }).join('') + tile(AR, tot, subs.ar) + tile(PD, tot, subs.pd);
		if (el('po-teams')) el('po-teams').innerHTML = teamChipsHtml();
		var tm = byTeam(rows);
		OV.forEach(function (o) {
			var vals = bucketSeries(grainB, rows, o.m);
			el('ov-sub-' + o.m).innerHTML = '<strong>' + pkrM(tot[o.m].v) + '</strong> · ' + subs[o.m] + ' · ' + esc(periodText());
			lineChart('ov-c-' + o.m, vals, o.color, o.label, statsOf(vals), grainB);
			foldSum('ov-' + o.m + '-trend', trendSum(vals, grainB));
				var trendTitle = document.querySelector('[data-uk-fold="ov-' + o.m + '-trend"] .uk-fold-title');
				if (trendTitle) trendTitle.textContent = o.label + ' by ' + (grainValue() === 'month' ? 'month' : 'week');
			renderDocs(o, rows);
			renderBrandSplit(o.m, rows);
			renderCustomers(o.m, customerGroups(o.m, rows), o.color);
			var l = leaderOf(tm, o.m);
			foldSum('ov-' + o.m + '-team', l && shownTeams().length > 1 ? '<strong>' + esc(teamShort(l.team)) + '</strong> leads with ' + pkrM(l.v) + (tot[o.m].v ? ' (' + pct(l.v / tot[o.m].v) + ')' : '') : '');
		});
		renderQuoteTeams(rows);
		renderEnquirySums(rows);
		renderPending();

		var leads = {};
		[['q', 'quotation'], ['po', 'PO'], ['dc', 'DC'], ['inv', 'invoiced']].forEach(function (x) {
			var l = leaderOf(tm, x[0]); if (l) (leads[l.team] = leads[l.team] || []).push(x[1]);
		});
		var parts = Object.keys(leads).map(function (t) { return '<strong>' + esc(teamShort(t)) + '</strong> leads ' + list(leads[t]) + ' value'; });
		el('ov-note').innerHTML = shownTeams().length > 1 && parts.length ? 'Over the period, ' + list(parts) + '.' : '';
		showPanel();
	}

	function renderWeekly(rows, wm) {
		var f = focus(), p = prev();
		var cols = [['enq', 'n', 'Enq.'], ['q', 'n', S.rev ? 'Quotes + rev.' : 'Quotes'], ['q', 'v', 'Quote M']];
		if (!S.rev) cols.push(['rq', 'n', 'Revised'], ['rq', 'v', 'Revised M']);
		cols.push(['po', 'n', 'POs'], ['po', 'v', 'PO M'], ['dc', 'n', 'DCs'], ['dc', 'v', 'DC M'], ['inv', 'n', 'Invoices'], ['inv', 'v', 'Invoiced M'], ['fu', 'n', 'Follow-ups']);
		var tot = blank();
		var body = WEEKS.map(function (w) {
			var b = wm[w.start];
			['enq', 'q', 'rq', 'po', 'dc', 'inv', 'fu'].forEach(function (m) { tot[m].n += b[m].n; tot[m].v += b[m].v; });
			return '<tr' + (w === f ? ' class="sd-focus-row"' : '') + '><td>' + esc(w.label) + ' <span style="color:var(--sd-muted);font-weight:500">' + esc(w.range) + '</span>' + (w.partial ? ' <span class="sd-flag" title="Partial week">*</span>' : '') + '</td>' +
				cols.map(function (c) {
					if (c[0] === 'fu' && !fuKnown(w.start)) return '<td title="Follow-ups were not recorded in the ERP yet">—</td>';
					var v = b[c[0]][c[1]];
					return '<td>' + (c[1] === 'v' ? m2(v) : num(v)) + (c[0] === 'fu' && fuPartial(w.start) ? ' <span class="sd-flag" title="Recording started mid-week">*</span>' : '') + '</td>';
				}).join('') + '</tr>';
		}).join('');
		el('wk-table').innerHTML = '<thead><tr><th>Week</th>' + cols.map(function (c) { return '<th>' + esc(c[2]) + '</th>'; }).join('') + '</tr></thead><tbody>' + body + '</tbody>' +
			'<tfoot><tr><td>Total</td>' + cols.map(function (c) { return '<td>' + (c[1] === 'v' ? m2(tot[c[0]].v) : num(tot[c[0]].n)) + '</td>'; }).join('') + '</tr></tfoot>';

		var fw = wm[f.start], pw = p ? wm[p.start] : null;
		var ch = function (m) { return pw ? change(fw[m].v, pw[m].v) : null; };
		var card = function (m, label, color) {
			var c = ch(m);
			return kpi(f.label + ' ' + label + ' change', '<span class="' + (c == null ? '' : c >= 0 ? 'sd-up' : 'sd-down') + '">' + pct(c, true) + '</span>', p ? 'Versus ' + esc(p.label) + ' value (' + pkrM(pw[m].v) + ' → ' + pkrM(fw[m].v) + ')' : 'No earlier week in range', color);
		};
		el('wk-changes').innerHTML = card('q', 'quote', C.q) + card('po', 'PO', C.po) + card('dc', 'DC', C.dc) + card('inv', 'invoiced', C.inv);
		var chSum = function (m, label) { var c = ch(m); return label + ' <strong class="' + (c == null ? '' : c >= 0 ? 'sd-up' : 'sd-down') + '">' + pct(c, true) + '</strong>'; };
		foldSum('wk-change', p ? esc(f.label) + ' vs ' + esc(p.label) + ': ' + [chSum('q', 'quote'), chSum('po', 'PO'), chSum('dc', 'DC'), chSum('inv', 'invoiced')].join(' · ') : '');
		foldSum('wk-score', num(WEEKS.length) + ' week' + (WEEKS.length === 1 ? '' : 's') + ' · ' + esc(WEEKS[0].label) + '–' + esc(f.label));
		var word = function (c) { return c == null ? 'could not be compared' : (c >= 0 ? 'rose ' : 'fell ') + Math.abs(Math.round(c * 100)) + '%'; };
		el('wk-note').innerHTML = p ? 'Management reading: quotation value <strong>' + word(ch('q')) + '</strong>, PO value <strong>' + word(ch('po')) + '</strong>, DC value <strong>' + word(ch('dc')) + '</strong> and invoiced value <strong>' + word(ch('inv')) + '</strong> versus ' + esc(p.label) + '. ' +
			esc(weekName(f)) + ' had ' + num(fw.enq.n) + ' enquiries and ' + num(fw.q.n) + ' ' + qLabel() + (fw.q.n ? ', an average of ' + pkrM(fw.q.v / fw.q.n) + ' per quotation' : '') + '.' : 'Only one week is shown, so there is nothing to compare with.';

		var stats = {};
		['q', 'po', 'dc', 'inv'].forEach(function (m) {
			var vals = series(wm, m);
			stats[m] = statsOf(vals); stats[m].z = zOf(fw[m].v, vals);
			var colors = WEEKS.map(function (w) { return w === f ? darker(MEASURES[m].color) : MEASURES[m].color; });
			barChart('wk-c-' + m, weekCats(), vals, colors, MEASURES[m].label, { stats: stats[m], tip: weekTip(MEASURES[m].label + ' value') });
			el('wk-s-' + m).innerHTML = '<strong style="color:var(--sd-ink)">Mean ' + pkrM(stats[m].mean) + '</strong> · Median ' + pkrM(stats[m].median) + ' · Std dev ' + pkrM(stats[m].sd);
		});
		var rel = function (m, label) {
			var z = stats[m].z;
			if (z == null) return label + ' has no spread to compare';
			if (Math.abs(z) < 0.25) return label + ' is near the ' + WEEKS.length + '-week mean';
			return label + ' is ' + (z > 0 ? 'above' : 'below') + ' the ' + WEEKS.length + '-week mean' + (Math.abs(z) > 2 ? ' (extraordinary, z ' + zText(z) + ')' : '');
		};
		foldSum('wk-trend', 'Mean, median and one std dev marked on each chart');
		el('wk-trend-note').innerHTML = esc(f.label) + ' ' + rel('q', 'quotation value') + ', ' + rel('po', 'PO value') + ', ' + rel('dc', 'DC value') + ' and ' + rel('inv', 'invoiced value') + '.';

		['q', 'po', 'dc', 'inv'].forEach(function (m) {
			var run = 0, cum = series(wm, m).map(function (v) { run += v; return run; });
			el('cu-f-' + m).textContent = 'Closing: ' + pkrM(run);
			chart('cu-c-' + m, {
				chart: { type: 'line' }, xAxis: Object.assign({ categories: weekCats() }, XAXIS), yAxis: yAxis(),
				tooltip: { useHTML: true, formatter: weekTip('Cumulative ' + MEASURES[m].label.toLowerCase()) },
				plotOptions: { series: { color: MEASURES[m].color, lineWidth: 3, marker: { radius: 5, symbol: 'circle' }, dataLabels: { enabled: true, formatter: function () { return this.y >= 100 ? Math.round(this.y) : this.y.toFixed(1); }, style: { color: MEASURES[m].color, fontWeight: '700', fontSize: '11px', textOutline: '2px #fff' } } } },
				series: [{ data: cum.map(function (v) { return Math.round(v / 1e4) / 100; }) }]
			});
		});
	}

	function teamTable(tm, withFu, fuOk) {
		var cols = [['enq', 'n', 'Enquiries'], ['q', 'n', S.rev ? 'Quotes + rev.' : 'Quotes'], ['q', 'v', 'Quote M'], ['po', 'n', 'POs'], ['po', 'v', 'PO M'], ['dc', 'n', 'DCs'], ['dc', 'v', 'DC M'], ['inv', 'n', 'Invoices'], ['inv', 'v', 'Invoiced M']];
		if (withFu) cols.push(['fu', 'n', 'Follow-ups']);
		var tot = blank();
		var teams = shownTeams();
		var body = teams.map(function (t) {
			var b = tm[t];
			Object.keys(tot).forEach(function (m) { tot[m].n += b[m].n; tot[m].v += b[m].v; });
			return '<tr><td><span class="sd-swatch" style="background:' + TEAM_COLOR[t] + '"></span>' + esc(t) + '</td>' + cols.map(function (c) {
				if (c[0] === 'fu' && !fuOk) return '<td>—</td>';
				return '<td>' + (c[1] === 'v' ? m3(b[c[0]].v) : num(b[c[0]].n)) + '</td>';
			}).join('') + '</tr>';
		}).join('');
		return '<thead><tr><th>Team</th>' + cols.map(function (c) { return '<th>' + esc(c[2]) + '</th>'; }).join('') + '</tr></thead><tbody>' + body + '</tbody>' +
			(teams.length > 1 ? '<tfoot><tr><td>Total</td>' + cols.map(function (c) { return '<td>' + (c[0] === 'fu' && !fuOk ? '—' : c[1] === 'v' ? m3(tot[c[0]].v) : num(tot[c[0]].n)) + '</td>'; }).join('') + '</tr></tfoot>' : '');
	}

	function renderTeams(rows, wm) {
		var f = focus(), teams = shownTeams();
		var first = WEEKS[0];
		el('tm-title-all').textContent = WEEKS.length + '-week performance by team · ' + first.label + '–' + f.label;
		var tm = byTeam(rows);
		el('tm-table').innerHTML = teamTable(tm, true, WEEKS.some(function (w) { return fuKnown(w.start); }));
		var cats = teams.map(teamShort), colors = teams.map(function (t) { return TEAM_COLOR[t]; });
		el('tm-share-pills').innerHTML = sharePills();
		var sm = S.share, allScope = first.label + '–' + f.label + ' · ' + periodText(), focusScope = weekName(f) + ' · ' + f.range + ' ' + f.start.substr(0, 4);
		el('tm-d-all-h').textContent = 'Team share of ' + shareLabel(sm);
		el('tm-d-all-sub').textContent = '100% = ' + shareLabel(sm) + ' of the teams shown, ' + allScope;
		shareDonut('tm-d-all', rows, sm, 'team', allScope);
		el('tm-d-focus-h').textContent = weekName(f) + ' team share of ' + shareLabel(sm);
		el('tm-d-focus-sub').textContent = '100% = ' + shareLabel(sm) + ' of the teams shown, ' + focusScope;
		shareDonut('tm-d-focus', rows.filter(function (r) { return r.wk === f.start; }), sm, 'team', focusScope);
		['q', 'po', 'dc', 'inv'].forEach(function (m) { barChart('tm-c-' + m, cats, teams.map(function (t) { return tm[t][m].v; }), colors, MEASURES[m].label + ' value'); });
		var lq = leaderOf(tm, 'q'), lpo = leaderOf(tm, 'po'), ldc = leaderOf(tm, 'dc'), linv = leaderOf(tm, 'inv');
		foldSum('tm-value', teams.length > 1 && lq ? '<strong>' + esc(teamShort(lq.team)) + '</strong> leads quotation value' : '');
		foldSum('tm-share', esc(shareTitle(sm)));
		el('tm-note').innerHTML = teams.length < 2 ? 'Only one team is selected.' :
			'Across ' + esc(first.label) + '–' + esc(f.label) + ', ' + (lq ? '<strong>' + esc(teamShort(lq.team)) + '</strong> leads quotation value' : 'no team has quotation value') +
			(lpo ? ', <strong>' + esc(teamShort(lpo.team)) + '</strong> leads PO value' : '') + (ldc ? ', <strong>' + esc(teamShort(ldc.team)) + '</strong> leads DC value' : '') + (linv ? ' and <strong>' + esc(teamShort(linv.team)) + '</strong> leads invoiced value' : '') + '.';

		el('tm-title-focus').textContent = weekName(f) + ' team performance · ' + f.range;
		var fRows = rows.filter(function (r) { return r.wk === f.start; });
		var ft = byTeam(fRows), fTot = blank();
		fRows.forEach(function (r) { add(fTot, r); });
		el('tf-table').innerHTML = teamTable(ft, true, fuKnown(f.start));
		var leaderCard = function (m, label, color) {
			var l = leaderOf(ft, m);
			return kpi(label + ' leader', l ? esc(teamShort(l.team)) + ': ' + pkrM(l.v) : '—', l && fTot[m].v ? Math.round(l.v / fTot[m].v * 100) + '% of ' + esc(f.label) + ' ' + LOWER[m] + ' value' : 'No value this week', color);
		};
		foldSum('tm-focus', esc(f.range) + ' · ' + pkrM(fTot.q.v) + ' quoted');
		el('tf-leaders').innerHTML = leaderCard('q', 'Quote', C.q) + leaderCard('po', 'PO', C.po) + leaderCard('dc', 'DC', C.dc) + leaderCard('inv', 'Invoiced', C.inv);
		var notes = [];
		if (fuKnown(f.start)) {
			var lf = leaderOf(ft, 'fu');
			if (lf && fTot.fu.n) notes.push('<strong>' + esc(teamShort(lf.team)) + '</strong> recorded ' + plural(lf.v, 'follow-up') + ', ' + Math.round(lf.v / fTot.fu.n * 100) + '% of ' + esc(f.label) + ' follow-up activity.');
		}
		var un = ft.Unassigned;
		if (un && teams.length > 1 && fTot.q.v + fTot.po.v + fTot.dc.v > 0) {
			var big = ['q', 'po', 'dc'].filter(function (m) { return fTot[m].v && un[m].v / fTot[m].v >= 0.3; });
			if (big.length) notes.push('Salespeople outside any team account for ' + list(big.map(function (m) { return Math.round(un[m].v / fTot[m].v * 100) + '% of ' + LOWER[m] + ' value'; })) + ' (see Data checks).');
		}
		var qs = teams.map(function (t) { return { t: t, v: ft[t].q.v }; }).sort(function (a, b) { return b.v - a.v; });
		if (qs.length > 1 && qs[1].v > 0) notes.push('<strong>' + esc(teamShort(qs[1].t)) + '</strong> is second in quoted value at ' + pkrM(qs[1].v) + '.');
		var quiet = teams.filter(function (t) { return !ft[t].q.n && !ft[t].po.n && !ft[t].dc.n; });
		if (quiet.length) notes.push(list(quiet.map(teamShort)) + ' had no quotations, POs or DCs this week.');
		el('tf-note').innerHTML = notes.join(' ') || 'No team activity this week.';

		if (!S.team || teams.indexOf(S.team) < 0) S.team = teams[0] || null;
		el('tt-pills').innerHTML = teams.map(function (t) { return '<button type="button" class="sd-pill" data-team="' + esc(t) + '" aria-pressed="' + (t === S.team) + '"><span class="sd-swatch" style="background:' + TEAM_COLOR[t] + '"></span>' + esc(t) + '</button>'; }).join('');
		if (!S.team) return;
		foldSum('tm-trend', '<span class="sd-swatch" style="background:' + TEAM_COLOR[S.team] + '"></span>' + esc(S.team));
		var trows = rows.filter(function (r) { return r.team === S.team; });
		var twm = byWeek(trows), tt = blank();
		trows.forEach(function (r) { add(tt, r); });
		var tw = twm[f.start], color = TEAM_COLOR[S.team];
		el('tt-kpis').innerHTML = kpi('Quotation value', pkrM(tt.q.v), f.label + ': ' + m3(tw.q.v), color) + kpi('PO value', pkrM(tt.po.v), f.label + ': ' + m3(tw.po.v), color) +
			kpi('DC value', pkrM(tt.dc.v), f.label + ': ' + m3(tw.dc.v), color) + kpi('Invoiced value', pkrM(tt.inv.v), f.label + ': ' + m3(tw.inv.v), color) +
			kpi('Follow-ups', WEEKS.some(function (w) { return fuKnown(w.start); }) ? num(tt.fu.n) : '—', fuKnown(f.start) ? f.label + ': ' + num(tw.fu.n) : 'Not recorded in these weeks', color);
		['q', 'po', 'dc', 'inv'].forEach(function (m) { barChart('tt-c-' + m, weekCats(), series(twm, m), color, MEASURES[m].label + ' value', { stats: statsOf(series(twm, m)), tip: weekTip(teamShort(S.team) + ' ' + MEASURES[m].label.toLowerCase()) }); });
		var lead = [];
		[['q', 'quoted value'], ['po', 'PO value'], ['dc', 'DC value'], ['inv', 'invoiced value']].forEach(function (x) { var l = leaderOf(ft, x[0]); if (l && l.team === S.team) lead.push(x[1]); });
		el('tt-note').innerHTML = esc(weekName(f)) + ': ' + num(tw.q.n) + ' ' + qLabel() + ', ' + num(tw.po.n) + ' POs, ' + num(tw.dc.n) + ' DC records and ' + num(tw.inv.n) + ' invoices.' + (lead.length && teams.length > 1 ? ' Leads ' + esc(f.label) + ' ' + list(lead) + '.' : '');
	}

	function heat(tableId, grid, fmt, color) {
		var max = 0;
		grid.forEach(function (row) { row.forEach(function (c) { if (c != null && c > max) max = c; }); });
		var html = '<thead><tr><th></th>' + WEEKS.map(function (w) { return '<th>' + esc(w.label) + '</th>'; }).join('') + '</tr></thead><tbody>';
		grid.forEach(function (row, i) {
			html += '<tr><th class="sd-rowhead">' + DAYS[i] + '</th>' + row.map(function (c, j) {
				var w = WEEKS[j];
				if (c == null) return '<td class="sd-na" title="' + esc(w.label) + ' ' + DAYS[i] + ': no data yet">–</td>';
				var a = max ? 0.08 + 0.8 * (c / max) : 0.08;
				return '<td style="background:' + alpha(color, a.toFixed(2)) + ';' + (a > 0.6 ? 'color:#fff' : '') + '" title="' + esc(w.label + ' ' + DAYS[i] + ' ' + dm(addDays(w.start, i))) + '">' + fmt(c) + '</td>';
			}).join('') + '</tr>';
		});
		el(tableId).innerHTML = html + '</tbody>';
	}
	function renderWeekdays(rows) {
		var opts = [['q', 'Quotations'], ['po', 'Purchase orders'], ['dc', 'Delivery challans'], ['inv', 'Invoices'], ['enq', 'Enquiries']];
		el('wd-pills').innerHTML = opts.map(function (o) { return '<button type="button" class="sd-pill" data-wd="' + o[0] + '" aria-pressed="' + (S.wdMetric === o[0]) + '">' + o[1] + '</button>'; }).join('');
		var m = S.wdMetric, M = MEASURES[m], asOf = D.period.asOf;
		var cnt = [], val = [];
		for (var i = 0; i < 6; i++) { cnt.push(WEEKS.map(function () { return 0; })); val.push(WEEKS.map(function () { return 0; })); }
		var wIx = {};
		WEEKS.forEach(function (w, j) { wIx[w.start] = j; });
		rows.forEach(function (r) {
			if (metricOf(r) !== m || r.wd > 6 || wIx[r.wk] == null) return;
			cnt[r.wd - 1][wIx[r.wk]]++;
			var v = valueOf(r); if (v != null) val[r.wd - 1][wIx[r.wk]] += v;
		});
		WEEKS.forEach(function (w, j) { for (var i = 0; i < 6; i++) {
			var day = addDays(w.start, i);
			if (day < D.period.from || day > asOf) { cnt[i][j] = null; val[i][j] = null; }
		} });
		el('wd-h-count').textContent = (m === 'enq' ? 'Enquiry' : m === 'inv' ? 'Invoice' : M.label.replace(/s$/, '').replace(/^Purchase order$/, 'PO').replace(/^Delivery challan$/, 'DC')) + ' count';
		heat('wd-count', cnt, function (c) { return num(c); }, M.color);
		if (M.value) {
			el('wd-h-value').textContent = M.label + ' value · PKR M';
			heat('wd-value', val, function (c) { return m === 'q' ? (c / 1e6).toFixed(2) : (c / 1e6).toFixed(3); }, M.color);
		} else {
			el('wd-h-value').textContent = 'Value';
			el('wd-value').innerHTML = '<tbody><tr><td class="sd-empty" style="background:none">Enquiries are counted, not valued.</td></tr></tbody>';
		}
		var f = focus(), fj = WEEKS.length - 1;
		var src = M.value ? val : cnt;
		var best = -1, bi = -1, second = -1, si = -1;
		for (var i = 0; i < 6; i++) { var v = src[i][fj]; if (v == null) continue; if (v > best) { second = best; si = bi; best = v; bi = i; } else if (v > second) { second = v; si = i; } }
		var fmtv = function (v) { return M.value ? pkrM(v, 3) : num(v); };
		if (bi < 0 || best <= 0) { el('wd-note').innerHTML = 'No ' + esc(M.label.toLowerCase()) + ' in ' + esc(weekName(f)) + '.'; }
		else {
			var dayRows = rows.filter(function (r) { return r.wk === f.start && r.wd === bi + 1 && metricOf(r) === m; });
			var bt = {};
			dayRows.forEach(function (r) { bt[r.team] = (bt[r.team] || 0) + (M.value ? (valueOf(r) || 0) : 1); });
			var topT = Object.keys(bt).sort(function (a, b) { return bt[b] - bt[a]; });
			var lead = topT.length ? (bt[topT[0]] / best > 0.6 ? ', mainly from ' + esc(teamShort(topT[0])) : ', led by ' + list(topT.slice(0, 2).map(teamShort))) : '';
			el('wd-note').innerHTML = esc(weekName(f)) + ' ' + esc(M.label.toLowerCase()) + ' ' + (M.value ? 'value ' : '') + 'peaks on <strong>' + ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'][bi] + '</strong> at ' + fmtv(best) + lead + '.' +
				(si >= 0 && second > 0 ? ' ' + ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'][si] + ' follows at ' + fmtv(second) + '.' : '') + ' Sunday documents count in their week but are not shown here.';
		}

		// Weekday baseline: quotation, PO, DC and invoiced value per weekday, focus week vs median and z.
		el('wd-base-title').textContent = 'Weekday baseline versus ' + weekName(f);
		var base = { q: [], po: [], dc: [], inv: [] };
		['q', 'po', 'dc', 'inv'].forEach(function (mm) { for (var i = 0; i < 6; i++) base[mm].push(WEEKS.map(function () { return 0; })); });
		rows.forEach(function (r) {
			var mm = metricOf(r); if (!base[mm] || r.wd > 6 || wIx[r.wk] == null) return;
			var v = valueOf(r); if (v != null) base[mm][r.wd - 1][wIx[r.wk]] += v;
		});
		var html = '<thead><tr><th>Weekday</th>' + ['Quote', 'PO', 'DC', 'Invoiced'].map(function (h) { return '<th>' + h + ': ' + esc(f.label) + ' / median / z</th>'; }).join('') + '</tr></thead><tbody>';
		for (var d = 0; d < 6; d++) {
			html += '<tr><td>' + DAYS[d] + '</td>' + ['q', 'po', 'dc', 'inv'].map(function (mm) {
				var all = base[mm][d].filter(function (x, j) { var day = addDays(WEEKS[j].start, d); return day >= D.period.from && day <= asOf; });
				if (addDays(f.start, d) > asOf) return '<td>not reached yet</td>';
				var x = base[mm][d][fj], z = zOf(x, all);
				return '<td' + (z != null && Math.abs(z) > 2 ? ' style="color:var(--sd-warn);font-weight:700"' : '') + '>' + m2(x) + ' / ' + m2(median(all)) + ' / ' + zText(z) + '</td>';
			}).join('') + '</tr>';
		}
		el('wd-base').innerHTML = html + '</tbody>';
	}

	function renderStats(rows, wm) {
		var f = focus();
		el('st-title').textContent = 'Weekly distribution and ' + weekName(f) + ' position · ' + WEEKS.length + ' weeks';
		var defs = [['Enquiries', 'enq', 'n', 1], [S.rev ? 'Quotations incl. revisions' : 'Quotation count', 'q', 'n', 1], ['Quotation value (PKR M)', 'q', 'v', 2], ['PO count', 'po', 'n', 1], ['PO value (PKR M)', 'po', 'v', 2], ['DC count', 'dc', 'n', 1], ['DC value (PKR M)', 'dc', 'v', 2], ['Invoices posted', 'inv', 'n', 1], ['Invoiced value (PKR M)', 'inv', 'v', 2], ['Follow-ups', 'fu', 'n', 1]];
		if (!S.rev) defs.splice(3, 0, ['Revised quotations', 'rq', 'n', 1]);
		var flagged = [];
		var body = defs.map(function (d) {
			var weeks = WEEKS.filter(function (w) { return d[1] !== 'fu' || fuKnown(w.start); });
			if (d[1] === 'fu' && weeks.indexOf(f) < 0) return '<tr><td>' + d[0] + '</td><td colspan="6" class="sd-left" style="color:var(--sd-muted)">Not recorded in the ERP during these weeks</td></tr>';
			var div = d[2] === 'v' ? 1e6 : 1;
			var vals = weeks.map(function (w) { return wm[w.start][d[1]][d[2]] / div; });
			var x = wm[f.start][d[1]][d[2]] / div, z = zOf(x, vals), pos = position(z);
			if (z != null && Math.abs(z) > 2) flagged.push(d[0].replace(/ \(PKR M\)/, ''));
			var fmt = function (v) { return v == null ? '—' : v.toFixed(d[3]); };
			return '<tr><td>' + esc(d[0]) + (d[1] === 'fu' && weeks.length < WEEKS.length ? ' <span class="sd-flag" title="Only weeks with recorded follow-ups">*</span>' : '') + '</td><td>' + fmt(mean(vals)) + '</td><td>' + fmt(median(vals)) + '</td><td>' + fmt(sd(vals)) + '</td><td>' + fmt(x) + '</td><td>' + zText(z) + '</td>' +
				'<td' + (z != null && Math.abs(z) > 2 ? ' style="color:var(--sd-warn);font-weight:700"' : '') + '>' + pos + '</td></tr>';
		}).join('');
		el('st-table').innerHTML = '<thead><tr><th>Metric</th><th>Mean</th><th>Median</th><th>Std dev</th><th>' + esc(f.label) + '</th><th>Z-score</th><th>Position</th></tr></thead><tbody>' + body + '</tbody>';
		el('st-note').innerHTML = esc(weekName(f)) + ' is measured against all ' + WEEKS.length + ' weekly observations shown, using the population standard deviation. Values beyond ±2 standard deviations are extraordinary' +
			(flagged.length ? '; this week that applies to <strong>' + esc(list(flagged)) + '</strong>.' : '; none are this week.');
	}

	function monthsOf() {
		var out = [], from = D.period.from, asOf = D.period.asOf;
		var d = parse(from); d.setDate(1);
		while (iso(d) <= asOf) {
			var y = d.getFullYear(), mo = d.getMonth();
			var start = iso(d), end = iso(new Date(y, mo + 1, 0));
			var a = start < from ? from : start, b = end > asOf ? asOf : end;
			var whole = a === start && b === end;
			out.push({ key: start.substr(0, 7), label: MONTHS[mo] + (whole ? '' : '*'), name: MONTHS[mo] + ' ' + y, from: a, to: b, whole: whole, days: reportingDays(a, b) });
			d = new Date(y, mo + 1, 1);
		}
		return out;
	}
	function renderMonthly(rows) {
		var months = monthsOf(), bm = {};
		months.forEach(function (m) { bm[m.key] = blank(); });
		rows.forEach(function (r) { if (bm[r.date.substr(0, 7)]) add(bm[r.date.substr(0, 7)], r); });
		var last = months[months.length - 1];
		el('mo-kpis').innerHTML = months.slice(-3).map(function (m, i, arr) {
			return kpi((m.whole ? 'Final · ' : 'Captured · ') + m.name, dm(m.from) + '–' + dm(m.to), num(m.days) + ' reporting day' + (m.days === 1 ? '' : 's'), [C.q, C.po, C.focus][(3 - arr.length + i) % 3]);
		}).join('') + kpi(last.name + ' quote value', pkrM(bm[last.key].q.v), last.days ? pkrM(bm[last.key].q.v / last.days) + ' per reporting day' : '', C.dc);
		var cats = months.map(function (m) { return m.label; });
		['q', 'po', 'dc', 'inv'].forEach(function (k) {
			var colors = months.map(function (m) { return m.whole ? MEASURES[k].color : alpha(MEASURES[k].color, 0.55); });
			barChart('mo-c-' + k, cats, months.map(function (m) { return bm[m.key][k].v; }), colors, MEASURES[k].label + ' value');
			el('mo-r-' + k).innerHTML = '<strong style="color:var(--sd-ink)">Per reporting day</strong><br>' + months.map(function (m) { return esc(m.label) + ': ' + (m.days ? pkrM(bm[m.key][k].v / m.days) : '—'); }).join(' · ');
		});
		var part = months.filter(function (m) { return !m.whole; });
		el('mo-note').innerHTML = (part.length ? 'Months marked * cover part of the month (' + part.map(function (m) { return esc(m.name) + ': ' + dm(m.from) + '–' + dm(m.to); }).join('; ') + '). Use the per-reporting-day rate for comparisons. ' : '') +
			'Reporting days are Monday to Saturday' + (Object.keys(D.calendar || {}).length ? ', adjusted by the approved reporting calendar' : '') + '.';
		if (!S.month || !bm[S.month]) S.month = (months.filter(function (m) { return m.whole; }).pop() || last).key;
		el('mo-pills').innerHTML = months.map(function (m) { return '<button type="button" class="sd-pill" data-month="' + m.key + '" aria-pressed="' + (m.key === S.month) + '">' + esc(m.name) + (m.whole ? '' : '*') + '</button>'; }).join('');
		var mm = months.filter(function (m) { return m.key === S.month; })[0];
		var mt = byTeam(rows.filter(function (r) { return r.date.substr(0, 7) === S.month; }));
		el('mo-table').innerHTML = teamTable(mt, true, !D.followupStart || mm.to >= D.followupStart);
	}

	function renderPeople(rows) {
		var f = focus();
		el('pp-pills').innerHTML = [['all', 'All ' + WEEKS.length + ' weeks'], ['focus', weekName(f)]].map(function (o) { return '<button type="button" class="sd-pill" data-pp="' + o[0] + '" aria-pressed="' + (S.ppScope === o[0]) + '">' + esc(o[1]) + '</button>'; }).join('');
		var src = S.ppScope === 'focus' ? rows.filter(function (r) { return r.wk === f.start; }) : rows;
		var ppScopeText = S.ppScope === 'focus' ? weekName(f) + ' · ' + f.range + ' ' + f.start.substr(0, 4) : WEEKS[0].label + '–' + f.label + ' · ' + periodText();
		el('pp-share-pills').innerHTML = sharePills();
		el('pp-d-h').textContent = 'Salesperson share of ' + shareLabel(S.share);
		foldSum('pp-share', esc(shareTitle(S.share)) + ' · ' + esc(S.ppScope === 'focus' ? weekName(f) : 'all weeks'));
		el('pp-d-sub').textContent = '100% = ' + shareLabel(S.share) + ' of the teams shown, ' + ppScopeText + '. Smaller shares are grouped as Other.';
		shareDonut('pp-d', src, S.share, 'person', ppScopeText);
		var m = {};
		src.forEach(function (r) { var k = r.person; if (!m[k]) m[k] = { name: k, team: r.team, b: blank() }; add(m[k].b, r); });
		var people = Object.keys(m).map(function (k) { return m[k]; }).sort(function (a, b) { return b.b.q.v - a.b.q.v || a.name.localeCompare(b.name); });
		if (!people.length) { el('pp-table').innerHTML = '<tbody><tr><td class="sd-empty">No documents for the teams selected.</td></tr></tbody>'; return; }
		var tot = blank();
		var cols = [['enq', 'n', 'Enq.'], ['q', 'n', S.rev ? 'Quotes + rev.' : 'Quotes'], ['q', 'v', 'Quote M'], ['po', 'n', 'POs'], ['po', 'v', 'PO M'], ['dc', 'n', 'DCs'], ['dc', 'v', 'DC M'], ['inv', 'n', 'Invoices'], ['inv', 'v', 'Invoiced M'], ['fu', 'n', 'Follow-ups']];
		el('pp-table').innerHTML = '<thead><tr><th>Salesperson</th><th class="sd-left">Team</th>' + cols.map(function (c) { return '<th>' + c[2] + '</th>'; }).join('') + '<th>Avg quote M</th></tr></thead><tbody>' +
			people.map(function (p) {
				Object.keys(tot).forEach(function (k) { tot[k].n += p.b[k].n; tot[k].v += p.b[k].v; });
				return '<tr><td>' + esc(p.name) + '</td><td class="sd-left"><span class="sd-swatch" style="background:' + TEAM_COLOR[p.team] + '"></span>' + esc(teamShort(p.team)) + '</td>' +
					cols.map(function (c) { return '<td>' + (c[1] === 'v' ? m3(p.b[c[0]].v) : num(p.b[c[0]].n)) + '</td>'; }).join('') + '<td>' + (p.b.q.n ? m3(p.b.q.v / p.b.q.n) : '—') + '</td></tr>';
			}).join('') + '</tbody><tfoot><tr><td>Total</td><td></td>' + cols.map(function (c) { return '<td>' + (c[1] === 'v' ? m3(tot[c[0]].v) : num(tot[c[0]].n)) + '</td>'; }).join('') + '<td>' + (tot.q.n ? m3(tot.q.v / tot.q.n) : '—') + '</td></tr></tfoot>';
	}

	function excludedTotal(m) { return (D.adjustments || []).filter(function (a) { return a.m === m && DOCS[m + '|' + a.k]; }).reduce(function (s, a) { return s + (a.v || 0); }, 0); }
	var DOCS = {};

	function renderChecks(rows) {
		var items = [], f = focus();
		var quotes = rows.filter(function (r) { return r.metric === 'q' || r.metric === 'rq'; });
		var noNet = quotes.filter(function (r) { return r.value == null && r.raw != null; });
		var noNetV = noNet.reduce(function (s, r) { return s + r.raw; }, 0);
		items.push(noNet.length
			? ['warn', num(noNet.length) + ' quotations (' + pkrM(noNetV) + ' line value) have no GST setting or are in a foreign currency, so their value without GST is not known.',
				S.basis === 'net' ? 'They are left out of quotation value with the current filter.' : S.basis === 'mixed' ? 'They are counted at line value with the current filter.' : 'Every quotation is shown as entered with the current filter.']
			: ['ok', 'Every quotation has a known value without GST.']);
		var noVal = rows.filter(function (r) { return (r.metric === 'q' || r.metric === 'rq' || r.metric === 'dc') && r.raw == null; });
		if (noVal.length) items.push(['warn', num(noVal.length) + ' quotations or DCs have no priced first-option lines, so they add to counts but not to value.', noVal.slice(0, 8).map(function (r) { return (r.metric === 'dc' ? 'DC ' : 'Quotation ') + esc(r.doc) + ' (' + esc(teamShort(r.team)) + ', ' + dm(r.date) + ')'; }).join(', ') + (noVal.length > 8 ? '…' : '')]);
		var adj = (D.adjustments || []).filter(function (a) { return DOCS[a.m + '|' + a.k] && !S.off[DOCS[a.m + '|' + a.k].team]; });
		items.push(adj.length
			? ['info', num(adj.length) + ' approved value exclusion' + (adj.length === 1 ? '' : 's') + ' applied (' + pkrM(adj.reduce(function (s, a) { return s + (a.v || 0); }, 0), 3) + '); the documents still count.', adj.map(function (a) { var r = DOCS[a.m + '|' + a.k]; return (a.m === 'dc' ? 'DC ' : 'Quotation ') + esc(a.k) + ' ' + esc(teamShort(r.team)) + ' ' + dm(r.date) + ': ' + pkrM(a.v, 3) + ' — ' + esc(a.reason); }).join('<br>')]
			: ['info', 'No approved value exclusions apply to these weeks.', 'Large pass-through orders (for example a customer’s own material) are excluded only through an approved adjustment in the Commercial Performance Report.']);
		var un = rows.filter(function (r) { return r.team === 'Unassigned'; });
		if (un.length && !S.off.Unassigned) {
			var who = {};
			un.forEach(function (r) { who[r.person] = (who[r.person] || 0) + 1; });
			items.push(['warn', num(Object.keys(who).length) + ' salespeople are in no sales team (or several), so ' + num(un.length) + ' documents are under “Unassigned”.', Object.keys(who).sort(function (a, b) { return who[b] - who[a]; }).map(function (p) { return esc(p) + ' (' + who[p] + ')'; }).join(', ') + '. Fix this in Sales Team Groups.']);
		}
		if (D.followupStart && D.followupStart > D.period.from) items.push(['info', 'Follow-ups have been recorded in My Sales Activity since ' + dm(D.followupStart) + ' ' + D.followupStart.substr(0, 4) + '.', 'Earlier weeks show “—”, not zero.']);
		if (f.partial) items.push(['info', esc(f.label) + ' is a partial week.', 'Figures cover ' + esc(f.range) + '.']);
		var gaps = [];
		var d = D.period.from;
		var active = {};
		rows.forEach(function (r) { if (r.metric !== 'fu') active[r.date] = true; });
		while (d <= D.period.asOf) { if (isWorkday(d) && !active[d]) gaps.push(d); d = addDays(d, 1); }
		if (gaps.length) items.push(['info', num(gaps.length) + ' reporting day' + (gaps.length === 1 ? ' has' : 's have') + ' no enquiries, quotations, POs, DCs or invoices at all for the teams selected.', gaps.map(dm).join(', ') + '. If these were holidays, add them to the reporting calendar so per-day rates stay right.']);

		// Possible duplicates: two quotations of at least PKR 1M, within 3 days, values within 0.01%.
		var big = quotes.filter(function (r) { var v = valueOf(r); return v != null && v >= 1e6; }).sort(function (a, b) { return valueOf(a) - valueOf(b); });
		var dups = [];
		for (var i = 0; i < big.length; i++) {
			for (var j = i + 1; j < big.length; j++) {
				var a = big[i], b = big[j], va = valueOf(a), vb = valueOf(b);
				if (vb - va > va * 0.0001 + 1) break;
				if (Math.abs((parse(a.date) - parse(b.date)) / 864e5) > 3 || a.doc === b.doc) continue;
				dups.push([a, b]);
			}
		}
		dups.sort(function (x, y) { return (x[0].team === x[1].team) - (y[0].team === y[1].team) || valueOf(y[0]) - valueOf(x[0]); });
		var qd = function (r) { return esc(r.doc.replace(/#\d+$/, '')) + (r.metric === 'rq' ? ' (rev.)' : '') + '<br><span style="color:var(--sd-muted)">' + esc(teamShort(r.team)) + ' · ' + esc(r.person) + ' · ' + dm(r.date) + '</span>'; };
		el('ck-dups').innerHTML = dups.length
			? '<thead><tr><th class="sd-left">Quotation</th><th class="sd-left">Matches</th><th>Value</th><th>Difference</th><th class="sd-left">Reading</th></tr></thead><tbody>' + dups.slice(0, 40).map(function (p) {
				var same = p[0].case === p[1].case;
				return '<tr><td class="sd-left">' + qd(p[0]) + '</td><td class="sd-left">' + qd(p[1]) + '</td><td>' + num(valueOf(p[1]), 2) + '</td><td>' + num(Math.abs(valueOf(p[1]) - valueOf(p[0])), 2) + '</td><td class="sd-left">' +
					(same ? 'Same sales case: likely a re-issue; check it is not counted twice' : p[0].team !== p[1].team ? '<span class="sd-flag">Different teams</span>: review for a shared enquiry' : 'Same team, different cases: review') + '</td></tr>';
			}).join('') + '</tbody>'
			: '<tbody><tr><td class="sd-empty">No two quotations of PKR 1M or more share a value within three days.</td></tr></tbody>';
		if (dups.length) items.push(['warn', num(dups.length) + ' pair' + (dups.length === 1 ? '' : 's') + ' of quotations look alike (same value within 0.01%, within three days).', 'Listed below; quotation value is not changed.']);

		// Concentration: a single document that is at least 40% of its week's value (and PKR 1M or more).
		var wk = {};
		rows.forEach(function (r) { var m = metricOf(r), v = valueOf(r); if (!MEASURES[m].value || v == null) return; var k = r.wk + '|' + m; wk[k] = (wk[k] || 0) + v; });
		var heavy = rows.filter(function (r) { var m = metricOf(r), v = valueOf(r); return MEASURES[m].value && v != null && v >= 1e6 && wk[r.wk + '|' + m] && v / wk[r.wk + '|' + m] >= 0.4; })
			.sort(function (a, b) { return b.wk.localeCompare(a.wk) || valueOf(b) - valueOf(a); });
		var wlab = {};
		WEEKS.forEach(function (w) { wlab[w.start] = w.label; });
		el('ck-big').innerHTML = heavy.length
			? '<thead><tr><th class="sd-left">Week</th><th class="sd-left">Measure</th><th class="sd-left">Document</th><th class="sd-left">Sales case</th><th class="sd-left">Team · salesperson</th><th>Value</th><th>Share of week</th></tr></thead><tbody>' + heavy.map(function (r) {
				var m = metricOf(r);
				return '<tr' + (r.wk === f.start ? ' class="sd-focus-row"' : '') + '><td class="sd-left">' + esc(wlab[r.wk]) + ' · ' + dm(r.date) + '</td><td class="sd-left">' + esc(MEASURES[m].label) + '</td><td class="sd-left">' + esc(r.doc.replace(/#\d+$/, '')) + '</td><td class="sd-left">' + caseLink(r.case) + '</td><td class="sd-left">' + esc(teamShort(r.team)) + ' · ' + esc(r.person) + '</td><td>' + num(valueOf(r)) + '</td><td>' + Math.round(valueOf(r) / wk[r.wk + '|' + m] * 100) + '%</td></tr>';
			}).join('') + '</tbody>'
			: '<tbody><tr><td class="sd-empty">No single document is 40% or more of a week’s value.</td></tr></tbody>';
		var fh = heavy.filter(function (r) { return r.wk === f.start; });
		if (fh.length) items.push(['warn', fh.length + ' document' + (fh.length === 1 ? ' makes' : 's make') + ' up 40% or more of ' + esc(f.label) + ' ' + list(fh.map(function (r) { return LOWER[metricOf(r)]; }).filter(function (v, i, a) { return a.indexOf(v) === i; })) + ' value.', 'One large order can swing the weekly comparison; see the table below.']);

		var warn = items.filter(function (x) { return x[0] === 'warn'; }).length;
		foldSum('ck-checks', warn ? '<strong>' + num(warn) + '</strong> to review' : 'Nothing to review');
		foldSum('ck-dup', dups.length ? '<strong>' + num(dups.length) + '</strong> pair' + (dups.length === 1 ? '' : 's') : 'None');
		foldSum('ck-heavy', heavy.length ? '<strong>' + num(heavy.length) + '</strong> document' + (heavy.length === 1 ? '' : 's') : 'None');
		el('sd-check-count').style.display = warn ? '' : 'none';
		el('sd-check-count').textContent = warn;
		var icon = { warn: '<i class="fa fa-exclamation-triangle" style="color:var(--sd-warn)"></i>', info: '<i class="fa fa-info-circle" style="color:var(--sd-q)"></i>', ok: '<i class="fa fa-check-circle sd-check-ok"></i>' };
		el('ck-list').innerHTML = items.map(function (x) { return '<li style="list-style:none;margin-left:-18px">' + icon[x[0]] + ' <span class="sd-check-head">' + x[1] + '</span>' + (x[2] ? '<div style="color:var(--sd-ink-2);font-size:12.5px;margin:2px 0 0 18px">' + x[2] + '</div>' : '') + '</li>'; }).join('');
	}

	/* ------------------------------------------------------------ orchestration */
	function renderTeamChips() {
		el('f-teams').innerHTML = teamChipsHtml();
		}
		function teamChipsHtml() { return TEAMS.map(function (t) {
			return '<button type="button" class="sd-team-chip" data-team="' + esc(t) + '" aria-pressed="' + (!S.off[t]) + '" title="' + (S.off[t] ? 'Include ' : 'Leave out ') + esc(t) + '"><span class="sd-dot" style="background:' + TEAM_COLOR[t] + '"></span>' + esc(t) + '</button>';
		}).join('');
	}
	function showView() {
		document.querySelectorAll('.sd-view').forEach(function (v) { v.style.display = v.getAttribute('data-view') === S.view ? '' : 'none'; });
		document.querySelectorAll('.sd-tab').forEach(function (b) { b.setAttribute('aria-selected', b.getAttribute('data-view') === S.view); });
		Object.keys(charts).forEach(function (k) { if (charts[k] && el(k) && el(k).offsetParent) charts[k].reflow(); });
		reflowDonuts();
		if (S.view === 'overview') window.reflowSalesReportCharts();
	}
	function render() {
		if (!D) return;
		var rows = visible(), wm = byWeek(rows), f = focus();
		renderTeamChips();
		el('sd-hero-sub').textContent = dm(D.period.from) + ' ' + D.period.from.substr(0, 4) + ' – ' + dm(D.period.asOf) + ' ' + D.period.asOf.substr(0, 4);
		// Charts need a visible box to size themselves, so every view renders while shown, then the chosen one stays.
		document.querySelectorAll('.sd-view').forEach(function (x) { x.style.display = ''; });
		if (window.UIKit) UIKit.closeDrawer(); // its records are from the figures being redrawn
		window.renderSalesReportCharts(D.salesTrends, ROOT, S.off, { place: placeTrend, show: showTrendDetail });
		renderOverview(rows, wm);
		renderWeekly(rows, wm);
		renderTeams(rows, wm);
		renderWeekdays(rows);
		renderStats(rows, wm);
		renderMonthly(rows);
		renderPeople(rows);
		renderChecks(rows);
		showView();
		syncUrl();
		renderApplied();
	}

	/* ------------------------------------------------------------ applied filters (shared kit) */
	function optionText(id) { var s = el(id); return s && s.selectedIndex >= 0 ? s.options[s.selectedIndex].text : ''; }
	function appliedFilters() {
		var off = TEAMS.filter(function (t) { return S.off[t]; });
		return [
			['Period', optionText('f-range') + ' · ' + periodText()],
			['Teams', off.length ? list(shownTeams()) : 'All teams'],
			['Quotation activity valuation', optionText('f-basis')],
			['Revised quotations', optionText('f-rev')]
		];
	}
	function renderApplied() {
		if (!window.UIKit || !D) return;
		var items = [{ label: 'Period', value: optionText('f-range') + ' · ' + periodText(), clear: el('f-range').value === 'mtd' ? null : function () { el('f-range').value = 'mtd'; syncDates(); load(); } }];
		var off = TEAMS.filter(function (t) { return S.off[t]; });
		if (!off.length) items.push({ label: 'Teams', value: 'All ' + TEAMS.length });
		off.forEach(function (t) { items.push({ label: 'Left out', value: t, clear: function () { S.off[t] = false; render(); } }); });
		if (S.basis !== 'mixed') items.push({ label: 'Valuation', value: optionText('f-basis'), clear: function () { S.basis = 'mixed'; el('f-basis').value = 'mixed'; render(); } });
		if (S.rev) items.push({ label: 'Revised quotations', value: 'Counted as quotations', clear: function () { S.rev = false; el('f-rev').value = '0'; render(); } });
		UIKit.chips(el('sd-applied'), items, {
			meta: 'Read from the ERP at ' + String(D.generatedAt).substr(11, 5) + ' · ' + num(D.rows.length) + ' documents',
			reset: function () {
				S.off = Object.create(null); S.basis = 'mixed'; S.rev = false;
				el('f-basis').value = 'mixed'; el('f-rev').value = '0';
				if (el('f-range').value !== 'mtd') { el('f-range').value = 'mtd'; syncDates(); load(); } else { render(); }
			}
		});
	}
	if (window.UIKit) {
		UIKit.context(function () {
			var tab = document.querySelector('.sd-tab[data-view="' + S.view + '"]');
			return { title: 'Sales Performance Dashboard · ' + (tab ? tab.textContent.replace(/\d+\s*$/, '').trim() : ''), filters: D ? appliedFilters() : [] };
		});
		UIKit.tables('#sd-app .sd-table, #sd-app .sd-heat, #sd-app .sr-table');
	}

	function syncUrl() {
		var p = periodQuery().split('&').concat(['view=' + S.view]);
		if (S.view === 'overview' && S.ov) p.push('open=' + S.ov);
		var off = Object.keys(S.off).filter(function (t) { return S.off[t]; });
		if (off.length) p.push('hide=' + encodeURIComponent(off.join('|')));
		if (S.basis !== 'mixed') p.push('basis=' + S.basis);
		if (S.rev) p.push('rev=1');
		if (window.history && history.replaceState) history.replaceState(null, '', 'salesPerformanceDashboard.php?' + p.join('&'));
	}

	function csv() {
		var labels = { enq: 'Enquiry', q: 'Quotation', rq: 'Revised quotation', po: 'PO received (OC)', dc: 'Delivery challan', inv: 'Posted invoice', fu: 'Follow-up' };
		var head = ['Date', 'Week', 'Weekday', 'Measure', 'Team', 'Salesperson', 'Document', 'Sales case', 'Value used (PKR)', 'Value without GST (PKR)', 'Line value as entered (PKR)'];
		var wl = {};
		WEEKS.forEach(function (w) { wl[w.start] = w.label; });
		var q = function (v) { v = v == null ? '' : String(v); return /[",\n\r]/.test(v) ? '"' + v.replace(/"/g, '""') + '"' : v; };
		var out = [head.map(q).join(',')].concat(visible().map(function (r) {
			return [r.date, wl[r.wk], ['', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'][r.wd], labels[r.metric], r.team, r.person, r.doc.replace(/#\d+$/, ''), r.case, valueOf(r), r.value, r.raw].map(q).join(',');
		}));
		var blob = new Blob(['﻿' + out.join('\r\n')], { type: 'text/csv;charset=utf-8' });
		var a = document.createElement('a');
		a.href = URL.createObjectURL(blob);
		a.download = 'sales-performance-' + D.period.from + '-to-' + D.period.asOf + '.csv';
		document.body.appendChild(a); a.click();
		setTimeout(function () { URL.revokeObjectURL(a.href); a.remove(); }, 500);
	}

	function periodQuery() {
		var range = el('f-range').value;
		return 'range=' + encodeURIComponent(range) + (range === 'custom'
			? '&from=' + encodeURIComponent(el('f-from').value) + '&to=' + encodeURIComponent(el('f-to').value) : '');
	}
	function syncDates() {
		var custom = el('f-range').value === 'custom';
		el('f-from').disabled = !custom;
		el('f-to').disabled = !custom;
		el('f-custom-submit').hidden = !custom;
	}
	var loadNumber = 0;
	function load() {
		if (el('f-range').value === 'custom' && (!el('f-from').value || !el('f-to').value || el('f-from').value > el('f-to').value || !el('f-to').checkValidity())) {
			el('sd-errors').textContent = 'Choose a valid date range ending today or earlier.';
			return;
		}
		var request = ++loadNumber;
		el('sd-loading').style.display = '';
		el('sd-content').style.display = 'none';
		el('sd-errors').innerHTML = '';
		fetch('salesPerformanceDashboard.php?data=1&' + periodQuery(), { credentials: 'same-origin', cache: 'no-store' })
			.then(function (r) { return r.json().then(function (d) { if (!r.ok) throw new Error(d.error || 'The server answered ' + r.status + '.'); return d; }); })
			.then(function (d) {
				if (request !== loadNumber) return;
				if (d.error) throw new Error(d.error);
				D = d;
				el('f-from').value = d.period.from;
				el('f-to').value = d.period.to;
				WEEKS = [];
				for (var s = weekStart(d.period.from); s <= d.period.to; s = addDays(s, 7)) {
					var e = addDays(s, 6);
					var first = s < d.period.from ? d.period.from : s;
					var last = e > d.period.asOf ? d.period.asOf : e;
					WEEKS.push({ start: s, end: e, label: 'W' + isoWeek(s), range: dm(first) + '–' + dm(last), partial: first !== s || last !== e });
				}
				var tn = Object.create(null);
				d.teams.forEach(function (t) { tn[t] = 1; });
				Object.values(d.salesTrends.teams).forEach(function (t) { tn[t] = 1; });
				PEND = ((d.pendingDc && d.pendingDc.rows) || []).map(function (a) {
					return { case: a[0], customer: a[1], brand: a[2] || 'No brand', team: a[3], person: a[4], stock: a[5], desc: a[6], qty: a[7], value: a[8], poDate: a[9], age: a[10], doc: a[11], date: a[12], gross: a[13], dba: a[14] };
				});
				PEND.forEach(function (p) { tn[p.team] = 1; });
				var people = d.people;
				ROWS = d.rows.map(function (a) {
					var p = people[a[1]] || ['?', 'Unassigned'];
					var dt = parse(a[0]);
					tn[p[1]] = 1;
					var r = { date: a[0], person: p[0], team: p[1], metric: a[2], value: a[3], raw: a[4], doc: a[5], case: a[6], wk: weekStart(a[0]), wd: dt.getDay() === 0 ? 7 : dt.getDay() };
					return r;
				});
				OUT = ((d.outstanding && d.outstanding.rows) || []).map(function (a) {
					var p = people[a[2]] || ['?', 'Unassigned'];
					tn[p[1]] = 1;
					var r = { metric: 'ar', doc: a[0], date: a[1], person: p[0], team: p[1], case: a[3], cust: d.outstanding.customers[a[4]], remaining: a[5], later: a[6] };
					r.value = balanceAt(r, d.period.asOf);
					return r;
				});
				DOCS = {};
				ROWS.forEach(function (r) { if (r.metric === 'dc') DOCS['dc|' + r.doc] = r; if (r.metric === 'q' || r.metric === 'rq') DOCS['q|' + r.doc.replace(/#\d+$/, '')] = r; });
				// Teams in Sales Team Groups order with Unassigned last; colours fixed by name.
				TEAMS = d.teams.slice();
				Object.keys(tn).forEach(function (t) { if (TEAMS.indexOf(t) < 0 && t !== 'Unassigned') TEAMS.push(t); });
				if (tn.Unassigned) TEAMS.push('Unassigned');
				var used = {};
				var pick = function (t) {
					var k = t.toLowerCase();
					if (k === 'unassigned') return C.grey;
					var pref = /central/.test(k) ? 0 : /south/.test(k) ? 1 : /north/.test(k) ? 2 : /show ?room/.test(k) ? 3 : /project/.test(k) ? 4 : -1;
					if (pref >= 0 && !used[pref]) { used[pref] = 1; return TEAM_SERIES[pref]; }
					for (var i = 0; i < TEAM_SERIES.length; i++) if (!used[i]) { used[i] = 1; return TEAM_SERIES[i]; }
					return C.grey;
				};
				TEAMS.filter(function (t) { return /central|south|north|show ?room|project/i.test(t); }).forEach(function (t) { TEAM_COLOR[t] = pick(t); });
				TEAMS.forEach(function (t) { if (!TEAM_COLOR[t]) TEAM_COLOR[t] = pick(t); });

				if (d.errors && d.errors.length) el('sd-errors').innerHTML = '<div class="sd-err"><strong>Some figures could not be read, so they may be incomplete:</strong> ' + d.errors.map(function (x) { return esc(x.figure); }).join(', ') + '. Refresh to try again.</div>';
				el('sd-notes').innerHTML = d.notes && d.notes.length ? '<details class="sd-notes"><summary><i class="fa fa-info-circle"></i> ' + d.notes.length + ' data note' + (d.notes.length === 1 ? '' : 's') + '</summary><ul>' + d.notes.map(function (n) { return '<li>' + esc(n) + '</li>'; }).join('') + '</ul></details>' : '';
				var g = String(d.generatedAt);
				el('sd-foot').textContent = 'Source: ERP documents (live) · ' + dm(d.period.from) + ' ' + d.period.from.substr(0, 4) + ' – ' + dm(d.period.asOf) + ' ' + d.period.asOf.substr(0, 4) + ' · read ' + g.substr(0, 16) + ' · ' + num(d.rows.length) + ' documents';
				el('sd-loading').style.display = 'none';
				el('sd-content').style.display = '';
				render();
			})
			.catch(function (err) {
				if (request !== loadNumber) return;
				el('sd-loading').style.display = 'none';
				el('sd-errors').innerHTML = '<div class="sd-err"><strong>The dashboard could not load.</strong> ' + esc(err.message) + '</div>';
			});
	}

	// Settings from the address bar, so a view can be shared.
	(function () {
		var s = window.location.search.replace(/^\?/, '');
		s.split('&').forEach(function (pair) {
			var i = pair.indexOf('='); if (i < 0) return;
			var k = pair.substr(0, i), v = decodeURIComponent(pair.substr(i + 1).replace(/\+/g, ' '));
			if (k === 'view' && VIEWS.indexOf(v) >= 0) S.view = v;
			if (k === 'open' && /^(q|po|dc|inv|ar|pd)$/.test(v)) S.ov = v;
			if (k === 'hide') v.split('|').forEach(function (t) { if (t) S.off[t] = true; });
			if (k === 'basis' && /^(mixed|net|raw)$/.test(v)) S.basis = v;
			if (k === 'rev') S.rev = v === '1';
		});
		el('f-basis').value = S.basis;
		el('f-rev').value = S.rev ? '1' : '0';
	})();

	el('ov-enq-open').addEventListener('click', function () { if (window.UIKit) showTrendDetail(el('sr-enquiries'), 'enquiries'); });
	if (el('sr-grain')) el('sr-grain').addEventListener('change', function () { if (D) renderOverview(visible(), byWeek(visible())); });
	el('ov-tiles').addEventListener('click', function (e) {
		var b = e.target.closest('.sd-tile'); if (!b) return;
		var m = b.getAttribute('data-metric');
		S.ov = S.ov === m ? '' : m;
		showPanel(); syncUrl();
	});
	Array.prototype.forEach.call(document.querySelectorAll('.sd-ov-panel'), function (panel) {
		// Opening or closing a section changes its height: redraw the charts inside so they do not overlap.
		panel.addEventListener('click', function (e) { if (e.target.closest('.uk-fold-head')) setTimeout(function () { reflowWithin(panel); }, 250); });
		panel.addEventListener('click', function (e) {
			if (e.target.closest('[data-close]')) {
				var m = S.ov; S.ov = ''; showPanel(); syncUrl();
				var t = document.querySelector('.sd-tile[data-metric="' + m + '"]'); if (t) t.focus();
				return;
			}
			var ca = e.target.closest('[data-cust-all]');
				if (ca && window.UIKit) customersAll(ca.getAttribute('data-cust-all'));
				var ba = e.target.closest('[data-brand-all]');
				if (ba && window.UIKit) brandsAll(ba.getAttribute('data-brand-all'));
				var ci = e.target.closest('[data-cust-inline]'); if (ci) toggleInline('cust', ci.getAttribute('data-cust-inline'));
				var bi = e.target.closest('[data-brand-inline]'); if (bi) toggleInline('brand', bi.getAttribute('data-brand-inline'));
				var b = e.target.closest('[data-docs]');
			if (b && window.UIKit) openDocs(b.getAttribute('data-docs'));
			if (e.target.closest('[data-quick]') && window.UIKit) {
				docDrawer(ovOf('q'), docsOf(visible(), 'q').filter(function (r) { return brandShares('q', r)[0][0] === BRAND_QUICK; }).slice().sort(function (x, y) { return (valueOf(y) || 0) - (valueOf(x) || 0); }), 'Quick quotations (no stock items)', periodText() + ' · largest first');
			}
		});
	});
	el('sd-tabs').addEventListener('click', function (e) { var b = e.target.closest('.sd-tab'); if (!b) return; S.view = b.getAttribute('data-view'); showView(); syncUrl(); });
	el('f-teams').addEventListener('click', function (e) {
		var b = e.target.closest('.sd-team-chip'); if (!b) return;
		var t = b.getAttribute('data-team');
		if (!S.off[t] && shownTeams().length === 1) return; // keep at least one team
		S.off[t] = !S.off[t];
		render();
	});
	// The Purchase orders panel has its own copy of the team chips; they set the same selection as the filter card.
		el('po-teams').addEventListener('click', function (e) {
			var b = e.target.closest('.sd-team-chip'); if (!b) return;
			var t = b.getAttribute('data-team');
			if (!S.off[t] && shownTeams().length === 1) return; // keep at least one team
			S.off[t] = !S.off[t];
			render();
		});
		el('f-basis').addEventListener('change', function () { S.basis = this.value; render(); });
	el('f-rev').addEventListener('change', function () { S.rev = this.value === '1'; render(); });
	el('tt-pills').addEventListener('click', function (e) { var b = e.target.closest('[data-team]'); if (!b) return; S.team = b.getAttribute('data-team'); render(); });
	el('wd-pills').addEventListener('click', function (e) { var b = e.target.closest('[data-wd]'); if (!b) return; S.wdMetric = b.getAttribute('data-wd'); render(); });
	el('mo-pills').addEventListener('click', function (e) { var b = e.target.closest('[data-month]'); if (!b) return; S.month = b.getAttribute('data-month'); render(); });
	el('pp-pills').addEventListener('click', function (e) { var b = e.target.closest('[data-pp]'); if (!b) return; S.ppScope = b.getAttribute('data-pp'); render(); });
	['tm-share-pills', 'pp-share-pills'].forEach(function (id) {
		el(id).addEventListener('click', function (e) { var b = e.target.closest('[data-share]'); if (!b) return; S.share = b.getAttribute('data-share'); render(); });
	});
	el('f-range').addEventListener('change', function () { syncDates(); if (this.value !== 'custom') load(); });
	el('f-apply').addEventListener('click', load);
	el('sd-refresh').addEventListener('click', load);
	el('sd-csv').addEventListener('click', function () { if (D) csv(); });
	el('sd-print').addEventListener('click', function () {
		// Every view, panel and folded section prints; charts first refit to their printed width.
		el('sd-app').classList.add('sd-printing');
		document.querySelectorAll('.sd-view').forEach(function (v) { v.style.display = ''; });
		if (window.Highcharts) (Highcharts.charts || []).forEach(function (c) { if (c) { try { c.reflow(); } catch (e) {} } });
		reflowDonuts();
		setTimeout(function () { window.print(); el('sd-app').classList.remove('sd-printing'); showView(); }, 300);
	});
	window.addEventListener('resize', function () { Object.keys(charts).forEach(function (k) { if (charts[k] && el(k) && el(k).offsetParent) charts[k].reflow(); }); });
	syncDates();
	load();
})();
</script>
<?php include_once('../v3/includes/footer.php'); ?>
