<?php
require_once __DIR__.'/auth.php';
require_once __DIR__.'/operations.php';
$user=require_login();
require_staff($user);
if ($_SERVER['REQUEST_METHOD']!=='GET') { http_response_code(405); header('Allow: GET'); exit('Unfinished starter: no operational write has been implemented.'); }
page_start('Complete an assigned repair',$user);
?>
<p class="notice"><strong>Student implementation area.</strong> This page is an outline. It does not query operational results or save changes.</p>
<h2>Required outcome</h2><p>A technician can complete only their assigned unresolved repair. Managers may inspect all jobs; technicians may inspect only their own. Check this on list, detail and write routes.</p><ol><li>Show job, bicycle, saved part requirement and current stock.</li><li>Under a transaction and the common operations lock, recheck assignment, job/bicycle state and stock.</li><li>Deduct the saved required quantity, close the job, record actor/time and set the bicycle to available together. Preserve its battery.</li></ol><p><strong>Test:</strong> repair 8 belongs to <code>tech_demo</code>. At stock 0 it fails. After receipt of order 11, it consumes one brake-pad set, leaving stock 2. B017 still has 10% battery and is not service-ready.</p><p><strong>Explain:</strong> Why must authorization and stock be rechecked before saving? What should a repeated completion do?</p>
<?php page_end(); ?>
