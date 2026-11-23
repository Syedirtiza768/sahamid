<?php

/* Preview tab of shopdc/makedc.php (shopdc/dc_file.js, Render button).
 * Saves the shop DC as tempPDF/dc/<DCNo>ints.pdf, which the page then shows in ViewerJS.
 * The document itself is built by shopdc/shopDCPrint.php so the preview matches the print.
 * Page security comes from the scripts table entry for previewShopDC.php. */

$_GET['DCNO'] = isset($_GET['DCNo']) ? (int) $_GET['DCNo'] : 0;
$shopDCPreviewFile = __DIR__ . '/tempPDF/dc/' . $_GET['DCNO'] . 'ints.pdf';

// shopDCPrint.php uses paths relative to the shopdc folder
chdir(__DIR__ . '/shopdc');
include __DIR__ . '/shopdc/shopDCPrint.php';
