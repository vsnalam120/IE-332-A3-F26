<?php
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/operations.php';

$user = require_login();
require_role($user, 'manager');

if (!in_array($_SERVER['REQUEST_METHOD'], ['GET', 'POST'], true)) {
    http_response_code(405);
    header('Allow: GET, POST');
    exit('This page accepts only GET and POST.');
}

$pdo = db();
$message = '';
$error = '';
$purpose = 'receive-parts';

if (!empty($_SESSION['procurement_message']) && is_string($_SESSION['procurement_message'])) {
    $message = $_SESSION['procurement_message'];
    unset($_SESSION['procurement_message']);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        require_csrf();
        $postedId = $_POST['order_id'] ?? null;
        if (!is_string($postedId) || !preg_match('/^[1-9][0-9]*$/', $postedId)) {
            throw new InvalidArgumentException('Enter a valid purchase order.');
        }
        require_submission_token($purpose);

        $pdo->beginTransaction();
        ops_lock($pdo);

        $orderQuery = $pdo->prepare(
            'SELECT order_id, part_id, quantity, status
             FROM a3_purchase_orders
             WHERE order_id = ?
             FOR UPDATE'
        );
        $orderQuery->execute([(int)$postedId]);
        $order = $orderQuery->fetch();
        if (!$order) {
            throw new InvalidArgumentException('That purchase order does not exist.');
        }
        if ($order['status'] !== 'ordered') {
            throw new InvalidArgumentException('That order is no longer ordered, so it was not received again.');
        }

        $quantity = (int)$order['quantity'];
        $partId = (int)$order['part_id'];
        if ($quantity < 1 || $partId < 1) {
            throw new InvalidArgumentException('The saved order cannot be received.');
        }

        $partQuery = $pdo->prepare(
            'SELECT part_id, quantity_on_hand
             FROM a3_parts
             WHERE part_id = ?
             FOR UPDATE'
        );
        $partQuery->execute([$partId]);
        $part = $partQuery->fetch();
        if (!$part) {
            throw new RuntimeException('The part on this order is missing.');
        }

        $updatePart = $pdo->prepare(
            'UPDATE a3_parts
             SET quantity_on_hand = quantity_on_hand + ?
             WHERE part_id = ?'
        );
        $updatePart->execute([$quantity, $partId]);
        if ($updatePart->rowCount() !== 1) {
            throw new RuntimeException('Stock was not updated.');
        }

        $updateOrder = $pdo->prepare(
            "UPDATE a3_purchase_orders
             SET status = 'received', received_by = ?, received_at = ?
             WHERE order_id = ? AND status = 'ordered'"
        );
        $updateOrder->execute([(int)$user['user_id'], date('Y-m-d H:i:s'), (int)$order['order_id']]);
        if ($updateOrder->rowCount() !== 1) {
            throw new RuntimeException('The order was not marked received.');
        }

        $pdo->commit();
        rotate_submission_token($purpose);
        $_SESSION['procurement_message'] = 'Order ' . (int)$order['order_id'] . ' was received. Stock increased by the saved quantity of ' . $quantity . '.';
        header('Location: procurement.php');
        exit;
    } catch (Throwable $failure) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $error = $failure instanceof InvalidArgumentException
            ? $failure->getMessage()
            : 'The receipt could not be saved. Stock and the order were left unchanged.';
    }
}

$ordersStmt = $pdo->query(
    'SELECT po.order_id, po.quantity, po.status, po.received_at,
            p.part_id, p.name AS part_name, p.quantity_on_hand,
            s.name AS supplier_name, u.username AS received_by_name
     FROM a3_purchase_orders po
     JOIN a3_parts p ON po.part_id = p.part_id
     JOIN a3_suppliers s ON po.supplier_id = s.supplier_id
     LEFT JOIN a3_users u ON po.received_by = u.user_id
     ORDER BY po.order_id ASC'
);
$orders = $ordersStmt->fetchAll();

page_start('Receive parts', $user);
?>
<?php if ($message !== ''): ?><p class="success" role="status"><?= h($message) ?></p><?php endif; ?>
<?php if ($error !== ''): ?><p class="notice" role="alert"><?= h($error) ?></p><?php endif; ?>
<h2>Purchase orders</h2>
<p>A manager receives an existing ordered purchase order in full. The saved quantity is added to stock, and the same stock is then visible to repairs.</p>
<table>
    <thead>
        <tr>
            <th>Order ID</th>
            <th>Supplier</th>
            <th>Part</th>
            <th>Current stock</th>
            <th>Order quantity</th>
            <th>Status</th>
            <th>Received by / at</th>
            <th>Action</th>
        </tr>
    </thead>
    <tbody>
        <?php foreach ($orders as $row): ?>
            <tr>
                <td><?= h((string)$row['order_id']) ?></td>
                <td><?= h($row['supplier_name']) ?></td>
                <td><?= h($row['part_name']) ?> (ID: <?= h((string)$row['part_id']) ?>)</td>
                <td><?= h((string)$row['quantity_on_hand']) ?></td>
                <td><?= h((string)$row['quantity']) ?></td>
                <td><?= h($row['status']) ?></td>
                <td>
                    <?php if ($row['status'] === 'received'): ?>
                        <?= h((string)($row['received_by_name'] ?? '')) ?> at <?= h((string)($row['received_at'] ?? '')) ?>
                    <?php else: ?>
                        —
                    <?php endif; ?>
                </td>
                <td>
                    <?php if ($row['status'] === 'ordered'): ?>
                        <form method="post" action="procurement.php">
                            <?php csrf_field(); ?>
                            <?php submission_field($purpose); ?>
                            <input type="hidden" name="order_id" value="<?= h((string)$row['order_id']) ?>">
                            <button type="submit">Receive</button>
                        </form>
                    <?php else: ?>
                        Completed
                    <?php endif; ?>
                </td>
            </tr>
        <?php endforeach; ?>
    </tbody>
</table>
<h2>Explain</h2>
<p><strong>Why is an ordered quantity not yet usable stock?</strong> The quantity on an ordered purchase order is still incoming. It is not added to <code>quantity_on_hand</code> until this receipt commits, so a repair cannot consume it before the parts are actually received.</p>
<p><strong>Which check prevents double receipt?</strong> Inside the transaction the order row is locked and updated only while <code>status</code> is still <code>ordered</code>. A repeated receipt finds that status already changed, updates zero rows, and rolls back, so stock is not increased again.</p>
<?php page_end(); ?>
