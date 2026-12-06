<?php
require_once __DIR__.'/auth.php';
require_once __DIR__.'/operations.php';
$user=require_login();
require_role($user,'customer');
if ($_SERVER['REQUEST_METHOD']!=='GET') { http_response_code(405); header('Allow: GET'); exit('Unfinished starter: no operational write has been implemented.'); }
page_start('Customer ride orders',$user);
?>
<p class="notice"><strong>Student implementation area.</strong> This page is an outline. It does not query operational results or save changes.</p>
<h2>Required outcome</h2><p>The customer starts a ride on an eligible bicycle and ends their own ride at a location with parking space. A ride order is stored as a trip in <code>a3_trips</code>; it is separate from a parts purchase order.</p><ol><li>Resolve the rider from the signed-in account's saved <code>rider_id</code>. Do not trust a posted rider ID.</li><li>For Start ride, recheck service readiness and that this rider has no active ride. In one transaction insert an active trip using actual start time/origin, mark the bicycle in use and set current location to NULL.</li><li>For End ride, recheck trip ownership and active state, bicycle state and return-location capacity. Save destination/end time/completed status and bicycle available/location together. Subtract 10 battery percentage points, with a minimum of 0, as the classroom simulation rule.</li><li>Show only the signed-in customer's own rides. Keep staff screens inaccessible to customers.</li></ol><p><strong>Test:</strong> after transfer 11, <code>customer_demo</code> starts B017 at Library and ends it at Dormitory. The ride appears in staff statistics/history. <code>customer2_demo</code> cannot inspect or end it; repeated Start or End must not duplicate changes.</p><p><strong>Explain:</strong> Which transaction prevents two customers from taking the same bicycle? How do start and end affect parking, readiness and trip counts?</p><p>Account registration, reservations, payment, GPS and password recovery are not required.</p>
<?php page_end(); ?>
