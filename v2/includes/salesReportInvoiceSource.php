<?php

/** One eligible invoice header per number, as used for Executive posted invoicing. */
function salesReportPostedInvoiceHeaders($from, $to) {
	return "(SELECT inv.invoiceno, MIN(inv.debtorno) debtorno, MIN(inv.branchcode) branchcode, MIN(inv.invoicesdate) invoicesdate
		FROM invoice inv WHERE inv.returned = 0 AND inv.inprogress = 0 AND inv.invoicesdate BETWEEN '$from' AND '$to'
		AND EXISTS (SELECT 1 FROM debtortrans pt WHERE pt.type = 10 AND pt.transno = inv.invoiceno AND pt.reversed = 0)
		GROUP BY inv.invoiceno)";
}
