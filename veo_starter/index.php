<?php
require_once __DIR__.'/auth.php';
$user=require_login();
page_start('VEO Bicycle Operations System | IE332',$user);
?>
<p class="success">Welcome to the VEO Bicycle Operations System. Sign in to access the application features available to your role.</p>

<p>VEO is a role-based bicycle operations application that coordinates customer rides and the staff processes needed to keep bicycles available and service-ready. The system connects procurement, maintenance, charging, bicycle relocation, and ride activity so that operational updates can be recorded and followed across the application.</p>

<div class="grid">
    <section class="card">
        <h2>Role-based access</h2>
        <p>The application supports three roles: customers, technicians, and managers. Customers access their own ride activity, while technicians and managers use the staff features to complete and oversee operational work. Access is controlled through the user's login and assigned role.</p>
    </section>
    <section class="card">
        <h2>One shared database</h2>
        <p>All three roles work with the same application database. Procurement receipts, maintenance work, charging activity, bicycle locations, transfers, and ride records are stored centrally, allowing related pages to use consistent bicycle and transaction information.</p>
    </section>
    <section class="card">
        <h2>Connected bicycle workflow</h2>
        <p>A bicycle's operational history can be followed through the processes that prepare it for use. The project demonstration traces bicycle B017 through parts receipt, maintenance, charging, relocation, and a customer ride, using the corresponding saved records.</p>
    </section>
</div>

<p><strong>Using the application.</strong> Sign in with an account assigned to the role you need to test. The pages and actions available depend on that role. Operational actions update the shared records, so subsequent steps should use the saved results from earlier steps rather than treating each page as a separate example.</p>

<p><strong>Project implementation.</strong> The application is built in PHP and uses a MySQL database through PDO. Authentication, session handling, role checks, request protection, and database transaction handling support the operational pages. The completed code and accompanying project documentation describe the workflows, database relationships, and testing evidence.</p>
<?php page_end(); ?>
