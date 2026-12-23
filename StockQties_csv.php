<?php
/* $Id: StockQties_csv.php 5785 2012-12-29 04:47:42Z daintree $*/

include ('includes/session.inc');
require_once(__DIR__ . '/includes/ExcelDownload.php');
$Title = _('Produce Stock Quantities CSV');
include ('includes/header.inc');

echo '<p class="page_title_text"><img src="'.$RootPath.'/css/'.$Theme.'/images/inventory.png" title="' . _('Inventory') .'" alt="" /><b>' . $Title. '</b></p>';

function stripcomma($str) { //because we're using comma as a delimiter
	return str_replace(',', '', $str);
}

echo '<div class="centre">' . _('Making a comma separated values file of the current stock quantities') . '</div>';

$ErrMsg = _('The SQL to get the stock quantities failed with the message');

$sql = "SELECT stockmaster.stockid,stockmaster.description,stockmaster.mnfCode,stockmaster.mnfpno, SUM(quantity) FROM locstock inner join stockmaster on locstock.stockid = stockmaster.stockid GROUP BY stockmaster.stockid HAVING SUM(quantity)<>0

order by SUM(quantity) desc";
$result = DB_query($sql, $db, $ErrMsg);

if (!file_exists($_SESSION['reports_dir'])){
	$Result = mkdir('./' . $_SESSION['reports_dir']);
}

$filename = $_SESSION['reports_dir'] . '/StockQties.csv';

$fp = fopen($filename,'w');

if ($fp==FALSE){

	prnMsg(_('Could not open or create the file under') . ' ' . $_SESSION['reports_dir'] . '/StockQties.csv','error');
	include('includes/footer.inc');
	exit;
}

While ($myrow = DB_fetch_row($result)){
	$line = stripcomma($myrow[0]) . ', ' . 
	 stripcomma($myrow[1]) . ', ' .
	  stripcomma($myrow[2]) . ', ' .
	   stripcomma($myrow[3]) . ', ' .
	stripcomma($myrow[4]);
	fputs($fp,"\xEF\xBB\xBF" . $line . "\n");
}

fclose($fp);
$filename = ExcelDownload_ConvertCsvFile($filename);

echo '<br /><div class="centre"><a href="' . $RootPath . '/' . $_SESSION['reports_dir'] . '/StockQties.xlsx">' . _('click here') . '</a> ' . _('to view the file') . '</div>';

include('includes/footer.inc');

?>
