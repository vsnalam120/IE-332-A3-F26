<?php
require_once __DIR__.'/auth.php';
require_once __DIR__.'/operations.php';
$user=require_login();
require_role($user,'manager');
if ($_SERVER['REQUEST_METHOD']!=='GET') { http_response_code(405); header('Allow: GET'); exit('Unfinished starter: no operational write has been implemented.'); }
page_start('Receive parts',$user);
?>
<p class="notice"><strong>Student implementation area.</strong> This page is an outline. It does not query operational results or save changes.</p>
<h2>Required outcome</h2><p>A manager receives an existing ordered purchase order in full. The same saved part stock must then be visible to the repair workflow. Creating new parts orders is not required.</p><ol><li>Read the saved order, supplier, part, quantity and status.</li><li>Accept a receipt request through an authenticated POST form. Validate CSRF and the manager role.</li><li>Begin a transaction, call <code>ops_lock($pdo)</code>, re-read/lock the order and part, and confirm that the order is still ordered.</li><li>Add its saved quantity to stock and record received status, actor and actual time together. Commit once; roll back on failure.</li></ol><p><strong>Test:</strong> part 3 starts at 0. Receive seeded order 11 for three brake-pad sets: stock becomes 3. A repeat receipt or technician request must leave it at 3.</p><p><strong>Explain:</strong> Why is an ordered quantity not yet usable stock? Which check prevents double receipt?</p>
<?php page_end(); ?>
