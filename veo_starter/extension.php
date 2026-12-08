<?php
// E1 Parts shortages: read-only scenario analysis.
// Compares unresolved repair demand with current stock and pending (ordered) supply,
// then repeats the projection with one selected delivery treated as delayed.
// This page never writes: it only answers GET requests and reads inside a READ ONLY transaction.
require_once __DIR__.'/auth.php';
require_once __DIR__.'/operations.php';
$user=require_login();
require_staff($user);
if ($_SERVER['REQUEST_METHOD']!=='GET') { http_response_code(405); header('Allow: GET'); exit('This analysis is read-only.'); }

$pdo=db();
$error=null;
$parts=[]; $jobs=[]; $pendingOrders=[];

// Input: optional order to treat as delayed. 0 means "no scenario, baseline only".
$excludeOrder=0;
if (isset($_GET['exclude_order']) && $_GET['exclude_order']!=='') {
    $excludeOrder=filter_var($_GET['exclude_order'], FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
    if ($excludeOrder===false) { $excludeOrder=0; $error='The selected order is not a valid order number, so no delivery was excluded.'; }
}
$showAll=isset($_GET['show_all']) && $_GET['show_all']==='1';

try {
    // READ ONLY makes the database reject any accidental write in this block.
    $pdo->exec('START TRANSACTION READ ONLY');

    // Pending orders for the drop-down (only status 'ordered' counts as incoming supply).
    $pendingOrders=$pdo->query(
        "SELECT o.order_id, o.part_id, p.name AS part_name, o.quantity, o.expected_date, s.name AS supplier_name
         FROM a3_purchase_orders o
         JOIN a3_parts p ON p.part_id=o.part_id
         JOIN a3_suppliers s ON s.supplier_id=o.supplier_id
         WHERE o.status='ordered'
         ORDER BY o.part_id, o.expected_date, o.order_id"
    )->fetchAll();

    // The selected order must be a pending order; otherwise ignore it and say so.
    $selectedOrder=null;
    if ($excludeOrder>0) {
        foreach ($pendingOrders as $o) { if ((int)$o['order_id']===$excludeOrder) { $selectedOrder=$o; break; } }
        if ($selectedOrder===null) { $error='Order '.$excludeOrder.' is not a pending order (it may already be received or may not exist), so no delivery was excluded.'; $excludeOrder=0; }
    }

    // Main E1 query. Demand and supply are each aggregated per part in their own
    // subquery FIRST, then joined to a3_parts. Joining the raw rows directly would
    // multiply each repair row by each order row and inflate both totals.
    $query=$pdo->prepare(
        "SELECT p.part_id, p.name, p.quantity_on_hand AS stock,
                COALESCE(d.demand_qty,0)    AS demand_qty,
                COALESCE(d.job_count,0)     AS job_count,
                COALESCE(s.incoming_all,0)  AS incoming_all,
                COALESCE(s.incoming_scn,0)  AS incoming_scn,
                COALESCE(s.order_count,0)   AS order_count,
                GREATEST(COALESCE(d.demand_qty,0) - p.quantity_on_hand, 0) AS short_now,
                GREATEST(COALESCE(d.demand_qty,0) - p.quantity_on_hand - COALESCE(s.incoming_all,0), 0) AS short_base,
                GREATEST(COALESCE(d.demand_qty,0) - p.quantity_on_hand - COALESCE(s.incoming_scn,0), 0) AS short_scn
         FROM a3_parts p
         LEFT JOIN (
             SELECT required_part_id AS part_id, SUM(required_quantity) AS demand_qty, COUNT(*) AS job_count
             FROM a3_maintenance
             WHERE status IN ('open','in_progress') AND required_part_id IS NOT NULL AND required_quantity>0
             GROUP BY required_part_id
         ) d ON d.part_id=p.part_id
         LEFT JOIN (
             SELECT part_id,
                    SUM(quantity) AS incoming_all,
                    SUM(CASE WHEN order_id=? THEN 0 ELSE quantity END) AS incoming_scn,
                    COUNT(*) AS order_count
             FROM a3_purchase_orders
             WHERE status='ordered'
             GROUP BY part_id
         ) s ON s.part_id=p.part_id
         ORDER BY p.part_id"
    );
    $query->execute([$excludeOrder]);
    $parts=$query->fetchAll();

    // Unresolved repair jobs that need a part, to show which repairs and bicycles are affected.
    $jobs=$pdo->query(
        "SELECT m.request_id, m.status, m.issue, m.opened_at, m.required_part_id, m.required_quantity,
                b.label AS bicycle_label, b.status AS bicycle_status, u.username AS assigned_to
         FROM a3_maintenance m
         JOIN a3_bicycles b ON b.bicycle_id=m.bicycle_id
         JOIN a3_users u ON u.user_id=m.assigned_to
         WHERE m.status IN ('open','in_progress') AND m.required_part_id IS NOT NULL AND m.required_quantity>0
         ORDER BY m.required_part_id, m.opened_at, m.request_id"
    )->fetchAll();

    $pdo->commit();
} catch (Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    http_response_code(500);
    page_start('Parts shortages (E1)',$user);
    echo '<p class="notice">The shortage analysis could not be loaded. Check the database connection.</p>';
    page_end();
    exit;
}

// Index part rows by ID and build summary counts.
$byPart=[];
$sum=['demand_parts'=>0,'short_now'=>0,'short_base'=>0,'short_scn'=>0,'jobs_now'=>0,'jobs_base'=>0,'jobs_scn'=>0];
foreach ($parts as $p) {
    $byPart[(int)$p['part_id']]=$p;
    if ($p['demand_qty']>0) $sum['demand_parts']++;
    if ($p['short_now']>0)  $sum['short_now']++;
    if ($p['short_base']>0) $sum['short_base']++;
    if ($p['short_scn']>0)  $sum['short_scn']++;
}
foreach ($jobs as $j) {
    $p=$byPart[(int)$j['required_part_id']];
    if ($p['short_now']>0)  $sum['jobs_now']++;
    if ($p['short_base']>0) $sum['jobs_base']++;
    if ($p['short_scn']>0)  $sum['jobs_scn']++;
}
$today=date('Y-m-d');

function e1_status(array $p, string $col): string
{
    if ((int)$p['demand_qty']===0) return 'No demand';
    if ((int)$p['short_now']===0) return 'Covered by stock';
    return (int)$p[$col]===0 ? 'Covered after delivery' : 'Still short';
}

page_start('Parts shortages (E1)',$user);
?>
<style>
table { border-collapse:collapse; width:100%; background:white; margin:.6rem 0 1.4rem; font-size:.92rem; }
th,td { border:1px solid #d5d1c8; padding:.35rem .5rem; text-align:left; vertical-align:top; }
th { background:#eae7df; }
td.num { text-align:right; }
tr.short td { background:#fdecea; }
tr.changed td { background:#fff5d9; }
.big { font-size:1.6rem; font-weight:bold; }
form.filters { max-width:none; }
</style>

<p>Compares open and in-progress repair demand with current stock and pending supplier orders.
Pick one pending order to treat as delayed and see which parts and repairs would still be short.
<strong>This is a scenario calculation only: it does not change stock, orders or repairs.</strong></p>

<?php if ($error): ?><p class="notice"><?= h($error) ?></p><?php endif; ?>

<form class="card filters" method="get" action="extension.php">
  <label for="exclude_order">Treat this pending delivery as delayed</label>
  <select id="exclude_order" name="exclude_order">
    <option value="">None (baseline only)</option>
    <?php foreach ($pendingOrders as $o): ?>
      <option value="<?= (int)$o['order_id'] ?>" <?= (int)$o['order_id']===$excludeOrder?'selected':'' ?>>
        Order <?= (int)$o['order_id'] ?>: <?= (int)$o['quantity'] ?> x <?= h($o['part_name']) ?> (part <?= (int)$o['part_id'] ?>), <?= h($o['supplier_name']) ?>, expected <?= h($o['expected_date']) ?><?= $o['expected_date']<$today?' - past expected date':'' ?>
      </option>
    <?php endforeach; ?>
  </select>
  <label><input type="checkbox" name="show_all" value="1" style="width:auto" <?= $showAll?'checked':'' ?>> Show all parts (including parts with no repair demand)</label>
  <button type="submit">Run analysis</button>
</form>

<?php if (!$pendingOrders): ?><p class="notice">There are no pending orders, so expected supply is zero for every part.</p><?php endif; ?>
<?php if (!$jobs): ?><p class="notice">There are no unresolved repairs that need parts, so there is no shortage to report.</p><?php endif; ?>

<h2>Summary</h2>
<div class="grid">
  <div class="card"><div class="big"><?= $sum['short_now'] ?></div>parts short now (stock only)<br><?= $sum['jobs_now'] ?> repair jobs waiting on them</div>
  <div class="card"><div class="big"><?= $sum['short_base'] ?></div>parts short after all pending deliveries<br><?= $sum['jobs_base'] ?> repair jobs affected</div>
  <div class="card"><div class="big"><?= $excludeOrder ? $sum['short_scn'] : '-' ?></div>
    <?= $excludeOrder ? 'parts short if order '.(int)$excludeOrder.' is delayed<br>'.$sum['jobs_scn'].' repair jobs affected' : 'Select a delayed order to compare' ?></div>
</div>

<h2>Shortage by part</h2>
<p>Shortage = demand - stock - incoming, never below 0. Rows in red are still short under the selected case; yellow rows change because of the delayed order.</p>
<table>
  <thead><tr>
    <th>Part</th><th>Open repair jobs</th><th>Demand</th><th>Stock</th><th>Short now</th>
    <th>Incoming (all pending)</th><th>Projected short (baseline)</th>
    <?php if ($excludeOrder): ?><th>Incoming without order <?= (int)$excludeOrder ?></th><th>Projected short (delayed)</th><?php endif; ?>
    <th>Status</th>
  </tr></thead>
  <tbody>
  <?php $shown=0; foreach ($parts as $p):
      if (!$showAll && (int)$p['demand_qty']===0) continue; $shown++;
      $col=$excludeOrder?'short_scn':'short_base';
      $cls=(int)$p[$col]>0?'short':'';
      if ($excludeOrder && (int)$p['short_scn']!==(int)$p['short_base']) $cls='changed';
  ?>
    <tr class="<?= $cls ?>">
      <td><?= (int)$p['part_id'] ?> - <?= h($p['name']) ?></td>
      <td class="num"><?= (int)$p['job_count'] ?></td>
      <td class="num"><?= (int)$p['demand_qty'] ?></td>
      <td class="num"><?= (int)$p['stock'] ?></td>
      <td class="num"><?= (int)$p['short_now'] ?></td>
      <td class="num"><?= (int)$p['incoming_all'] ?> (<?= (int)$p['order_count'] ?> orders)</td>
      <td class="num"><?= (int)$p['short_base'] ?></td>
      <?php if ($excludeOrder): ?>
        <td class="num"><?= (int)$p['incoming_scn'] ?></td>
        <td class="num"><?= (int)$p['short_scn'] ?></td>
      <?php endif; ?>
      <td><?= h(e1_status($p,$col)) ?></td>
    </tr>
  <?php endforeach; ?>
  <?php if ($shown===0): ?><tr><td colspan="10">No parts have unresolved repair demand.</td></tr><?php endif; ?>
  </tbody>
</table>

<h2>Repairs waiting on short parts</h2>
<p>Unresolved repairs whose part has a current shortage. Actual repairs stay blocked until an order is received on the Parts receipt page.</p>
<table>
  <thead><tr><th>Repair</th><th>Bicycle</th><th>Issue</th><th>Job status</th><th>Assigned to</th><th>Part</th><th>Qty</th><th>After all deliveries</th><?php if ($excludeOrder): ?><th>If order <?= (int)$excludeOrder ?> delayed</th><?php endif; ?></tr></thead>
  <tbody>
  <?php $listed=0; foreach ($jobs as $j):
      $p=$byPart[(int)$j['required_part_id']];
      if ((int)$p['short_now']===0) continue; $listed++;
  ?>
    <tr class="<?= $excludeOrder && (int)$p['short_scn']>0 ? 'short' : '' ?>">
      <td><?= (int)$j['request_id'] ?></td>
      <td><?= h($j['bicycle_label']) ?> (<?= h($j['bicycle_status']) ?>)</td>
      <td><?= h($j['issue']) ?></td>
      <td><?= h($j['status']) ?></td>
      <td><?= h($j['assigned_to']) ?></td>
      <td><?= (int)$p['part_id'] ?> - <?= h($p['name']) ?></td>
      <td class="num"><?= (int)$j['required_quantity'] ?></td>
      <td><?= (int)$p['short_base']>0 ? 'Part still short' : 'Part covered' ?></td>
      <?php if ($excludeOrder): ?><td><?= (int)$p['short_scn']>0 ? 'Part still short' : 'Part covered' ?></td><?php endif; ?>
    </tr>
  <?php endforeach; ?>
  <?php if ($listed===0): ?><tr><td colspan="9">No unresolved repair is waiting on a short part.</td></tr><?php endif; ?>
  </tbody>
</table>

<p><strong>Limits:</strong> part-level totals do not decide which job gets scarce parts first; incoming supply assumes each pending order arrives in full; orders past their expected date are still counted unless you mark one as delayed.</p>
<?php page_end(); ?>