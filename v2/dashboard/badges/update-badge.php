<?php
include_once __DIR__ . '/../../../db_config.php';
require_once __DIR__ . '/../../includes/salesReportInvoiceSource.php'; // salesReportDcGstDivisor()

if (!isset($db)) {
    session_start();
    $db = mysqli_connect(SAHAMID_DB_HOST, SAHAMID_DB_USER, SAHAMID_DB_PASSWORD, 'sahamid');
}

if (!isset($_SESSION['UserID'])) {
    return;
}

if (isset($_POST['salesman']) || (isset($_POST['from']) && isset($_POST['to']))) {
    $salesman = $_POST['salesman'];
    $salesman = "'" . implode("', '", $salesman) . "'";
    $from = $_POST['from'];
    $to = $_POST['to'];
    $startYear = 0;
    if (isset($_POST['startYear'])) {
        $startYear = $_POST['startYear'];
    }

    if (isset($_POST['startMonth'])) {
        $startMonth = $_POST['startMonth'];
    }

    if (isset($_POST['endMonth'])) {
        $endMonth = $_POST['endMonth'];
    }


    // Salescase badge value update
    $SQL = "SELECT count(*) as count FROM salescase 
INNER JOIN www_users ON www_users.realname = salescase.salesman
WHERE salescase.salesman IN($salesman)
AND commencementdate >= '$from'
				AND commencementdate <= '$to'";
    $salescaseCount = mysqli_fetch_assoc(mysqli_query($db, $SQL))['count'];

    $SQL = "SELECT count(*) as count FROM salescase 
	INNER JOIN www_users ON www_users.realname = salescase.salesman
	WHERE salescase.salesman IN($salesman)
	AND commencementdate >= '$from'
					AND commencementdate <= '$to'
AND debtorno LIKE 'SR%'";
    $salescaseCountSR = mysqli_fetch_assoc(mysqli_query($db, $SQL))['count'];


    $SQL = "SELECT count(*) as count FROM salescase 
INNER JOIN www_users ON www_users.realname = salescase.salesman
WHERE salescase.salesman IN($salesman)
AND commencementdate >= '$from'
				AND commencementdate <= '$to'
AND debtorno LIKE 'MT%'";
    $salescaseCountMT = mysqli_fetch_assoc(mysqli_query($db, $SQL))['count'];


    // Quotations badge value update
    $quototal = 0;
    $SQL = 'SELECT salesorders.orderno as quoteno,SUM(salesorderdetails.unitprice* (1 - salesorderdetails.discountpercent)*salesorderdetails.quantity*salesorderoptions.quantity
    ) as totalamount from salesorderdetails INNER JOIN salesorderoptions on (salesorderdetails.orderno = salesorderoptions.orderno AND salesorderdetails.orderlineno = salesorderoptions.lineno) 
    INNER JOIN salesorders on salesorders.orderno = salesorderdetails.orderno
    INNER JOIN salescase on salescase.salescaseref=salesorders.salescaseref
    INNER JOIN debtorsmaster on debtorsmaster.debtorno=salescase.debtorno
    
    AND salesorders.orddate BETWEEN  "' . $from . '" AND "' . $to . '"
    WHERE salesorderdetails.lineoptionno = 0  
    and salesorderoptions.optionno = 0 
    AND salescase.salesman IN( ' . $salesman . ')
    GROUP BY salesorderdetails.orderno
    ORDER BY salesorderdetails.orderno';

    $ressData = mysqli_query($db, $SQL);
    // if ($ressData != NULL) {
    while ($rowData = mysqli_fetch_assoc($ressData)) {
        $quototal  += $rowData['totalamount'];
        // }
    }
    $quototal = (int)$quototal;
    $SQL = "SELECT count(*) as count FROM salesorders 
				INNER JOIN salescase ON salescase.salescaseref = salesorders.salescaseref
				INNER JOIN www_users ON www_users.realname = salescase.salesman
                WHERE salescase.salesman IN($salesman)
				AND orddate >= '$from'
				AND orddate <= '$to' ";
    $quotationCount = mysqli_fetch_assoc(mysqli_query($db, $SQL))['count'];

    $SQL = "SELECT count(*) as count FROM salesorders 
				INNER JOIN salescase ON salescase.salescaseref = salesorders.salescaseref
				INNER JOIN www_users ON www_users.realname = salescase.salesman
                WHERE salescase.salesman IN($salesman)
				AND orddate >= '$from'
				AND orddate <= '$to' 
                AND salescase.debtorno LIKE 'SR%'";
    $quotationCountSR = mysqli_fetch_assoc(mysqli_query($db, $SQL))['count'];

    $SQL = "SELECT count(*) as count FROM salesorders 
				INNER JOIN salescase ON salescase.salescaseref = salesorders.salescaseref
				INNER JOIN www_users ON www_users.realname = salescase.salesman
                WHERE salescase.salesman IN($salesman)
				AND orddate >= '$from'
				AND orddate <= '$to' 
                AND salescase.debtorno LIKE 'MT%'";
    $quotationCountMT = mysqli_fetch_assoc(mysqli_query($db, $SQL))['count'];

    // Order Confirmation badge value update
    $octotal = 0;
    $SQL = 'SELECT ocs.orderno as ocno,SUM(ocdetails.unitprice* (1 - ocdetails.discountpercent)*ocdetails.quantity*ocoptions.quantity
    ) as totalamount from ocdetails INNER JOIN ocoptions on (ocdetails.orderno = ocoptions.orderno AND ocdetails.orderlineno = ocoptions.lineno) 
    INNER JOIN ocs on ocs.orderno = ocdetails.orderno
    INNER JOIN salescase on salescase.salescaseref=ocs.salescaseref
    INNER JOIN debtorsmaster on debtorsmaster.debtorno=salescase.debtorno
    
    AND ocs.orddate BETWEEN  "' . $from . '" AND "' . $to . '"
    WHERE ocdetails.lineoptionno = 0  
    and ocoptions.optionno = 0 
    AND salescase.salesman IN( ' . $salesman . ')
    GROUP BY ocdetails.orderno
    ORDER BY ocdetails.orderno';
    $ressData = mysqli_query($db, $SQL);
    // if ($ressData != NULL) {
    while ($rowData = mysqli_fetch_assoc($ressData)) {
        $octotal  += $rowData['totalamount'];
        // }
    }
    $octotal = (int)$octotal;
    $SQL = "SELECT count(*) as count FROM ocs 
				INNER JOIN salescase ON salescase.salescaseref = ocs.salescaseref
				INNER JOIN www_users ON www_users.realname = salescase.salesman
				WHERE salescase.salesman IN($salesman)
				AND orddate >= '$from'
				AND orddate <= '$to'";
    $ocCount = mysqli_fetch_assoc(mysqli_query($db, $SQL))['count'];

    $SQL = "SELECT count(*) as count FROM ocs 
				INNER JOIN salescase ON salescase.salescaseref = ocs.salescaseref
				INNER JOIN www_users ON www_users.realname = salescase.salesman
				WHERE salescase.salesman IN($salesman)
				AND orddate >= '$from'
				AND orddate <= '$to'
                AND salescase.debtorno LIKE 'SR%'";
    $ocCountSR = mysqli_fetch_assoc(mysqli_query($db, $SQL))['count'];

    $SQL = "SELECT count(*) as count FROM ocs 
				INNER JOIN salescase ON salescase.salescaseref = ocs.salescaseref
				INNER JOIN www_users ON www_users.realname = salescase.salesman
				WHERE salescase.salesman IN($salesman)
				AND orddate >= '$from'
				AND orddate <= '$to'
                AND salescase.debtorno LIKE 'MT%'";
    $ocCountMT = mysqli_fetch_assoc(mysqli_query($db, $SQL))['count'];

    // Delivery Challan badge value update
    $dctotal = 0;
    $SQL = 'SELECT dcs.orderno as dcno,SUM(dcdetails.unitprice* (1 - dcdetails.discountpercent)*dcdetails.quantity*dcoptions.quantity
		 	) as totalamount from dcdetails INNER JOIN dcoptions on (dcdetails.orderno = dcoptions.orderno AND dcdetails.orderlineno = dcoptions.lineno) 
		INNER JOIN dcs on dcs.orderno = dcdetails.orderno
		INNER JOIN salescase on salescase.salescaseref=dcs.salescaseref
		INNER JOIN debtorsmaster on debtorsmaster.debtorno=salescase.debtorno
		
		AND dcs.orddate BETWEEN  "' . $from . '" AND "' . $to . '"
		AND dcs.grbdate LIKE "0000-00-00 00:00:00"
		WHERE dcdetails.lineoptionno = 0  
			and dcoptions.optionno = 0 
		 	AND salescase.salesman IN( ' . $salesman . ')
		GROUP BY dcdetails.orderno
		ORDER BY dcdetails.orderno';
    $ressData = mysqli_query($db, $SQL);
    // if ($ressData != NULL) {
    while ($rowData = mysqli_fetch_assoc($ressData)) {
        $dctotal  += $rowData['totalamount'];
        // }
    }
    $dctotal = (int)$dctotal;

    $SQL = "SELECT count(*) as count FROM dcs 
			INNER JOIN salescase ON salescase.salescaseref = dcs.salescaseref
			INNER JOIN www_users ON www_users.realname = salescase.salesman
			WHERE orddate >= '$from'
			AND orddate <= '$to'
			AND salescase.salesman IN($salesman)";
    $dcCount = mysqli_fetch_assoc(mysqli_query($db, $SQL))['count'];

    $SQL = "SELECT count(*) as count FROM dcs 
			INNER JOIN salescase ON salescase.salescaseref = dcs.salescaseref
			INNER JOIN www_users ON www_users.realname = salescase.salesman
			WHERE orddate >= '$from'
			AND orddate <= '$to'
			AND salescase.salesman IN($salesman)
            AND salescase.debtorno LIKE 'SR%'";
    $dcCountSR = mysqli_fetch_assoc(mysqli_query($db, $SQL))['count'];

    $SQL = "SELECT count(*) as count FROM dcs 
			INNER JOIN salescase ON salescase.salescaseref = dcs.salescaseref
			INNER JOIN www_users ON www_users.realname = salescase.salesman
			WHERE orddate >= '$from'
			AND orddate <= '$to'
			AND salescase.salesman IN($salesman)
            AND salescase.debtorno LIKE 'MT%'";
    $dcCountMT = mysqli_fetch_assoc(mysqli_query($db, $SQL))['count'];

    // Pending Delivery Challan badge value update
    $SQL = "SELECT dcs.orderno as dcno,dcs.orddate as date,dcs.salescaseref,debtorsmaster.name as client,
			salescase.salesman,debtorsmaster.dba,SUM(dcdetails.unitprice* (1 - dcdetails.discountpercent)*dcdetails.quantity*dcoptions.quantity
		 	) as totalamount,dcs.GSTAdd as gst, SUM(dcdetails.unitprice* (1 - dcdetails.discountpercent)*dcdetails.quantity*dcoptions.quantity
                / " . salesReportDcGstDivisor('dcs') . ") as exclusivegsttotalamount from dcdetails INNER JOIN dcoptions on (dcdetails.orderno = dcoptions.orderno AND dcdetails.orderlineno = dcoptions.lineno) 
		INNER JOIN dcs on dcs.orderno = dcdetails.orderno
		INNER JOIN salescase on salescase.salescaseref=dcs.salescaseref
		INNER JOIN debtorsmaster on debtorsmaster.debtorno=salescase.debtorno
		WHERE salescase.salesman IN($salesman)
        AND dcdetails.lineoptionno = 0  
		AND dcoptions.optionno = 0 
		AND dcs.orddate <= '" . date("Y-m-31 23:59:59") . "'
		AND dcs.orddate >= '" . date("Y-m-01 00:00:00") . "'
		AND dcs.courierslipdate = '0000-00-00 00:00:00' AND dcs.invoicedate='0000-00-00 00:00:00' 
		AND dcs.grbdate='0000-00-00 00:00:00'
		AND dcs.invoicegroupid is null
		GROUP BY dcs.orderno
		";
    $pdcCount = NULL;
    $resp = mysqli_query($db, $SQL);
    while ($row = mysqli_fetch_assoc($resp)) {
        $pdcCount = $row['exclusivegsttotalamount'] + $pdcCount;
    }
    $pdcCount = round($pdcCount, 0);


    // Total Score badge value update
    $SQL = "SELECT 
debtortrans.ovamount as price,
salesman.salesmanname,
invoice.invoiceno,
invoice.shopinvoiceno,
invoice.invoicedate,
invoice.invoicesdate,
debtorsmaster.name as client, 
debtorsmaster.dba,
invoice.services,
invoice.gst,
debtortrans.alloc,
debtortrans.settled
FROM invoice 
INNER JOIN custbranch ON invoice.branchcode = custbranch.branchcode
INNER JOIN debtorsmaster ON invoice.debtorno = debtorsmaster.debtorno
INNER JOIN salesman ON custbranch.salesman = salesman.salesmancode
INNER JOIN debtortrans ON (debtortrans.type = 10
                            AND debtortrans.transno = invoice.invoiceno
                            AND debtortrans.reversed = 0)
WHERE salesman.salesmanname IN($salesman)
AND invoice.returned = 0
AND invoice.inprogress = 0
-- AND invoice.invoicesdate >= '$from'
-- AND invoice.invoicesdate <= '$to'
		";
    $totalScore = NULL;
    $resp = mysqli_query($db, $SQL);
    while ($row = mysqli_fetch_assoc($resp)) {
        $totalScore = $row['price'] + $totalScore;
    }
    $totalScore = round($totalScore, 0);


    // Total Sales Taregt badge value update
    $SQL = "SELECT * FROM salesman WHERE salesmanname IN($salesman)";
    $res = mysqli_query($db, $SQL);
    $salestarget  = NULL;
    while ($row = mysqli_fetch_assoc($res)) {
        $salestarget = $row['target'] + $salestarget;
    }
    $salestarget = round($salestarget, 0);

    // Total Outstanding badge value update
    $SQL = "SELECT  debtorsmaster.debtorno,
debtorsmaster.name,
debtorsmaster.dba,
invoice.shopinvoiceno,
invoice.invoicesdate,
invoice.branchcode,
invoice.invoiceno,
invoice.comment,
ROUND(debtortrans.ovamount) as total,
ROUND(debtortrans.alloc) as paid,
(
CASE WHEN GSTwithhold = 0 AND WHT = 0 
    THEN ovamount - alloc
WHEN GSTwithhold = 0 AND WHT = 1 
    THEN ovamount - alloc - WHTamt
WHEN GSTwithhold = 1 AND WHT = 0 
    THEN ovamount - alloc - GSTamt
WHEN GSTwithhold = 1 AND WHT = 1 
    THEN ovamount - alloc - GSTamt - WHTamt
END
) AS remaining  ,
salescase.salesman as salesperson,
invoice.salescaseref,
invoice.due,
invoice.expected,
debtortrans.state,
dcgroups.dcnos
FROM debtorsmaster
INNER JOIN invoice ON (invoice.debtorno = debtorsmaster.debtorno
AND invoice.returned = 0)
INNER JOIN salescase ON invoice.salescaseref=salescase.salescaseref
INNER JOIN dcgroups ON dcgroups.id = invoice.groupid
INNER JOIN debtortrans ON (debtortrans.transno = invoice.invoiceno AND debtortrans.type = 10
        AND debtortrans.reversed = 0
        AND debtortrans.settled = 0)
INNER JOIN www_users ON salescase.salesman = www_users.realname AND ( salescase.salesman IN( $salesman ))
		";

    $outstanding = NULL;
    $resp = mysqli_query($db, $SQL);
    if ($resp === FALSE) {
        $outstanding  = 0;
    } else {
        while ($row = mysqli_fetch_assoc($resp)) {
            $outstanding = $row['remaining'] + $outstanding;
        }
        $outstanding = round($outstanding, 0);
    }


    // Total Cart Value Update
    $SQL = "SELECT      stockissuance.salesperson,
                    SUM(stockissuance.issued*stockmaster.materialcost) as totalValue
						
					FROM stockissuance,
						stockmaster
						
					WHERE stockissuance.stockid=stockmaster.stockid
					AND stockissuance.salesperson IN($salesman)
 GROUP BY stockissuance.salesperson
ORDER BY totalValue desc
            ";
    $res = mysqli_query($db, $SQL);

    if ($res === FALSE) {
        $totalCart  = 0;
    } else {


        $totalCart = NULL;
        while ($clients = mysqli_fetch_assoc($res)) {
            $totalCart = $clients['totalValue'] + $totalCart;
        }
        $totalCart = round($totalCart, 0);
    }


    // Total Acheive Target Update
    $acheiveRatio = 0;
    $acheivedTarget = 0;
    $target = 0;
    if ($startYear != 0) {
        $SQL = "SELECT * FROM salesman WHERE salesmanname IN($salesman)";
        $res = mysqli_query($db, $SQL);
        $totalTarget  = NULL;
        while ($row = mysqli_fetch_assoc($res)) {
            $totalTarget = $row['target'] + $totalTarget;
        }
        $Target = $totalTarget / 12;

        $months = [];
        $acheived = [];

        for ($i = 1; $i <= 12; $i++) {
            $month = 0;
            if ($i <= 9)
                $month .= $i;
            else
                $month = $i;
            $startDate = date($startYear . '-' . $month . '-01');
            $endDate = date($startYear . '-' . $month . '-31');
            $SQL = "SELECT SUM((((invoicedetails.unitprice / 100) * ((1-invoicedetails.discountpercent)*100))
            *invoicedetails.quantity)*invoiceoptions.quantity) as price,custbranch.salesman,
            invoice.services,invoice.gst
            FROM invoice 
            INNER JOIN custbranch ON invoice.branchcode = custbranch.branchcode
            INNER JOIN invoiceoptions ON invoice.invoiceno = invoiceoptions.invoiceno
            INNER JOIN invoicedetails ON (invoice.invoiceno = invoicedetails.invoiceno
                AND invoicedetails.invoicelineno = invoiceoptions.invoicelineno
                AND invoicedetails.invoiceoptionno = invoiceoptions.invoiceoptionno)
            INNER JOIN salesman ON salesman.salesmancode = custbranch.salesman
            WHERE salesman.salesmanname IN( $salesman)
            AND invoice.returned = 0
                AND invoice.inprogress = 0
                AND invoiceoptions.invoiceoptionno = 0
                        AND invoice.invoicesdate >= '" . $startDate . "'
                        AND invoice.invoicesdate <= '" . $endDate . "'
                        GROUP BY invoice.invoiceno";

            $result = mysqli_query($db, $SQL);
            if ($result === FALSE) {
                $acheived[] = 0;
            } else {
                $res = mysqli_query($db, $SQL);

                $saleValue = 0;

                while ($row = mysqli_fetch_assoc($res)) {

                    $percent = $row['services'] == 1 ? 1.18 : 1.18;

                    if ($row['gst'] == "inclusive") {
                        $saleValue += $row['price'] / $percent;
                    } else {
                        $saleValue += $row['price'];
                    }
                }

                $acheived[] = ($saleValue ? round($saleValue) : 0);
            }

            // $sale = mysqli_fetch_assoc(mysqli_query($db, $SQL))['price'];
            // $acheived[]  = ($i > (int)(date('m'))) ? null : ((int)($sale ?: 0));
            $months[] = date("M", strtotime($startDate));
        }

        $targets = [];
        $months = 0;
        foreach (range($startMonth, $endMonth) as $number) {
            $months  += 1;
        }
        $target = 0;
        $actualTarget = 0;
        $monthsRemaining = 12;
        $totalAcheive = 0;
        $acheivedTarget = 0;
        $endMonth = $endMonth - 1;
        $startMonth = $startMonth - 1;
        $formula = 12 - $startMonth;
        for ($i = 0; $i <= $endMonth; $i++) {

            if ($i >= $startMonth && $i <= $endMonth) {
                $acheivedTarget += $acheived[$i];
                if ($startMonth == 0) {
                    $target = $Target * $months;
                }
                if ($i == $startMonth && $i != 0) {
                    $actualTarget = $totalTarget - $totalAcheive;
                    $actualTarget = $actualTarget / $formula;
                    $target = $actualTarget  * $months;
                }
            }
            $totalAcheive = $totalAcheive + $acheived[$i];
        }
        if ($target != 0) {
            $acheiveRatio = ($acheivedTarget * 100) / $target;
        } else {
            $acheivedTarget = 0;
        }
        $target = round($target, 0);
        $acheivedTarget = round($acheivedTarget, 0);
        $acheiveRatio = round($acheiveRatio, 2) . "%";
    }



    $data = array(
        'acheivedTarget' => $acheivedTarget,
        'target' => $target,
        'acheiveRatio' => $acheiveRatio,


        'salescaseCount' => $salescaseCount,
        'salescaseCountSR' => $salescaseCountSR,
        'salescaseCountMT' => $salescaseCountMT,

        'quototal' => $quototal,
        'quotationCount' => $quotationCount,
        'quotationCountSR' => $quotationCountSR,
        'quotationCountMT' => $quotationCountMT,

        'octotal' => $octotal,
        'ocCount' => $ocCount,
        'ocCountSR' => $ocCountSR,
        'ocCountMT' => $ocCountMT,

        'dctotal' => $dctotal,
        'dcCount' => $dcCount,
        'dcCountSR' => $dcCountSR,
        'dcCountMT' => $dcCountMT,

        'pdcCount' => $pdcCount,

        'totalScore' => $totalScore,

        'salestarget' => $salestarget,

        'outstanding' => $outstanding,

        'totalCart' => $totalCart,
    );
    echo json_encode($data);
}
