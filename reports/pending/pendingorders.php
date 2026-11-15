<?php

	$PathPrefix='../../';

	include('../../includes/session.inc');
	include('../../includes/SQL_CommonFunctions.inc');

    if(!userHasPermission($db,"pending_orders_report")){
        header('Location: ' . $_SERVER['HTTP_REFERER']);
        return;
    }

    // userHasPermission also grants access to users with the global "*" permission.
    $canViewFinancialColumns = userHasPermission($db, 'director_special');

	if(isset($_GET['json'])) {
        $SQL = "SELECT ocs.salescaseref,ocdetails.stkcode,stockmaster.mnfpno,manufacturers.manufacturers_name, 
              stockmaster.description,salescase.podate, DATEDIFF(CURRENT_DATE,salescase.podate) AS age,
              SUM(ocdetails.quantity*ocoptions.quantity) as sumQtyPO, CASE WHEN debtorsmaster.debtorno LIKE 'MT%' THEN 'Model Town'
              WHEN debtorsmaster.debtorno LIKE 'SR%' THEN 'Show Room' ELSE 'N/A' END as location, debtorsmaster.name,
              salescase.salesman FROM ocs inner join ocdetails ON ocs.orderno=ocdetails.orderno 
              INNER JOIN ocoptions ON (ocdetails.orderno=ocoptions.orderno AND ocdetails.orderlineno = ocoptions.lineno)
              INNER JOIN stockmaster
              ON stockmaster.stockid=ocdetails.stkcode INNER JOIN manufacturers 
              ON stockmaster.brand=manufacturers.manufacturers_id INNER JOIN salescase
              ON ocs.salescaseref=salescase.salescaseref INNER JOIN debtorsmaster
              ON salescase.debtorno=debtorsmaster.debtorno
              WHERE ocs.salescaseref like '%%' 
              AND salescase.closed=0
              ";
        if ($_POST['manufacturer'] != "all") {
            $SQL .= " AND stockmaster.brand = '" . $_POST['manufacturer'] . "'";
        }

        if (isset($_POST['stockid']) && $_POST['stockid'] != "") {
            $SQL .= " AND stockmaster.stockid = '" . $_POST['stockid'] . "'";
        }

        if (isset($_POST['from']) && $_POST['from'] != "") {
            $SQL .= " AND ocs.orddate >= '" . $_POST['from'] . "'";
        }

        if (isset($_POST['to']) && $_POST['to'] != "") {
            $SQL .= " AND ocs.orddate <= '" . $_POST['to'] . "'";
        }
        $SQL .= " group by ocdetails.stkcode,ocs.salescaseref ";


        $response = [];
        $responseout = [];

        $res = mysqli_query($db, $SQL);
        while ($row = mysqli_fetch_assoc($res)) {
            $salescaseref = $row['salescaseref'];
            $item = $row['stkcode'];

            $response[$salescaseref][$item] = $row;
            $response[$salescaseref][$item]['sumQtyDC'] = 0;
            $response[$salescaseref][$item]['sumQtyQ'] = 0;
        }


        $SQL = "SELECT salesorders.salescaseref,salesorderdetails.stkcode,SUM(salesorderdetails.quantity*salesorderoptions.quantity) as sumQtyQ
              FROM salesorders inner join salesorderdetails ON salesorders.orderno=salesorderdetails.orderno
              INNER JOIN salesorderoptions ON (salesorderdetails.orderno=salesorderoptions.orderno AND salesorderdetails.orderlineno = salesorderoptions.lineno)
              
              ";

        if (isset($_POST['stockid']) && $_POST['stockid'] != "") {
            $SQL .= " AND salesorderdetails.stkcode = '" . $_POST['stockid'] . "'";
        }

        if (isset($_POST['from']) && $_POST['from'] != "") {
            $SQL .= " AND salesorders.orddate >= '" . $_POST['from'] . "'";
        }

        if (isset($_POST['to']) && $_POST['to'] != "") {
            $SQL .= " AND salesorders.orddate <= '" . $_POST['to'] . "'";
        }
        $SQL .= " group by salesorderdetails.stkcode,salesorders.salescaseref ";
        $res = mysqli_query($db, $SQL);
        $response2 = [];
        while ($row = mysqli_fetch_assoc($res)) {
            $salescaseref = $row['salescaseref'];
            $item = $row['stkcode'];
            if (is_array($response[$salescaseref][$item]))
                $response[$salescaseref][$item]['sumQtyQ'] = $row['sumQtyQ'];
        }


        $SQL = "SELECT dcs.salescaseref,dcdetails.stkcode,SUM(dcdetails.quantity*dcoptions.quantity) as sumQtyDC
              FROM dcs inner join dcdetails ON dcs.orderno=dcdetails.orderno
              INNER JOIN dcoptions ON (dcdetails.orderno=dcoptions.orderno AND dcdetails.orderlineno = dcoptions.lineno)
              
              ";

        if (isset($_POST['stockid']) && $_POST['stockid'] != "") {
            $SQL .= " AND dcdetails.stkcode = '" . $_POST['stockid'] . "'";
        }

        if (isset($_POST['from']) && $_POST['from'] != "") {
            $SQL .= " AND dcs.orddate >= '" . $_POST['from'] . "'";
        }

        if (isset($_POST['to']) && $_POST['to'] != "") {
            $SQL .= " AND dcs.orddate <= '" . $_POST['to'] . "'";
        }
        $SQL .= " group by dcdetails.stkcode,dcs.salescaseref ";
        $res = mysqli_query($db, $SQL);
        $response2 = [];
        while ($row = mysqli_fetch_assoc($res)) {
            $salescaseref = $row['salescaseref'];
            $item = $row['stkcode'];
            if (is_array($response[$salescaseref][$item]))
                $response[$salescaseref][$item]['sumQtyDC'] = $row['sumQtyDC'];
        }
        $output = [];
        foreach ($response as $key => $value) {
            foreach ($value as $key2 => $value2) {
                $responseout[] = $value2;

            }

        }

        $purchaseUnitPrices = [];
        $sellingUnitPrices = [];
        if ($canViewFinancialColumns && count($responseout) > 0) {
            require_once __DIR__ . '/../../itemsReport/report_helpers.php';

            $stockIds = [];
            $salescaseRefs = [];
            foreach ($responseout as $row) {
                if ((float)$row['sumQtyPO'] <= (float)$row['sumQtyDC']) {
                    continue;
                }
                $stockIds[$row['stkcode']] = $row['stkcode'];
                $salescaseRefs[$row['salescaseref']] = $row['salescaseref'];
            }

            if (count($stockIds) > 0) {
                $stockIdsSql = "'" . implode("','", array_map(function ($id) use ($db) {
                    return mysqli_real_escape_string($db, $id);
                }, array_values($stockIds))) . "'";

                // Match Cross-sectional Stock Analysis / Items List: price current
                // on-hand stock from newest landed IGP cost lots, then use the
                // latest adjusted price when no lot cost can value the stock.
                $parchinoData = [];
                $SQL = "SELECT stockid, quantity, price, adjust_unit_price, landing_factor
                        FROM igp_parchi
                        WHERE stockid IN ($stockIdsSql)
                        ORDER BY stockid, pdate DESC, id DESC";
                $res = mysqli_query($db, $SQL);
                while ($row = mysqli_fetch_assoc($res)) {
                    $parchinoData[$row['stockid']][] = [
                        'quantity' => (float)$row['quantity'],
                        'price' => (float)$row['price'],
                        'adjust_unit_price' => (float)($row['adjust_unit_price'] ?? 0),
                        'landing_factor' => (float)($row['landing_factor'] ?? 1)
                    ];
                }

                $currentQuantities = [];
                $SQL = "SELECT stockid, SUM(quantity) AS total_qty
                        FROM locstock
                        WHERE stockid IN ($stockIdsSql)
                        GROUP BY stockid";
                $res = mysqli_query($db, $SQL);
                while ($row = mysqli_fetch_assoc($res)) {
                    $currentQuantities[$row['stockid']] = (float)$row['total_qty'];
                }

                $fallbackPrices = getReportFallbackPrices($db, $stockIdsSql);
                foreach (array_values($stockIds) as $stockid) {
                    $currentQty = $currentQuantities[$stockid] ?? 0;
                    $priceData = calculatePriceForStock(
                        $parchinoData[$stockid] ?? [],
                        $currentQty,
                        $fallbackPrices[$stockid]['price'] ?? 0
                    );
                    $landedUnitPrice = ($currentQty > 0 && (float)$priceData['total_quantity'] > 0)
                        ? (float)$priceData['total_bpitems_price'] / $currentQty
                        : 0;

                    $latestAdjust = 0;
                    $latestLandingFactor = 1;
                    if (!empty($parchinoData[$stockid])) {
                        $latestAdjust = (float)($parchinoData[$stockid][0]['adjust_unit_price'] ?? 0);
                        $latestLandingFactor = (float)($parchinoData[$stockid][0]['landing_factor'] ?? 1);
                    }
                    if ($latestLandingFactor <= 0) {
                        foreach ($parchinoData[$stockid] ?? [] as $parchino) {
                            $candidateFactor = (float)($parchino['landing_factor'] ?? 0);
                            if ($candidateFactor > 0) {
                                $latestLandingFactor = $candidateFactor;
                                break;
                            }
                        }
                        if ($latestLandingFactor <= 0) {
                            $latestLandingFactor = 1;
                        }
                    }

                    $unitPrice = $landedUnitPrice > 0
                        ? $landedUnitPrice
                        : $latestAdjust * $latestLandingFactor;
                    $purchaseUnitPrices[$stockid] = $unitPrice > 0 ? round($unitPrice, 2) : null;
                }
            }

            if (count($salescaseRefs) > 0 && count($stockIds) > 0) {
                $salescaseRefsSql = "'" . implode("','", array_map(function ($id) use ($db) {
                    return mysqli_real_escape_string($db, $id);
                }, array_values($salescaseRefs))) . "'";

                // Salescase item analysis uses the average OC unit price and
                // average discount for each salescase/item pair (its "OC Net").
                $SQL = "SELECT ocs.salescaseref, ocdetails.stkcode,
                               AVG(ocdetails.unitprice) AS avg_unit_price,
                               AVG(ocdetails.discountpercent) AS avg_discount
                        FROM ocs
                        INNER JOIN ocdetails ON ocs.orderno = ocdetails.orderno
                        WHERE ocs.salescaseref IN ($salescaseRefsSql)
                          AND ocdetails.stkcode IN ($stockIdsSql)
                        GROUP BY ocs.salescaseref, ocdetails.stkcode";
                $res = mysqli_query($db, $SQL);
                while ($row = mysqli_fetch_assoc($res)) {
                    $sellingUnitPrices[$row['salescaseref']][$row['stkcode']] =
                        (float)$row['avg_unit_price'] * (1 - (float)$row['avg_discount']);
                }
            }
        }

        foreach($responseout as $key=>$resp) {
            if ($resp['sumQtyPO']<=$resp['sumQtyDC'])
                continue;
            $outputRow = [
                0 => "<a target='_blank' href='../../salescase/salescaseview.php?salescaseref=".$resp['salescaseref']."'>".$resp['salescaseref']."</a>",
                1 => $resp['stkcode'],
                2 => $resp['mnfpno'],
                3 => $resp['manufacturers_name'],
                4 => $resp['description'],
                5 => $resp['podate'],
                6 => $resp['age'],
                7 => $resp['sumQtyQ'],
                8 => $resp['sumQtyPO'],
                9 => $resp['sumQtyDC'],
                10 => $resp['location'],
                11 => $resp['name'],
                12 => $resp['salesman']

            ];

            if ($canViewFinancialColumns) {
                $pendingQty = max(0, (float)$resp['sumQtyPO'] - (float)$resp['sumQtyDC']);
                $purchaseUnitPrice = $purchaseUnitPrices[$resp['stkcode']] ?? null;
                $sellingUnitPrice = $sellingUnitPrices[$resp['salescaseref']][$resp['stkcode']] ?? null;
                $purchaseTotal = $purchaseUnitPrice === null ? null : round($pendingQty * $purchaseUnitPrice, 2);
                $sellingTotal = $sellingUnitPrice === null ? null : round($pendingQty * $sellingUnitPrice, 2);
                $margin = ($purchaseTotal === null || $sellingTotal === null)
                    ? null
                    : round($sellingTotal - $purchaseTotal, 2);

                $outputRow[13] = $purchaseUnitPrice;
                $outputRow[14] = $purchaseTotal;
                $outputRow[15] = $sellingUnitPrice === null ? null : round($sellingUnitPrice, 2);
                $outputRow[16] = $sellingTotal;
                $outputRow[17] = $margin;
            }

            $output[] = $outputRow;
        }
            echo json_encode($output);
            return;

    }
	$SQL = "SELECT manufacturers_id as id, manufacturers_name as name FROM manufacturers";
	$manufacturers = mysqli_query($db, $SQL);

?>
<!DOCTYPE html>
<html>
<head>

	<title>Brandwise Sales To Customer</title>

	<meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, user-scalable=no" />

	<link rel="stylesheet" href="../../quotation/assets/vendor/bootstrap/css/bootstrap.css" />
	<link rel="stylesheet" href="../../quotation/assets/vendor/font-awesome/css/font-awesome.css" />
	<link rel="stylesheet" href="../../quotation/assets/stylesheets/theme.css" />
	<link rel="stylesheet" href="../../quotation/assets/vendor/sweetalert/sweetalert.css" />
	<link rel="stylesheet" href="../../quotation/assets/stylesheets/skins/default.css" />
	<link rel="stylesheet" href="../../quotation/assets/vendor/select2/select2.css" />
	<link rel="stylesheet" href="../../quotation/assets/vendor/jquery-datatables-bs3/assets/css/datatables.css" />

	<script src="../../quotation/assets/vendor/modernizr/modernizr.js"></script>

	<style>
		th{
			text-align: center;
		}
		td{
			text-align: center;
			vertical-align: middle !important;
		}
		.dataTables_filter label{
			width: 100% !important;
		}

		.dataTables_filter input{
		    border: 1px #ccc solid;
			border-radius: 5px;
		}
		.textLeft{
			text-align: left;
		}
	</style>
	<style>
	.table-head{position: relative; top:60px; background: #424242; left: 0; color: white;} .table-head th{border: 1px solid white;} .center-fit{width: 1%; white-space: nowrap; text-align: center;} .modal{display:none;position:fixed;z-index:1000;left:0;top: 0;width: 100%;height:100%;overflow:auto;background-color:rgb(0,0,0);background-color:rgba(0,0,0,0.4);}.modal-content{background-color:#fefefe;margin: 5% auto;padding: 20px;border: 1px solid #888;width: 80%;}.close {color: #aaa;float: right;font-size: 28px;font-weight: bold;}.close:hover,.close:focus{color: black;text-decoration: none;cursor: pointer;}.tasktitle{border:1px solid #424242; border-radius: 7px; padding: 5px; width: 100%}.taskdescription{border:1px solid #424242; border-radius: 7px;padding: 5px; width: 100%; max-width: 100%; min-width: 100%;min-height: 100px;max-height: 100px;}#saveNewTask{margin-top:15px;}.warningsbox{display:none; margin-top: 15px;}.dontFBreak{width: 1%; white-space: nowrap;}td{vertical-align: middle !important;}.tooltip {position: relative;display: inline-block;border-bottom: 1px dotted black;visibility: visible !important;opacity: 1 !important;z-index: 998 !important;}.tooltip .tooltiptext {visibility: hidden;width: 400px;background-color: black;color: #fff;text-align: center;border-radius: 6px;padding: 10px;white-space: pre-wrap;position: absolute;top: -17px;left: 105%;}.tooltip:hover .tooltiptext {visibility: visible;background: #424242;}.dataTables_wrapper .dataTables_filter input{border:1px solid #424242; border-radius: 7px; padding:6px;} #datatb_wrapper{padding-top:5px;padding-bottom: 10px;}#datatb_info{padding-left:10px}
	</style>
	<link rel="stylesheet" href="../../v2/assets/datatables/datatables.min.css" />
	<link rel="stylesheet" href="../../v2/assets/datatables/buttons.datatables.min.css" />
	<link rel="stylesheet" href="../../quotation/assets/vendor/jquery-datatables-bs3/assets/css/datatables.css" />

	<script>
		var datatable = null;
	</script>

</head>
<body>
	<header style="font-size:1em; padding:7px; width:100%; background:#424242;">
      	<span style="color:white">
      		<?php echo stripslashes($_SESSION['CompanyRecord']['coyname']); ?> 
      		&nbsp;|&nbsp;
      		<span style="color:#ccc">
      			<?php echo stripslashes($_SESSION['UsersRealName']); ?>
          </span>
      		<span class="pull-right" style="background:#424242; padding: 0 10px;">
      			<a href="../../v2/pendingOrdersDashboard.php" style="color: white; text-decoration: none; margin-right:20px;">Pending Orders Dashboard</a>
      			<a href="<?php echo $RootPath; ?>/../../index.php" style="color: white; text-decoration: none;">Main Menu</a>
      			<a class="bold" href="<?php echo $RootPath; ?>/../../Logout.php" style="color: white; text-decoration: none; margin-left:20px;">Logout</a>
      		</span>
      	</span>
  	</header>

  	<div class="col-md-12" style="margin-top:15px">
		<select id="manufacturer" class="col-md-4">
			<option value="all">All Brands</option>
			<?php while($row = mysqli_fetch_assoc($manufacturers)){ ?>
				<option value="<?php echo $row['id']; ?>"><?php echo $row['name']; ?></option>
			<?php } ?>
		</select>
		<input type="date" class="col-md-4" id="from-date">
		<input type="date" class="col-md-4" id="to-date">
		<input type="text" class="col-md-4" id="stockid" placeholder="StockID">
		<button class="col-md-12 btn btn-info" id="getTheResults">Search</button>
	</div>
	
	<div class="col-md-12" style="margin-top:15px; margin-bottom: 50px;">
		<table class="table table-responsive table-striped" id="datatable">
			<thead>
            <tr style="background:#424242; color:white;">
					<th>salescase</th>
                    <th>stock code</th>
					<th>itemPno</th>
					<th>itemBrand</th>
                    <th>Description</th>
                    <th>DateofPO</th>
                    <th>Age</th>
                    <th>QtyQuotation</th>
                    <th>QtyPO</th>
                    <th>QtyDC</th>
                    <th>Location</th>
                    <th>Customer</th>
                    <th>SalesPerson</th>
					<?php if ($canViewFinancialColumns) { ?>
						<th>Unit Purchase Price</th>
						<th>Total Purchase Price</th>
						<th>Unit Selling Price</th>
						<th>Total Selling Price</th>
						<th>Margin</th>
					<?php } ?>
				</tr>
			</thead>
			<tbody>
			</tbody>
			<tfoot>
				<tr>
                    <th>salescase</th>
                    <th>stock code</th>
                    <th>itemPno</th>
                    <th>itemBrand</th>
                    <th>Description</th>
                    <th>DateofPO</th>
                    <th>Age</th>
                    <th>QtyQuotation</th>
                    <th>QtyPO</th>
                    <th>QtyDC</th>
                    <th>Location</th>
                    <th>Customer</th>
                    <th>SalesPerson</th>
					<?php if ($canViewFinancialColumns) { ?>
						<th>Unit Purchase Price</th>
						<th>Total Purchase Price</th>
						<th>Unit Selling Price</th>
						<th>Total Selling Price</th>
						<th>Margin</th>
					<?php } ?>
				</tr>
			</tfoot>
		</table>
	</div>

  	<footer style="background:#424242; position:fixed; bottom:0; width:100%; text-align:center; z-index:150; padding: 5px">
		Powered By&nbsp;:&nbsp;<span class="bold" style="color:#aaa;">Compresol</span>
	</footer>

	<script src="../../quotation/assets/vendor/jquery/jquery.js"></script>
	<script src="../../quotation/assets/vendor/bootstrap/js/bootstrap.js"></script>
	<script src="../../quotation/assets/vendor/nanoscroller/nanoscroller.js"></script>
	<script src="../../quotation/assets/javascripts/theme.js"></script>
	<script src="../../quotation/assets/vendor/sweetalert/sweetalert.min.js"></script>
	<script src="../../quotation/assets/vendor/jquery-datatables/media/js/jquery.dataTables.js"></script>
	<script src="../../quotation/assets/vendor/jquery-datatables/extras/TableTools/js/dataTables.tableTools.min.js"></script>
	<script src="../../quotation/assets/vendor/jquery-datatables-bs3/assets/js/datatables.js"></script>
	<script src="../../quotation/assets/vendor/jquery-datatables/extras/sum.js"></script>
	<script src="../../v2/assets/datatables/jquery.dataTables.min.js"></script>
	<script src="../../v2/assets/datatables/dataTables.buttons.min.js"></script>
	<script src="../../v2/assets/datatables/buttons.html5.min.js"></script>
	<script src="../../quotation/assets/vendor/jquery-datatables/extras/sum.js"></script>

	<script>
		(function( $ ) {

			'use strict';

			var datatableInit = function() {

				datatable = $('#datatable').DataTable({
					"aoColumnDefs": [
						{ "sClass": "textLeft", "aTargets": [ 1 ] }
					],
                    <?php
					if(!$canViewFinancialColumns){
                        echo '
					"lengthMenu": [[10, 25, 50, -1], [10, 25, 50, "All"]],
					dom: "Bflrtip",
					buttons: [
				            { extend: "csvHtml5", text: "Download CSV", exportOptions: { modifier: { page: "all" } } }
			        ],';
                    }
                    else {
                        echo '
					"lengthMenu": [[10, 25, 50, -1], [10, 25, 50, "All"]],
					dom: "Bflrtip",
					buttons: [
			            "excelHtml5",
				            { extend: "csvHtml5", text: "Download CSV", exportOptions: { modifier: { page: "all" } } },
			        ],';
                    }
					?>

					language: {
				        search: "_INPUT_",
				        searchPlaceholder: "Search..."
				    },
				    drawCallback: function () {
				      	var api = this.api();
				     	/* tbd $( api.table().footer() ).html(
				     	 	'<tr style="background-color:#424242; color:white">'+
				     	 	'<th>--</th><th>--</th>'+
				     	 	'<th>'+numberWithCommas(api.column(2,{search:'applied'}).data().sum())+'</th></tr>'
				       	);*/
				    }
				});

			};

			$(function() {
				datatableInit();
			});

		}).apply( this, [ jQuery ]);
		
		$("#getTheResults").on("click", function(){
			
			let manufacturer = $("#manufacturer").val();
			let from = $("#from-date").val();
			let to = $("#to-date").val();
			let stockid = $("#stockid").val();
			let FormID = "<?php echo $_SESSION['FormID']; ?>";
			
			let ref = $(this);
			ref.prop("disabled",true);
			
			$.post("pendingorders.php?json",{
				manufacturer,
				from,
				to,
				stockid,
				FormID
			}, function(res, status, soma){
				
				res = JSON.parse(res);
				
				datatable.clear().draw();
				datatable.rows.add(res).draw();
				
				ref.prop("disabled",false);
				
			});
			
		});
		
		const numberWithCommas = (x) => {
			let parts = x.toString().split(".");
			parts[0] = parts[0].replace(/\B(?=(\d{3})+(?!\d))/g, ",");
			return parts.join(".");
		}
		
	</script>


</body>
</html>
