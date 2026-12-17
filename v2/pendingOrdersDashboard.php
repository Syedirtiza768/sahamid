<?php
/**
 * Pending Orders Dashboard
 * -------------------------------------------------------------------------
 * Order lines confirmed by the customer (OC) but not yet delivered (DC), shown by
 * team, brand, customer, salesperson and age, with the full line list underneath.
 * Same rules as the Pending Orders report (reports/pending/pendingorders.php); see
 * includes/pendingOrdersData.php.
 *
 * The server sends every pending line once (?data=1); filtering, the charts and the
 * tables are worked out in the browser, so clicking a bar or a cell filters the whole
 * page at once. Cost and margin are only sent to users with director_special.
 */

$active = 'pending_orders_dashboard';
$title = 'Pending Orders Dashboard';
include_once('config.php'); // -> ../includes/session.inc : $db, $_SESSION, $NewRootPath
include_once(__DIR__ . '/includes/pendingOrdersData.php');

// Same permission as the Pending Orders report. userHasPermission() also passes '*' (admins).
if (!userHasPermission($db, 'pending_orders_report')) {
	if (isset($_GET['data'])) {
		header('Content-Type: application/json; charset=utf-8');
		http_response_code(403);
		echo json_encode(['error' => 'forbidden']);
	} else {
		header('Location: ' . $NewRootPath . 'v2/reportLinks.php');
	}
	exit;
}
$withCost = userHasPermission($db, 'director_special');

// OC period. No "from" in the address = this year, which is how the classic report is
// usually run; an empty "from" = all dates.
$validDate = function ($v) { return (is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) && strtotime($v)) ? $v : ''; };
$from = array_key_exists('from', $_GET) ? $validDate($_GET['from']) : date('Y-01-01');
$to = $validDate($_GET['to'] ?? '');

if (isset($_GET['data'])) {
	header('Content-Type: application/json; charset=utf-8');
	header('Cache-Control: no-store');
	$payload = poCompute($db, $withCost, $from, $to);
	$payload['period'] = ['from' => $from, 'to' => $to];
	$payload['generatedAt'] = date('Y-m-d H:i:s');
	$json = json_encode($payload, JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE);
	if ($json === false) {
		http_response_code(500);
		echo json_encode(['error' => 'The report data could not be encoded.']);
		exit;
	}
	echo $json;
	exit;
}

include_once('../v3/includes/header.php');
include_once('../v3/includes/sidebar.php');
?>
<link rel="stylesheet" href="<?php echo $NewRootPath; ?>v3/assets/salesPerformanceReport.css">
<?php include __DIR__ . '/includes/uiKit.php'; ?>
<style>
	#po-app { --po-navy: #1d3557; --po-navy-2: #274872; --po-ink: #1f2d3a; --po-ink-2: #52606d; --po-muted: #7b8794; --po-line: #e5e9ee; --po-surface: #fff; --po-bg: #f4f6f9; --po-blue: #2a78d6; --po-warn: #c0392b; }
	#po-app .content { padding-top: 0; }
	.po-hero { background: linear-gradient(100deg, var(--po-navy), var(--po-navy-2)); color: #fff; border-radius: 0 0 10px 10px; padding: 16px 20px; margin: 0 -15px 16px; display: flex; flex-wrap: wrap; gap: 14px 22px; align-items: center; }
	.po-hero-title { display: flex; align-items: center; gap: 14px; flex: 1 1 320px; min-width: 0; }
	.po-hero-title .fa { font-size: 34px; opacity: .9; }
	.po-hero h1 { margin: 0; font-size: 26px; font-weight: 700; color: #fff; letter-spacing: .2px; }
	.po-hero h1 + div { color: #c9d6e6; font-size: 14px; margin-top: 2px; }
	.po-asof { background: rgba(255,255,255,.1); border: 1px solid rgba(255,255,255,.18); border-radius: 8px; padding: 7px 12px; display: flex; gap: 10px; align-items: center; font-size: 12px; color: #c9d6e6; }
	.po-asof strong { display: block; color: #fff; font-size: 14px; }
	.po-hero-actions { display: flex; gap: 8px; flex-wrap: wrap; }
	.po-hero-actions .btn { background: rgba(255,255,255,.12); border: 1px solid rgba(255,255,255,.25); color: #fff; }
	.po-hero-actions .btn:hover, .po-hero-actions .btn:focus { background: rgba(255,255,255,.22); color: #fff; }

	.po-filters { display: grid; grid-template-columns: repeat(6, minmax(0, 1fr)) minmax(0, 1.4fr); gap: 10px; align-items: end; }
	.po-filters label { font-size: 11.5px; font-weight: 600; color: var(--po-ink-2); margin-bottom: 3px; display: block; }
	.po-filters .form-control { height: 34px; padding: 6px 9px; }
	.po-period { display: grid; grid-template-columns: 170px 160px 160px 1fr; gap: 10px; align-items: end; padding-bottom: 12px; margin-bottom: 12px; border-bottom: 1px solid var(--po-line); }
	.po-period label { font-size: 11.5px; font-weight: 600; color: var(--po-ink-2); margin-bottom: 3px; display: block; }
	.po-period .form-control { height: 34px; padding: 6px 9px; }
	.po-period-hint { font-size: 11.5px; color: var(--po-muted); padding-bottom: 8px; }
	@media (max-width: 991px) { .po-period { grid-template-columns: 1fr 1fr; } .po-period > div:first-child, .po-period-hint { grid-column: 1 / -1; } }
	.po-chips { display: flex; flex-wrap: wrap; gap: 6px; align-items: center; margin-top: 10px; min-height: 26px; font-size: 12px; color: var(--po-muted); }
	.po-chip { display: inline-flex; align-items: center; gap: 6px; background: #eaf2fc; color: #1d4f8f; border: 1px solid #c7dbf3; border-radius: 14px; padding: 2px 4px 2px 10px; font-weight: 600; }
	.po-chip button { border: 0; background: transparent; color: inherit; font-size: 15px; line-height: 1; padding: 0 5px; cursor: pointer; }
	.po-chip-clear { border: 0; background: none; color: var(--po-blue); text-decoration: underline; cursor: pointer; font-size: 12px; }

	.po-kpis { display: grid; grid-template-columns: repeat(auto-fit, minmax(190px, 1fr)); gap: 12px; margin-bottom: 16px; }
	.po-kpi { background: var(--po-surface); border: 1px solid var(--po-line); border-radius: 10px; padding: 13px 14px; display: flex; gap: 12px; align-items: center; box-shadow: 0 2px 8px rgba(30,50,70,.04); min-width: 0; }
	.po-kpi-icon { flex: 0 0 44px; height: 44px; border-radius: 50%; display: flex; align-items: center; justify-content: center; color: #fff; font-size: 19px; }
	.po-kpi-label { font-size: 12.5px; color: var(--po-ink-2); font-weight: 600; }
	.po-kpi-value { font-size: 23px; font-weight: 700; color: var(--po-ink); line-height: 1.15; font-variant-numeric: tabular-nums; white-space: nowrap; }
	.po-kpi-sub { font-size: 11.5px; color: var(--po-muted); }
	.po-kpi.po-kpi-warn { border-color: #f1c7c2; background: #fffafa; }
	.po-kpi.po-kpi-warn .po-kpi-value { color: var(--po-warn); }

	.po-grid { display: grid; gap: 16px; margin-bottom: 16px; }
	.po-grid-3 { grid-template-columns: 1.05fr 1.05fr .9fr; }
	.po-grid-2 { grid-template-columns: 1fr 1.25fr; }
	.po-grid-2b { grid-template-columns: 1.1fr 1fr; }
	.po-card { background: var(--po-surface); border: 1px solid var(--po-line); border-radius: 10px; overflow: hidden; box-shadow: 0 2px 8px rgba(30,50,70,.04); min-width: 0; }
	.po-card-head { background: var(--po-navy); color: #fff; padding: 9px 14px; display: flex; justify-content: space-between; align-items: baseline; gap: 10px; }
	.po-card-head h3 { margin: 0; font-size: 15px; font-weight: 600; color: #fff; }
	.po-card-head span { font-size: 11.5px; color: #c9d6e6; }
	.po-card-body { padding: 10px 12px; }
	.po-chart { height: 290px; }
	.po-ranking-controls { display: flex; align-items: center; justify-content: space-between; gap: 8px; margin-bottom: 4px; color: var(--po-ink-2); font-size: 12px; }
	.po-ranking-controls [hidden] { display: none; }
	.po-ranking-list.is-expanded { max-height: 440px; overflow: auto; }
	.po-ranking-list.is-expanded thead th { position: sticky; top: 0; z-index: 1; }
	#po-lines-section { scroll-margin-top: 65px; }
	.po-age-values summary { cursor: pointer; font-size: 12px; color: var(--po-blue); }
	.po-hint { font-size: 11.5px; color: var(--po-muted); margin: 2px 2px 0; }

	.po-table { width: 100%; border-collapse: collapse; font-size: 12.5px; }
	.po-table th { background: #eef2f6; color: var(--po-ink-2); font-weight: 600; padding: 7px 8px; border-bottom: 1px solid var(--po-line); white-space: nowrap; }
	.po-table td { padding: 6px 8px; border-bottom: 1px solid #f0f2f5; color: var(--po-ink); }
	.po-table .num { text-align: right; white-space: nowrap; font-variant-numeric: tabular-nums; }
	.po-table tfoot td { font-weight: 700; background: #f7f9fb; border-top: 1px solid var(--po-line); }
	.po-table tr.po-click { cursor: pointer; }
	.po-table tr.po-click:hover td { background: #f3f8fe; }
	.po-matrix td.po-cell { cursor: pointer; }
	.po-matrix td.po-cell:hover { outline: 2px solid var(--po-blue); outline-offset: -2px; }
	.po-matrix th { text-align: center; white-space: normal; min-width: 70px; }
	.po-matrix td:first-child, #t-people td:nth-child(2) { white-space: nowrap; }
	.po-swatch { display: inline-block; width: 10px; height: 10px; border-radius: 2px; margin-right: 6px; vertical-align: -1px; }
	.po-empty { color: var(--po-muted); text-align: center; padding: 30px 10px; font-size: 13px; }
	.po-age { display: inline-block; min-width: 38px; text-align: center; border-radius: 10px; padding: 1px 7px; font-size: 11.5px; font-weight: 600; background: #eef2f6; color: var(--po-ink-2); }
	.po-age.a90 { background: #fdf0e1; color: #9a5800; }
	.po-age.a180 { background: #fbe4e2; color: #a12a1d; }
	.po-case-tools { display: flex; flex-wrap: wrap; gap: 8px 14px; align-items: center; justify-content: space-between; margin-bottom: 8px; font-size: 12px; color: var(--po-muted); }
	.po-case-tools select { display: inline-block; width: auto; height: 28px; padding: 2px 6px; font-size: 12px; margin-left: 6px; }
	.po-link-btn { border: 0; background: none; color: var(--po-blue); cursor: pointer; font-size: 12px; padding: 2px 0; text-decoration: underline; }
	.po-cases tr.po-case { cursor: pointer; }
	.po-cases tr.po-case:hover td { background: #f3f8fe; }
	.po-cases tr.po-case.open td { background: #f3f8fe; border-bottom-color: #dfe8f3; }
	.po-cases .po-tog { border: 0; background: none; padding: 0; width: 16px; color: var(--po-ink-2); margin-right: 4px; cursor: pointer; }
	.po-cases tr.po-sub td { background: #fafbfc; font-size: 12px; color: var(--po-ink-2); }
	.po-cases tr.po-sub td:first-child { padding-left: 28px; white-space: nowrap; }
	.po-cases td:first-child, .po-cases td.nw { white-space: nowrap; }
	.po-more { text-align: center; padding: 10px 0 2px; font-size: 12px; color: var(--po-muted); }

	#po-lines_wrapper .dataTables_length, #po-lines_wrapper .dataTables_info { font-size: 12px; color: var(--po-muted); }
	#po-lines td { vertical-align: middle; }
	#po-lines td.desc { min-width: 220px; }
	#po-lines td.nw { white-space: nowrap; }
	.po-err { background: #fdf3f2; border: 1px solid #f1c7c2; color: #8f2a1d; border-radius: 8px; padding: 10px 13px; margin-bottom: 14px; font-size: 13px; }
	.po-notes { background: #fffbea; border: 1px solid #f3e2a6; border-radius: 8px; padding: 9px 13px; margin-bottom: 14px; font-size: 12.5px; color: #6b5300; }
	.po-notes summary, .po-how summary { cursor: pointer; font-weight: 600; }
	.po-notes ul, .po-how ul { margin: 7px 0 2px 18px; padding: 0; }
	.po-how { font-size: 12.5px; color: var(--po-ink-2); padding: 12px 14px; }
	.po-how li { margin-bottom: 4px; }
	.po-loading { text-align: center; padding: 60px 0; color: var(--po-muted); font-size: 14px; }

	/* Shared dashboard kit: light card heads with the kit's blue titles, room for the chart tools. */
	#po-app.uk-page .po-card-head { background: #fff; color: var(--uk-ink); border-bottom: 1px solid var(--uk-line); }
	#po-app.uk-page .po-card-head span { color: var(--uk-muted); }
	#po-app .po-card.uk-has-tools > .po-card-head { padding-right: 76px; }
	#po-app .po-card.uk-expanded { overflow: auto; }
	#po-app .uk-expanded .po-ranking-list.is-expanded { max-height: none; }
	#po-chips.uk-applied { margin: 10px 0 0; }
	/* 3D share donuts: the total line sits above the donut, so the donut itself is a little shorter than a bar chart. */
	#po-app .po-chart.po-donut { height: 272px; min-height: 0; }
	#po-app .po-shares .po-chart.po-donut { height: 310px; }
	#po-app .po-card-head span[id$="-sub"] { text-align: right; }

	@media (max-width: 1280px) { .po-grid-3 { grid-template-columns: 1fr 1fr; } .po-grid-3 > :last-child { grid-column: 1 / -1; } .po-filters { grid-template-columns: repeat(4, minmax(0, 1fr)); } }
	@media (max-width: 991px) { .po-grid-3, .po-grid-2, .po-grid-2b { grid-template-columns: 1fr; } .po-filters { grid-template-columns: repeat(2, minmax(0, 1fr)); } .po-hero { margin: 0 -15px 14px; } }
	@media (max-width: 520px) { .po-filters { grid-template-columns: 1fr; } .po-kpi-value { font-size: 20px; } }
	@media print {
		.main-sidebar, .main-header, .main-footer, .po-hero-actions, .po-filter-card, #po-lines_wrapper .dataTables_paginate, #po-lines_wrapper .dataTables_length { display: none !important; }
		.content-wrapper { margin-left: 0 !important; }
		.po-card, .po-kpi { break-inside: avoid; box-shadow: none; }
		.po-hero, .po-card-head { -webkit-print-color-adjust: exact; print-color-adjust: exact; }
	}
</style>

<div class="content-wrapper sp-page uk-page" id="po-app">
	<section class="content">
		<div class="po-hero uk-hero">
			<div class="po-hero-title">
				<i class="fa fa-shopping-cart" aria-hidden="true"></i>
				<div>
					<h1>Pending Orders Dashboard</h1>
					<div>Ordered by customers, not yet delivered · by team, brand and sales value</div>
				</div>
			</div>
			<div class="po-asof"><i class="fa fa-calendar" aria-hidden="true"></i><div>Data as of<strong id="po-asof">…</strong></div></div>
			<div class="po-hero-actions">
				<button type="button" class="btn btn-sm" id="po-refresh" title="Read the ERP again"><i class="fa fa-refresh"></i> Refresh</button>
				<button type="button" class="btn btn-sm" id="po-csv" title="Download the filtered lines as CSV"><i class="fa fa-download"></i> CSV</button>
				<button type="button" class="btn btn-sm" id="po-print"><i class="fa fa-print"></i> Print</button>
				<a class="btn btn-sm" href="<?php echo $NewRootPath; ?>reports/pending/pendingorders.php" title="The original line report"><i class="fa fa-list"></i> Classic report</a>
			</div>
		</div>

		<div class="sp-filter-card po-filter-card" data-uk-filters="Filters">
			<div class="po-period">
				<div><label for="p-range">OC date</label>
					<select id="p-range" class="form-control">
						<option value="ytd">This year</option><option value="last12">Last 12 months</option><option value="all">All dates</option><option value="custom">Custom dates</option>
					</select></div>
				<div><label for="p-from">From</label><input type="date" id="p-from" class="form-control" value="<?php echo htmlspecialchars($from); ?>"></div>
				<div><label for="p-to">To</label><input type="date" id="p-to" class="form-control" value="<?php echo htmlspecialchars($to); ?>"></div>
				<div class="po-period-hint">Order confirmations, deliveries and quotations dated in this period, as in the Pending Orders report.</div>
			</div>
			<div class="po-filters">
				<div><label for="f-team">Team</label><select id="f-team" class="form-control" data-key="team"></select></div>
				<div><label for="f-brand">Brand</label><select id="f-brand" class="form-control" data-key="brand"></select></div>
				<div><label for="f-customer">Customer</label><select id="f-customer" class="form-control" data-key="customer"></select></div>
				<div><label for="f-salesperson">Salesperson</label><select id="f-salesperson" class="form-control" data-key="salesperson"></select></div>
				<div><label for="f-location">Location</label><select id="f-location" class="form-control" data-key="location"></select></div>
				<div><label for="f-age">Age since PO</label><select id="f-age" class="form-control" data-key="age"></select></div>
				<div><label for="f-q">Search</label><input type="search" id="f-q" class="form-control" placeholder="Case, item, part no., description…"></div>
			</div>
			<div class="po-chips uk-applied" id="po-chips"></div>
		</div>

		<div id="po-errors"></div>
		<div id="po-loading" class="po-loading"><i class="fa fa-circle-o-notch fa-spin"></i> Reading pending orders from the ERP…</div>

		<div id="po-content" style="display:none">
			<div id="po-notes"></div>
			<div class="po-kpis" id="po-kpis"></div>

			<div class="po-grid po-grid-3">
				<div class="po-card uk-skin-card"><div class="po-card-head"><h3 class="uk-skin-title">Pending sales value by team</h3><span>PKR · click a bar to filter</span></div><div class="po-card-body"><div id="c-team" class="po-chart"></div></div></div>
				<div class="po-card uk-skin-card">
					<div class="po-card-head"><h3 class="uk-skin-title" id="c-brand-title">Pending sales value by brand</h3><span>PKR</span></div>
					<div class="po-card-body">
						<div class="po-ranking-controls"><span id="c-brand-count" aria-live="polite"></span><button type="button" class="po-link-btn" id="c-brand-toggle" aria-controls="c-brand-list" aria-expanded="false" data-label="brands by pending sales value" hidden>Show all</button></div>
						<div class="po-ranking-list" id="c-brand-list" role="region" aria-labelledby="c-brand-title"><div id="c-brand" class="po-chart"></div></div>
					</div>
				</div>
				<div class="po-card uk-skin-card"><div class="po-card-head"><h3 class="uk-skin-title">Team contribution</h3><span id="c-share-sub">Share of pending value</span></div><div class="po-card-body"><div id="c-share" class="po-chart po-donut"></div></div></div>
			</div>

			<div class="po-grid po-grid-2">
				<div class="po-card uk-skin-card">
					<div class="po-card-head"><h3 class="uk-skin-title" id="c-qty-title">Pending quantity by brand</h3><span>Units</span></div>
					<div class="po-card-body">
						<div class="po-ranking-controls"><span id="c-qty-count" aria-live="polite"></span><button type="button" class="po-link-btn" id="c-qty-toggle" aria-controls="c-qty-list" aria-expanded="false" data-label="brands by pending quantity" hidden>Show all</button></div>
						<div class="po-ranking-list" id="c-qty-list" role="region" aria-labelledby="c-qty-title"><div id="c-qty" class="po-chart"></div></div>
					</div>
				</div>
				<div class="po-card uk-skin-card"><div class="po-card-head"><h3 class="uk-skin-title">Team vs brand · pending sales value</h3><span>PKR · click a cell to filter</span></div><div class="po-card-body"><div class="table-responsive"><table class="po-table po-matrix uk-skin-table" id="t-matrix"></table></div></div></div>
			</div>

			<div class="po-grid po-grid-2b">
				<div class="po-card uk-skin-card">
					<div class="po-card-head"><h3 class="uk-skin-title">How long orders have waited</h3><span>Days since customer PO · PKR</span></div>
					<div class="po-card-body">
						<div id="c-age" class="po-chart"></div>
						<details id="po-age-values" class="po-age-values" hidden>
							<summary>View ageing values and order lines</summary>
							<div class="table-responsive"><table class="po-table uk-skin-table" id="t-age-values"></table></div>
						</details>
					</div>
				</div>
				<div class="po-card uk-skin-card">
					<div class="po-card-head"><h3 class="uk-skin-title" id="t-customers-title">Customers waiting</h3><span>By pending value · click to filter</span></div>
					<div class="po-card-body">
						<div class="po-ranking-controls"><span id="t-customers-count" aria-live="polite"></span><button type="button" class="po-link-btn" id="t-customers-toggle" aria-controls="t-customers-list" aria-expanded="false" data-label="customers by pending value" hidden>Show all</button></div>
						<div class="table-responsive po-ranking-list" id="t-customers-list" role="region" aria-labelledby="t-customers-title"><table class="po-table uk-skin-table" id="t-customers"></table></div>
					</div>
				</div>
			</div>

			<div class="po-grid po-grid-3 po-shares">
				<div class="po-card uk-skin-card"><div class="po-card-head"><h3 class="uk-skin-title">Brand share</h3><span id="c-brand-share-sub">Share of pending value</span></div><div class="po-card-body"><div id="c-brand-share" class="po-chart po-donut"></div></div></div>
				<div class="po-card uk-skin-card"><div class="po-card-head"><h3 class="uk-skin-title">Share by waiting time</h3><span id="c-age-share-sub">Share of pending value</span></div><div class="po-card-body"><div id="c-age-share" class="po-chart po-donut"></div></div></div>
				<div class="po-card uk-skin-card"><div class="po-card-head"><h3 class="uk-skin-title">Customer concentration</h3><span id="c-cust-share-sub">Share of pending value</span></div><div class="po-card-body"><div id="c-cust-share" class="po-chart po-donut"></div></div></div>
			</div>

			<div class="po-card uk-skin-card" style="margin-bottom:16px"><div class="po-card-head"><h3 class="uk-skin-title">By salesperson</h3><span>Click a row to filter</span></div><div class="po-card-body"><div class="table-responsive"><table class="po-table uk-skin-table" id="t-people"></table></div></div></div>

			<div class="po-card uk-skin-card" style="margin-bottom:16px">
				<div class="po-card-head"><h3 class="uk-skin-title">By sales case</h3><span id="po-cases-count"></span></div>
				<div class="po-card-body">
					<div class="po-case-tools">
						<span>Open a case to see its pending items and current quantity on hand across all stock locations.</span>
						<span><label for="cs-sort" style="font-weight:600">Sort</label><select id="cs-sort" class="form-control"><option value="value">Largest pending value</option><option value="age">Waiting longest</option><option value="case">Sales case number</option></select>
						<button type="button" class="po-link-btn" id="cs-expand" style="margin-left:12px">Open all shown</button></span>
					</div>
					<div class="table-responsive"><table class="po-table po-cases uk-skin-table" id="t-cases"></table></div>
					<div class="po-more" id="cs-more"></div>
				</div>
			</div>

			<div class="po-card uk-skin-card" id="po-lines-section" style="margin-bottom:16px">
				<div class="po-card-head"><h3 class="uk-skin-title" id="po-lines-title" tabindex="-1">Pending order lines</h3><span id="po-lines-count"></span></div>
				<div class="po-card-body"><div class="table-responsive"><table class="table table-condensed po-table" id="po-lines" style="width:100%"></table></div></div>
			</div>

			<div class="po-card uk-skin-card" style="margin-bottom:24px">
				<details class="po-how">
					<summary>How these figures are worked out</summary>
					<ul>
						<li><strong>Pending line</strong>: an item on an open sales case where the quantity on its order confirmations (OCs) is more than the quantity on its delivery challans (DCs). Same rule as the Pending Orders report.</li>
						<li><strong>Quantities</strong>: line quantity × option quantity, all OCs (or DCs) on the case, per item. Pending qty = OC qty − DC qty.</li>
						<li><strong>QOH</strong>: current quantity on hand for each stock code across all locations, independent of the selected order dates. The same stock can appear on multiple cases, so QOH is shown per item.</li>
						<li><strong>Pending sales value</strong>: pending qty × unit price, where unit price is the average OC unit price less the average OC discount for that case and item. Excludes GST.</li>
						<li><strong>Age</strong>: days since the customer PO date on the sales case. Cases without a PO date show “No PO date”.</li>
						<li><strong>Team</strong>: the salesperson’s team in Sales Team Groups. Anyone in no team, or in more than one, is under “Unassigned” (see the data notes).</li>
						<li><strong>Share donuts</strong>: each slice is a pending sales value as a share of the donut’s total (shown above it). A donut keeps every slice of the dimension you filter by, the others dimmed, like the bar charts. Click a slice to filter the page; the “Other” slice lists its pending lines instead.</li>
						<li><strong>Location</strong>: Model Town for customer codes starting MT, Show Room for SR.</li>
						<?php if ($withCost) { ?><li><strong>Cost and margin</strong>: pending qty × landed unit cost (newest IGP cost lots for stock on hand, else the latest adjusted price × landing factor), the same as the report’s purchase price. Margin covers lines with a known cost only.</li><?php } ?>
					</ul>
				</details>
			</div>
		</div>
	</section>
</div>

<script>
(function () {
	'use strict';
	var ROOT = <?php echo json_encode($NewRootPath); ?>;
	var WITH_COST = <?php echo $withCost ? 'true' : 'false'; ?>;
	// Categorical slots in fixed order; a team keeps its colour whatever the filter.
	var SERIES = ['#2a78d6', '#eb6834', '#1baf7a', '#eda100', '#e87ba4', '#008300', '#6250d6', '#e34948'];
	var GREY = '#9aa5b1', BAR = '#2a78d6';
	var AGE_BANDS = ['0–30 days', '31–60 days', '61–90 days', '91–180 days', 'Over 180 days', 'No PO date'];
	var KEYS = ['team', 'brand', 'customer', 'salesperson', 'location', 'age'];
	var LABELS = { team: 'Team', brand: 'Brand', customer: 'Customer', salesperson: 'Salesperson', location: 'Location', age: 'Age' };

	var ALL = [], TEAM_COLOR = {}, F = { q: '' }, charts = {}, linesTable = null, generatedAt = '';
	var PERIOD = { from: '', to: '' }; // the OC period of the data on screen, as the server applied it

	function el(id) { return document.getElementById(id); }
	function esc(s) { return (s == null ? '' : String(s)).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); }
	function num(n, d) { return n == null ? '—' : Number(n).toLocaleString('en-US', { maximumFractionDigits: d || 0, minimumFractionDigits: d || 0 }); }
	function qty(n) { return n == null ? '—' : Number(n).toLocaleString('en-US', { maximumFractionDigits: 2 }); }
	function pkr(n) { return n == null ? '—' : 'PKR ' + num(n); }
	function short(n) {
		if (n == null) return '—';
		var a = Math.abs(n);
		if (a >= 1e9) return (n / 1e9).toFixed(2) + 'B';
		if (a >= 1e6) return (n / 1e6).toFixed(2) + 'M';
		if (a >= 1e3) return (n / 1e3).toFixed(0) + 'K';
		return num(n);
	}
	function dmy(d) { if (!d) return ''; var p = String(d).substr(0, 10).split('-'); return p.length === 3 ? p[2] + '/' + p[1] + '/' + p[0] : d; }
	function band(age) {
		if (age == null) return AGE_BANDS[5];
		if (age <= 30) return AGE_BANDS[0];
		if (age <= 60) return AGE_BANDS[1];
		if (age <= 90) return AGE_BANDS[2];
		if (age <= 180) return AGE_BANDS[3];
		return AGE_BANDS[4];
	}
	function teamColor(t) { return TEAM_COLOR[t] || GREY; }
	function caseLink(ref) { return '<a href="' + ROOT + 'salescase/salescaseview.php?salescaseref=' + encodeURIComponent(ref) + '" target="_blank" rel="noopener">' + esc(ref) + '</a>'; }
	function ageBadge(a) { return a == null ? '<span class="po-age">—</span>' : '<span class="po-age' + (a > 180 ? ' a180' : a > 90 ? ' a90' : '') + '">' + a + '</span>'; }

	/* ------------------------------------------------------------ grouping */
	function sumBy(rows, key, extra) {
		var m = {};
		rows.forEach(function (r) {
			var k = typeof key === 'function' ? key(r) : r[key];
			var g = m[k] || (m[k] = { key: k, value: 0, qty: 0, lines: 0, cases: {}, cost: 0, costValue: 0, costLines: 0, maxAge: null, ageSum: 0, ageN: 0 });
			g.value += r.value; g.qty += r.qtyPending; g.lines++; g.cases[r.case] = 1;
			if (r.cost != null) { g.cost += r.cost; g.costValue += r.value; g.costLines++; }
			if (r.age != null) { g.ageSum += r.age; g.ageN++; if (g.maxAge == null || r.age > g.maxAge) g.maxAge = r.age; }
			if (extra) extra(g, r);
		});
		return Object.keys(m).map(function (k) { var g = m[k]; g.caseCount = Object.keys(g.cases).length; return g; });
	}
	function byValue(a, b) { return b.value - a.value || String(a.key).localeCompare(String(b.key)); }

	/* ------------------------------------------------------------ filters */
	function matches(r, skip) {
		for (var i = 0; i < KEYS.length; i++) {
			var k = KEYS[i];
			if (k === skip || F[k] == null) continue;
			if ((k === 'age' ? r.band : r[k]) !== F[k]) return false;
		}
		if (F.q) {
			var q = F.q;
			if ((r.case + ' ' + r.stockid + ' ' + r.partNo + ' ' + r.description + ' ' + r.customer + ' ' + r.brand + ' ' + r.salesperson).toLowerCase().indexOf(q) < 0) return false;
		}
		return true;
	}
	function filtered() { return ALL.filter(function (r) { return matches(r); }); }

	function fillSelects() {
		KEYS.forEach(function (k) {
			var sel = el('f-' + k);
			// Options come from the rows matching the other filters, so every choice has results.
			var seen = {};
			ALL.forEach(function (r) { if (matches(r, k)) seen[k === 'age' ? r.band : r[k]] = 1; });
			var vals = k === 'age' ? AGE_BANDS.filter(function (b) { return seen[b]; }) : Object.keys(seen).sort(function (a, b) { return a.localeCompare(b); });
			if (F[k] != null && vals.indexOf(F[k]) < 0) vals.unshift(F[k]);
			sel.innerHTML = '<option value="">All</option>' + vals.map(function (v) { return '<option' + (F[k] === v ? ' selected' : '') + '>' + esc(v) + '</option>'; }).join('');
		});
	}
	function setFilter(k, v) {
		F[k] = (v === '' || v == null || F[k] === v) ? null : v; // clicking the active choice again clears it
		apply();
	}
	/* ------------------------------------------------------------ applied filters (shared kit) */
	var MONTHS = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
	function longDate(d) { var p = String(d).split('-'); return +p[2] + ' ' + MONTHS[+p[1] - 1] + ' ' + p[0]; }
	function periodText() {
		if (!PERIOD.from && !PERIOD.to) return 'All OC dates';
		return 'OC dates ' + (PERIOD.from ? longDate(PERIOD.from) : 'from the start') + ' – ' + (PERIOD.to ? longDate(PERIOD.to) : 'today');
	}
	function presetText() {
		var o = el('p-range').querySelector('option[value="' + presetFor(PERIOD.from, PERIOD.to) + '"]');
		return o ? o.text : '';
	}
	function appliedFilters() {
		var out = [['OC date', presetText() + ' · ' + periodText()]];
		KEYS.forEach(function (k) { out.push([LABELS[k], F[k] == null ? 'All' : F[k]]); });
		if (F.q) out.push(['Search', F.q]);
		return out;
	}
	function resetPeriod() {
		// Same as choosing "This year" in the OC date list.
		el('p-range').value = 'ytd'; el('p-from').value = new Date().getFullYear() + '-01-01'; el('p-to').value = '';
		load();
	}
	function renderChips() {
		var on = KEYS.filter(function (k) { return F[k] != null; });
		if (window.UIKit) {
			var isYtd = presetFor(PERIOD.from, PERIOD.to) === 'ytd';
			var items = [{ label: 'OC date', value: presetText() + ' · ' + periodText(), clear: isYtd ? null : resetPeriod }];
			on.forEach(function (k) { items.push({ label: LABELS[k], value: F[k], clear: function () { F[k] = null; apply(); } }); });
			if (F.q) items.push({ label: 'Search', value: F.q, clear: function () { F.q = ''; el('f-q').value = ''; apply(); } });
			UIKit.chips(el('po-chips'), items, {
				meta: (on.length || F.q ? '' : 'Click a bar, cell or row to filter · ') + num(filtered().length) + ' of ' + num(ALL.length) + ' lines' + (generatedAt ? ' · read ' + String(generatedAt).substr(11, 5) : ''),
				reset: function () {
					KEYS.forEach(function (x) { F[x] = null; }); F.q = ''; el('f-q').value = '';
					if (isYtd) apply(); else resetPeriod();
				}
			});
			return;
		}
		if (!on.length && !F.q) { el('po-chips').innerHTML = '<span>Showing every pending line. Click a bar, cell or row to filter.</span>'; return; }
		el('po-chips').innerHTML = '<span>Filtered by:</span>' + on.map(function (k) {
			return '<span class="po-chip">' + esc(LABELS[k]) + ': ' + esc(F[k]) + '<button type="button" data-clear="' + k + '" aria-label="Remove ' + esc(LABELS[k]) + ' filter">×</button></span>';
		}).join('') + (F.q ? '<span class="po-chip">Search: ' + esc(F.q) + '<button type="button" data-clear="q" aria-label="Clear search">×</button></span>' : '') +
			'<button type="button" class="po-chip-clear" data-clear="all">Clear all</button>';
	}
	function periodQuery() { return 'from=' + encodeURIComponent(el('p-from').value) + (el('p-to').value ? '&to=' + encodeURIComponent(el('p-to').value) : ''); }
	function syncUrl() {
		var p = [periodQuery()];
		KEYS.forEach(function (k) { if (F[k] != null) p.push(k + '=' + encodeURIComponent(F[k])); });
		if (F.q) p.push('q=' + encodeURIComponent(F.q));
		if (window.history && history.replaceState) history.replaceState(null, '', 'pendingOrdersDashboard.php?' + p.join('&'));
	}

	/* ------------------------------------------------------------ render */
	function kpi(icon, color, label, value, sub, warn, title) {
		return '<div class="po-kpi uk-skin-card' + (warn ? ' po-kpi-warn' : '') + '"' + (title ? ' title="' + esc(title) + '"' : '') + '><div class="po-kpi-icon" style="background:' + color + '"><i class="fa ' + icon + '" aria-hidden="true"></i></div>' +
			'<div style="min-width:0"><div class="po-kpi-label uk-skin-kpi-label">' + esc(label) + '</div><div class="po-kpi-value uk-skin-kpi-value">' + value + '</div><div class="po-kpi-sub">' + sub + '</div>' +
			'<span class="uk-kpi-period">' + esc(periodText()) + '</span></div></div>';
	}
	function renderKpis(rows) {
		var value = 0, q = 0, cases = {}, customers = {}, brands = {}, teams = {}, items = {}, old = 0, oldN = 0, cost = 0, costValue = 0, costLines = 0;
		rows.forEach(function (r) {
			value += r.value; q += r.qtyPending; cases[r.case] = 1; customers[r.customer] = 1; brands[r.brand] = 1; teams[r.team] = 1; items[r.stockid] = 1;
			if (r.age != null && r.age > 90) { old += r.value; oldN++; }
			if (r.cost != null) { cost += r.cost; costValue += r.value; costLines++; }
		});
		var n = function (o) { return Object.keys(o).length; };
		var html =
			kpi('fa-file-text-o', '#2a78d6', 'Pending sales cases', num(n(cases)), num(rows.length) + ' order lines · ' + num(n(items)) + ' items') +
			kpi('fa-cube', '#1baf7a', 'Pending quantity', qty(q), 'units still to deliver') +
			kpi('fa-database', '#e34948', 'Pending sales value', 'PKR ' + short(value), pkr(value), false, pkr(value)) +
			kpi('fa-hourglass-half', '#c0392b', 'Waiting over 90 days', 'PKR ' + short(old), (value ? (old / value * 100).toFixed(1) : '0.0') + '% of value · ' + num(oldN) + ' lines', old > 0, pkr(old)) +
			kpi('fa-tag', '#6250d6', 'Brands', num(n(brands)), num(n(customers)) + ' customers · ' + num(n(teams)) + ' teams');
		if (WITH_COST) {
			var margin = costValue - cost;
			html += costLines
				? kpi('fa-line-chart', '#008300', 'Pending margin', 'PKR ' + short(margin), (costValue ? (margin / costValue * 100).toFixed(1) : '0.0') + '% on ' + num(costLines) + ' of ' + num(rows.length) + ' lines with a cost', margin < 0, pkr(margin))
				: kpi('fa-line-chart', '#008300', 'Pending margin', '—', 'no item cost on record for these lines');
		}
		el('po-kpis').innerHTML = html;
	}

	function chart(id, cfg) {
		if (charts[id]) { charts[id].destroy(); charts[id] = null; }
		if (!window.Highcharts) { el(id).innerHTML = '<div class="po-empty">Charts are not available on this page.</div>'; return; }
		cfg.credits = { enabled: false };
		cfg.title = cfg.title || { text: null };
		cfg.chart = Object.assign({ style: { fontFamily: 'inherit' }, spacing: [8, 6, 6, 6] }, cfg.chart || {});
		charts[id] = Highcharts.chart(id, cfg);
	}
	function emptyChart(id) { if (charts[id]) { charts[id].destroy(); charts[id] = null; } el(id).innerHTML = '<div class="po-empty">No pending orders match these filters.</div>'; }

	/* ------------------------------------------------------------ 3D share donuts (shared kit) */
	// Same palette order as the kit's donuts; a filtered dimension keeps its slices, the rest dimmed.
	var DONUT_COLORS = ['#1a68b2', '#13a073', '#e9a82a', '#7b5cc9', '#22a6c8', '#d0587e', '#eb6834', '#5c6bc0', '#8bb33b', '#b8382b', '#4e7fa8', '#9aa5b1'];
	var AGE_COLORS = ['#13a073', '#8bb33b', '#e9a82a', '#eb6834', '#b8382b', '#9aa5b1']; // follows AGE_BANDS: fresh green to old red, no date grey
	var DONUTS = ['c-share', 'c-brand-share', 'c-age-share', 'c-cust-share'];
	var DONUT_PLURAL = { team: 'teams', brand: 'brands', age: 'age bands', customer: 'customers' };
	function dimColor(k, key, c) { return F[k] != null && F[k] !== key && window.Highcharts ? Highcharts.color(c).setOpacity(0.25).get() : c; }
	function dimValue(r, k) { return k === 'age' ? r.band : r[k]; }
	/** Removes a donut and its total line, leaving the page's empty message. */
	function clearDonut(id, msg) {
		var t = el(id), i = t.getAttribute('data-highcharts-chart');
		if (i != null && window.Highcharts && Highcharts.charts[+i]) { try { Highcharts.charts[+i].destroy(); } catch (e) {} }
		t.removeAttribute('data-highcharts-chart');
		var line = t.previousElementSibling;
		if (line && line.classList.contains('uk-donut-total')) line.parentNode.removeChild(line);
		t.innerHTML = '<div class="po-empty">' + esc(msg || 'No pending orders match these filters.') + '</div>';
	}
	/** Pending lines behind one or more slices of a dimension, for the other filters on the page. */
	function sliceLines(k, keys) {
		var set = {};
		keys.forEach(function (x) { set[x] = 1; });
		return ALL.filter(function (r) { return set[dimValue(r, k)] === 1 && matches(r, k); }).sort(function (a, b) { return b.value - a.value; });
	}
	var SLICE_COLS = ['Sales case', 'PO date', 'Age (days)', 'Customer', 'Brand', 'Item', 'Team', 'Salesperson', 'Pending qty', 'Pending value (PKR)'];
	function sliceRow(r) {
		return [{ html: caseLink(r.case) }, r.poDate ? dmy(r.poDate) : '', r.age == null ? '' : r.age, r.customer, r.brand,
			[r.partNo || r.stockid, r.description].filter(function (v) { return v; }).join(' · '), r.team, r.salesperson, r.qtyPending, r.value];
	}
	/**
	 * One share donut: groups from sumBy() for dimension k. A slice click filters the page by that
	 * value, as a bar click does; the folded "Other" slice opens its pending lines in the records drawer.
	 */
	function shareDonut(id, k, groups, title, maxSlices) {
		var others = KEYS.some(function (x) { return x !== k && F[x] != null; }) || !!F.q;
		var left = groups.filter(function (g) { return !(g.value > 0); }).length;
		el(id + '-sub').textContent = '100% = pending sales value, all ' + DONUT_PLURAL[k] + (others ? ' (other filters applied)' : '') +
			(F[k] != null ? ' · selection highlighted' : '') + (left ? ' · ' + left + ' with no positive value left out' : '');
		if (!window.UIKit || !UIKit.donut3d) { clearDonut(id, 'Charts are not available on this page.'); return; }
		var data = groups.filter(function (g) { return g.value > 0; });
		if (!data.length) { clearDonut(id); return; }
		var rank = 0;
		UIKit.donut3d(el(id), {
			title: title,
			maxSlices: maxSlices || 10,
			format: pkr,
			data: data.map(function (g) {
				var c = k === 'team' ? teamColor(g.key) : k === 'age' ? AGE_COLORS[AGE_BANDS.indexOf(g.key)] || GREY : DONUT_COLORS[rank++ % DONUT_COLORS.length];
				return { name: g.key, y: g.value, key: g.key, color: dimColor(k, g.key, c) };
			}),
			onSlice: function (slice) {
				if (!slice.members) { setFilter(k, slice.key); return; }
				UIKit.sliceDrawer(slice, {
					title: LABELS[k], columns: SLICE_COLS, numeric: [2, 8, 9],
					note: 'Pending order lines of the ' + slice.members.length + ' smaller ' + DONUT_PLURAL[k] + ', largest value first, for the other filters on the page. Click a named slice to filter the whole page instead.',
					rowsFor: function (keys) { return sliceLines(k, keys).map(sliceRow); }
				});
			}
		});
	}
	var AXIS = { lineColor: '#d5dbe1', tickColor: '#d5dbe1', labels: { style: { color: '#52606d', fontSize: '11.5px' } } };
	var VAXIS = { title: { text: null }, gridLineColor: '#eef1f4', labels: { style: { color: '#7b8794', fontSize: '11px' }, formatter: function () { return short(this.value); } } };
	var RANK_LIMIT = 10;
	var showAllRankings = { 'c-brand': false, 'c-qty': false, 't-customers': false };
	function ranked(id, entries) {
		var expandable = entries.length > RANK_LIMIT;
		var expanded = expandable && showAllRankings[id];
		var shown = expanded ? entries : entries.slice(0, RANK_LIMIT);
		var toggle = el(id + '-toggle');
		var list = el(id + '-list');
		var action = expanded ? 'Show top ' + RANK_LIMIT : 'Show all';
		toggle.hidden = !expandable;
		toggle.textContent = action;
		toggle.setAttribute('aria-label', action + ' ' + toggle.dataset.label);
		toggle.setAttribute('aria-expanded', String(expanded));
		el(id + '-count').textContent = entries.length ? 'Showing ' + num(shown.length) + ' of ' + num(entries.length) : '';
		list.classList.toggle('is-expanded', expanded);
		if (expanded) list.tabIndex = 0; else list.removeAttribute('tabindex');
		if (id !== 't-customers') {
			// Keep each brand label readable in the scrollable all-brands view.
			el(id).style.height = expanded ? (75 + shown.length * 27) + 'px' : '';
		}
		return shown;
	}

	function openAgeSegment(team, age) {
		F.team = team;
		F.age = age;
		apply();
		el('po-lines-section').scrollIntoView({ block: 'start' });
		el('po-lines-title').focus({ preventScroll: true });
	}

	function renderAgeValues(teams, bands, values) {
		el('po-age-values').hidden = false;
		el('t-age-values').innerHTML = '<thead><tr><th scope="col">Team</th>' + bands.map(function (b) {
			return '<th scope="col" class="num">' + esc(b) + '</th>';
		}).join('') + '</tr></thead><tbody>' + teams.map(function (team) {
			return '<tr><th scope="row">' + esc(team) + '</th>' + bands.map(function (b) {
				var value = values[team + '|' + b] || 0;
				return '<td class="num">' + (value ? '<button type="button" class="po-link-btn" aria-controls="po-lines-section" aria-label="' +
					esc('View pending lines for ' + team + ', ' + b + ', ' + pkr(value)) + '" data-team="' + esc(team) + '" data-band="' + esc(b) + '">' +
					num(value) + '</button>' : '0') + '</td>';
			}).join('') + '</tr>';
		}).join('') + '</tbody>';
	}

	function renderCharts(rows) {
		if (!rows.length) {
			el('po-age-values').hidden = true;
			ranked('c-brand', []);
			ranked('c-qty', []);
			['c-team', 'c-brand', 'c-qty', 'c-age'].forEach(emptyChart);
			DONUTS.forEach(function (id) { clearDonut(id); });
			return;
		}
		// A chart of the dimension being filtered keeps its other bars, dimmed, so the
		// selection can still be compared and switched with one click.
		var except = function (k) { return F[k] == null ? rows : ALL.filter(function (r) { return matches(r, k); }); };
		var dim = function (k, key, c) { return F[k] != null && F[k] !== key ? Highcharts.color(c).setOpacity(0.25).get() : c; };
		var teams = sumBy(except('team'), 'team').sort(byValue);
		var total = teams.reduce(function (s, t) { return s + t.value; }, 0);
		var tip = function (g) { return '<b>' + esc(g.key) + '</b><br>' + pkr(g.value) + '<br>' + num(g.caseCount) + ' cases · ' + num(g.lines) + ' lines · ' + qty(g.qty) + ' units'; };

		chart('c-team', {
			chart: { type: 'column' },
			xAxis: Object.assign({}, AXIS, { categories: teams.map(function (t) { return t.key; }), labels: { autoRotation: false, style: { color: '#52606d', fontSize: '11.5px', textOverflow: 'none' } } }),
			yAxis: VAXIS, legend: { enabled: false },
			tooltip: { useHTML: true, formatter: function () { return tip(this.point.g); } },
			plotOptions: { series: { cursor: 'pointer', borderRadius: 3, borderWidth: 0, maxPointWidth: 64, dataLabels: { enabled: true, formatter: function () { return short(this.y); }, style: { fontWeight: '600', color: '#1f2d3a', textOutline: 'none' } }, point: { events: { click: function () { setFilter('team', this.g.key); } } } } },
			series: [{ name: 'Pending value', data: teams.map(function (t) { return { y: t.value, color: dim('team', t.key, teamColor(t.key)), g: t }; }) }]
		});

		var brandRows = except('brand');
		var brandGroups = sumBy(brandRows, 'brand').sort(byValue);
		var brands = ranked('c-brand', brandGroups);
		chart('c-brand', {
			chart: { type: 'bar' },
			xAxis: Object.assign({ categories: brands.map(function (b) { return b.key; }) }, AXIS),
			yAxis: VAXIS, legend: { enabled: false },
			tooltip: { useHTML: true, formatter: function () { return tip(this.point.g); } },
			plotOptions: { series: { cursor: 'pointer', color: BAR, borderRadius: 3, borderWidth: 0, pointPadding: .08, groupPadding: .06, dataLabels: { enabled: true, formatter: function () { return short(this.y); }, style: { fontWeight: '600', color: '#1f2d3a', textOutline: 'none' } }, point: { events: { click: function () { setFilter('brand', this.g.key); } } } } },
			series: [{ name: 'Pending value', data: brands.map(function (b) { return { y: b.value, color: dim('brand', b.key, BAR), g: b }; }) }]
		});

		// Team contribution: 3D donut of the same team totals as the bar chart; a slice click filters by team.
		shareDonut('c-share', 'team', teams, 'Team contribution');

		var bq = ranked('c-qty', brandGroups.slice().sort(function (a, b) { return b.qty - a.qty || a.key.localeCompare(b.key); }));
		chart('c-qty', {
			chart: { type: bq.length > RANK_LIMIT ? 'bar' : 'column' },
			xAxis: Object.assign({ categories: bq.map(function (b) { return b.key; }) }, AXIS),
			yAxis: VAXIS, legend: { enabled: false },
			tooltip: { useHTML: true, formatter: function () { var g = this.point.g; return '<b>' + esc(g.key) + '</b><br>' + qty(g.qty) + ' units<br>' + pkr(g.value) + ' · ' + num(g.lines) + ' lines'; } },
			plotOptions: { series: { cursor: 'pointer', color: '#1baf7a', borderRadius: 3, borderWidth: 0, maxPointWidth: 46, dataLabels: { enabled: true, formatter: function () { return qty(this.y); }, style: { fontWeight: '600', color: '#1f2d3a', textOutline: 'none' } }, point: { events: { click: function () { setFilter('brand', this.g.key); } } } } },
			series: [{ name: 'Pending quantity', data: bq.map(function (b) { return { y: b.qty, color: dim('brand', b.key, '#1baf7a'), g: b }; }) }]
		});

		// Ageing: one stacked column per age band, a segment per team.
		var ageRows = except('age');
		var teamOrder = sumBy(ageRows, 'team').map(function (t) { return t.key; }).sort();
		var bands = AGE_BANDS.filter(function (b) { return ageRows.some(function (r) { return r.band === b; }); });
		var cell = {};
		ageRows.forEach(function (r) { var k = r.team + '|' + r.band; cell[k] = (cell[k] || 0) + r.value; });
		chart('c-age', {
			chart: { type: 'column' },
			xAxis: Object.assign({ categories: bands }, AXIS),
			yAxis: Object.assign({}, VAXIS, { stackLabels: { enabled: true, formatter: function () { return short(this.total); }, style: { fontWeight: '600', color: '#1f2d3a', textOutline: 'none' } } }),
			legend: { enabled: true, itemStyle: { fontWeight: '500', color: '#1f2d3a', fontSize: '12px' } },
			tooltip: { shared: true, useHTML: true, formatter: function () {
				var s = '<b>' + esc(this.x) + '</b>';
				this.points.slice().reverse().forEach(function (p) { if (p.y) s += '<br><span style="color:' + p.color + '">●</span> ' + esc(p.series.name) + ': ' + pkr(p.y); });
				return s + '<br><b>Total: ' + pkr(this.points[0].total) + '</b>';
			} },
			plotOptions: { column: { stacking: 'normal', borderColor: '#fff', borderWidth: 1, maxPointWidth: 70, cursor: 'pointer', point: { events: { click: function () {
				if (this.y) openAgeSegment(this.series.name, this.category);
			} } } } },
			series: teamOrder.map(function (t) { return { name: t, color: teamColor(t), data: bands.map(function (b) { return { y: cell[t + '|' + b] || 0, color: dim('age', b, teamColor(t)) }; }) }; })
		});
		renderAgeValues(teamOrder, bands, cell);

		// Share donuts over the same rows as the bar and ageing charts: top 9 named, the rest one "Other" slice.
		shareDonut('c-brand-share', 'brand', brandGroups, 'Brand share of pending value');
		shareDonut('c-age-share', 'age', sumBy(ageRows, 'band').sort(function (a, b) { return AGE_BANDS.indexOf(a.key) - AGE_BANDS.indexOf(b.key); }), 'Pending value by waiting time');
		shareDonut('c-cust-share', 'customer', sumBy(except('customer'), 'customer').sort(byValue), 'Customer concentration of pending value');
	}

	function renderMatrix(rows) {
		var t = el('t-matrix');
		if (!rows.length) { t.innerHTML = '<tbody><tr><td class="po-empty">No pending orders match these filters.</td></tr></tbody>'; return; }
		var top = sumBy(rows, 'brand').sort(byValue).slice(0, 5).map(function (b) { return b.key; });
		var teams = sumBy(rows, 'team').sort(byValue).map(function (g) { return g.key; });
		var hasOther = rows.some(function (r) { return top.indexOf(r.brand) < 0; });
		var cols = top.concat(hasOther ? ['Others'] : []);
		var m = {}, colTot = {}, max = 0, grand = 0;
		rows.forEach(function (r) {
			var c = top.indexOf(r.brand) < 0 ? 'Others' : r.brand;
			var k = r.team + '|' + c;
			m[k] = (m[k] || 0) + r.value; colTot[c] = (colTot[c] || 0) + r.value; grand += r.value;
		});
		Object.keys(m).forEach(function (k) { if (m[k] > max) max = m[k]; });
		// Sequential shading: one hue, darker = more value. Ink flips to white on dark cells.
		var shade = function (v) {
			if (!v || !max) return '';
			var a = 0.08 + 0.72 * (v / max);
			return ' style="background:rgba(42,120,214,' + a.toFixed(2) + ');' + (a > 0.5 ? 'color:#fff;' : '') + '"';
		};
		var html = '<thead><tr><th style="text-align:left">Team</th>' + cols.map(function (c) { return '<th>' + esc(c) + '</th>'; }).join('') + '<th>Total</th></tr></thead><tbody>';
		teams.forEach(function (tm) {
			var tot = 0;
			html += '<tr><td><span class="po-swatch" style="background:' + teamColor(tm) + '"></span>' + esc(tm) + '</td>';
			cols.forEach(function (c) {
				var v = m[tm + '|' + c] || 0; tot += v;
				html += '<td class="num' + (c !== 'Others' ? ' po-cell' : '') + '"' + shade(v) + (c !== 'Others' ? ' data-team="' + esc(tm) + '" data-brand="' + esc(c) + '" title="' + esc(tm + ' · ' + c + ': ' + pkr(v)) + '"' : ' title="' + esc(tm + ' · other brands: ' + pkr(v)) + '"') + '>' + (v ? num(v) : '–') + '</td>';
			});
			html += '<td class="num"><strong>' + num(tot) + '</strong></td></tr>';
		});
		html += '</tbody><tfoot><tr><td>Total</td>' + cols.map(function (c) { return '<td class="num">' + num(colTot[c] || 0) + '</td>'; }).join('') + '<td class="num">' + num(grand) + '</td></tr></tfoot>';
		t.innerHTML = html;
	}

	function renderCustomers(rows) {
		var t = el('t-customers');
		var g = sumBy(rows, 'customer').sort(byValue);
		var shown = ranked('t-customers', g);
		if (!g.length) { t.innerHTML = '<tbody><tr><td class="po-empty">No pending orders match these filters.</td></tr></tbody>'; return; }
		var total = g.reduce(function (s, x) { return s + x.value; }, 0);
		t.innerHTML = '<thead><tr><th>Customer</th><th class="num">Cases</th><th class="num">Lines</th><th class="num">Pending value</th><th class="num">Share</th><th class="num">Oldest (days)</th></tr></thead><tbody>' +
			shown.map(function (x) {
				return '<tr class="po-click" data-k="customer" data-v="' + esc(x.key) + '"><td>' + esc(x.key) + '</td><td class="num">' + num(x.caseCount) + '</td><td class="num">' + num(x.lines) + '</td><td class="num">' + num(x.value) + '</td><td class="num">' + (total ? (x.value / total * 100).toFixed(1) : '0.0') + '%</td><td class="num">' + ageBadge(x.maxAge) + '</td></tr>';
			}).join('') + '</tbody>' +
			(g.length > shown.length ? '<tfoot><tr><td colspan="3">' + num(g.length - shown.length) + ' more customers</td><td class="num">' + num(g.slice(shown.length).reduce(function (s, x) { return s + x.value; }, 0)) + '</td><td colspan="2"></td></tr></tfoot>' : '');
	}

	function renderPeople(rows) {
		var t = el('t-people');
		var g = sumBy(rows, 'salesperson', function (x, r) { x.team = r.team; }).sort(byValue);
		if (!g.length) { t.innerHTML = '<tbody><tr><td class="po-empty">No pending orders match these filters.</td></tr></tbody>'; return; }
		var T = { cases: 0, lines: 0, qty: 0, value: 0, cost: 0, costValue: 0, costLines: 0 };
		var head = '<thead><tr><th>Salesperson</th><th>Team</th><th class="num">Cases</th><th class="num">Lines</th><th class="num">Pending qty</th><th class="num">Pending value</th>' + (WITH_COST ? '<th class="num">Margin</th>' : '') + '<th class="num">Average age</th><th class="num">Oldest</th></tr></thead>';
		var body = g.map(function (x) {
			T.cases += x.caseCount; T.lines += x.lines; T.qty += x.qty; T.value += x.value; T.cost += x.cost; T.costValue += x.costValue; T.costLines += x.costLines;
			return '<tr class="po-click" data-k="salesperson" data-v="' + esc(x.key) + '"><td>' + esc(x.key) + '</td><td><span class="po-swatch" style="background:' + teamColor(x.team) + '"></span>' + esc(x.team) + '</td><td class="num">' + num(x.caseCount) + '</td><td class="num">' + num(x.lines) + '</td><td class="num">' + qty(x.qty) + '</td><td class="num">' + num(x.value) + '</td>' +
				(WITH_COST ? '<td class="num"' + (x.costLines < x.lines ? ' title="Cost known for ' + x.costLines + ' of ' + x.lines + ' lines"' : '') + '>' + (x.costLines ? num(x.costValue - x.cost) : '—') + '</td>' : '') +
				'<td class="num">' + (x.ageN ? num(x.ageSum / x.ageN) + ' d' : '—') + '</td><td class="num">' + ageBadge(x.maxAge) + '</td></tr>';
		}).join('');
		t.innerHTML = head + '<tbody>' + body + '</tbody><tfoot><tr><td colspan="2">Total</td><td class="num">' + num(T.cases) + '</td><td class="num">' + num(T.lines) + '</td><td class="num">' + qty(T.qty) + '</td><td class="num">' + num(T.value) + '</td>' + (WITH_COST ? '<td class="num">' + (T.costLines ? num(T.costValue - T.cost) : '—') + '</td>' : '') + '<td colspan="2"></td></tr></tfoot>';
	}

	// By sales case: one row per case with its items underneath, like the case > item pivot in the staff spreadsheet.
	var CS = { sort: 'value', open: {}, show: 25, rows: [] };
	function caseGroups(rows) {
		var g = sumBy(rows, 'case', function (x, r) {
			(x.items || (x.items = [])).push(r);
			x.customer = r.customer; x.salesperson = r.salesperson; x.team = r.team; x.poDate = r.poDate; x.age = r.age;
		});
		var byCase = function (a, b) { return String(a.key).localeCompare(String(b.key), undefined, { numeric: true }); };
		if (CS.sort === 'age') g.sort(function (a, b) { return (b.age == null ? -1 : b.age) - (a.age == null ? -1 : a.age) || b.value - a.value || byCase(a, b); });
		else if (CS.sort === 'case') g.sort(byCase);
		else g.sort(byValue);
		g.forEach(function (x) { x.items.sort(function (a, b) { return b.value - a.value || String(a.stockid).localeCompare(String(b.stockid)); }); });
		return g;
	}
	function renderCases(rows) {
		if (rows) CS.rows = rows;
		var t = el('t-cases'), more = el('cs-more');
		var g = caseGroups(CS.rows);
		el('po-cases-count').textContent = num(g.length) + ' case' + (g.length === 1 ? '' : 's');
		if (!g.length) { t.innerHTML = '<tbody><tr><td class="po-empty">No pending orders match these filters.</td></tr></tbody>'; more.innerHTML = ''; el('cs-expand').style.display = 'none'; return; }
		var shown = g.slice(0, CS.show);
		var allOpen = shown.every(function (x) { return CS.open[x.key]; });
		var exp = el('cs-expand');
		exp.style.display = '';
		exp.textContent = allOpen ? 'Close all' : 'Open all shown';
		var T = { lines: 0, qty: 0, value: 0, cost: 0, costValue: 0, costLines: 0 };
		g.forEach(function (x) { T.lines += x.lines; T.qty += x.qty; T.value += x.value; T.cost += x.cost; T.costValue += x.costValue; T.costLines += x.costLines; });
		var marginCell = function (lines, costLines, costValue, cost) {
			return WITH_COST ? '<td class="num"' + (costLines < lines ? ' title="Cost known for ' + costLines + ' of ' + lines + ' lines"' : '') + '>' + (costLines ? num(costValue - cost) : '—') + '</td>' : '';
		};
		var head = '<thead><tr><th>Sales case</th><th>Customer</th><th>Salesperson</th><th>Team</th><th>PO date</th><th class="num">Age (days)</th><th class="num">Lines</th><th class="num">Pending qty</th><th class="num"><abbr title="Current quantity on hand across all locations">QOH</abbr></th><th class="num">Pending value</th>' + (WITH_COST ? '<th class="num">Margin</th>' : '') + '</tr></thead>';
		var body = shown.map(function (x) {
			var open = !!CS.open[x.key];
			var h = '<tr class="po-case' + (open ? ' open' : '') + '" data-case="' + esc(x.key) + '"><td><button type="button" class="po-tog" aria-expanded="' + open + '" aria-label="' + (open ? 'Close' : 'Open') + ' case ' + esc(x.key) + '"><i class="fa fa-caret-' + (open ? 'down' : 'right') + '" aria-hidden="true"></i></button>' + caseLink(x.key) + '</td>' +
				'<td>' + esc(x.customer) + '</td><td>' + esc(x.salesperson) + '</td><td class="nw"><span class="po-swatch" style="background:' + teamColor(x.team) + '"></span>' + esc(x.team) + '</td>' +
				'<td class="nw">' + (x.poDate ? dmy(x.poDate) : '—') + '</td><td class="num">' + ageBadge(x.age) + '</td><td class="num">' + num(x.lines) + '</td><td class="num">' + qty(x.qty) + '</td><td></td><td class="num"><strong>' + num(x.value) + '</strong></td>' +
				marginCell(x.lines, x.costLines, x.costValue, x.cost) + '</tr>';
			if (open) x.items.forEach(function (r) {
				h += '<tr class="po-sub"><td>' + esc(r.stockid) + '</td><td colspan="4">' + esc([r.brand, r.partNo, r.description].filter(function (v) { return v; }).join(' · ')) + '</td>' +
					'<td class="num" colspan="2">' + qty(r.qtyPo) + ' ordered, ' + qty(r.qtyDc) + ' delivered · @ ' + num(r.unitPrice) + '</td><td class="num">' + qty(r.qtyPending) + '</td><td class="num">' + qty(r.qtyOnHand) + '</td><td class="num">' + num(r.value) + '</td>' +
					marginCell(1, r.cost == null ? 0 : 1, r.value, r.cost || 0) + '</tr>';
			});
			return h;
		}).join('');
		t.innerHTML = head + '<tbody>' + body + '</tbody><tfoot><tr><td colspan="6">Total, ' + num(g.length) + ' case' + (g.length === 1 ? '' : 's') + '</td><td class="num">' + num(T.lines) + '</td><td class="num">' + qty(T.qty) + '</td><td></td><td class="num">' + num(T.value) + '</td>' + marginCell(T.lines, T.costLines, T.costValue, T.cost) + '</tr></tfoot>';
		var left = g.length - shown.length;
		more.innerHTML = left > 0 ? 'Showing ' + num(shown.length) + ' of ' + num(g.length) + ' cases. <button type="button" class="po-link-btn" data-more="25">Show ' + Math.min(25, left) + ' more</button>' + (left > 25 ? ' · <button type="button" class="po-link-btn" data-more="all">Show all</button>' : '') : '';
	}

	var LINE_COLS = [
		{ k: 'case', t: 'Sales case', cls: 'nw', r: function (v, type) { return type === 'display' ? caseLink(v) : v; } },
		{ k: 'poDate', t: 'PO date', cls: 'nw', r: function (v, type) { return type === 'display' ? (v ? dmy(v) : '—') : (v || ''); } },
		{ k: 'age', t: 'Age (days)', num: 1, r: function (v, type) { return type === 'display' ? ageBadge(v) : (v == null ? -1 : v); } },
		{ k: 'brand', t: 'Brand' },
		{ k: 'partNo', t: 'Part no.' },
		{ k: 'description', t: 'Description', cls: 'desc' },
		{ k: 'customer', t: 'Customer' },
		{ k: 'team', t: 'Team', cls: 'nw' },
		{ k: 'salesperson', t: 'Salesperson' },
		{ k: 'qtyPo', t: 'PO qty', num: 1, r: function (v, type) { return type === 'display' ? qty(v) : v; } },
		{ k: 'qtyDc', t: 'Delivered', num: 1, r: function (v, type) { return type === 'display' ? qty(v) : v; } },
		{ k: 'qtyPending', t: 'Pending qty', num: 1, r: function (v, type) { return type === 'display' ? '<strong>' + qty(v) + '</strong>' : v; } },
		{ k: 'unitPrice', t: 'Unit price', num: 1, r: function (v, type) { return type === 'display' ? num(v) : v; } },
		{ k: 'value', t: 'Pending value', num: 1, r: function (v, type) { return type === 'display' ? '<strong>' + num(v) + '</strong>' : v; } }
	];
	if (WITH_COST) LINE_COLS.push(
		{ k: 'cost', t: 'Pending cost', num: 1, r: function (v, type) { return type === 'display' ? num(v) : v; } },
		{ k: 'margin', t: 'Margin', num: 1, r: function (v, type) { return type === 'display' ? num(v) : v; } }
	);

	function renderLines(rows) {
		el('po-lines-count').textContent = num(rows.length) + ' lines · newest PO first';
		if (!window.jQuery || !jQuery.fn.DataTable) { el('po-lines').innerHTML = '<tbody><tr><td class="po-empty">The line table could not load.</td></tr></tbody>'; return; }
		if (!linesTable) {
			linesTable = jQuery('#po-lines').DataTable({
				data: [], deferRender: true, pageLength: 25, lengthMenu: [[10, 25, 50, 100, -1], [10, 25, 50, 100, 'All']],
				order: [[1, 'desc'], [0, 'asc']], dom: 'rtlip', autoWidth: false,
				language: { emptyTable: 'No pending orders match these filters.', info: 'Lines _START_ to _END_ of _TOTAL_' },
				columns: LINE_COLS.map(function (c) {
					return { title: c.t, data: c.k, className: (c.num ? 'num' : '') + (c.cls ? ' ' + c.cls : ''), render: c.r || function (v, type) { return type === 'display' ? esc(v) : v; } };
				})
			});
		}
		linesTable.clear().rows.add(rows).draw();
	}

	function apply() {
		var rows = filtered();
		fillSelects();
		renderChips();
		renderKpis(rows);
		renderCharts(rows);
		renderMatrix(rows);
		renderCustomers(rows);
		renderPeople(rows);
		CS.show = 25;
		renderCases(rows);
		renderLines(rows);
		syncUrl();
	}

	/* ------------------------------------------------------------ CSV */
	function csv() {
		var rows = filtered();
		var cols = [['case', 'Sales case'], ['poDate', 'PO date'], ['age', 'Age (days)'], ['brand', 'Brand'], ['stockid', 'Stock code'], ['partNo', 'Part no.'], ['description', 'Description'],
			['customer', 'Customer'], ['location', 'Location'], ['salesperson', 'Salesperson'], ['team', 'Team'], ['qtyQuoted', 'Quoted qty'], ['qtyPo', 'PO qty'], ['qtyDc', 'Delivered qty'],
			['qtyPending', 'Pending qty'], ['unitPrice', 'Unit selling price'], ['value', 'Pending sales value']];
		if (WITH_COST) cols.push(['unitCost', 'Unit cost'], ['cost', 'Pending cost'], ['margin', 'Margin']);
		var q = function (v) { v = v == null ? '' : String(v); return /[",\n\r]/.test(v) ? '"' + v.replace(/"/g, '""') + '"' : v; };
		var out = [cols.map(function (c) { return q(c[1]); }).join(',')].concat(rows.map(function (r) { return cols.map(function (c) { return q(r[c[0]]); }).join(','); }));
		var blob = new Blob(['﻿' + out.join('\r\n')], { type: 'text/csv;charset=utf-8' });
		var a = document.createElement('a');
		a.href = URL.createObjectURL(blob);
		a.download = 'pending-orders-' + generatedAt.substr(0, 10) + '.csv';
		document.body.appendChild(a); a.click();
		setTimeout(function () { URL.revokeObjectURL(a.href); a.remove(); }, 500);
	}

	/* ------------------------------------------------------------ load */
	function load() {
		el('po-loading').style.display = '';
		el('po-errors').innerHTML = '';
		syncUrl();
		fetch('pendingOrdersDashboard.php?data=1&' + periodQuery(), { credentials: 'same-origin', cache: 'no-store' })
			.then(function (r) { if (!r.ok) throw new Error('The server answered ' + r.status + '.'); return r.json(); })
			.then(function (d) {
				if (d.error) throw new Error(d.error);
				generatedAt = d.generatedAt;
				PERIOD = d.period || { from: el('p-from').value, to: el('p-to').value };
				ALL = d.rows.map(function (a) {
					var o = {};
					d.cols.forEach(function (c, i) { o[c] = a[i]; });
					o.band = band(o.age);
					o.margin = o.cost == null ? null : Math.round((o.value - o.cost) * 100) / 100;
					return o;
				});
				// Fixed team colours, by team name, so a filter never repaints a team.
				var names = {};
				ALL.forEach(function (r) { names[r.team] = 1; });
				Object.keys(names).filter(function (t) { return t !== 'Unassigned'; }).sort().forEach(function (t, i) { TEAM_COLOR[t] = i < SERIES.length ? SERIES[i] : GREY; });
				TEAM_COLOR.Unassigned = GREY;

				var p = String(d.generatedAt).split(' ');
				var dt = new Date(p[0] + 'T' + (p[1] || '00:00:00'));
				el('po-asof').textContent = isNaN(dt) ? d.generatedAt : dt.toLocaleDateString('en-GB', { day: 'numeric', month: 'short', year: 'numeric' }) + ', ' + (p[1] || '').substr(0, 5);

				if (d.errors && d.errors.length) {
					el('po-errors').innerHTML = '<div class="po-err"><strong>Some data could not be read, so figures may be incomplete:</strong> ' + d.errors.map(function (x) { return esc(x.figure); }).join(', ') + '. Refresh to try again.</div>';
				}
				el('po-notes').innerHTML = d.notes && d.notes.length ? '<details class="po-notes"><summary><i class="fa fa-info-circle"></i> ' + d.notes.length + ' data note' + (d.notes.length === 1 ? '' : 's') + '</summary><ul>' + d.notes.map(function (n) { return '<li>' + esc(n) + '</li>'; }).join('') + '</ul></details>' : '';

				el('po-loading').style.display = 'none';
				el('po-content').style.display = '';
				apply();
			})
			.catch(function (err) {
				el('po-loading').style.display = 'none';
				el('po-errors').innerHTML = '<div class="po-err"><strong>The dashboard could not load.</strong> ' + esc(err.message) + '</div>';
			});
	}

	// Filters from the address bar, so a filtered view can be shared.
	(function () {
		var s = window.location.search.replace(/^\?/, '');
		if (!s) return;
		s.split('&').forEach(function (pair) {
			var i = pair.indexOf('='); if (i < 0) return;
			var k = pair.substr(0, i), v = decodeURIComponent(pair.substr(i + 1).replace(/\+/g, ' '));
			if (KEYS.indexOf(k) >= 0 && v) F[k] = v;
			if (k === 'q' && v) { F.q = v.toLowerCase(); el('f-q').value = v; }
		});
	})();

	KEYS.forEach(function (k) { el('f-' + k).addEventListener('change', function () { F[k] = this.value === '' ? null : this.value; apply(); }); });
	var qTimer = null;
	el('f-q').addEventListener('input', function () { var v = this.value; clearTimeout(qTimer); qTimer = setTimeout(function () { F.q = v.trim().toLowerCase(); apply(); }, 250); });
	el('po-chips').addEventListener('click', function (e) {
		var k = e.target.getAttribute('data-clear'); if (!k) return;
		if (k === 'all') { KEYS.forEach(function (x) { F[x] = null; }); F.q = ''; el('f-q').value = ''; }
		else if (k === 'q') { F.q = ''; el('f-q').value = ''; }
		else F[k] = null;
		apply();
	});
	el('t-matrix').addEventListener('click', function (e) {
		var td = e.target.closest('td.po-cell'); if (!td) return;
		var tm = td.getAttribute('data-team'), br = td.getAttribute('data-brand');
		var same = F.team === tm && F.brand === br;
		F.team = same ? null : tm; F.brand = same ? null : br; apply();
	});
	el('t-age-values').addEventListener('click', function (e) {
		var button = e.target.closest('button[data-band]');
		if (button) openAgeSegment(button.dataset.team, button.dataset.band);
	});
	['t-customers', 't-people'].forEach(function (id) {
		el(id).addEventListener('click', function (e) { var tr = e.target.closest('tr.po-click'); if (tr) setFilter(tr.getAttribute('data-k'), tr.getAttribute('data-v')); });
	});
	Object.keys(showAllRankings).forEach(function (id) {
		el(id + '-toggle').addEventListener('click', function () {
			showAllRankings[id] = !showAllRankings[id];
			var rows = filtered();
			if (id === 't-customers') renderCustomers(rows); else renderCharts(rows);
			el(id + '-list').scrollTop = 0;
		});
	});
	el('t-cases').addEventListener('click', function (e) {
		if (e.target.closest('a')) return; // the case number opens the case itself
		var tr = e.target.closest('tr.po-case'); if (!tr) return;
		var k = tr.getAttribute('data-case');
		if (CS.open[k]) delete CS.open[k]; else CS.open[k] = 1;
		renderCases();
	});
	el('cs-sort').addEventListener('change', function () { CS.sort = this.value; renderCases(); });
	el('cs-expand').addEventListener('click', function () {
		var shown = caseGroups(CS.rows).slice(0, CS.show);
		var allOpen = shown.every(function (x) { return CS.open[x.key]; });
		shown.forEach(function (x) { if (allOpen) delete CS.open[x.key]; else CS.open[x.key] = 1; });
		renderCases();
	});
	el('cs-more').addEventListener('click', function (e) {
		var m = e.target.getAttribute('data-more'); if (!m) return;
		CS.show = m === 'all' ? Infinity : CS.show + 25;
		renderCases();
	});
	el('po-refresh').addEventListener('click', load);
	// Period: presets fill the dates; any change reloads from the ERP.
	function iso(d) { return d.getFullYear() + '-' + ('0' + (d.getMonth() + 1)).slice(-2) + '-' + ('0' + d.getDate()).slice(-2); }
	function presetFor(f, t) {
		var now = new Date(), y = now.getFullYear(), l = new Date(now); l.setFullYear(y - 1); l.setDate(l.getDate() + 1);
		if (!f && !t) return 'all';
		if (!t && f === y + '-01-01') return 'ytd';
		if (!t && f === iso(l)) return 'last12';
		return 'custom';
	}
	el('p-range').value = presetFor(el('p-from').value, el('p-to').value);
	el('p-range').addEventListener('change', function () {
		var now = new Date(), v = this.value;
		if (v === 'ytd') { el('p-from').value = now.getFullYear() + '-01-01'; el('p-to').value = ''; }
		else if (v === 'last12') { var l = new Date(now); l.setFullYear(now.getFullYear() - 1); l.setDate(l.getDate() + 1); el('p-from').value = iso(l); el('p-to').value = ''; }
		else if (v === 'all') { el('p-from').value = ''; el('p-to').value = ''; }
		if (v !== 'custom') load();
	});
	['p-from', 'p-to'].forEach(function (id) { el(id).addEventListener('change', function () { el('p-range').value = presetFor(el('p-from').value, el('p-to').value); load(); }); });
	el('po-csv').addEventListener('click', csv);
	if (window.UIKit) {
		UIKit.context(function () { return { title: 'Pending Orders Dashboard', filters: ALL.length || generatedAt ? appliedFilters() : [] }; });
		// Summary tables only: the line list is a paginated DataTable with its own CSV button, and the case list pages itself.
		UIKit.tables('#po-app #t-matrix, #po-app #t-customers, #po-app #t-people, #po-app #t-age-values');
	}
	el('po-print').addEventListener('click', function () { window.print(); });
	window.addEventListener('resize', function () { Object.keys(charts).forEach(function (k) { if (charts[k]) charts[k].reflow(); }); });
	load();
})();
</script>
<?php include_once('../v3/includes/footer.php'); ?>
