<?php

	$PathPrefix='../../';

	include('../misc.php');
	include('../../includes/session.inc');
	include('../../includes/SQL_CommonFunctions.inc');
	include('../../includes/SalescasePriority.php');

	if(!salescaseCanSetPriority()){

		echo json_encode([
				'status' => 'error',
				'message' => 'You are not allowed to change the priority of a sales case.'
			]);
		return;

	}

	$salescaseref = trim(isset($_POST['salescaseref']) ? $_POST['salescaseref'] : '');
	$priority 	  = isset($_POST['priority']) ? (int) $_POST['priority'] : 0;

	if(!array_key_exists($priority, salescasePriorityLevels())){

		echo json_encode([
				'status' => 'error',
				'message' => 'Priority must be 1 (Normal), 2 (High) or 3 (Very High).'
			]);
		return;

	}

	$ref = mysqli_real_escape_string($db, $salescaseref);

	$SQL = "SELECT * FROM salescase
			WHERE closed=0
			AND salescaseref='".$ref."'";
	$res = mysqli_query($db, $SQL);

	if(mysqli_num_rows($res) <= 0){

		echo json_encode([

				'status' => 'error',
				'message' => 'closed or invalid'

			]);
		return;

	}

	$SQL = "UPDATE salescase SET priority=".$priority.", priority_added=1,
				priority_updated_by='".mysqli_real_escape_string($db, $_SESSION['UsersRealName'])."'
			WHERE salescaseref='".$ref."'";
	DB_Query($SQL, $db);

	// High and Very High cases go on the changer's watchlist
	// (watchlist priority 1 is the most urgent).
	if($priority >= 2){

		$SQL = "SELECT * FROM salescase_watchlist
				WHERE salescaseref='".$ref."'
				AND userid='".mysqli_real_escape_string($db, $_SESSION['UserID'])."'";
		$res = mysqli_query($db, $SQL);

		if(mysqli_num_rows($res) == 0){

			$watchPriority = ($priority == 3) ? 1 : 2;

			$SQL = "INSERT INTO salescase_watchlist (userid,salescaseref,created_at,priority,notes)
					VALUES ('".mysqli_real_escape_string($db, $_SESSION['UserID'])."','".$ref."','".date('Y-m-d H:i:s')."',".$watchPriority.",'')";
			DB_Query($SQL,$db);

		}

	}

	echo json_encode([

			'status' => 'success',
			'message' => 'updated',
			'priority' => $priority,
			'label' => salescasePriorityLabel($priority),
			'updated_by' => $_SESSION['UsersRealName']

		]);
	return;
