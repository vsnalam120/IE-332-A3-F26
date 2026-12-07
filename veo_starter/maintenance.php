<?php
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/operations.php';

$user = require_login();
require_staff($user);

if (!in_array($_SERVER['REQUEST_METHOD'], ['GET', 'POST'], true)) {
    http_response_code(405);
    header('Allow: GET, POST');
    exit('This page accepts only GET and POST.');
}

$pdo = db();
$message = '';
$error = '';
$purpose = 'complete-repair';

if (!empty($_SESSION['maintenance_message']) && is_string($_SESSION['maintenance_message'])) {
    $message = $_SESSION['maintenance_message'];
    unset($_SESSION['maintenance_message']);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        require_csrf();
        $postedId = $_POST['request_id'] ?? null;
        if (!is_string($postedId) || !preg_match('/^[1-9][0-9]*$/', $postedId)) {
            throw new InvalidArgumentException('Enter a valid repair.');
        }
        if ($user['role'] !== 'technician') {
            throw new InvalidArgumentException('Only the assigned technician can complete a repair.');
        }
        require_submission_token($purpose);

        $pdo->beginTransaction();
        ops_lock($pdo);

        $jobQuery = $pdo->prepare(
            'SELECT request_id, bicycle_id, assigned_to, status, required_part_id, required_quantity
             FROM a3_maintenance
             WHERE request_id = ?
             FOR UPDATE'
        );
        $jobQuery->execute([(int)$postedId]);
        $job = $jobQuery->fetch();
        if (!$job) {
            throw new InvalidArgumentException('That repair does not exist.');
        }
        if ($job['status'] === 'closed') {
            throw new InvalidArgumentException('That repair is already closed, so it was not completed again.');
        }
        if (!in_array($job['status'], ['open', 'in_progress'], true)) {
            throw new InvalidArgumentException('That repair cannot be completed.');
        }
        if ((int)$job['assigned_to'] !== (int)$user['user_id']) {
            throw new InvalidArgumentException('This repair is assigned to a different technician.');
        }

        $quantity = (int)$job['required_quantity'];
        $partId = $job['required_part_id'] !== null ? (int)$job['required_part_id'] : 0;
        if ($quantity < 0 || ($quantity > 0 && $partId < 1)) {
            throw new RuntimeException('The saved part requirement is not usable.');
        }
        if ($partId > 0) {
            $partQuery = $pdo->prepare(
                'SELECT part_id, quantity_on_hand
                 FROM a3_parts
                 WHERE part_id = ?
                 FOR UPDATE'
            );
            $partQuery->execute([$partId]);
            $part = $partQuery->fetch();
            if (!$part) {
                throw new RuntimeException('The part for this repair is missing.');
            }
            if ((int)$part['quantity_on_hand'] < $quantity) {
                throw new InvalidArgumentException('Not enough stock to complete this repair. Nothing was changed.');
            }
            if ($quantity > 0) {
                $updatePart = $pdo->prepare(
                    'UPDATE a3_parts
                     SET quantity_on_hand = quantity_on_hand - ?
                     WHERE part_id = ? AND quantity_on_hand >= ?'
                );
                $updatePart->execute([$quantity, $partId, $quantity]);
                if ($updatePart->rowCount() !== 1) {
                    throw new RuntimeException('Stock was not updated.');
                }
            }
        }

        $bikeQuery = $pdo->prepare(
            'SELECT bicycle_id, status, battery_percent
             FROM a3_bicycles
             WHERE bicycle_id = ?
             FOR UPDATE'
        );
        $bikeQuery->execute([(int)$job['bicycle_id']]);
        $bike = $bikeQuery->fetch();
        if (!$bike) {
            throw new RuntimeException('The bicycle for this repair is missing.');
        }

        $othersQuery = $pdo->prepare(
            "SELECT request_id
             FROM a3_maintenance
             WHERE bicycle_id = ? AND request_id <> ? AND status <> 'closed'
             FOR UPDATE"
        );
        $othersQuery->execute([(int)$job['bicycle_id'], (int)$job['request_id']]);
        $otherOpenRepairs = $othersQuery->fetchAll();

        $closeJob = $pdo->prepare(
            "UPDATE a3_maintenance
             SET status = 'closed', closed_at = ?, completed_by = ?
             WHERE request_id = ? AND status IN ('open', 'in_progress')"
        );
        $closeJob->execute([date('Y-m-d H:i:s'), (int)$user['user_id'], (int)$job['request_id']]);
        if ($closeJob->rowCount() !== 1) {
            throw new RuntimeException('The repair was not closed.');
        }

        if ($otherOpenRepairs === [] && $bike['status'] === 'maintenance') {
            $updateBike = $pdo->prepare(
                "UPDATE a3_bicycles
                 SET status = 'available'
                 WHERE bicycle_id = ? AND status = 'maintenance'"
            );
            $updateBike->execute([(int)$bike['bicycle_id']]);
            if ($updateBike->rowCount() !== 1) {
                throw new RuntimeException('The bicycle state was not updated.');
            }
        }

        $pdo->commit();
        rotate_submission_token($purpose);
        $_SESSION['maintenance_message'] = 'Repair ' . (int)$job['request_id'] . ' was completed. Battery was left at ' . (int)$bike['battery_percent'] . '%.';
        header('Location: maintenance.php');
        exit;
    } catch (Throwable $failure) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $error = $failure instanceof InvalidArgumentException
            ? $failure->getMessage()
            : 'The repair could not be saved. Stock, the job, and the bicycle were left unchanged.';
    }
}

$listSql = 'SELECT m.request_id, m.bicycle_id, m.issue, m.required_quantity, m.status, m.assigned_to,
                   m.opened_at, m.closed_at,
                   b.label AS bicycle_label, b.status AS bike_status, b.battery_percent,
                   p.part_id, p.name AS part_name, p.quantity_on_hand,
                   u.username AS assigned_username
            FROM a3_maintenance m
            JOIN a3_bicycles b ON m.bicycle_id = b.bicycle_id
            JOIN a3_users u ON m.assigned_to = u.user_id
            LEFT JOIN a3_parts p ON m.required_part_id = p.part_id';
if ($user['role'] === 'technician') {
    $jobsStmt = $pdo->prepare($listSql . ' WHERE m.assigned_to = ? ORDER BY m.request_id ASC');
    $jobsStmt->execute([(int)$user['user_id']]);
} else {
    $jobsStmt = $pdo->query($listSql . ' ORDER BY m.request_id ASC');
}
$jobs = $jobsStmt->fetchAll();

page_start('Complete an assigned repair', $user);
?>
<?php if ($message !== ''): ?><p class="success" role="status"><?= h($message) ?></p><?php endif; ?>
<?php if ($error !== ''): ?><p class="notice" role="alert"><?= h($error) ?></p><?php endif; ?>
<h2>Repair jobs</h2>
<p>A manager can inspect every job. A technician sees only assigned jobs and can complete an unresolved one when saved stock covers the saved part quantity.</p>
<table>
    <thead>
        <tr>
            <th>Repair</th>
            <th>Bicycle</th>
            <th>Assigned technician</th>
            <th>Issue</th>
            <th>Part needed (stock)</th>
            <th>Status</th>
            <th>Action</th>
        </tr>
    </thead>
    <tbody>
        <?php foreach ($jobs as $job): ?>
            <tr>
                <td><?= h((string)$job['request_id']) ?></td>
                <td><?= h($job['bicycle_label']) ?> (<?= h($job['bike_status']) ?>, <?= h((string)$job['battery_percent']) ?>%)</td>
                <td><?= h($job['assigned_username']) ?></td>
                <td><?= h($job['issue']) ?></td>
                <td>
                    <?php if ($job['part_id'] !== null): ?>
                        <?= h($job['part_name']) ?> &times; <?= h((string)$job['required_quantity']) ?> (stock <?= h((string)$job['quantity_on_hand']) ?>)
                    <?php else: ?>
                        None
                    <?php endif; ?>
                </td>
                <td><?= h($job['status']) ?></td>
                <td>
                    <?php if ($user['role'] === 'technician' && in_array($job['status'], ['open', 'in_progress'], true)): ?>
                        <form method="post" action="maintenance.php">
                            <?php csrf_field(); ?>
                            <?php submission_field($purpose); ?>
                            <input type="hidden" name="request_id" value="<?= h((string)$job['request_id']) ?>">
                            <button type="submit">Complete repair</button>
                        </form>
                    <?php elseif ($job['status'] === 'closed'): ?>
                        Closed
                    <?php else: ?>
                        Open
                    <?php endif; ?>
                </td>
            </tr>
        <?php endforeach; ?>
    </tbody>
</table>
<h2>Explain</h2>
<p><strong>Why must authorization and stock be rechecked before saving?</strong> The list on screen can be stale. Inside the transaction the locked repair row is the authority for <code>assigned_to</code>, and the locked part row is the authority for <code>quantity_on_hand</code>. A technician who is no longer assigned, or a stock balance that has since dropped below <code>required_quantity</code>, is rejected before any update.</p>
<p><strong>What should a repeated completion do?</strong> It finds the repair already <code>closed</code>, updates nothing, and rolls back. Stock, the job, and the bicycle battery stay as they were.</p>
<?php page_end(); ?>
