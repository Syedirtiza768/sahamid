<?php
/*
 * Sales case priority levels, stored in salescase.priority (TINYINT).
 * See migrations/salescase_priority_levels.sql.
 */

if (!function_exists('salescasePriorityLevels')) {

	function salescasePriorityLevels() {
		return array(
			1 => 'Normal',
			2 => 'High',
			3 => 'Very High',
		);
	}

	/* Returns 1, 2 or 3; anything unknown (including old words) is Normal,
	   except 'high', which the migration also maps to 2. */
	function salescasePriorityValue($priority) {
		if (is_string($priority) && strtolower(trim($priority)) === 'high') {
			return 2;
		}
		$value = (int) $priority;
		return array_key_exists($value, salescasePriorityLevels()) ? $value : 1;
	}

	function salescasePriorityLabel($priority) {
		$levels = salescasePriorityLevels();
		return $levels[salescasePriorityValue($priority)];
	}

	/* Bootstrap colour class for a priority badge or banner. */
	function salescasePriorityClass($priority) {
		switch (salescasePriorityValue($priority)) {
			case 3:  return 'btn-danger';
			case 2:  return 'btn-warning';
			default: return 'btn-info';
		}
	}

	/* Users who may change a case's priority (same as the view page). */
	function salescaseCanSetPriority() {
		return isset($_SESSION['AccessLevel']) && in_array((int) $_SESSION['AccessLevel'], array(8, 10), true);
	}
}
