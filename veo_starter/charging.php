<?php
// charging.php: technicians start/finish charges; managers inspect all sessions.
require_once __DIR__.'/auth.php';
require_once __DIR__.'/operations.php';
$user = require_login();
require_staff($user);              // customers get 403

$pdo     = db();
$isTech  = $user['role'] === 'technician';
$uid     = (int)$user['user_id'];
$message = null;
$error   = null;

// ---------- 1. Method check ----------
$method = $_SERVER['REQUEST_METHOD'];
if ($method !== 'GET' && $method !== 'POST') {
    http_response_code(405);
    header('Allow: GET, POST');
    exit('Method not allowed.');
}

// ---------- 5 & 6. Form handling (must run before any HTML output) ----------
if ($method === 'POST') {
    require_csrf();
    try {
        require_submission_token('charging');   // blocks repeated submits
        if (!$isTech) throw new InvalidArgumentException('Only technicians can start or finish charges.');
        $action = $_POST['action'] ?? '';
        $id = filter_var($_POST['id'] ?? null, FILTER_VALIDATE_INT);
        if (!$id) throw new InvalidArgumentException('Invalid ID.');

        $pdo->beginTransaction();
        ops_lock($pdo);                          // always first after beginTransaction
        $now = date('Y-m-d H:i:s');

        if ($action === 'start') {
            // ----- 5. Start action -----
            // a) Lock the bike row
            $q = $pdo->prepare('SELECT bicycle_id, status, current_location_id, battery_percent
                                FROM a3_bicycles WHERE bicycle_id = ? FOR UPDATE');
            $q->execute([$id]);
            $bike = $q->fetch();
            if (!$bike) throw new InvalidArgumentException('Bicycle not found.');

            // b) Available, below 100%, has a location
            if ($bike['status'] !== 'available') throw new InvalidArgumentException('Bicycle is not available.');
            if ((int)$bike['battery_percent'] >= 100) throw new InvalidArgumentException('Battery is already 100%.');
            if ($bike['current_location_id'] === null) throw new InvalidArgumentException('Bicycle has no recorded location.');

            // c) No unresolved repair
            $q = $pdo->prepare("SELECT 1 FROM a3_maintenance
                                WHERE bicycle_id = ? AND status IN ('open','in_progress') LIMIT 1");
            $q->execute([$id]);
            if ($q->fetch()) throw new InvalidArgumentException('Bicycle has an unresolved repair.');

            // d) No active charge
            $q = $pdo->prepare("SELECT 1 FROM a3_charge_sessions
                                WHERE bicycle_id = ? AND status = 'charging' LIMIT 1");
            $q->execute([$id]);
            if ($q->fetch()) throw new InvalidArgumentException('Bicycle already has an active charge.');

            // e) Free slot at its location
            $loc = (int)$bike['current_location_id'];
            $q = $pdo->prepare('SELECT charging_slots FROM a3_locations WHERE location_id = ?');
            $q->execute([$loc]);
            $slotsHere = (int)$q->fetchColumn();
            $q = $pdo->prepare("SELECT COUNT(*) FROM a3_charge_sessions
                                WHERE location_id = ? AND status = 'charging'");
            $q->execute([$loc]);
            if ((int)$q->fetchColumn() >= $slotsHere) throw new InvalidArgumentException('No free charging slot at this location.');

            // Write 1: create the session
            $q = $pdo->prepare("INSERT INTO a3_charge_sessions
                  (bicycle_id, location_id, created_by, started_at, start_battery, status)
                  VALUES (?, ?, ?, ?, ?, 'charging')");
            $q->execute([$id, $loc, $uid, $now, (int)$bike['battery_percent']]);
            $newId = (int)$pdo->lastInsertId();

            // Write 2: mark the bike as charging (location stays; it still takes a parking spot)
            $q = $pdo->prepare("UPDATE a3_bicycles SET status = 'charging' WHERE bicycle_id = ?");
            $q->execute([$id]);

            $message = "Started charge #$newId.";

        } elseif ($action === 'finish') {
            // ----- 6. Finish action -----
            $q = $pdo->prepare('SELECT charge_id, bicycle_id, created_by, status
                                FROM a3_charge_sessions WHERE charge_id = ? FOR UPDATE');
            $q->execute([$id]);
            $s = $q->fetch();
            if (!$s) throw new InvalidArgumentException('Charge session not found.');

            // Ownership check uses the SAVED created_by, never anything from the form
            if ((int)$s['created_by'] !== $uid) throw new InvalidArgumentException('You can only finish charges you started.');
            if ($s['status'] !== 'charging') throw new InvalidArgumentException('This charge is already finished.');

            $q = $pdo->prepare('SELECT status FROM a3_bicycles WHERE bicycle_id = ? FOR UPDATE');
            $q->execute([(int)$s['bicycle_id']]);
            if ($q->fetchColumn() !== 'charging') throw new InvalidArgumentException('Bicycle is not in charging status.');

            // Write 1: close the session (this frees the slot)
            $q = $pdo->prepare("UPDATE a3_charge_sessions
                  SET status = 'completed', completed_at = ?, end_battery = 100, completed_by = ?
                  WHERE charge_id = ?");
            $q->execute([$now, $uid, $id]);

            // Write 2: bike back to available at 100%
            $q = $pdo->prepare("UPDATE a3_bicycles SET status = 'available', battery_percent = 100
                                WHERE bicycle_id = ?");
            $q->execute([(int)$s['bicycle_id']]);

            $message = "Finished charge #$id.";

        } else {
            throw new InvalidArgumentException('Unknown action.');
        }

        $pdo->commit();
        rotate_submission_token('charging');     // only after a successful save
    } catch (InvalidArgumentException $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        $error = $e->getMessage();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        $error = 'The change could not be saved.';
    }
}

// Small page-only helper for the Start/Finish buttons
function charge_button(string $action, int $id, string $label): string
{
    ob_start();
    echo '<form method="post" style="display:inline">';
    csrf_field();
    submission_field('charging');
    echo '<input type="hidden" name="action" value="'.h($action).'">';
    echo '<input type="hidden" name="id" value="'.$id.'">';
    echo '<button type="submit">'.h($label).'</button></form>';
    return ob_get_clean();
}

page_start('Charging', $user);
if ($message) echo '<p class="notice">'.h($message).'</p>';
if ($error)   echo '<p class="notice"><strong>Not saved:</strong> '.h($error).'</p>';

// ---------- 2. Charging slots table ----------
$slots = $pdo->query("
    SELECT l.name, l.charging_slots,
           (SELECT COUNT(*) FROM a3_charge_sessions c
             WHERE c.location_id = l.location_id AND c.status = 'charging') AS in_use
    FROM a3_locations l ORDER BY l.location_id")->fetchAll();

echo '<h2>Charging slots</h2><table><tr><th>Location</th><th>Slots</th><th>In use</th><th>Free</th></tr>';
foreach ($slots as $r) {
    echo '<tr><td>'.h($r['name']).'</td><td>'.h($r['charging_slots']).'</td><td>'.h($r['in_use'])
       .'</td><td>'.h($r['charging_slots'] - $r['in_use']).'</td></tr>';
}
echo '</table>';

// ---------- 3. Charge sessions table ----------
$sql = "SELECT c.charge_id, b.label, l.name AS location, u.username AS started_by,
               c.started_at, c.start_battery, c.status, c.completed_at, c.end_battery, c.created_by
        FROM a3_charge_sessions c
        JOIN a3_bicycles b ON b.bicycle_id = c.bicycle_id
        JOIN a3_locations l ON l.location_id = c.location_id
        JOIN a3_users u ON u.user_id = c.created_by";
$params = [];
if ($isTech) { $sql .= ' WHERE c.created_by = ?'; $params[] = $uid; }
$sql .= ' ORDER BY c.charge_id DESC';
$q = $pdo->prepare($sql);
$q->execute($params);
$sessions = $q->fetchAll();

echo '<h2>'.($isTech ? 'My charge sessions' : 'All charge sessions').'</h2>';
if (!$sessions) {
    echo '<p>No charge sessions.</p>';
} else {
    echo '<table><tr><th>ID</th><th>Bike</th><th>Location</th><th>Started by</th><th>Started</th>'
       .'<th>Start %</th><th>Status</th><th>Completed</th><th>End %</th><th></th></tr>';
    foreach ($sessions as $s) {
        $btn = ($isTech && $s['status'] === 'charging' && (int)$s['created_by'] === $uid)
             ? charge_button('finish', (int)$s['charge_id'], 'Finish') : '';
        echo '<tr><td>'.h($s['charge_id']).'</td><td>'.h($s['label']).'</td><td>'.h($s['location'])
           .'</td><td>'.h($s['started_by']).'</td><td>'.h($s['started_at']).'</td><td>'.h($s['start_battery'])
           .'</td><td>'.h($s['status']).'</td><td>'.h($s['completed_at']).'</td><td>'.h($s['end_battery'])
           .'</td><td>'.$btn.'</td></tr>';
    }
    echo '</table>';
}

// ---------- 4. Eligible bikes table ----------
$eligible = $pdo->query("
    SELECT b.bicycle_id, b.label, l.name AS location, b.battery_percent
    FROM a3_bicycles b
    JOIN a3_locations l ON l.location_id = b.current_location_id
    WHERE b.status = 'available' AND b.battery_percent < 100
      AND NOT EXISTS (SELECT 1 FROM a3_maintenance m
                       WHERE m.bicycle_id = b.bicycle_id AND m.status IN ('open','in_progress'))
      AND NOT EXISTS (SELECT 1 FROM a3_charge_sessions c
                       WHERE c.bicycle_id = b.bicycle_id AND c.status = 'charging')
      AND (SELECT COUNT(*) FROM a3_charge_sessions c
            WHERE c.location_id = l.location_id AND c.status = 'charging') < l.charging_slots
    ORDER BY b.battery_percent, b.bicycle_id")->fetchAll();

echo '<h2>Bikes eligible to charge</h2>';
if (!$eligible) {
    echo '<p>No eligible bikes right now.</p>';
} else {
    echo '<table><tr><th>Bike</th><th>Location</th><th>Battery %</th><th></th></tr>';
    foreach ($eligible as $b) {
        $btn = $isTech ? charge_button('start', (int)$b['bicycle_id'], 'Start charge') : '';
        echo '<tr><td>'.h($b['label']).'</td><td>'.h($b['location']).'</td><td>'
           .h($b['battery_percent']).'</td><td>'.$btn.'</td></tr>';
    }
    echo '</table>';
}
echo '<h2>Explain</h2>';
echo '<p><strong>Which saved records decide whether a slot is taken?</strong> Each row in a3_charge_sessions at that location with status = \'charging\' takes one slot. Free slots are a3_locations.charging_slots minus that count. Finishing a charge sets the row to completed, which frees the slot.</p>';
echo '<p><strong>Why does a charging bike still take a parking spot?</strong> The bike keeps its current_location_id while it charges. It is still physically at that location, so it takes up a parking space even though nobody can ride it.</p>';
page_end();