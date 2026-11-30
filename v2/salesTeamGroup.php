<?php
$active = 'dashboard';
$title = 'Sales Team Groups';
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/pendingOrdersData.php';

if (empty($_SESSION['UserID'])) {
    header('Location: ' . $NewRootPath . 'index.php');
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Content-Type: application/json; charset=utf-8');
    $reply = function ($status, $message) {
        http_response_code($status);
        echo json_encode(['message' => $message]);
        exit;
    };

    // Read JSON so the ERP's legacy form escaping does not alter names used by prepared statements.
    $input = json_decode(file_get_contents('php://input'), true);
    if (!is_array($input)) $reply(400, 'The team change could not be read. Reload the page and try again.');
    $token = $input['FormID'] ?? '';
    if (!is_string($token) || $token === '' || !hash_equals($_SESSION['FormID'] ?? '', $token)) {
        $reply(403, 'Your session could not be verified. Reload the page and try again.');
    }

    $action = $input['action'] ?? '';
    $id = filter_var($input['id'] ?? 0, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if (!in_array($action, ['create', 'edit', 'delete'], true) || ($action !== 'create' && !$id)) {
        $reply(400, 'Choose a valid team action.');
    }
    try {
        if ($action === 'delete') {
            $stmt = $db->prepare('DELETE FROM salesteam WHERE id = ?');
            $stmt->bind_param('i', $id);
        } else {
            $name = $input['name'] ?? '';
            $lead = $input['lead'] ?? '';
            $members = $input['members'] ?? [];
            if (!is_string($name) || !is_string($lead) || !is_array($members) ||
                count(array_filter($members, 'is_string')) !== count($members)) {
                $reply(422, 'Enter a team name, lead and valid members.');
            }
            $name = trim($name);
            $lead = trim($lead);
            $members = array_unique(array_filter(array_map('trim', $members), 'strlen'));
            foreach ($members as $member) {
                if (strpos($member, ',') !== false) $reply(422, 'A member name contains a comma and cannot be stored in a team.');
            }
            $memberList = implode(',', $members);
            if ($name === '' || $lead === '' || strlen($name) > 255 || strlen($lead) > 255 || strlen($memberList) > 255) {
                $reply(422, 'Enter a team name and lead, and shorten any fields that exceed the team storage limit.');
            }
            if ($action === 'create') {
                $stmt = $db->prepare('INSERT INTO salesteam (name, lead, members) VALUES (?, ?, ?)');
                $stmt->bind_param('sss', $name, $lead, $memberList);
            } else {
                $stmt = $db->prepare('UPDATE salesteam SET name = ?, lead = ?, members = ? WHERE id = ?');
                $stmt->bind_param('sssi', $name, $lead, $memberList, $id);
            }
        }
        if (!$stmt->execute()) $reply(500, 'The team change could not be saved. Try again.');
        if ($action === 'delete' && $stmt->affected_rows === 0) $reply(404, 'This team has already been removed.');
    } catch (Throwable $error) {
        $reply(500, 'The team change could not be saved. Try again.');
    }
    $_SESSION['sales_team_message'] = $action === 'delete' ? 'Team deleted.' : ($action === 'create' ? 'Team created.' : 'Team updated.');
    $reply(200, $_SESSION['sales_team_message']);
}

$errors = [];
$map = poTeamMap($db, $errors);
$people = poRows($db, 'SELECT DISTINCT salesmanname FROM salesman ORDER BY salesmanname', 'Salespeople', $errors);
$teams = [];
foreach ($map['teams'] as $id => $name) $teams[$id] = ['id' => $id, 'name' => $name, 'lead' => '', 'members' => []];
foreach ($map['leadOf'] as $name => $assignments) foreach ($assignments as $id => $label) $teams[$id]['lead'] = (string)$name;
foreach ($map['memberOf'] as $name => $assignments) foreach ($assignments as $id => $label) $teams[$id]['members'][] = (string)$name;
uasort($teams, function ($left, $right) { return strnatcasecmp($left['name'], $right['name']); });

$options = [];
$issues = [];
foreach ($people as $person) {
    $name = trim($person['salesmanname']);
    if ($name === '') continue;
    $options[$name] = true;
    list($team, $note) = poTeamFor($map, $name);
    if (!$errors && $note !== null) $issues[$name] = $note;
}
foreach (array_keys($map['memberOf'] + $map['leadOf']) as $name) {
    if (!isset($options[$name])) {
        $options[$name] = false;
        $issues[$name] = 'is assigned to a team with no matching salesperson record.';
    }
}
uksort($options, 'strnatcasecmp');
$h = function ($value) { return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); };
$message = $_SESSION['sales_team_message'] ?? '';
unset($_SESSION['sales_team_message']);

include_once __DIR__ . '/includes/header.php';
include_once __DIR__ . '/includes/sidebar.php';
?>
<link rel="stylesheet" href="assets/bower_components/select2/dist/css/select2.min.css">
<link rel="stylesheet" href="assets/salesTeamGroup.css">
<div class="content-wrapper" id="sales-teams">
    <section class="content">
        <header class="st-header">
            <div><h1>Sales Team Groups</h1><p>Manage which salespeople appear together in sales reports.</p></div>
            <button type="button" class="btn btn-primary" id="st-create"<?php echo $errors ? ' disabled' : ''; ?>><i class="fa fa-plus" aria-hidden="true"></i> Create team</button>
        </header>
        <?php if ($message !== '') { ?><p class="alert alert-success" role="status"><?php echo $h($message); ?></p><?php } ?>
        <?php if ($errors) { ?><p class="alert alert-danger" role="alert">Team assignments could not be loaded. Reload the page to try again.</p><?php } ?>
        <div class="st-toolbar">
            <div><label for="st-search">Search teams</label><input id="st-search" class="form-control" type="search" placeholder="Team, lead or member" autocomplete="off"></div>
            <p id="st-count" aria-live="polite"></p>
        </div>
        <?php if ($issues) { ?>
            <details class="st-issues">
                <summary><?php echo count($issues); ?> assignment <?php echo count($issues) === 1 ? 'issue' : 'issues'; ?></summary>
                <p>Salespeople with missing or conflicting team assignments appear under Unassigned in reports.</p>
                <ul><?php foreach ($issues as $name => $note) { ?><li><strong><?php echo $h($name); ?></strong> <?php echo $h($note); ?></li><?php } ?></ul>
            </details>
        <?php } ?>
        <div class="st-grid" id="st-list">
            <?php foreach ($teams as $team) { ?>
                <article class="st-card" data-team="<?php echo $team['id']; ?>">
                    <div class="st-card-body">
                        <h2><?php echo $h($team['name']); ?></h2>
                        <p><strong>Lead</strong> <?php echo $h($team['lead'] ?: 'Unassigned'); ?></p>
                        <h3><?php echo count($team['members']); ?> <?php echo count($team['members']) === 1 ? 'member' : 'members'; ?></h3>
                        <?php if ($team['members']) { ?>
                            <ul class="st-members"><?php foreach ($team['members'] as $name) { ?><li><?php echo $h($name); ?></li><?php } ?></ul>
                        <?php } ?>
                    </div>
                    <div class="st-actions">
                        <button type="button" class="btn btn-default" data-action="edit" aria-label="Edit <?php echo $h($team['name']); ?>">Edit</button>
                        <button type="button" class="btn btn-default st-danger" data-action="delete" aria-label="Delete <?php echo $h($team['name']); ?>">Delete</button>
                    </div>
                </article>
            <?php } ?>
        </div>
        <p class="st-empty" id="st-empty" hidden><?php echo $teams ? 'No teams match your search.' : 'No sales teams have been created.'; ?></p>
    </section>
</div>

<div class="modal fade" id="st-modal" tabindex="-1" role="dialog" aria-labelledby="st-title">
    <div class="modal-dialog" role="document">
        <form class="modal-content" id="st-form">
            <div class="modal-header">
                <button type="button" class="close" data-dismiss="modal" aria-label="Close"><span aria-hidden="true">&times;</span></button>
                <h2 class="modal-title" id="st-title">Create team</h2>
            </div>
            <div class="modal-body">
                <input type="hidden" name="FormID" value="<?php echo $h($_SESSION['FormID']); ?>">
                <input type="hidden" name="id" id="st-id">
                <input type="hidden" name="action" id="st-action">
                <div id="st-fields">
                    <div class="form-group"><label for="st-name">Team name</label><input class="form-control" id="st-name" name="name" maxlength="255" required></div>
                    <div class="form-group"><label for="st-lead">Team lead</label>
                        <select class="form-control" id="st-lead" name="lead" required>
                            <option value=""></option>
                            <?php foreach ($options as $name => $current) { ?><option value="<?php echo $h($name); ?>"><?php echo $h($name . ($current ? '' : ' (no salesperson record)')); ?></option><?php } ?>
                        </select>
                    </div>
                    <div class="form-group"><label for="st-members">Team members</label>
                        <select class="form-control" id="st-members" name="members[]" multiple>
                            <?php foreach ($options as $name => $current) { ?><option value="<?php echo $h($name); ?>"><?php echo $h($name . ($current ? '' : ' (no salesperson record)')); ?></option><?php } ?>
                        </select>
                    </div>
                </div>
                <p id="st-confirm" hidden></p>
                <p id="st-error" class="alert alert-danger" role="alert" hidden></p>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-default" data-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-primary" id="st-save">Save team</button>
            </div>
        </form>
    </div>
</div>
<script src="assets/bower_components/select2/dist/js/select2.min.js"></script>
<script>
window.salesTeamGroups = <?php echo json_encode($teams, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE); ?>;
</script>
<script src="assets/salesTeamGroup.js"></script>
<?php
include_once __DIR__ . '/includes/footer.php';
include_once __DIR__ . '/includes/foot.php';
?>
