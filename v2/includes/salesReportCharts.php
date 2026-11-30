<?php if (empty($salesReportChartsAssets)) { $salesReportChartsAssets = true; ?>
<link rel="stylesheet" href="<?php echo $NewRootPath; ?>v2/assets/salesReportCharts.css?v=<?php echo filemtime(__DIR__ . '/../assets/salesReportCharts.css'); ?>">
<script src="<?php echo $NewRootPath; ?>v2/assets/salesReportCharts.js?v=<?php echo filemtime(__DIR__ . '/../assets/salesReportCharts.js'); ?>"></script>
<?php } ?>
<section class="sr-charts" id="sales-report-charts" aria-labelledby="sr-charts-title">
	<header class="sr-header">
		<div><h2 id="sr-charts-title">Sales trends by team</h2><p>Current Sales Team Groups assignments</p><p>Select a chart segment or table value to see its records.</p></div>
		<div><label for="sr-grain">Group by</label>
			<select id="sr-grain" class="form-control"><option value="week">Week</option><option value="month" selected>Month</option></select>
		</div>
	</header>
	<div class="sr-grid" id="sr-grid"></div>
	<section class="sr-card sr-drill" id="sr-records" aria-labelledby="sr-record-title" hidden></section>
	<section class="sr-card sr-drill" id="sr-enquiries" aria-labelledby="sr-enquiry-title"></section>
</section>
