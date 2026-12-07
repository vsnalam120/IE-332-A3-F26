<?php
// rides.php: a customer starts and ends their own rides.
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/operations.php';

// Only signed-in customers may use this page.
$user = require_login();
require_role($user, 'customer');

// This page accepts GET (view) and POST (start or end a ride).
if ($_SERVER['REQUEST_METHOD'] !== 'GET' && $_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    header('Allow: GET, POST');
    exit('Method not allowed.');
}

$message = null;
$error = null;
$pdo = db();

// The rider comes from the saved account, never from the form.
$riderId = $user['rider_id'];
if ($riderId === null) {
    $error = 'This account is not linked to a rider, so rides are not available.';
}

// ---------- Handle a submitted form ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $riderId !== null) {
    require_csrf(); // stops forms sent from other websites
    $action = $_POST['action'] ?? null;

    // ----- Start a ride -----
    if ($action === 'start') {
        try {
            require_submission_token('ride_start'); // stops the same form being sent twice

            $bikeId = filter_var($_POST['bicycle_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($bikeId === false) {
                throw new RuntimeException('Choose a valid bicycle.');
            }
            $now = date('Y-m-d H:i:s'); // campus time, set in auth.php

            $pdo->beginTransaction();
            ops_lock($pdo); // one operation at a time

            // 1. This rider must not already have an active ride.
            $stmt = $pdo->prepare("SELECT trip_id FROM a3_trips WHERE rider_id = ? AND status = 'active' FOR UPDATE");
            $stmt->execute([$riderId]);
            if ($stmt->fetch()) {
                throw new RuntimeException('You already have an active ride. End it first.');
            }

            // 2. Lock the bike row and read its saved state.
            $stmt = $pdo->prepare('SELECT bicycle_id, label, status, current_location_id, battery_percent FROM a3_bicycles WHERE bicycle_id = ? FOR UPDATE');
            $stmt->execute([$bikeId]);
            $bike = $stmt->fetch();
            if (!$bike) {
                throw new RuntimeException('That bicycle does not exist.');
            }
            if ($bike['status'] !== 'available') {
                throw new RuntimeException('Bicycle ' . $bike['label'] . ' is not available.');
            }
            if ((int)$bike['battery_percent'] < 20) {
                throw new RuntimeException('Bicycle ' . $bike['label'] . ' has less than 20% battery.');
            }
            if ($bike['current_location_id'] === null) {
                throw new RuntimeException('Bicycle ' . $bike['label'] . ' is not parked at a location.');
            }

            // 3. The bike must not be on someone else's active trip.
            $stmt = $pdo->prepare("SELECT trip_id FROM a3_trips WHERE bicycle_id = ? AND status = 'active' FOR UPDATE");
            $stmt->execute([$bikeId]);
            if ($stmt->fetch()) {
                throw new RuntimeException('Bicycle ' . $bike['label'] . ' is already on an active ride.');
            }

            // 4. No unfinished repair.
            $stmt = $pdo->prepare("SELECT COUNT(*) FROM a3_maintenance WHERE bicycle_id = ? AND status <> 'closed' FOR UPDATE");
            $stmt->execute([$bikeId]);
            if ((int)$stmt->fetchColumn() > 0) {
                throw new RuntimeException('Bicycle ' . $bike['label'] . ' has an unfinished repair.');
            }

            // 5. Not charging right now.
            $stmt = $pdo->prepare("SELECT COUNT(*) FROM a3_charge_sessions WHERE bicycle_id = ? AND status = 'charging' FOR UPDATE");
            $stmt->execute([$bikeId]);
            if ((int)$stmt->fetchColumn() > 0) {
                throw new RuntimeException('Bicycle ' . $bike['label'] . ' is charging.');
            }

            // Save the new active trip. The origin is the bike's saved location.
            $stmt = $pdo->prepare("INSERT INTO a3_trips (bicycle_id, rider_id, start_location_id, end_location_id, start_time, end_time, status) VALUES (?, ?, ?, NULL, ?, NULL, 'active')");
            $stmt->execute([$bikeId, $riderId, $bike['current_location_id'], $now]);
            if ($stmt->rowCount() !== 1) {
                throw new RuntimeException('The trip was not saved.');
            }
            $tripId = $pdo->lastInsertId();

            // The bike is now in use and has left its location.
            $stmt = $pdo->prepare("UPDATE a3_bicycles SET status = 'in_use', current_location_id = NULL WHERE bicycle_id = ?");
            $stmt->execute([$bikeId]);
            if ($stmt->rowCount() !== 1) {
                throw new RuntimeException('The bicycle was not updated.');
            }

            $pdo->commit(); // both changes are saved together
            rotate_submission_token('ride_start');

            // Save the message, reload the page, so a refresh cannot resubmit.
            $_SESSION['rides_message'] = 'Ride ' . $tripId . ' started on bicycle ' . $bike['label'] . '.';
            header('Location: rides.php');
            exit;
        } catch (PDOException $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            $error = 'Database error. Nothing was saved.';
        } catch (Exception $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            $error = $e->getMessage();
        }

    // ----- End a ride -----
    } elseif ($action === 'end') {
        try {
            require_submission_token('ride_end');

            $tripId = filter_var($_POST['trip_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            $locationId = filter_var($_POST['location_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($tripId === false || $locationId === false) {
                throw new RuntimeException('Enter a valid trip ID and destination.');
            }
            $now = date('Y-m-d H:i:s');

            $pdo->beginTransaction();
            ops_lock($pdo);

            // 1. The trip must be this rider's and still active.
            $stmt = $pdo->prepare("SELECT trip_id, bicycle_id FROM a3_trips WHERE trip_id = ? AND rider_id = ? AND status = 'active' FOR UPDATE");
            $stmt->execute([$tripId, $riderId]);
            $trip = $stmt->fetch();
            if (!$trip) {
                // Same message whether it is someone else's trip or already ended.
                throw new RuntimeException('Trip ' . $tripId . ' is not one of your active rides.');
            }

            // 2. The bike must be in use.
            $stmt = $pdo->prepare('SELECT bicycle_id, label, status FROM a3_bicycles WHERE bicycle_id = ? FOR UPDATE');
            $stmt->execute([$trip['bicycle_id']]);
            $bike = $stmt->fetch();
            if (!$bike || $bike['status'] !== 'in_use') {
                throw new RuntimeException('The bicycle on this trip is not in use.');
            }

            // 3. The destination must exist.
            $stmt = $pdo->prepare('SELECT location_id, name, parking_capacity FROM a3_locations WHERE location_id = ? FOR UPDATE');
            $stmt->execute([$locationId]);
            $location = $stmt->fetch();
            if (!$location) {
                throw new RuntimeException('That destination does not exist.');
            }

            // 4. Count every bike parked there (any status) and compare to capacity.
            $stmt = $pdo->prepare('SELECT COUNT(*) FROM a3_bicycles WHERE current_location_id = ? FOR UPDATE');
            $stmt->execute([$locationId]);
            $parked = (int)$stmt->fetchColumn();
            if ($parked >= (int)$location['parking_capacity']) {
                throw new RuntimeException($location['name'] . ' is full. Choose another destination.');
            }

            // Complete the trip.
            $stmt = $pdo->prepare("UPDATE a3_trips SET end_location_id = ?, end_time = ?, status = 'completed' WHERE trip_id = ?");
            $stmt->execute([$locationId, $now, $tripId]);
            if ($stmt->rowCount() !== 1) {
                throw new RuntimeException('The trip was not updated.');
            }

            // Park the bike at the destination and use 10 battery points (never below 0).
            $stmt = $pdo->prepare("UPDATE a3_bicycles SET status = 'available', current_location_id = ?, battery_percent = GREATEST(battery_percent - 10, 0) WHERE bicycle_id = ?");
            $stmt->execute([$locationId, $trip['bicycle_id']]);
            if ($stmt->rowCount() !== 1) {
                throw new RuntimeException('The bicycle was not updated.');
            }

            $pdo->commit();
            rotate_submission_token('ride_end');

            $_SESSION['rides_message'] = 'Ride ' . $tripId . ' ended at ' . $location['name'] . '.';
            header('Location: rides.php');
            exit;
        } catch (PDOException $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            $error = 'Database error. Nothing was saved.';
        } catch (Exception $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            $error = $e->getMessage();
        }

    } else {
        $error = 'Unknown action.';
    }
}

// Show a message saved before the reload, then forget it.
if (isset($_SESSION['rides_message'])) {
    $message = $_SESSION['rides_message'];
    unset($_SESSION['rides_message']);
}

// ---------- Read data for the page ----------
$activeTrip = null;
$readyBikes = [];
$myTrips = [];
$locations = [];
if ($riderId !== null) {
    // This rider's active ride, if any.
    $stmt = $pdo->prepare("SELECT t.trip_id, b.label, l.name AS start_name, t.start_time
        FROM a3_trips t
        JOIN a3_bicycles b ON b.bicycle_id = t.bicycle_id
        JOIN a3_locations l ON l.location_id = t.start_location_id
        WHERE t.rider_id = ? AND t.status = 'active'");
    $stmt->execute([$riderId]);
    $activeTrip = $stmt->fetch();

    // Destinations with free parking spaces (every parked bike counts).
    $stmt = $pdo->prepare('SELECT l.location_id, l.name, l.parking_capacity - COUNT(b.bicycle_id) AS free_spaces
        FROM a3_locations l
        LEFT JOIN a3_bicycles b ON b.current_location_id = l.location_id
        GROUP BY l.location_id, l.name, l.parking_capacity
        ORDER BY l.name');
    $stmt->execute();
    $locations = $stmt->fetchAll();

    // Bikes that pass the same readiness rules as Start.
    $stmt = $pdo->prepare("SELECT b.bicycle_id, b.label, b.battery_percent, l.name AS location_name
        FROM a3_bicycles b
        JOIN a3_locations l ON l.location_id = b.current_location_id
        WHERE b.status = 'available' AND b.battery_percent >= 20
          AND NOT EXISTS (SELECT 1 FROM a3_trips t WHERE t.bicycle_id = b.bicycle_id AND t.status = 'active')
          AND NOT EXISTS (SELECT 1 FROM a3_maintenance m WHERE m.bicycle_id = b.bicycle_id AND m.status <> 'closed')
          AND NOT EXISTS (SELECT 1 FROM a3_charge_sessions c WHERE c.bicycle_id = b.bicycle_id AND c.status = 'charging')
        ORDER BY l.name, b.label");
    $stmt->execute();
    $readyBikes = $stmt->fetchAll();

    // Only this rider's own trips.
    $stmt = $pdo->prepare('SELECT t.trip_id, b.label, s.name AS start_name, e.name AS end_name, t.start_time, t.end_time, t.status
        FROM a3_trips t
        JOIN a3_bicycles b ON b.bicycle_id = t.bicycle_id
        JOIN a3_locations s ON s.location_id = t.start_location_id
        LEFT JOIN a3_locations e ON e.location_id = t.end_location_id
        WHERE t.rider_id = ?
        ORDER BY t.start_time DESC, t.trip_id DESC');
    $stmt->execute([$riderId]);
    $myTrips = $stmt->fetchAll();
}

// ---------- Page output ----------
page_start('Customer ride orders', $user);

if ($message !== null) {
    echo '<p class="success">' . h($message) . '</p>';
}
if ($error !== null) {
    echo '<p class="notice">' . h($error) . '</p>';
}

if ($riderId !== null) {
    // Active ride with an End form.
    if ($activeTrip) {
        echo '<h2>Your active ride</h2>';
        echo '<p>Trip ' . h($activeTrip['trip_id']) . ' on bicycle ' . h($activeTrip['label'])
            . ', started at ' . h($activeTrip['start_name']) . ' on ' . h($activeTrip['start_time']) . '.</p>';
        echo '<form class="card" method="post" action="rides.php">';
        csrf_field();
        submission_field('ride_end');
        echo '<input type="hidden" name="action" value="end">';
        echo '<input type="hidden" name="trip_id" value="' . h($activeTrip['trip_id']) . '">';
        echo '<label>Destination <select name="location_id" required>';
        foreach ($locations as $loc) {
            echo '<option value="' . h($loc['location_id']) . '">' . h($loc['name']) . ' (' . h($loc['free_spaces']) . ' free)</option>';
        }
        echo '</select></label> <button type="submit">End ride</button></form>';
    } else {
        // No active ride: list bikes that are ready to start.
        echo '<h2>Start a ride</h2>';
        if (count($readyBikes) === 0) {
            echo '<p>No bicycles are ready right now.</p>';
        } else {
            echo '<table><thead><tr><th>Bicycle</th><th>Location</th><th>Battery</th><th></th></tr></thead><tbody>';
            foreach ($readyBikes as $bike) {
                echo '<tr><td>' . h($bike['label']) . '</td><td>' . h($bike['location_name']) . '</td><td>' . h($bike['battery_percent']) . '%</td><td>';
                echo '<form method="post" action="rides.php">';
                csrf_field();
                submission_field('ride_start');
                echo '<input type="hidden" name="action" value="start">';
                echo '<input type="hidden" name="bicycle_id" value="' . h($bike['bicycle_id']) . '">';
                echo '<button type="submit">Start ride</button></form></td></tr>';
            }
            echo '</tbody></table>';
        }
    }

    // End by trip ID: used to show that other riders' trips are rejected.
    echo '<h2>End a ride by trip ID</h2>';
    echo '<form class="card" method="post" action="rides.php">';
    csrf_field();
    submission_field('ride_end');
    echo '<input type="hidden" name="action" value="end">';
    echo '<label>Trip ID <input type="number" name="trip_id" min="1" required></label> ';
    echo '<label>Destination <select name="location_id" required>';
    foreach ($locations as $loc) {
        echo '<option value="' . h($loc['location_id']) . '">' . h($loc['name']) . ' (' . h($loc['free_spaces']) . ' free)</option>';
    }
    echo '</select></label> <button type="submit">End ride</button></form>';

    // This rider's ride history.
    echo '<h2>My rides</h2>';
    if (count($myTrips) === 0) {
        echo '<p>You have no rides yet.</p>';
    } else {
        echo '<table><thead><tr><th>Trip</th><th>Bicycle</th><th>From</th><th>To</th><th>Start</th><th>End</th><th>Status</th></tr></thead><tbody>';
        foreach ($myTrips as $trip) {
            echo '<tr><td>' . h($trip['trip_id']) . '</td><td>' . h($trip['label']) . '</td><td>' . h($trip['start_name'])
                . '</td><td>' . h($trip['end_name'] ?? '') . '</td><td>' . h($trip['start_time']) . '</td><td>' . h($trip['end_time'] ?? '')
                . '</td><td>' . h($trip['status']) . '</td></tr>';
        }
        echo '</tbody></table>';
    }
}

// Answers to the starter's Explain question.
echo '<h2>Explain</h2>';
echo '<p><strong>Which transaction stops two customers taking the same bicycle?</strong> The Start ride transaction. '
    . 'It first calls ops_lock, so operations run one at a time. It then locks the bicycle row with SELECT ... FOR UPDATE '
    . 'and rechecks that the bicycle is available and has no active trip. If two customers press Start together, the second one '
    . 'waits, then sees the bicycle is in_use with an active trip, and its transaction rolls back without saving anything.</p>';
echo '<p><strong>Parking.</strong> On start, the bicycle\'s location is set to NULL, so it leaves its origin and frees a space there. '
    . 'On end, it is placed at the destination and takes one space. That is why End counts every bicycle parked at the destination '
    . '(including retired, charging and maintenance ones) before allowing the return.</p>';
echo '<p><strong>Readiness.</strong> An in_use bicycle is not ready, so starting a ride lowers the ready count by one. '
    . 'After the ride ends it is available again, but it is only ready if its battery is still at least 20% after the 10 point drop '
    . 'and it has no open repair or active charge.</p>';
echo '<p><strong>Trip counts.</strong> Starting a ride adds an active trip, which the dashboard does not count. Only completed trips count, '
    . 'so the trip appears in the completed trip count, rider count and daily chart after it ends, on the date it started.</p>';

page_end();