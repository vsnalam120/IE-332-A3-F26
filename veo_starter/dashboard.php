<?php
// Dashboard: read-only trip analytics and current fleet readiness.
require_once __DIR__.'/auth.php';
require_once __DIR__.'/operations.php';
$user=require_login();
require_staff($user);
if ($_SERVER['REQUEST_METHOD']!=='GET') { http_response_code(405); header('Allow: GET'); exit('This analysis is read-only.'); }
$pdo=db();
$from=$_GET['from']??'2026-10-01';
$to=$_GET['to']??date('Y-m-d');
$location=0; $locations=[]; $daily=[]; $error=null; $k=null; $fleet=null;
// Validate calendar dates, not merely their textual format.
function dashboard_date_valid($value): bool {
    if (!is_string($value) || !preg_match('/^\d{4}-\d{2}-\d{2}$/D',$value)) return false;
    $d=DateTimeImmutable::createFromFormat('!Y-m-d',$value);
    return $d && $d->format('Y-m-d')===$value && $value>='1000-01-01' && $value<'9999-12-31';
}
try {
    if (!dashboard_date_valid($from) || !dashboard_date_valid($to) || $from>$to) throw new InvalidArgumentException('Choose a valid date range.');
    $start=new DateTimeImmutable($from); $last=new DateTimeImmutable($to);
    if ($start->diff($last)->days>3660) throw new InvalidArgumentException('Choose a range of at most 3661 days.');
    // Exclusive upper bound includes every time on the selected final day.
    $end=$last->modify('+1 day')->format('Y-m-d');
    $raw=$_GET['location']??'0';
    $location=is_string($raw)?filter_var($raw,FILTER_VALIDATE_INT,['options'=>['min_range'=>0]]):false;
    if ($location===false) throw new InvalidArgumentException('Invalid location.');
    // One consistent read snapshot; no operational lock or database writes.
    $pdo->exec('START TRANSACTION READ ONLY');
    $locations=$pdo->query('SELECT location_id,name FROM a3_locations ORDER BY name')->fetchAll();
    if ($location && !in_array($location,array_map('intval',array_column($locations,'location_id')),true)) throw new InvalidArgumentException('Unknown location.');
    // Count completed trips by start time and optional origin, not destination.
    $where="status='completed' AND start_time>=? AND start_time<?";
    $args=[$from,$end];
    if ($location) { $where.=' AND start_location_id=?'; $args[]=$location; }
    $q=$pdo->prepare("SELECT COUNT(*) AS trips, COUNT(DISTINCT rider_id) AS riders FROM a3_trips WHERE $where");
    $q->execute($args); $k=$q->fetch();
    $q=$pdo->prepare("SELECT DATE(start_time) AS day, COUNT(*) AS n FROM a3_trips WHERE $where GROUP BY DATE(start_time) ORDER BY day");
    $q->execute($args); $counts=array_column($q->fetchAll(),'n','day');
    // SQL grouping omits empty dates, so explicitly insert zero-count days.
    for ($d=$start;$d<=$last;$d=$d->modify('+1 day')) { $day=$d->format('Y-m-d'); $daily[$day]=(int)($counts[$day]??0); }
    // Readiness uses CURRENT bicycle state, not the historical trip date range.
    // NOT EXISTS avoids multiplying bicycles with several repair/charge records.
    $sql="SELECT COUNT(*) AS managed, COALESCE(SUM(CASE WHEN b.status='available'
        AND b.battery_percent>=20 AND b.current_location_id IS NOT NULL
        AND NOT EXISTS (SELECT 1 FROM a3_maintenance m WHERE m.bicycle_id=b.bicycle_id AND m.status<>'closed')
        AND NOT EXISTS (SELECT 1 FROM a3_charge_sessions c WHERE c.bicycle_id=b.bicycle_id AND c.status='charging')
        THEN 1 ELSE 0 END),0) AS ready FROM a3_bicycles b WHERE b.status<>'retired'";
    $q=$pdo->prepare($sql.($location?' AND b.current_location_id=?':''));
    $q->execute($location?[$location]:[]); $fleet=$q->fetch();
    $pdo->commit();
} catch (Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    $error=$e instanceof InvalidArgumentException?$e->getMessage():'The dashboard could not be loaded. Check the database connection.';
    http_response_code($e instanceof InvalidArgumentException?400:500);
}
page_start('Dashboard',$user);
?>
<style>
form.filters { max-width:none; } .big { font-size:1.6rem; font-weight:bold; }
table { border-collapse:collapse; width:100%; background:white; margin:.6rem 0 1.4rem; font-size:.92rem; }
th,td { border:1px solid #d5d1c8; padding:.35rem .5rem; text-align:left; } th { background:#eae7df; }
.bar { background:#477d66; height:1rem; min-width:0; } .track { background:#eae7df; width:100%; }
</style>
<p>Completed trips are filtered by start date and origin. Fleet readiness uses current state and current location.</p>
<?php if ($error): ?><p class="notice"><?= h($error) ?></p><p><a href="dashboard.php">Reset filters</a></p><?php else: ?>
<form class="card filters" method="get" action="dashboard.php">
<label>From <input type="date" name="from" value="<?= h($from) ?>" required></label>
<label>To <input type="date" name="to" value="<?= h($to) ?>" required></label>
<label>Location <select name="location"><option value="0">All locations</option>
<?php foreach ($locations as $l): ?><option value="<?= (int)$l['location_id'] ?>" <?= (int)$l['location_id']===$location?'selected':'' ?>><?= h($l['name']) ?></option><?php endforeach; ?>
</select></label><button type="submit">Filter</button></form>
<div class="grid">
<div class="card"><div class="big"><?= (int)$k['trips'] ?></div>Completed trips</div>
<div class="card"><div class="big"><?= (int)$k['riders'] ?></div>Distinct riders</div>
<div class="card"><div class="big"><?= $fleet['managed']?number_format(100*$fleet['ready']/$fleet['managed'],1).'%':'N/A' ?></div>Current readiness: <?= (int)$fleet['ready'] ?>/<?= (int)$fleet['managed'] ?> nonretired bicycles</div>
</div>
<h2>Daily completed trips</h2>
<?php $max=max(1,max($daily)); ?>
<table><thead><tr><th>Date</th><th>Trips</th><th>Daily count (maximum <?= $max ?>)</th></tr></thead><tbody>
<?php foreach ($daily as $day=>$n): ?><tr><td><?= h($day) ?></td><td><?= $n ?></td><td style="width:65%"><div class="track"><div class="bar" style="width:<?= 100*$n/$max ?>%"></div></div></td></tr><?php endforeach; ?>
</tbody></table>
<?php endif; page_end(); ?>
