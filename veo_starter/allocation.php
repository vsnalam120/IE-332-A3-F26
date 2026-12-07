
<?php
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/operations.php';

$user = require_login();
require_staff($user);

$pdo = db();
$flash = $_SESSION['allocation_flash'] ?? null;
unset($_SESSION['allocation_flash']);

/*
 * Return the number of service-ready bicycles at a location.
 * Service-ready means:
 * - available
 * - battery >= 20%
 * - has a current location
 * - no unresolved maintenance
 * - no active charging session
 */
function allocation_ready_count(PDO $pdo, int $locationId): int
{
    $sql = "
        SELECT COUNT(*)
        FROM a3_bicycles b
        WHERE b.current_location_id = ?
          AND b.status = 'available'
          AND b.battery_percent >= 20
          AND NOT EXISTS (
              SELECT 1
              FROM a3_maintenance m
              WHERE m.bicycle_id = b.bicycle_id
                AND m.status IN ('open', 'in_progress')
          )
          AND NOT EXISTS (
              SELECT 1
              FROM a3_charge_sessions c
              WHERE c.bicycle_id = b.bicycle_id
                AND c.status = 'charging'
          )
    ";

    $stmt = $pdo->prepare($sql);
    $stmt->execute([$locationId]);

    return (int)$stmt->fetchColumn();
}

/* =========================================================
   PROCESS TRANSFER COMPLETION
   ========================================================= */

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    require_csrf();

    try {
        // Only technicians can complete their own assigned transfers.
        require_role($user, 'technician');

        require_submission_token('allocation');

        $transferId = filter_input(
            INPUT_POST,
            'transfer_id',
            FILTER_VALIDATE_INT
        );

        if (!$transferId || $transferId < 1) {
            throw new InvalidArgumentException('Invalid transfer ID.');
        }

        $pdo->beginTransaction();

        // MUST be the first database lock in this transaction.
        $plan = ops_lock($pdo);

        // Lock and re-read the transfer.
        $stmt = $pdo->prepare("
            SELECT
                transfer_id,
                bicycle_id,
                from_location_id,
                to_location_id,
                status,
                allocation_plan_id,
                assigned_to
            FROM a3_transfers
            WHERE transfer_id = ?
              AND allocation_plan_id = 1
            FOR UPDATE
        ");
        $stmt->execute([$transferId]);
        $transfer = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$transfer) {
            throw new DomainException(
                'Transfer not found in allocation plan 1.'
            );
        }

        // Confirm it is still pending.
        if ($transfer['status'] !== 'pending') {
            throw new DomainException(
                'This transfer has already been completed.'
            );
        }

        // Recheck assignment using the saved database value.
        if ((int)$transfer['assigned_to'] !== (int)$user['user_id']) {
            throw new DomainException(
                'You are not assigned to this transfer.'
            );
        }

        $bicycleId = (int)$transfer['bicycle_id'];
        $originId = (int)$transfer['from_location_id'];
        $destinationId = (int)$transfer['to_location_id'];

        // A bicycle cannot be transferred to its current location.
        if ($originId === $destinationId) {
            throw new DomainException(
                'Origin and destination must be different.'
            );
        }

        // Lock and re-read the bicycle.
        $stmt = $pdo->prepare("
            SELECT
                bicycle_id,
                label,
                status,
                current_location_id,
                battery_percent
            FROM a3_bicycles
            WHERE bicycle_id = ?
            FOR UPDATE
        ");
        $stmt->execute([$bicycleId]);
        $bicycle = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$bicycle) {
            throw new DomainException('Bicycle not found.');
        }

        // Confirm the bicycle is still at its recorded origin.
        if ((int)$bicycle['current_location_id'] !== $originId) {
            throw new DomainException(
                'The bicycle is no longer at the recorded origin.'
            );
        }

        // Confirm the bicycle is service-ready.
        if (
            $bicycle['status'] !== 'available' ||
            (int)$bicycle['battery_percent'] < 20
        ) {
            throw new DomainException(
                'The bicycle is not service-ready.'
            );
        }

        $stmt = $pdo->prepare("
            SELECT COUNT(*)
            FROM a3_maintenance
            WHERE bicycle_id = ?
              AND status IN ('open', 'in_progress')
        ");
        $stmt->execute([$bicycleId]);

        if ((int)$stmt->fetchColumn() > 0) {
            throw new DomainException(
                'The bicycle has an unresolved repair.'
            );
        }

        $stmt = $pdo->prepare("
            SELECT COUNT(*)
            FROM a3_charge_sessions
            WHERE bicycle_id = ?
              AND status = 'charging'
        ");
        $stmt->execute([$bicycleId]);

        if ((int)$stmt->fetchColumn() > 0) {
            throw new DomainException(
                'The bicycle is currently charging.'
            );
        }

        // Retrieve origin and destination targets and capacities.
       
$stmt = $pdo->prepare("
    SELECT
        l.location_id,
        l.name,
        l.parking_capacity,
        t.target_ready
    FROM a3_locations l
    JOIN a3_allocation_targets t
        ON t.location_id = l.location_id
       AND t.plan_id = 1
    WHERE l.location_id IN (?, ?)
");

        $stmt->execute([$originId, $destinationId]);

        $locations = [];

        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $location) {
            $locations[(int)$location['location_id']] = $location;
        }

        if (
            !isset($locations[$originId]) ||
            !isset($locations[$destinationId])
        ) {
            throw new DomainException(
                'An allocation target is missing for this location.'
            );
        }

        $origin = $locations[$originId];
        $destination = $locations[$destinationId];

        // Recalculate ready counts inside the transaction.
        $originReady = allocation_ready_count($pdo, $originId);
        $destinationReady = allocation_ready_count($pdo, $destinationId);

        // Origin must have more ready bicycles than its target.
        if ($originReady <= (int)$origin['target_ready']) {
            throw new DomainException(
                'The origin does not have a surplus of ready bicycles.'
            );
        }

        // Destination must have fewer ready bicycles than its target.
        if ($destinationReady >= (int)$destination['target_ready']) {
            throw new DomainException(
                'The destination does not have a ready-bicycle deficit.'
            );
        }

        // Parking occupancy counts ALL bicycles, including retired bikes.
        $stmt = $pdo->prepare("
            SELECT COUNT(*)
            FROM a3_bicycles
            WHERE current_location_id = ?
        ");
        $stmt->execute([$destinationId]);

        $destinationOccupied = (int)$stmt->fetchColumn();

        if (
            $destinationOccupied >=
            (int)$destination['parking_capacity']
        ) {
            throw new DomainException(
                'The destination has no available parking spaces.'
            );
        }

        // Calculate remaining plan moves.
        $stmt = $pdo->prepare("
            SELECT COUNT(*)
            FROM a3_transfers
            WHERE allocation_plan_id = 1
              AND status = 'completed'
        ");
        $stmt->execute();

        $completedMoves = (int)$stmt->fetchColumn();
        $remainingMoves = (int)$plan['move_budget'] - $completedMoves;

        if ($remainingMoves <= 0) {
            throw new DomainException(
                'The allocation plan has no remaining moves.'
            );
        }

        // Update bicycle location. Battery and status are preserved.
        $stmt = $pdo->prepare("
            UPDATE a3_bicycles
            SET current_location_id = ?
            WHERE bicycle_id = ?
              AND current_location_id = ?
              AND status = 'available'
        ");
        $stmt->execute([
            $destinationId,
            $bicycleId,
            $originId
        ]);

        if ($stmt->rowCount() !== 1) {
            throw new DomainException(
                'Bicycle location could not be updated.'
            );
        }

        // Record completion actor and actual completion time.
        $stmt = $pdo->prepare("
            UPDATE a3_transfers
            SET
                status = 'completed',
                completed_at = CURRENT_TIMESTAMP,
                completed_by = ?
            WHERE transfer_id = ?
              AND status = 'pending'
              AND assigned_to = ?
        ");
        $stmt->execute([
            (int)$user['user_id'],
            $transferId,
            (int)$user['user_id']
        ]);

        if ($stmt->rowCount() !== 1) {
            throw new DomainException(
                'Transfer completion could not be recorded.'
            );
        }

        // Both changes succeed together.
        $pdo->commit();

        // Prevent reuse of the same form submission.
        rotate_submission_token('allocation');

        $_SESSION['allocation_flash'] = [
            'type' => 'success',
            'message' => 'Transfer ' . $transferId .
                ' completed successfully.'
        ];

    } catch (Throwable $error) {

        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        // Show validation messages; keep unexpected database details
        // out of the browser.
        if (
            $error instanceof DomainException ||
            $error instanceof InvalidArgumentException
        ) {
            $message = $error->getMessage();
        } else {
            error_log('Allocation error: ' . $error->getMessage());
            $message = 'The transfer could not be completed. Check the application error log.';
        }

        $_SESSION['allocation_flash'] = [
            'type' => 'error',
            'message' => $message
        ];
    }

    header('Location: allocation.php');
    exit;
}

/* =========================================================
   DISPLAY PLAN, TARGETS AND TRANSFER REQUESTS
   ========================================================= */

// Read plan 1.
$stmt = $pdo->prepare("
    SELECT plan_id, label, move_budget
    FROM a3_allocation_plans
    WHERE plan_id = 1
");
$stmt->execute();
$plan = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$plan) {
    http_response_code(500);
    exit('Allocation plan 1 was not found.');
}

// Calculate completed and remaining moves.
$stmt = $pdo->prepare("
    SELECT COUNT(*)
    FROM a3_transfers
    WHERE allocation_plan_id = 1
      AND status = 'completed'
");
$stmt->execute();

$completedMoves = (int)$stmt->fetchColumn();
$remainingMoves = max(
    0,
    (int)$plan['move_budget'] - $completedMoves
);

// Retrieve all location targets, ready counts and parking occupancy.
$stmt = $pdo->prepare("
    SELECT
        l.location_id,
        l.name,
        l.parking_capacity,
        t.target_ready
    FROM a3_locations l
    INNER JOIN a3_allocation_targets t
        ON t.location_id = l.location_id
       AND t.plan_id = 1
    ORDER BY l.location_id
");
$stmt->execute();
$locations = $stmt->fetchAll(PDO::FETCH_ASSOC);

foreach ($locations as &$location) {
    $locationId = (int)$location['location_id'];

    $location['ready_count'] =
        allocation_ready_count($pdo, $locationId);

    $stmt = $pdo->prepare("
        SELECT COUNT(*)
        FROM a3_bicycles
        WHERE current_location_id = ?
    ");
    $stmt->execute([$locationId]);

    $location['parked_count'] = (int)$stmt->fetchColumn();

    $location['remaining_capacity'] =
        (int)$location['parking_capacity'] -
        (int)$location['parked_count'];
}
unset($location);

// Managers inspect every transfer.
// Technicians inspect only transfers assigned to themselves.
$sql = "
    SELECT
        tr.transfer_id,
        tr.status,
        tr.bicycle_id,
        tr.from_location_id,
        tr.to_location_id,
        tr.assigned_to,
        tr.completed_at,
        tr.completed_by,
        b.label AS bicycle_label,
        origin.name AS origin_name,
        destination.name AS destination_name,
        assigned.username AS assigned_username,
        completed.username AS completed_username
    FROM a3_transfers tr
    INNER JOIN a3_bicycles b
        ON b.bicycle_id = tr.bicycle_id
    INNER JOIN a3_locations origin
        ON origin.location_id = tr.from_location_id
    INNER JOIN a3_locations destination
        ON destination.location_id = tr.to_location_id
    INNER JOIN a3_users assigned
        ON assigned.user_id = tr.assigned_to
    LEFT JOIN a3_users completed
        ON completed.user_id = tr.completed_by
    WHERE tr.allocation_plan_id = 1
";

$params = [];

if ($user['role'] === 'technician') {
    $sql .= " AND tr.assigned_to = ?";
    $params[] = (int)$user['user_id'];
}

$sql .= " ORDER BY tr.status, tr.transfer_id";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$transfers = $stmt->fetchAll(PDO::FETCH_ASSOC);

page_start('Bicycle relocation', $user);
?>

<h2>Allocation plan</h2>

<p>
    <strong><?php echo h($plan['label']); ?></strong>
</p>

<p>
    Total move allowance:
    <strong><?php echo h($plan['move_budget']); ?></strong>
</p>

<p>
    Completed moves:
    <strong><?php echo h($completedMoves); ?></strong>
</p>

<p>
    Remaining moves:
    <strong><?php echo h($remainingMoves); ?></strong>
</p>

<?php if ($flash): ?>
    <p class="notice">
        <strong><?php echo h($flash['message']); ?></strong>
    </p>
<?php endif; ?>

<h2>Location targets and readiness</h2>

<table>
    <thead>
        <tr>
            <th>Location</th>
            <th>Ready bikes</th>
            <th>Target ready</th>
            <th>Parked bikes</th>
            <th>Parking capacity</th>
            <th>Spaces remaining</th>
        </tr>
    </thead>
    <tbody>
        <?php foreach ($locations as $location): ?>
            <tr>
                <td><?php echo h($location['name']); ?></td>
                <td><?php echo h($location['ready_count']); ?></td>
                <td><?php echo h($location['target_ready']); ?></td>
                <td><?php echo h($location['parked_count']); ?></td>
                <td><?php echo h($location['parking_capacity']); ?></td>
                <td><?php echo h($location['remaining_capacity']); ?></td>
            </tr>
        <?php endforeach; ?>
    </tbody>
</table>

<h2>Transfer requests</h2>

<?php if (!$transfers): ?>
    <p class="notice">There are no transfer requests assigned to this account.</p>
<?php else: ?>

    <table>
        <thead>
            <tr>
                <th>Transfer</th>
                <th>Bicycle</th>
                <th>Origin</th>
                <th>Destination</th>
                <th>Assigned technician</th>
                <th>Status</th>
                <th>Completion</th>
                <th>Action</th>
            </tr>
        </thead>
        <tbody>
            <?php foreach ($transfers as $transfer): ?>
                <tr>
                    <td><?php echo h($transfer['transfer_id']); ?></td>

                    <td><?php echo h($transfer['bicycle_label']); ?></td>

                    <td><?php echo h($transfer['origin_name']); ?></td>

                    <td><?php echo h($transfer['destination_name']); ?></td>

                    <td><?php echo h($transfer['assigned_username']); ?></td>

                    <td><?php echo h($transfer['status']); ?></td>

                    <td>
                        <?php if ($transfer['completed_at']): ?>
                            <?php echo h($transfer['completed_at']); ?>
                            <br>
                            By: <?php echo h($transfer['completed_username']); ?>
                        <?php else: ?>
                            Not completed
                        <?php endif; ?>
                    </td>

                    <td>
                        <?php if (
                            $user['role'] === 'technician' &&
                            $transfer['status'] === 'pending'
                        ): ?>

                            <form method="post" action="allocation.php">
                                <?php csrf_field(); ?>
                                <?php submission_field('allocation'); ?>

                                <input
                                    type="hidden"
                                    name="transfer_id"
                                    value="<?php echo h($transfer['transfer_id']); ?>"
                                >

                                <button type="submit">
                                    Complete transfer
                                </button>
                            </form>

                        <?php elseif ($transfer['status'] === 'completed'): ?>

                            Completed

                        <?php else: ?>

                            Inspection only

                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
        </tbody>
    </table>

<?php endif; ?>

<?php page_end(); ?>
