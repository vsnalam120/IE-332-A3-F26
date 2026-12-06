<?php
require_once __DIR__.'/auth.php';
require_once __DIR__.'/operations.php';
$user=require_login();
require_staff($user);
if ($_SERVER['REQUEST_METHOD']!=='GET') { http_response_code(405); header('Allow: GET'); exit('Unfinished starter: no operational write has been implemented.'); }
page_start('Bicycle movement history',$user);
?>
<p class="notice"><strong>Student implementation area.</strong> This page is an outline. It does not query operational results or save changes.</p>
<h2>Required outcome</h2><p>For a selected bicycle and completion-date window, combine completed customer trips and completed staff transfers. Keep one row per source record.</p><ol><li>Show kind, source ID, origin/destination and completion time; show trip start time where known.</li><li>Use stable ordering by completion time, kind and source ID. Flag a mismatch between the previous destination and next origin.</li><li>Show current stored location separately. Do not treat transfer request time as departure time or invent travel between incomplete observations.</li></ol><p><strong>Test:</strong> completed transfer 11 and B017's newly completed customer ride should appear when their completion dates are included. Pending, active and rejected movements should not appear as completed.</p><p>A map is optional unless selected as the extension. Supplied schematic coordinates do not represent GPS trajectories.</p>
<?php page_end(); ?>
