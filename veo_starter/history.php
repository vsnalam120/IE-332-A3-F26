<?php
// Bicycle history: read-only timeline of saved completed rides and transfers.
require_once __DIR__.'/auth.php';
require_once __DIR__.'/operations.php';
$user=require_login(); require_staff($user);
if ($_SERVER['REQUEST_METHOD']!=='GET') { http_response_code(405); header('Allow: GET'); exit('This analysis is read-only.'); }
$pdo=db(); $error=null; $bikes=[]; $events=[]; $bike=null;
$from=$_GET['from']??'2026-08-01'; $to=$_GET['to']??date('Y-m-d');
function history_date_valid($value): bool {
    if (!is_string($value) || !preg_match('/^\d{4}-\d{2}-\d{2}$/D',$value)) return false;
    $d=DateTimeImmutable::createFromFormat('!Y-m-d',$value);
    return $d && $d->format('Y-m-d')===$value && $value>='1000-01-01' && $value<'9999-12-31';
}
try {
    if (!history_date_valid($from) || !history_date_valid($to) || $from>$to) throw new InvalidArgumentException('Choose a valid date range.');
    $end=(new DateTimeImmutable($to))->modify('+1 day')->format('Y-m-d');
    $raw=$_GET['bike']??'17';
    $id=is_string($raw)?filter_var($raw,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]):false;
    if ($id===false) throw new InvalidArgumentException('Invalid bicycle.');
    $pdo->exec('START TRANSACTION READ ONLY');
    $bikes=$pdo->query('SELECT bicycle_id,label FROM a3_bicycles ORDER BY label')->fetchAll();
    // Current location is a separate snapshot, not an inferred historical endpoint.
    $q=$pdo->prepare('SELECT b.label,b.status,b.battery_percent,l.name AS location FROM a3_bicycles b LEFT JOIN a3_locations l ON l.location_id=b.current_location_id WHERE b.bicycle_id=?');
    $q->execute([$id]); $bike=$q->fetch();
    if (!$bike) throw new InvalidArgumentException('Unknown bicycle.');
    // UNION ALL preserves every saved movement, even when timestamps coincide.
    // Transfer requests do not record actual departure time, so use NULL for it.
    // Stable tie-break gives repeatable display order, not proof of real sequence.
    $q=$pdo->prepare("SELECT e.*,a.name AS origin,z.name AS destination FROM (
        SELECT 'ride' AS event_type,trip_id AS event_id,start_location_id AS origin_id,end_location_id AS dest_id,start_time AS started,end_time AS finished
        FROM a3_trips WHERE bicycle_id=? AND status='completed'
        UNION ALL
        SELECT 'transfer',transfer_id,from_location_id,to_location_id,NULL,completed_at
        FROM a3_transfers WHERE bicycle_id=? AND status='completed'
        ) e LEFT JOIN a3_locations a ON a.location_id=e.origin_id
        LEFT JOIN a3_locations z ON z.location_id=e.dest_id
        WHERE e.finished>=? AND e.finished<? ORDER BY e.finished,e.event_type,e.event_id");
    $q->execute([$id,$id,$from,$end]); $events=$q->fetchAll();
    // Compare adjacent saved endpoints within the selected window. Flag both
    // members of a tied timestamp; gaps involving ties are not conclusive.
    foreach ($events as $i=>&$event) {
        $prev=$events[$i-1]??null; $next=$events[$i+1]??null;
        $tie=($prev && $prev['finished']===$event['finished']) || ($next && $next['finished']===$event['finished']);
        $gap=$prev && $prev['dest_id']!==null && $event['origin_id']!==null && (int)$prev['dest_id']!==(int)$event['origin_id'];
        $flags=[];
        if ($gap) $flags[]='Endpoint gap (display order)';
        if ($tie) $flags[]='Tied time: actual order uncertain';
        if ($event['origin_id']===null || $event['dest_id']===null) $flags[]='Missing endpoint';
        $event['flag']=implode('; ',$flags); $event['warning']=$gap||$tie||!empty($flags);
    }
    unset($event); $pdo->commit();
} catch (Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    $error=$e instanceof InvalidArgumentException?$e->getMessage():'The history could not be loaded. Check the database connection.';
    http_response_code($e instanceof InvalidArgumentException?400:500);
}
page_start('Bicycle history',$user);
?>
<style>
form.filters { max-width:none; } table { border-collapse:collapse; width:100%; background:white; margin:.6rem 0 1.4rem; font-size:.92rem; }
th,td { border:1px solid #d5d1c8; padding:.35rem .5rem; text-align:left; vertical-align:top; } th { background:#eae7df; } tr.warning td { background:#fff5d9; }
</style>
<p>Completed rides and transfers are ordered by completion time, event type and ID. Date filters apply to completion time.</p>
<?php if ($error): ?><p class="notice"><?= h($error) ?></p><p><a href="history.php">Reset filters</a></p><?php else: ?>
<form class="card filters" method="get" action="history.php">
<label>Bicycle <select name="bike"><?php foreach ($bikes as $b): ?><option value="<?= (int)$b['bicycle_id'] ?>" <?= (int)$b['bicycle_id']===$id?'selected':'' ?>><?= h($b['label']) ?></option><?php endforeach; ?></select></label>
<label>From <input type="date" name="from" value="<?= h($from) ?>" required></label>
<label>To <input type="date" name="to" value="<?= h($to) ?>" required></label><button type="submit">Filter</button></form>
<div class="card"><h2><?= h($bike['label']) ?> — current state</h2><p>Location: <?= h($bike['location']??'None') ?> | Status: <?= h($bike['status']) ?> | Battery: <?= (int)$bike['battery_percent'] ?>%</p></div>
<h2>Completed movements (<?= count($events) ?>)</h2>
<div style="overflow:auto"><table><thead><tr><th>Type</th><th>ID</th><th>Origin</th><th>Destination</th><th>Ride start</th><th>Completed at</th><th>Warnings</th></tr></thead><tbody>
<?php foreach ($events as $e): ?><tr class="<?= $e['warning']?'warning':'' ?>"><td><?= h($e['event_type']) ?></td><td><?= (int)$e['event_id'] ?></td><td><?= h($e['origin']??'Unknown') ?></td><td><?= h($e['destination']??'Unknown') ?></td><td><?= h($e['started']??'Not recorded') ?></td><td><?= h($e['finished']) ?></td><td><?= h($e['flag']?:'None') ?></td></tr><?php endforeach; ?>
<?php if (!$events): ?><tr><td colspan="7">No completed movements in this date range.</td></tr><?php endif; ?>
</tbody></table></div>
<p><strong>Limits:</strong> gaps compare adjacent displayed movements only; tied times do not establish actual order. The timeline is not a GPS route and does not infer missing movements.</p>
<?php endif; page_end(); ?>
