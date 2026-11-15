<?php
/**
 * "Got it" on Home's one-time "Find your way around" card: put the card away for this person, for good,
 * then go back to Home. POST only, with the form's CSRF token. It changes what Home shows this one
 * person (lib/onboarding.php, mp_find_your_way_dismiss()) and nothing else.
 */
declare(strict_types=1);
require_once __DIR__ . '/../lib/render.php';
require_once __DIR__ . '/../lib/tenancy.php';
require_once __DIR__ . '/../lib/onboarding.php';
enforce_https();
$user = require_login();
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Location: index.php', true, 303);
    exit;
}
csrf_check();
// Home shows the card to administrators and technicians only, so only they can put it away.
if (in_array((string)($user['role'] ?? ''), ['admin', 'tech'], true)) {
    try {
        mp_find_your_way_dismiss(db(), tenant_require(), (int)$user['id']);
    } catch (TenantScopeMissing|TenantNotScoped $e) {
        throw $e;
    } catch (Throwable $e) {
        // The card is a convenience: if it cannot be put away now, Home still opens and shows it again.
        error_log('find_your_way: the card could not be put away (' . get_class($e) . ')');
    }
}
header('Location: index.php', true, 303);
exit;
