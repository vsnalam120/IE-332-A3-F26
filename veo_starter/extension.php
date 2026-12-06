<?php
require_once __DIR__.'/auth.php';
require_once __DIR__.'/operations.php';
$user=require_login();
require_staff($user);
if ($_SERVER['REQUEST_METHOD']!=='GET') { http_response_code(405); header('Allow: GET'); exit('Unfinished starter: no operational write has been implemented.'); }
page_start('One extension: 15 points',$user);
?>
<p class="notice"><strong>Student implementation area.</strong> This page is an outline. It does not query operational results or save changes.</p>
<h2>Choose one extension - all are worth 15 points</h2>
<p>Difficulty estimates assume the core works. Choose a manageable option; harder choices do not earn extra points.</p>
<ul>
<li><strong>E1 Parts shortages - moderate (most approachable):</strong> compare unresolved repair demand with stock and pending supply, then exclude one delayed order. Aggregate demand and supply separately before combining them.</li>
<li><strong>E2 Charging priorities - challenging:</strong> compare lowest-battery-first with location-deficit-first under the same crew and free-slot limits. Specify deterministic ties and test a zero-budget case.</li>
<li><strong>E3 Allocation targets - challenging:</strong> compare equal-share and observed-trip-share integer targets under one total. Explain rounding, capacity conflicts and a no-trip case; do not change real plan targets.</li>
<li><strong>E4 History map - moderate to challenging:</strong> draw recorded endpoints using the optional schematic coordinates, show gaps and staff-move share, and compare two selections. Test an empty selection; do not invent GPS routes.</li>
<li><strong>E5 Customer failure reports - moderate to challenging:</strong> let a customer report a fault linked to their own completed ride. Add separate report storage and customer/manager views. A manager marks the report reviewed with a note and time; the customer can see the outcome. Compare a normal completed ride with a reported one, and test duplicate or unauthorized reporting. Reports do not automatically alter bicycle state, end a ride or create a repair.</li>
</ul>
<p>Connect at least two components, implement a usable result, compare a baseline with a changed condition, test one edge case and explain limitations. E1-E4 are read-only analyses. E5 saves reports and review outcomes but keeps the existing operational workflow unchanged. Custom options need teaching-team approval by the end of November 23, 2026.</p>
<p><strong>E5 scope:</strong> identify the reporter from the authenticated account and the bicycle from the saved trip. Permit at most one report per completed trip, reject empty descriptions, and limit customer access to their own reports. Add a separate customer report page linked from rides.php; do not remove this page's staff restriction to expose all reports. Keep manager review restricted. The manager review is an acknowledgement/triage record, not a claim that a repair is complete. Supply a migration SQL file and update the ERD if you choose this option; no report table or completed implementation is supplied.</p>
<p><strong>Example E1:</strong> brake pad sets (part 3) have demand 1, stock 0 and incoming 3 from order 11. Current shortage is 1 and projected shortage is 0. Excluding order 11 makes projected shortage 1. Actual repair stays blocked until receipt.</p>
<p>Credit: problem/value 3, working integration 5, evaluation 4, interpretation 3 (15 total).</p>
<?php page_end(); ?>
