<?php

/** Cross-Section open-invoice basis, before applying allocations. */
function salesReportReceivableBase($alias) {
	return "$alias.ovamount - CASE WHEN $alias.WHT = 1 THEN $alias.WHTamt ELSE 0 END
		- CASE WHEN $alias.GSTwithhold = 1 THEN $alias.GSTamt ELSE 0 END";
}

function salesReportReceivableEligible($alias) {
	return "$alias.type = 10 AND $alias.reversed = 0
		AND $alias.GSTwithhold IN (0, 1) AND $alias.WHT IN (0, 1)";
}
