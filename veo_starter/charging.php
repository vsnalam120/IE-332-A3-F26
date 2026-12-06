<?php
require_once __DIR__.'/auth.php';
require_once __DIR__.'/operations.php';
$user=require_login();
require_staff($user);
if ($_SERVER['REQUEST_METHOD']!=='GET') { http_response_code(405); header('Allow: GET'); exit('Unfinished starter: no operational write has been implemented.'); }
page_start('Simulate charging',$user);
?>
<p class="notice"><strong>Student implementation area.</strong> This page is an outline. It does not query operational results or save changes.</p>
<h2>Required outcome</h2><p>A technician starts charging an eligible bicycle at a location with a free charging slot, then completes only their own active session. Managers inspect sessions; technicians see their own.</p><ol><li>On start, recheck available status, battery below 100%, recorded location, no unresolved repair, no active charge and free slot.</li><li>Create a session with actor/time/starting battery and set bicycle status to charging in one transaction.</li><li>On finish, recheck ownership and active state; set battery to 100%, bicycle available and session completed with actor/time. The slot is then free.</li></ol><p><strong>Test:</strong> repair B017, start and finish its charge as <code>tech_demo</code>. Save the generated session ID. <code>tech2_demo</code> must not inspect or finish that session.</p><p><strong>Explain:</strong> Which saved records determine slot occupancy? Why does a charging bicycle still occupy parking?</p>
<?php page_end(); ?>
