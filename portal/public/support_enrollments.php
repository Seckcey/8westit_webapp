<?php
declare(strict_types=1);
require_once __DIR__ . '/../lib/render.php';
require_once __DIR__ . '/../lib/support_enrollment.php';
enforce_https();
$user=require_login();
header('Cache-Control: no-store');
$store=null; $rows=[]; $error=''; $notice='';
try {
    mp_support_enrollment_access(db(),tenant_require(),$user);
    $store=mp_support_enrollment_store();
} catch (Throwable) {
    http_response_code(403);
    layout_header('Business enrollments',$user,false,true);
    echo '<div class="card"><h1>Business enrollments unavailable</h1><p>This inbox requires an 8 West IT administrator and enabled server configuration.</p></div>';
    layout_footer(true); exit;
}
$id=is_string($_POST['request'] ?? $_GET['request'] ?? null) ? (string)($_POST['request'] ?? $_GET['request']) : '';
if ($_SERVER['REQUEST_METHOD']==='POST') {
    csrf_check();
    try {
        $action=$_POST['action'] ?? '';
        if ($action==='review') {
            $slug=is_string($_POST['slug'] ?? null) ? $_POST['slug'] : '';
            $_SESSION['support_enrollment_plan']=mp_support_enrollment_plan(db(),$store,tenant_require(),$user,$id,$slug);
            $notice='Review the permanent contact and business identity below before approving.';
        } elseif ($action==='approve') {
            $plan=$_SESSION['support_enrollment_plan'] ?? null;
            if (!is_array($plan) || $plan['request_id']!==$id || ($_POST['verified'] ?? '')!=='yes') throw new RuntimeException('Review the request and confirm the contact first.');
            $customer=mp_support_enrollment_apply(db(),$store,tenant_require(),$user,$plan);
            unset($_SESSION['support_enrollment_plan']);
            $notice='Customer created in 8 West IT. Continue the ID and portal handoff below; no invitation was sent by this approval.';
        } elseif ($action==='recover') {
            $customer=mp_support_enrollment_resume(db(),$store,tenant_require(),$user,$id);
            unset($_SESSION['support_enrollment_plan']);
            $notice=$customer===null ? 'No committed customer found. Review this request again before creating it.' : 'Existing customer recovered. No duplicate was created.';
        } elseif ($action==='decline') {
            mp_support_enrollment_decline(db(),$store,tenant_require(),$user,$id);
            unset($_SESSION['support_enrollment_plan']);
            $notice='Request declined. No customer created and no email sent. Follow up with the requester separately.';
        } else throw new RuntimeException('Choose a valid enrollment action.');
    } catch (Throwable) {
        // Do not claim rollback after a lost commit acknowledgment or expose SQL/contact details.
        $error='The action could not be confirmed. Check the saved status below. Recover an interrupted approval before retrying; existing customer or contact conflicts need operator review.';
        error_log('Support enrollment action unavailable');
    }
}
try { $rows=support_enrollment_rows($store); }
catch (Throwable) { $error='The enrollment inbox could not be read. No new action was taken.'; }
$plan=$_SESSION['support_enrollment_plan'] ?? null;
layout_header('Business enrollments',$user,false,true);
?>
<div class="page-header"><h1>Business enrollments</h1><p>Review requests to become a client of 8 West IT. These businesses do not receive MSP subscriptions.</p><a href="clients.php">← Clients &amp; computers</a></div>
<?php if ($notice): ?><div class="alert" role="status"><?= e($notice) ?></div><?php endif; ?>
<?php if ($error): ?><div class="alert alert-err" role="alert"><?= e($error) ?></div><?php endif; ?>
<?php if (!$rows): ?><div class="card">No support enrollment requests.</div><?php endif; ?>
<?php foreach ($rows as $row): if ($id!=='' && $row['id']!==$id) continue;
    $state=$row['review']['state'];
    $labels=['pending'=>'Awaiting staff review','declined'=>'Declined','creating'=>'Approval interrupted — recover before retrying','created'=>'Customer created — access handoff remains'];
    $selected=is_array($plan) && ($plan['request_id'] ?? null)===$row['id'] && $state==='pending';
?>
<section class="card" style="margin-bottom:24px" aria-label="<?= e($row['business']) ?>">
<h2><?= e($row['business']) ?></h2><p><strong><?= e($labels[$state]) ?></strong> · Reference <?= e(substr($row['id'],0,16)) ?></p>
<p><?= e($row['name']) ?> · <?= e($row['email']) ?></p><p style="white-space:pre-wrap"><?= e($row['message']) ?></p>
<?php if ($state==='pending'): ?>
<?php if ($selected): $customerPlan=$plan['customer_plan']; ?>
<h3>Review customer setup</h3><dl><dt>Managing MSP</dt><dd>8 West IT (8west)</dd><dt>Business</dt><dd><?= e($customerPlan['display_name']) ?></dd><dt>Permanent customer ID name</dt><dd><?= e($customerPlan['identity_tenant_slug']) ?></dd><dt>Weekly report contact and future portal owner</dt><dd><?= e($customerPlan['weekly_report_email']) ?></dd></dl>
<p>The customer and shared setup records are created together. Invitations, report delivery, computer enrollment and paid service activation are separate steps.</p>
<form method="post"><input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="request" value="<?= e($row['id']) ?>"><input type="hidden" name="action" value="approve">
<label><input type="checkbox" name="verified" value="yes" required> I verified this requester’s authority and confirmed this email as the report contact and customer portal owner.</label><p><button class="btn-primary" type="submit">Approve &amp; create customer</button></p></form>
<?php else: ?>
<form method="post"><input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="request" value="<?= e($row['id']) ?>"><input type="hidden" name="action" value="review">
<label>Permanent customer ID name <input name="slug" pattern="[a-z0-9][a-z0-9-]{1,62}" maxlength="63" required autocomplete="off" placeholder="example-business"></label><p>Check for an existing customer first. This name cannot be changed later. No customer is created until the next review is approved.</p><button class="btn-primary" type="submit">Review customer setup</button></form>
<?php endif; ?>
<form method="post" style="margin-top:16px"><input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="request" value="<?= e($row['id']) ?>"><input type="hidden" name="action" value="decline"><button class="btn-sm btn-ghost" type="submit">Decline request</button></form>
<?php elseif ($state==='creating'): ?>
<form method="post"><input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="request" value="<?= e($row['id']) ?>"><input type="hidden" name="action" value="recover"><button class="btn-primary" type="submit">Recover approval status</button></form>
<?php elseif ($state==='created'): $customer=$row['review']['customer']; ?>
<p>Customer identity: <?= e($customer['identity_tenant_slug']) ?>. Customer UUID: <code><?= e($customer['customer_id']) ?></code>.</p>
<ol><li>Allow the existing customer workers to deliver and reconcile the records. Configuration holds must be resolved for this exact customer.</li><li><a href="https://id.8westit.com/customer-setup.php">Open ID customer setup</a>, select this business, confirm its identity is ready, then use <strong>Send customer invitation</strong>. A disabled invitation must be enabled for this exact customer by an authorized operator.</li><li>Confirm the Safeharbor customer binding and have the customer accept the invitation. Verify that <a href="https://safeharbor.8westit.com/portal/">Customer sign in</a> shows only their business. An email accepted for sending is not proof of inbox receipt or portal access.</li></ol>
<p><a href="deploy.php?client_id=<?= (int)$customer['client_id'] ?>">Open this customer’s computer setup</a>. Devices, agreed support service and billing are configured separately.</p>
<?php endif; ?></section>
<?php endforeach; ?>
<?php if ($id!==''): ?><p><a href="support_enrollments.php">All enrollment requests</a></p><?php endif; ?>
<?php layout_footer(true); ?>
