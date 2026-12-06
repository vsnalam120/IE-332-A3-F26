<?php
require_once __DIR__.'/auth.php';
require_once __DIR__.'/operations.php';
$user=require_login();
require_staff($user);
if ($_SERVER['REQUEST_METHOD']!=='GET') { http_response_code(405); header('Allow: GET'); exit('Unfinished starter: no operational write has been implemented.'); }
page_start('Complete a relocation',$user);
?>
<p class="notice"><strong>Student implementation area.</strong> This page is an outline. It does not query operational results or save changes.</p>
<h2>Required outcome</h2><p>Complete an existing assigned transfer when the move remains feasible. Managers inspect all requests; technicians inspect and complete their own.</p><ol><li>Display plan 1 targets, ready counts, parking capacity and remaining move allowance.</li><li>Under a transaction and plan lock, recheck assignment, pending state, service readiness, recorded origin and distinct destination.</li><li>Check origin surplus, destination deficit, destination parking capacity and remaining plan budget. Save bicycle location and completed transfer actor/time together; preserve battery.</li></ol><p><strong>Test:</strong> after repairing and charging B017, complete transfer 11 from Engineering to Library. Its saved location and completed movement history must agree. Repeating the action must not spend another move.</p><p><strong>Explain:</strong> Why can a request that was feasible earlier become infeasible before completion?</p>
<?php page_end(); ?>
