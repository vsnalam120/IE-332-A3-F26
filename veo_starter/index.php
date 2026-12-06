<?php
require_once __DIR__.'/auth.php';
$user=require_login();
page_start('VEO student starter | 2026Fall | Three-week project',$user);
?>
<p class="success">Your application login and database connection work. You are using the unfinished student starter.</p>
<p>The starter supplies login/logout, password changes, PDO configuration, session/role helpers, CSRF protection and a common transaction lock. Feature pages contain implementation outlines. They do not save operational changes or display calculated results yet.</p>
<div class="grid"><section class="card"><h2>Follow one bicycle</h2><p>Receive seeded parts order 11, repair B017 (job 8), charge it, relocate it (transfer 11), then let a customer start and end a ride. Follow the same saved IDs across the system.</p></section><section class="card"><h2>Explain the data</h2><p>Draw an ERD with primary/foreign keys and relationship cardinalities. Build three KPIs, a daily-trip chart and bicycle history from saved records.</p></section><section class="card"><h2>Understand your code</h2><p>Choose one 15-point extension. The code explanation and prediction/test experiment are worth 15 points. Record a group demonstration in which every member presents a separate individual part with their face camera on; disclose real AI use. All marks belong to one group score.</p></section></div>
<p>There are three application roles and five demonstration accounts. The customer accounts access their own ride orders; staff accounts access operational work. Use a private window or separate browser profile to compare different logins.</p>
<p><strong>Work locally now.</strong> Use XAMPP to run the required PHP application and database on your own computer. Purdue PHP may or may not become available during the project; do not depend on its return. Any later server deployment is subject to teaching-team instructions. Each teammate has a separate local database; share code and deliberate exports when integrating.</p>
<p><strong>Start with AI-assisted code reading.</strong> Ask AI to explain every supplied file, distinguish working support from unfinished features, and trace a browser form through PHP to SQL. Verify its claims against the actual code, discuss the explanation as a team, and record your AI use. Read the separately posted IE332_A3_Instructions.pdf; detailed and step-by-step instructions will follow next week.</p>
<p><strong>Public project page.</strong> Create your own HTML project page and publish it on your existing Purdue personal webspace. It presents the project, evidence and demonstration links; it does not execute the PHP application or connect to its local database.</p>
<p>Custom extensions require teaching-team approval by the end of November 23, 2026.</p>
<?php page_end(); ?>
