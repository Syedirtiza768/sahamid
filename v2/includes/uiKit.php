<?php
/**
 * Shared dashboard and report kit: one stylesheet and one script.
 * Include it after Highcharts is loaded and wrap the page in class="uk-page".
 * The file times version the URLs so browsers pick up changes.
 * See docs/ui-kit/dashboard-ux-spec.md.
 */
if (empty($uiKitIncluded)) {
	$uiKitIncluded = true;
	// Web path of the application root, ending in '/'. v2/v3 pages have $NewRootPath;
	// a page outside them sets $uiKitBase before including this file.
	$uiKitRoot = isset($uiKitBase) ? $uiKitBase : (isset($NewRootPath) ? $NewRootPath : '/');
	$uiKitDir = __DIR__ . '/../assets/ui-kit/';
	?>
<link rel="stylesheet" href="<?php echo htmlspecialchars($uiKitRoot, ENT_QUOTES); ?>v2/assets/ui-kit/ui-kit.css?v=<?php echo (int) @filemtime($uiKitDir . 'ui-kit.css'); ?>">
<script src="<?php echo htmlspecialchars($uiKitRoot, ENT_QUOTES); ?>v2/assets/ui-kit/ui-kit.js?v=<?php echo (int) @filemtime($uiKitDir . 'ui-kit.js'); ?>"></script>
<?php
}
