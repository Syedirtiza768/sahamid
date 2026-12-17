<?php

include('includes/session.inc');
	if(!userHasPermission($db, 'csv_crv_items_filter')) {

			header("Location: /sahamid/v2/reportLinks.php");
			exit;
		}

	// Results are only produced from the filter form (POST with FormID)
	if (!isset($_POST['startdate']) OR !isset($_POST['enddate'])) {
		header("Location: csvcrvitemsfilter.php");
		exit;
	}

	$startdate = $_POST['startdate'];
	$enddate = $_POST['enddate'];
	if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $startdate) OR !preg_match('/^\d{4}-\d{2}-\d{2}$/', $enddate)) {
		die('Enter a valid start and end date.');
	}

	// Channel is a shop-sale payment type: CRV or CSV (both when blank)
	$channel = isset($_POST['channel']) ? strtoupper(trim($_POST['channel'])) : '';
	if (!in_array($channel, array('', 'CRV', 'CSV'), true)) {
		die('Choose CRV, CSV or both.');
	}
	$channelSQL = ($channel === '') ? "UPPER(shopsale.payment) IN ('CRV','CSV')" : "UPPER(shopsale.payment) = '" . $channel . "'";

	$customerInput = isset($_POST['customer']) ? trim($_POST['customer']) : '';
	$salespersonInput = isset($_POST['salesperson']) ? trim($_POST['salesperson']) : '';
	$customer = mysqli_real_escape_string($db, $customerInput);
	$salesperson = mysqli_real_escape_string($db, $salespersonInput);

	// One row per shop-sale component (shopsalesitems) per selling line (shopsalelines).
	// Lines with no component are listed too, so every sold line appears once or more.
	// Component Subtotal uses the rate saved on the component; Line Sale Value is what the
	// customer was charged for the line after header discounts, which is what the edit
	// screen's internal discount is meant to make the components add up to
	// (see docs/BI_RECONCILIATION_SHOP_SALES.md).
	// shopsalesitems has no index on orderno/lineno, so components are joined to their line
	// by the line's primary key, and lines without components are added in a second query.
	$lineColumns = "shopsale.orderno,
		UPPER(shopsale.payment) AS channel,
		shopsale.orddate,
		shopsale.due,
		shopsale.salesman,
		shopsale.discount AS headerdiscount,
		shopsale.discountPKR AS headerdiscountpkr,
		debtorsmaster.name AS customer,
		ordertotals.gross AS ordergross,
		shopsalelines.id AS lineid,
		shopsalelines.description AS linedescription,
		shopsalelines.quantity AS lineqty,
		shopsalelines.price AS lineprice,
		linecomponents.unitsubtotal,
		linecomponents.unsaveddiscount";

	$headerJoins = "INNER JOIN shopsale ON shopsale.orderno = shopsalelines.orderno
		INNER JOIN debtorsmaster ON debtorsmaster.debtorno = shopsale.debtorno
		INNER JOIN (SELECT orderno, SUM(quantity * price) AS gross
			FROM shopsalelines
			GROUP BY orderno) AS ordertotals ON ordertotals.orderno = shopsale.orderno
		LEFT JOIN (SELECT orderno, lineno,
				SUM(quantity * rate * (1 - discountpercent / 100)) AS unitsubtotal,
				SUM(rate <= 1 AND discountpercent = 0) AS unsaveddiscount
			FROM shopsalesitems
			GROUP BY orderno, lineno) AS linecomponents ON (linecomponents.orderno = shopsalelines.orderno AND linecomponents.lineno = shopsalelines.id)";

	$filterSQL = "WHERE shopsale.complete = 1
		AND " . $channelSQL . "
		AND shopsale.orddate BETWEEN '" . mysqli_real_escape_string($db, $startdate) . "' AND '" . mysqli_real_escape_string($db, $enddate) . "'
		AND debtorsmaster.name LIKE '%" . $customer . "%'
		AND shopsale.salesman LIKE '%" . $salesperson . "%'";

	$SQL = "SELECT " . $lineColumns . ",
		shopsalesitems.id AS componentid,
		shopsalesitems.rate,
		shopsalesitems.discountpercent,
		stockmaster.stockid,
		stockmaster.mnfCode,
		stockmaster.mnfpno,
		stockmaster.description,
		manufacturers.manufacturers_name,
		stockmaster.materialcost AS catalogcost,
		(shopsalesitems.quantity * shopsalelines.quantity) AS qty,
		(shopsalesitems.quantity * shopsalesitems.rate * (1 - shopsalesitems.discountpercent / 100) * shopsalelines.quantity) AS subtotal
		FROM shopsalesitems
		INNER JOIN shopsalelines ON (shopsalelines.orderno = shopsalesitems.orderno AND shopsalelines.id = shopsalesitems.lineno)
		" . $headerJoins . "
		LEFT JOIN stockmaster ON stockmaster.stockid = shopsalesitems.stockid
		LEFT JOIN manufacturers ON manufacturers.manufacturers_id = stockmaster.brand
		" . $filterSQL . "
		UNION ALL
		SELECT " . $lineColumns . ",
		NULL AS componentid, NULL AS rate, NULL AS discountpercent,
		NULL AS stockid, NULL AS mnfCode, NULL AS mnfpno, NULL AS description,
		NULL AS manufacturers_name, NULL AS catalogcost, NULL AS qty, NULL AS subtotal
		FROM shopsalelines
		" . $headerJoins . "
		" . $filterSQL . "
		AND linecomponents.lineno IS NULL
		ORDER BY orderno, lineid, componentid";

	$result = mysqli_query($db, $SQL) or die('Could not load CSV / CRV items.');

	// A line passes when its components add up to its sale value within PKR 1
	$checkTolerance = 1;
	$checkLabels = array(
		'ok'          => 'OK',
		'unattached'  => 'No component attached',
		'unsaved'     => 'Cost 0 or 1.00, discount not saved',
		'above'       => 'Components above sale',
		'below'       => 'Components below sale'
	);

	$data = [];
	$subtotalTotal = 0;
	$saleTotal = 0;
	$lineChecks = array_fill_keys(array_keys($checkLabels), 0);
	$seenLines = [];
	while($row = mysqli_fetch_assoc($result)){
		// Spread header discounts over lines in proportion to their value, as the edit screen does
		$netFactor = ($row['ordergross'] != 0)
			? ($row['ordergross'] * (1 - $row['headerdiscount'] / 100) - $row['headerdiscountpkr']) / $row['ordergross']
			: 1;
		$row['linesale'] = $row['lineqty'] * $row['lineprice'] * $netFactor;

		if ($row['unitsubtotal'] === null) {
			$row['check'] = 'unattached';
		} else {
			$difference = $row['unitsubtotal'] * $row['lineqty'] - $row['linesale'];
			if (abs($difference) <= $checkTolerance) {
				$row['check'] = 'ok';
			} elseif ($row['unsaveddiscount'] > 0) {
				$row['check'] = 'unsaved';
			} else {
				$row['check'] = ($difference > 0) ? 'above' : 'below';
			}
		}

		if (!isset($seenLines[$row['lineid']])) {
			$seenLines[$row['lineid']] = true;
			$saleTotal += $row['linesale'];
			$lineChecks[$row['check']]++;
		}

		$data[] = $row;
		$subtotalTotal += $row['subtotal'];
	}

	if (!isset($RootPath)){
		$RootPath = dirname(htmlspecialchars($_SERVER['PHP_SELF']));
		if ($RootPath == '/' OR $RootPath == "\\") {
			$RootPath = '';
		}
	}

	$StrictXHTML=False;

	if (!headers_sent()){
		if ($StrictXHTML) {
			header('Content-type: application/xhtml+xml; charset=utf-8');
		} else {
			header('Content-type: text/html; charset=utf-8');
		}
	}
	echo '<!DOCTYPE html PUBLIC "-//W3C//DTD XHTML 1.0 Strict//EN"
			"http://www.w3.org/TR/xhtml1/DTD/xhtml1-strict.dtd">';

	echo '<html xmlns="http://www.w3.org/1999/xhtml"><head><title> S A HAMID ERP</title>';
	if ($StrictXHTML) {
		echo '<meta http-equiv="Content-Type" content="application/xhtml+xml; charset=utf-8" />';
	} else {
		echo '<meta http-equiv="Content-Type" content="application/html; charset=utf-8" />';
	}
	echo '<link href="' . $RootPath . '/css/'. $_SESSION['Theme'] .'/default.css" rel="stylesheet" type="text/css" />';
	echo '<link href="' . $RootPath . '/css/'. $_SESSION['Theme'] .'/foundation.css" rel="stylesheet" type="text/css" />';

	echo '<script type="text/javascript" src = "'.$RootPath.'/javascripts/MiscFunctions.js"></script>';
?>

	<meta name="viewport" content="initial-scale=1.0, maximum-scale=2.0">
	<link rel="stylesheet" type="text/css" href="media/css/jquery.dataTables.css">
	<link rel="stylesheet" type="text/css" href="media/css/buttons.dataTables.css">

	<script type="text/javascript" language="javascript" src="includes/jquery.js"></script>
	<script type="text/javascript" language="javascript" src="media/js/jquery.dataTables.js?v=20261217"></script>
	<script type="text/javascript" src="extensions/responsive/js/dataTables.responsive.min.js"></script>
	<script type="text/javascript" language="javascript" src="media/js/dataTables.buttons.js"></script>
	<script type="text/javascript" language="javascript" src="media/js/jszip.min.js"></script>
	<script type="text/javascript" language="javascript" src="media/js/buttons.html5.js"></script>

	<script type="text/javascript" language="javascript" class="init">
	$(document).ready(function() {
		$('#example').DataTable({
			"processing": true,
			responsive: true,
			"lengthMenu": [[10, 25, 50, 100, -1], [10, 25, 50, 100, "All"]],
			"dom": 'Blfrtip',
			"buttons": [
				'copyHtml5',
				'excelHtml5',
				'csvHtml5'
			]
		});
	});
	</script>
<?php
	echo '</head>';


	echo '<body>';
	echo '<input type="hidden" name="Lang" id="Lang" value="'.$Lang.'" />';

    echo '<div id="CanvasDiv">';
	echo '<div id="HeaderDiv">';
	echo '<div id="HeaderWrapDiv">';

		echo '<div id="AppInfoDiv">'; //===HJ===
			echo '<div id="AppInfoCompanyDiv">';
				echo '<img src="'.$RootPath.'/css/'.$Theme.'/images/company.png" title="'._('Company').'" alt="'._('Company').'"/>' . stripslashes($_SESSION['CompanyRecord']['coyname']);
			echo '</div>';
			echo '<div id="AppInfoUserDiv">';
				echo '<a href="#"><img src="'.$RootPath.'/css/'.$Theme.'/images/user.png" title="User" alt="'._('User').'"/>' . stripslashes($_SESSION['UsersRealName']) . '</a>';
			echo '</div>';
			echo '<div id="AppInfoModuleDiv">';
				echo 'CSV / CRV Items';
			echo '</div>';
		echo '</div>'; // AppInfoDiv


		echo '<div id="QuickMenuDiv" style = "padding-right:250px;"><ul>';

		echo '<li><a href="'.$RootPath.'/index.php">' . _('Main Menu') . '</a></li>';

		if (count($_SESSION['AllowedPageSecurityTokens'])>1){

			echo '<li><a href="'.$RootPath.'/SelectProduct.php">' ._('Items')     . '</a></li>';

		}

		echo '<li><a href="'.$RootPath.'/Logout.php" onclick="return confirm(\''._('Are you sure you wish to logout?').'\');">' . _('Logout') . '</a></li>';

		echo '</ul></div>'; // QuickMenuDiv

	echo '</div>'; // HeaderWrapDiv
	echo '</div>'; // Headerdiv
	echo '<div id="BodyDiv">';
	echo '<div id="BodyWrapDiv">';

	$channelLabel = ($channel === '') ? 'CRV and CSV' : $channel;

	// Shared dashboard kit (docs/ui-kit/README.md): this page is in the app root, so the kit lives under $RootPath/v2/.
	echo '<link rel="stylesheet" href="' . $RootPath . '/v2/assets/bower_components/font-awesome/css/font-awesome.min.css" />';
	$uiKitBase = $RootPath . '/';
	include(__DIR__ . '/v2/includes/uiKit.php');
	echo '<style>
	.cc-page{padding:10px 12px}
	.cc-page .cc-card{padding:12px 14px;margin:0 0 14px}
	.cc-page .cc-card > table{margin:0 0 10px}
	.cc-page .cc-kpis{display:flex;flex-wrap:wrap;gap:10px;margin:0 0 4px}
	.cc-page .cc-kpi{flex:1 1 160px;padding:10px 12px}
	.cc-page .cc-kpi .uk-skin-kpi-label,.cc-page .cc-kpi .uk-skin-kpi-value{display:block}
	.cc-page .cc-kpi .uk-skin-kpi-value{font-size:20px;font-weight:600;line-height:1.3}
	.cc-page #example thead th,.cc-page #example tfoot th{background-color:#e9f1fa;color:#183a5c;font-weight:600}
	.cc-page .cc-donut-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(300px,1fr));gap:14px;margin:0 0 14px}
	.cc-page .cc-donut-card{margin:0;min-width:0}
	.cc-page .cc-donut-sub{margin:2px 0 2px;color:#74828f;font-size:12px}
	.cc-page .cc-donut-note{margin:4px 0;padding:5px 8px;border-radius:4px;background:#fff8e8;color:#916a24;font-size:11px}
	.cc-page .cc-donut{height:300px}
	.cc-page .cc-slice-bar{display:flex;flex-wrap:wrap;align-items:center;gap:8px;margin:0 0 10px;padding:7px 10px;border-radius:6px;background:#eef5fc;color:#183a5c;font-size:12px}
	.cc-page .cc-slice-bar[hidden]{display:none}
	.cc-page .cc-slice-bar button{border:1px solid #b7cde3;background:#fff;color:#1a68b2;border-radius:4px;padding:3px 9px;font-size:12px;cursor:pointer}
	</style>';

	echo '<div class="uk-page cc-page" id="cc-page">';
	echo '<div class="uk-skin-card cc-card"><h2 class="uk-skin-title">CSV / CRV shop-sale items</h2>';
	echo '<h4 class="uk-skin-section">Filters</h4>'.
	'<table border=1><tr><td colspan="2">Between: '.htmlspecialchars($startdate).' AND '.htmlspecialchars($enddate).'</td></tr>'.
	'<tr><td>Channel: '.htmlspecialchars($channelLabel).'</td><td>Customer: '.htmlspecialchars($customerInput).'</td></tr>'.
	'<tr><td colspan="2">SalesPerson: '.htmlspecialchars($salespersonInput).'</td></tr></table>';

	echo '<div class="uk-applied" id="cc-applied"></div>';

	// Totals for the chosen period and filters, as KPI tiles
	$periodLine = '<span class="uk-kpi-period">'.htmlspecialchars($startdate).' → '.htmlspecialchars($enddate).'</span>';
	echo '<div class="cc-kpis">'.
		'<div class="uk-skin-card cc-kpi"><span class="uk-skin-kpi-label">Rows</span><span class="uk-skin-kpi-value">'.count($data).'</span>'.$periodLine.'</div>'.
		'<div class="uk-skin-card cc-kpi"><span class="uk-skin-kpi-label">Lines</span><span class="uk-skin-kpi-value">'.count($seenLines).'</span>'.$periodLine.'</div>'.
		'<div class="uk-skin-card cc-kpi"><span class="uk-skin-kpi-label">Line Sale Value</span><span class="uk-skin-kpi-value">'.number_format($saleTotal, 2).'</span>'.$periodLine.'</div>'.
		'<div class="uk-skin-card cc-kpi"><span class="uk-skin-kpi-label">Component Subtotal</span><span class="uk-skin-kpi-value">'.number_format($subtotalTotal, 2).'</span>'.$periodLine.'</div>'.
		'</div>';
	echo '</div>'; // filters and totals card

	echo '<div class="uk-skin-card cc-card"><h3 class="uk-skin-title">Line check</h3>';
	echo '<table border=1 class="uk-skin-table" id="cc-line-checks"><thead><tr><th>Line Check</th><th>Lines</th></tr></thead><tbody>';
	foreach ($checkLabels as $checkKey => $checkLabel) {
		echo '<tr><td>'.htmlspecialchars($checkLabel).'</td><td>'.$lineChecks[$checkKey].'</td></tr>';
	}
	echo '</tbody></table>';

	echo '<p><small>Line Sale Value is the line quantity times its sale price, less its share of the header discount; it repeats on every component row of the line, so total it once per line. '.
		'Saved Rate is the component rate copied from the stock master when the item was attached; Catalogue Cost is the stock master cost today. '.
		'Component Subtotal uses the saved rate and discount. Line Check compares the components of each line with its sale value. '.
		'Totals above cover all rows, not the table search.</small></p>';
	echo '</div>'; // line check card

	// Shared kit 3D donuts: shares of the figures above, grouped from the same rows.
	// Line Sale Value is taken once per line (as the KPI tile does); Component Subtotal once per component row.
	$ccShare = array('channel' => array(), 'salesman' => array(), 'brand' => array());
	$ccShareLeftOut = array('channel' => array(), 'salesman' => array(), 'brand' => array());
	$ccShareSeen = array();
	foreach ($data as $row) {
		if (!isset($ccShareSeen[$row['lineid']])) {
			$ccShareSeen[$row['lineid']] = true;
			$ccChannel = (string)$row['channel'];
			$ccSalesman = (string)$row['salesman'];
			$ccShare['channel'][$ccChannel] = (isset($ccShare['channel'][$ccChannel]) ? $ccShare['channel'][$ccChannel] : 0) + $row['linesale'];
			$ccShare['salesman'][$ccSalesman] = (isset($ccShare['salesman'][$ccSalesman]) ? $ccShare['salesman'][$ccSalesman] : 0) + $row['linesale'];
		}
		if ($row['componentid'] !== null) {
			$ccBrand = (string)$row['manufacturers_name'];
			$ccShare['brand'][$ccBrand] = (isset($ccShare['brand'][$ccBrand]) ? $ccShare['brand'][$ccBrand] : 0) + $row['subtotal'];
		}
	}
	$ccDonutData = array();
	foreach ($ccShare as $ccDim => $ccGroups) {
		$ccDonutData[$ccDim] = array();
		foreach ($ccGroups as $ccKey => $ccValue) {
			$ccKey = (string)$ccKey;
			$ccName = $ccKey !== '' ? $ccKey : ($ccDim === 'brand' ? '(No brand)' : '(Blank)');
			if ($ccValue > 0) {
				$ccDonutData[$ccDim][] = array('name' => $ccName, 'y' => (float)$ccValue, 'key' => $ccKey);
			} elseif ($ccValue < 0) {
				$ccShareLeftOut[$ccDim][] = $ccName . ' (' . number_format($ccValue, 2) . ')';
			}
		}
	}
	$ccDonutData['check'] = array();
	foreach ($checkLabels as $checkKey => $checkLabel) {
		$ccDonutData['check'][] = array('name' => $checkLabel, 'y' => (int)$lineChecks[$checkKey], 'key' => $checkLabel);
	}
	$ccDonutCards = array(
		array('cc-donut-channel', 'Channel share of Line Sale Value', '100% = Line Sale Value of all lines ('.number_format($saleTotal, 2).'), '.$channelLabel, 'channel'),
		array('cc-donut-check', 'Line check', '100% = all '.count($seenLines).' lines; the table lists each line once per component', 'check'),
		array('cc-donut-salesman', 'Salesperson share of Line Sale Value', '100% = Line Sale Value of all lines, by the order\'s salesperson', 'salesman'),
		array('cc-donut-brand', 'Brand share of Component Subtotal', '100% = Component Subtotal of rows with a component ('.number_format($subtotalTotal, 2).')', 'brand')
	);
	echo '<div class="cc-donut-grid">';
	foreach ($ccDonutCards as $ccCard) {
		$ccNote = (isset($ccShareLeftOut[$ccCard[3]]) && count($ccShareLeftOut[$ccCard[3]]) > 0)
			? '<p class="cc-donut-note">Left out because the amount is below zero: '.htmlspecialchars(implode(', ', $ccShareLeftOut[$ccCard[3]])).'. The donut shows the share of the remaining amounts.</p>'
			: '';
		echo '<div class="uk-skin-card cc-card cc-donut-card"><h3 class="uk-skin-title">'.htmlspecialchars($ccCard[1]).'</h3>'.
			'<p class="cc-donut-sub">'.htmlspecialchars($ccCard[2]).' &middot; a slice filters the Items table</p>'.$ccNote.
			'<div class="cc-donut" id="'.$ccCard[0].'"></div></div>';
	}
	echo '</div>';

?>
	<div class="uk-skin-card cc-card" id="cc-items"><h3 class="uk-skin-title">Items</h3>
	<div class="cc-slice-bar" id="cc-slice-bar" hidden="hidden"><span id="cc-slice-text"></span><button type="button" id="cc-slice-clear">Show all rows</button></div>
	<table id="example" class="display" cellspacing="0" width="100%">
				<thead>
					<tr>
						<th>Sno.</th>
						<th>Channel</th>
						<th>Order #</th>
						<th>Line Description</th>
						<th>Line Qty</th>
						<th>Sale Price</th>
						<th>Line Sale Value</th>
						<th>Stock ID</th>
						<th>MNF Code</th>
						<th>MNF #</th>
						<th>Description</th>
						<th>MNF Name</th>
						<th>Quantity</th>
						<th>Saved Rate</th>
						<th>Catalogue Cost</th>
						<th>Discount %</th>
						<th>Component Subtotal</th>
						<th>Line Check</th>
						<th>Client</th>
						<th>Salesman</th>
						<th>Order Date</th>
						<th>Due Date</th>
					</tr>
				</thead>
				<tbody>
				<?php
					$count = 1;
					foreach($data as $row){
						echo '<tr>';
						echo '<td>'.$count++.'</td>';
						echo '<td>'.htmlspecialchars($row['channel']).'</td>';
						$hasComponent = ($row['componentid'] !== null);
						echo '<td>'.htmlspecialchars($row['orderno']).'</td>';
						echo '<td>'.htmlspecialchars($row['linedescription']).'</td>';
						echo '<td>'.htmlspecialchars($row['lineqty']).'</td>';
						echo '<td>'.number_format($row['lineprice'], 2, '.', '').'</td>';
						echo '<td>'.number_format($row['linesale'], 2, '.', '').'</td>';
						echo '<td>'.htmlspecialchars($row['stockid']).'</td>';
						echo '<td>'.htmlspecialchars($row['mnfCode']).'</td>';
						echo '<td>'.htmlspecialchars($row['mnfpno']).'</td>';
						echo '<td>'.htmlspecialchars($row['description']).'</td>';
						echo '<td>'.htmlspecialchars($row['manufacturers_name']).'</td>';
						echo '<td>'.htmlspecialchars($row['qty']).'</td>';
						echo '<td>'.($hasComponent ? number_format($row['rate'], 2, '.', '') : '').'</td>';
						echo '<td>'.($hasComponent ? number_format($row['catalogcost'], 2, '.', '') : '').'</td>';
						echo '<td>'.($hasComponent ? number_format($row['discountpercent'], 2, '.', '') : '').'</td>';
						echo '<td>'.($hasComponent ? number_format($row['subtotal'], 2, '.', '') : '').'</td>';
						$checkStyle = ($row['check'] === 'ok') ? '' : ' style="color:#b00020;font-weight:bold"';
						echo '<td'.$checkStyle.'>'.htmlspecialchars($checkLabels[$row['check']]).'</td>';
						echo '<td>'.htmlspecialchars($row['customer']).'</td>';
						echo '<td>'.htmlspecialchars($row['salesman']).'</td>';
						echo '<td>'.htmlspecialchars($row['orddate']).'</td>';
						echo '<td>'.htmlspecialchars($row['due']).'</td>';
						echo '</tr>';
					}
				?>
				</tbody>
				<tfoot>
					<tr>
						<th>Sno.</th>
						<th>Channel</th>
						<th>Order #</th>
						<th>Line Description</th>
						<th>Line Qty</th>
						<th>Sale Price</th>
						<th>Line Sale Value</th>
						<th>Stock ID</th>
						<th>MNF Code</th>
						<th>MNF #</th>
						<th>Description</th>
						<th>MNF Name</th>
						<th>Quantity</th>
						<th>Saved Rate</th>
						<th>Catalogue Cost</th>
						<th>Discount %</th>
						<th>Component Subtotal</th>
						<th>Line Check</th>
						<th>Client</th>
						<th>Salesman</th>
						<th>Order Date</th>
						<th>Due Date</th>
					</tr>
				</tfoot>
			</table>
	</div>
	</div>
<?php
	// Shared kit: what this report was run for (the filter form posts, so the chips only show it)
	$ccFilters = array(
		array('Period', $startdate.' → '.$enddate),
		array('Channel', $channelLabel),
		array('Customer', $customerInput !== '' ? $customerInput : 'All'),
		array('Salesperson', $salespersonInput !== '' ? $salespersonInput : 'All')
	);
	$ccChips = array($ccFilters[0], $ccFilters[1]);
	if ($customerInput !== '') { $ccChips[] = $ccFilters[2]; }
	if ($salespersonInput !== '') { $ccChips[] = $ccFilters[3]; }
	$ccUi = array(
		'title' => 'CSV / CRV shop-sale items',
		'filters' => $ccFilters,
		'chips' => $ccChips,
		'meta' => number_format(count($data)).' rows · Read '.date('j M Y H:i')
	);
?>
	<script type="text/javascript">
	(function () {
		if (!window.UIKit) { return; }
		var CC = <?php echo json_encode($ccUi, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_PARTIAL_OUTPUT_ON_ERROR); ?>;
		var items = [];
		for (var i = 0; i < CC.chips.length; i++) { items.push({ label: CC.chips[i][0], value: CC.chips[i][1] }); }
		UIKit.context(function () { return { title: CC.title, filters: CC.filters }; });
		UIKit.chips(document.getElementById('cc-applied'), items, { meta: CC.meta });
		UIKit.tables('#cc-page #cc-line-checks');

		// Shared kit 3D donuts. A slice filters the Items table with its own column search to the rows
		// behind that slice ("Other" to all of its parts) and scrolls to it; "Show all rows" or the chip clears it.
		if (!UIKit.donut3d) { return; }
		var DN = <?php echo json_encode($ccDonutData, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_PARTIAL_OUTPUT_ON_ERROR); ?>;
		var COLS = { channel: 1, brand: 11, check: 17, salesman: 19 };
		var NAMES = { channel: 'Channel', brand: 'MNF Name', check: 'Line Check', salesman: 'Salesman' };
		var bar = document.getElementById('cc-slice-bar');
		var active = null;
		function rx(s) { return String(s).replace(/[\-\[\]\/\{\}\(\)\*\+\?\.\\\^\$\|]/g, '\\$&'); }
		function itemsTable() { return ($.fn.dataTable && $.fn.dataTable.isDataTable('#example')) ? $('#example').DataTable() : null; }
		function money(v) { return Number(v || 0).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 }); }
		function lines(v) { return Number(v || 0).toLocaleString('en-US') + (v === 1 ? ' line' : ' lines'); }
		function showChips() {
			var list = items.slice();
			if (active) { list.push({ label: NAMES[active.dim] + ' (Items table)', value: active.text, clear: clearSlice }); }
			UIKit.chips(document.getElementById('cc-applied'), list, { meta: CC.meta });
		}
		function resetColumns(t) {
			for (var k in COLS) { if (COLS.hasOwnProperty(k)) { t.column(COLS[k]).search(''); } }
		}
		function clearSlice() {
			var t = itemsTable();
			if (t) { resetColumns(t); t.draw(); }
			active = null;
			bar.setAttribute('hidden', 'hidden');
			showChips();
		}
		function filterTo(dim, slice) {
			var t = itemsTable();
			if (!t) { return; }
			var parts = slice.members || [{ key: slice.key, name: slice.name }];
			resetColumns(t);
			t.column(COLS[dim]).search('^(' + parts.map(function (m) { return rx(m.key); }).join('|') + ')$', true, false).draw();
			active = { dim: dim, text: slice.members ? slice.name + ': ' + parts.map(function (m) { return m.name; }).join(', ') : slice.name };
			document.getElementById('cc-slice-text').textContent = 'Items table filtered to ' + NAMES[dim] + ' = ' + active.text + ' · ' +
				t.rows({ search: 'applied' }).count().toLocaleString('en-US') + ' rows' + (t.search() ? ' (the table search also applies)' : '');
			bar.removeAttribute('hidden');
			showChips();
			document.getElementById('cc-items').scrollIntoView();
		}
		document.getElementById('cc-slice-clear').addEventListener('click', clearSlice);
		var CARDS = [
			['cc-donut-channel', 'channel', 'Channel share of Line Sale Value', 'Line Sale Value', money],
			['cc-donut-check', 'check', 'Line check', 'Lines', lines],
			['cc-donut-salesman', 'salesman', 'Salesperson share of Line Sale Value', 'Line Sale Value', money],
			['cc-donut-brand', 'brand', 'Brand share of Component Subtotal', 'Component Subtotal', money]
		];
		for (var c = 0; c < CARDS.length; c++) {
			(function (card) {
				UIKit.donut3d(document.getElementById(card[0]), {
					title: card[2], data: DN[card[1]] || [], format: card[4], height: 300, centerLabel: card[3],
					empty: 'Nothing to show for this report.',
					onSlice: function (slice) { filterTo(card[1], slice); }
				});
			})(CARDS[c]);
		}
	})();
	</script>
<?php
include('includes/footer.inc');
?>
