<?php
require_once __DIR__.'/auth.php';
require_once __DIR__.'/operations.php';
$user=require_login();
require_staff($user);
if ($_SERVER['REQUEST_METHOD']!=='GET') { http_response_code(405); header('Allow: GET'); exit('Unfinished starter: no operational write has been implemented.'); }
page_start('Operational dashboard',$user);
?>
<p class="notice"><strong>Student implementation area.</strong> This page is an outline. It does not query operational results or save changes.</p>
<h2>Required outcome</h2><p>Calculate three KPI cards from saved records: completed trips, distinct active riders and current service-ready percentage. Add one daily completed-trip chart, including zero days.</p><ol><li>Validate an inclusive start/end date range and optional trip-start location. Use the same qualifying rows for completed trips, rider count and chart.</li><li>Use trip start time for historical filters. The current readiness card is a present-state fleet measure; do not label it as historical readiness.</li><li>Compute readiness using available status, battery at least 20%, a location, no unresolved repair and no active charge. Exclude retired bicycles from the managed-fleet denominator.</li><li>Handle invalid dates and empty valid results clearly. Use <code>database/expected_results.json</code> for independent baseline checks.</li></ol><p><strong>Explain:</strong> What is the counting unit of each KPI? Which joins could accidentally multiply rows? What changes when a new customer ride ends?</p>
<?php page_end(); ?>
