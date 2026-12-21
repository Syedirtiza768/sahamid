<?php

/** One eligible invoice header per number, as used for Executive posted invoicing. */
function salesReportPostedInvoiceHeaders($from, $to, $withCase = false) {
	$case = $withCase ? ', MIN(inv.salescaseref) salescaseref' : '';
	return "(SELECT inv.invoiceno, MIN(inv.debtorno) debtorno, MIN(inv.branchcode) branchcode, MIN(inv.invoicesdate) invoicesdate, MIN(inv.gst) gst, MIN(inv.services) services $case
		FROM invoice inv WHERE inv.returned = 0 AND inv.inprogress = 0 AND inv.invoicesdate BETWEEN '$from' AND '$to'
		AND EXISTS (SELECT 1 FROM debtortrans pt WHERE pt.type = 10 AND pt.transno = inv.invoiceno AND pt.reversed = 0)
		GROUP BY inv.invoiceno)";
}

/**
 * SQL divisor that takes GST out of a document's value: 16% on services; on goods 17% before 14 Feb 2023 and
 * 18% from that date, the same rates the ERP prints on its documents and posts on its invoices.
 * $modes = the GST settings whose value includes GST ('inclusive'; a posted amount also includes it on
 * 'exclusive' invoices). Any other or blank setting is taken as entered (divisor 1).
 */
function salesReportGstDivisor($mode, $services, $date, array $modes = ['inclusive']) {
	$in = "'" . implode("','", $modes) . "'";
	return "(CASE WHEN LOWER(TRIM($mode)) NOT IN ($in) THEN 1 WHEN $services = 1 THEN 1.16 WHEN $date < '2023-02-14' THEN 1.17 ELSE 1.18 END)";
}

/**
 * SQL divisor that takes GST out of a DC's value. The DC's GST setting is GSTAdd, which its PDF prints; dcs.gst is
 * never filled in. $dcs is the alias of the dcs table.
 */
function salesReportDcGstDivisor($dcs) {
	return salesReportGstDivisor("$dcs.GSTAdd", "$dcs.services", "(CASE WHEN $dcs.quotedate > '1900-01-01' THEN $dcs.quotedate ELSE $dcs.orddate END)");
}

/** SQL divisor that takes GST out of a posted invoice amount, which includes it on inclusive and exclusive invoices. */
function salesReportPostedGstDivisor($invoice) {
	return salesReportGstDivisor("$invoice.gst", "$invoice.services", "$invoice.invoicesdate", ['inclusive', 'exclusive']);
}
