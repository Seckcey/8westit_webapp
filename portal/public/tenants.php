<?php
/**
 * Milepost — Phase 7 / T-6 (endgame Slice C): tenant lifecycle (ADMIN-ONLY).
 *
 * The registry surface over the T-2 `tenants` table: list, create (slug immutable, validated
 * against the T-3 producer rules), rename (display name only), suspend / reactivate / close, and
 * each non-house tenant's stored alert recipients (the Slice B `mp_alert_recipients()` storage).
 * Every mutation is CSRF-checked, audited, and PRG-redirected. Follows policies.php's patterns.
 *
 * WHAT THIS PAGE NEVER DOES:
 *   - It is NOT billing. Creating or suspending a tenant here has no commercial meaning — billing
 *     is deliberately deferred until a second real MSP exists (endgame plan, Slice C).
 *   - It never deletes. Closing is a terminal lifecycle state with RESTRICT semantics — refused
 *     while the tenant still owns non-archived devices or active users, and the fifteen T-2
 *     foreign keys forbid deleting a tenants row outright. Data outlives the relationship.
 *   - It does not create the identity-provider side. A tenant's technicians can only sign in once
 *     the 8 West ID producer mints tokens carrying this exact slug (`8west:tenant`, the T-3
 *     claims contract) — creating the row here is the Milepost half only.
 *   - The HOUSE tenant (id 1, 8 West itself) can be renamed but never suspended or closed:
 *     suspending it would stop every cron sweep and refuse every operator login — including the
 *     admin trying to undo it. That is a portal-bricking foot-gun, not a lifecycle decision.
 *
 * SUSPENSION MEANING (the closed list, pinned by tests/repo/tenancy_suspension.test.js): login
 * refused (T-3), enrollment refused (T-4), no cron work at all (Slice B), and — once
 * `tenancy.mode` is 'pool' — svc-channel writes and agent heartbeats refuse too (Slice C; in
 * single mode both tolerate, byte-identical to today). In-flight job results are drained either
 * way: refusing a result upload would lose work a device already performed.
 */
declare(strict_types=1);
require_once __DIR__ . '/../lib/render.php';
require_once __DIR__ . '/../lib/tenancy.php';

enforce_https();
$user = require_admin();

// T-7 (pre-flight finding #2): the tenant registry is the CONTROL PLANE — creating, suspending,
// closing, and redirecting the alert email of every MSP on the platform. require_admin() alone
// answers "is this person an admin somewhere", which at tenant 2 would let another MSP's admin
// operate this page. Only the HOUSE tenant's admins may. Inert today (every operator IS tenant 1);
// under any future break-glass this still holds, because a bind is a scope the seam accepts and
// the house operator binds their own tenant here, never a customer's.
if (tenant_require() !== MP_SINGLE_TENANT_ID) {
    audit((int)$user['id'], null, 'tenants_page_denied', 'tenant=' . tenant_require());
    http_response_code(403);
    exit('The tenant registry is operated by the platform owner only.');
}

$flash = $_SESSION['mp_flash'] ?? null; unset($_SESSION['mp_flash']);

function tn_redirect(): void
{
    header('Location: tenants.php');
    exit;
}

/** One registry row by id, or null. (The registry is not tenant-scoped — it is the list OF tenants.) */
function tn_get(int $id): ?array
{
    $st = db()->prepare('SELECT id, slug, name, status FROM tenants WHERE id = ?');
    $st->execute([$id]);
    return $st->fetch() ?: null;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    csrf_check();
    $action = (string)($_POST['action'] ?? '');
    $uid = (int)$user['id'];

    try {
        if ($action === 'tenant_create') {
            // The approval is for the exact posted lowercase slug, not a normalized approximation.
            // Case, whitespace, arrays, and every other non-canonical shape must be refused.
            $postedSlug = $_POST['slug'] ?? null;
            $slug = is_string($postedSlug) ? $postedSlug : '';
            $name = mb_substr(trim((string)($_POST['name'] ?? '')), 0, 128);
            if (!mp_tenant_slug_valid($slug)) {
                $_SESSION['mp_flash'] = ['err', 'The slug must be 1-64 characters: lowercase letters, digits, hyphens, starting with a letter or digit.'];
            } elseif (in_array($slug, ['8west', 'internal'], true)) {
                $_SESSION['mp_flash'] = ['err', 'That slug is reserved by the claims contract and can never be customer-assigned.'];
            } elseif ($name === '') {
                $_SESSION['mp_flash'] = ['err', 'A display name is required.'];
            } elseif (tenant_mode() !== 'pool' || !mp_tenant_admission_allows($slug)) {
                // Pool is necessary but deliberately insufficient: Stage A runs in pool mode while
                // tenant creation remains forbidden. The independent, exact-slug gate opens for one
                // separately approved Stage-B client only.
                $_SESSION['mp_flash'] = ['err', 'Tenant admission is not approved for that slug.'];
            } else {
                $pdo = db();
                try {
                    // This never-pruned ledger row is the permanent pool->single rollback barrier.
                    // Keep it in the SAME transaction as the registry insert: neither may survive
                    // without the other.
                    $newId = mp_tenant_create_atomic(
                        $pdo,
                        $slug,
                        $name,
                        static function (int $tenantId, PDO $transactionPdo) use ($uid, $slug, $name): void {
                            // audit() uses db()'s request-static PDO. Refuse if that ever stops being
                            // the transaction connection; a marker on another connection is not atomic.
                            if (db() !== $transactionPdo) {
                                throw new RuntimeException('tenant admission audit connection mismatch');
                            }
                            audit($uid, null, 'tenant_create', 'id=' . $tenantId . ' slug=' . $slug . ' name=' . $name);
                        }
                    );
                    $_SESSION['mp_flash'] = ['ok', 'Tenant created. Remember: sign-in for its technicians also needs the matching 8 West ID tenant (slug "' . $slug . '").'];
                } catch (Throwable $e) {
                    if ($e instanceof PDOException && $e->getCode() === '23000') {
                        $_SESSION['mp_flash'] = ['err', 'A tenant with that slug already exists (slugs are never recycled).'];
                    } else {
                        throw $e;
                    }
                }
            }
            tn_redirect();
        }

        if ($action === 'tenant_rename') {
            $id   = (int)($_POST['id'] ?? 0);
            $name = mb_substr(trim((string)($_POST['name'] ?? '')), 0, 128);
            $t = tn_get($id);
            if (!$t || $name === '') {
                $_SESSION['mp_flash'] = ['err', 'Pick a tenant and a non-empty name. The slug is immutable by contract.'];
            } else {
                db()->prepare('UPDATE tenants SET name = ? WHERE id = ?')->execute([$name, $id]);
                audit($uid, null, 'tenant_rename', 'id=' . $id . ' slug=' . $t['slug'] . ' name=' . $name);
                $_SESSION['mp_flash'] = ['ok', 'Renamed. The slug (and every sign-in) is unchanged.'];
            }
            tn_redirect();
        }

        if ($action === 'tenant_suspend' || $action === 'tenant_reactivate' || $action === 'tenant_close') {
            $id = (int)($_POST['id'] ?? 0);
            $t = tn_get($id);
            if (!$t) { $_SESSION['mp_flash'] = ['err', 'No such tenant.']; tn_redirect(); }

            if ($id === MP_SINGLE_TENANT_ID && $action !== 'tenant_reactivate') {
                $_SESSION['mp_flash'] = ['err', 'The house tenant (8 West) can never be suspended or closed — that would stop every sweep and refuse every operator sign-in, including yours.'];
                tn_redirect();
            }

            if ($action === 'tenant_suspend') {
                if ($t['status'] !== 'active') { $_SESSION['mp_flash'] = ['err', 'Only an active tenant can be suspended.']; tn_redirect(); }
                db()->prepare("UPDATE tenants SET status = 'suspended' WHERE id = ? AND status = 'active'")->execute([$id]);
                audit($uid, null, 'tenant_suspend', 'id=' . $id . ' slug=' . $t['slug']);
                $_SESSION['mp_flash'] = ['ok', 'Suspended. Sign-in and enrollment refuse; cron does no work for it; its data is untouched and reactivation restores everything on the next tick.'];
            } elseif ($action === 'tenant_reactivate') {
                if ($t['status'] !== 'suspended') { $_SESSION['mp_flash'] = ['err', 'Only a suspended tenant can be reactivated (closed is terminal).']; tn_redirect(); }
                db()->prepare("UPDATE tenants SET status = 'active' WHERE id = ? AND status = 'suspended'")->execute([$id]);
                audit($uid, null, 'tenant_reactivate', 'id=' . $id . ' slug=' . $t['slug']);
                $_SESSION['mp_flash'] = ['ok', 'Reactivated.'];
            } else {
                // Close: RESTRICT semantics — never while the tenant still owns live things.
                $agSt = db()->prepare('SELECT COUNT(*) FROM agents WHERE tenant_id = ? AND is_archived = 0');
                $agSt->execute([$id]);
                $liveAgents = (int)$agSt->fetchColumn();
                $usSt = tenant_prepare(db(), 'SELECT COUNT(*) FROM users WHERE tenant_id = ? AND is_active = 1', $id);
                $usSt->execute([$id]);
                $liveUsers = (int)$usSt->fetchColumn();
                if ($liveAgents > 0 || $liveUsers > 0) {
                    $_SESSION['mp_flash'] = ['err', "Refused: this tenant still owns $liveAgents non-archived device(s) and $liveUsers active user(s). Archive the devices and deactivate the users first — closing never cascades."];
                } else {
                    db()->prepare("UPDATE tenants SET status = 'closed' WHERE id = ? AND status IN ('active','suspended')")->execute([$id]);
                    audit($uid, null, 'tenant_close', 'id=' . $id . ' slug=' . $t['slug']);
                    $_SESSION['mp_flash'] = ['ok', 'Closed. The slug is never recycled and the data is retained.'];
                }
            }
            tn_redirect();
        }

        if ($action === 'tenant_recipients') {
            $id = (int)($_POST['id'] ?? 0);
            $t = tn_get($id);
            if (!$t) { $_SESSION['mp_flash'] = ['err', 'No such tenant.']; tn_redirect(); }
            if ($id === MP_SINGLE_TENANT_ID) {
                $_SESSION['mp_flash'] = ['err', "The house tenant's alert recipients come from config.php (alerts.email_to) — stored values are never read for it."];
                tn_redirect();
            }
            $clean = [];
            foreach (preg_split('/[\s,;]+/', (string)($_POST['emails'] ?? '')) as $addr) {
                $addr = trim($addr);
                if ($addr === '' || strlen($addr) > 190) continue;
                if (filter_var($addr, FILTER_VALIDATE_EMAIL) === false) continue;
                if (count($clean) >= 20) break;
                if (!in_array($addr, $clean, true)) $clean[] = $addr;
            }
            // Explicit target tenant through the seam: the acting admin edits ANOTHER tenant's
            // stored recipients, which is exactly what the explicit-tenant parameter exists for.
            tenant_query(db(),
                'INSERT INTO tenant_settings (tenant_id, alert_email_to) VALUES (?, ?)
                 ON DUPLICATE KEY UPDATE alert_email_to = VALUES(alert_email_to)',
                [$id, $clean === [] ? null : json_encode($clean, JSON_UNESCAPED_SLASHES)],
                $id);
            audit($uid, null, 'tenant_recipients_set', 'id=' . $id . ' slug=' . $t['slug'] . ' count=' . count($clean));
            $_SESSION['mp_flash'] = ['ok', $clean === []
                ? 'Recipients cleared — this tenant is in-app-only until addresses are stored.'
                : 'Stored ' . count($clean) . ' recipient(s) for its alert email.'];
            tn_redirect();
        }

        $_SESSION['mp_flash'] = ['err', 'Unknown action.'];
        tn_redirect();
    } catch (TenantScopeMissing | TenantNotScoped $e) {
        throw $e;   // a seam refusal is a bug, never a flash message
    } catch (Throwable $e) {
        $_SESSION['mp_flash'] = ['err', 'The action failed.'];
        tn_redirect();
    }
}

/* ── Reads for the listing. ─────────────────────────────────────────────────────────────────── */

$tenants = db()->query('SELECT id, slug, name, status, created_at FROM tenants ORDER BY id')->fetchAll();

// Per-tenant ownership counts, for the close-refusal display. agents/users read directly by the
// R3 owner column; clients through the seam (ambient admin session — one active tenant today).
$agentCounts = []; $userCounts = []; $clientCounts = [];
foreach (db()->query('SELECT tenant_id, COUNT(*) c FROM agents WHERE is_archived = 0 GROUP BY tenant_id') as $r) {
    $agentCounts[(int)$r['tenant_id']] = (int)$r['c'];
}
foreach (tenant_query(db(), 'SELECT tenant_id, COUNT(*) c FROM users WHERE is_active = 1 GROUP BY tenant_id') as $r) {
    $userCounts[(int)$r['tenant_id']] = (int)$r['c'];
}
foreach (tenant_query(db(), 'SELECT tenant_id, COUNT(*) c FROM clients GROUP BY tenant_id') as $r) {
    $clientCounts[(int)$r['tenant_id']] = (int)$r['c'];
}

// Stored recipients per tenant (presence + list for the editor). Tolerant pre-migration.
$recipients = [];
try {
    foreach (tenant_query(db(), 'SELECT tenant_id, alert_email_to FROM tenant_settings WHERE tenant_id > 0') as $r) {
        $list = json_decode((string)($r['alert_email_to'] ?? ''), true);
        $recipients[(int)$r['tenant_id']] = is_array($list) ? array_values(array_filter($list, 'is_string')) : [];
    }
} catch (TenantScopeMissing | TenantNotScoped $e) {
    throw $e;
} catch (Throwable $e) {
    $recipients = [];   // table not migrated yet — the editor shows "storage pending migration"
}

$houseCfg = mp_alert_recipients(db(), MP_SINGLE_TENANT_ID);

$csrf = csrf_token();
layout_header('Tenants', $user);
?>
<div class="page-head"><h2>Tenants</h2></div>
<p class="page-sub">The MSPs this Milepost serves. One row per tenant; 8 West is the house tenant. Creating or
suspending a tenant here is a lifecycle action, not billing — and closing never deletes anything.</p>
<?php if ($flash): ?><div class="alert<?= $flash[0] === 'ok' ? ' alert-ok' : '' ?>"><?= e($flash[1]) ?></div><?php endif; ?>

<section class="card">
  <table class="grid">
    <thead><tr><th>Id</th><th>Slug</th><th>Name</th><th>Status</th><th>Clients</th><th>Devices</th><th>Users</th><th>Alert email</th><th>Actions</th></tr></thead>
    <tbody>
    <?php foreach ($tenants as $t):
        $tid = (int)$t['id'];
        $isHouse = $tid === MP_SINGLE_TENANT_ID;
        $status = (string)$t['status'];
    ?>
      <tr>
        <td><?= $tid ?></td>
        <td><code><?= e((string)$t['slug']) ?></code></td>
        <td>
          <form method="post" class="inline-form">
            <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
            <input type="hidden" name="action" value="tenant_rename">
            <input type="hidden" name="id" value="<?= $tid ?>">
            <input type="text" name="name" value="<?= e((string)$t['name']) ?>" maxlength="128">
            <button class="btn btn-small" type="submit">Rename</button>
          </form>
        </td>
        <td><?= e($status) ?><?= $isHouse ? ' <span class="muted">(house)</span>' : '' ?></td>
        <td><?= (int)($clientCounts[$tid] ?? 0) ?></td>
        <td><?= (int)($agentCounts[$tid] ?? 0) ?></td>
        <td><?= (int)($userCounts[$tid] ?? 0) ?></td>
        <td>
          <?php if ($isHouse): ?>
            <span class="muted"><?= e($houseCfg['email_to'] ? implode(', ', $houseCfg['email_to']) : 'none configured') ?> — from config.php</span>
          <?php else: ?>
            <form method="post" class="inline-form">
              <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
              <input type="hidden" name="action" value="tenant_recipients">
              <input type="hidden" name="id" value="<?= $tid ?>">
              <input type="text" name="emails" value="<?= e(implode(', ', $recipients[$tid] ?? [])) ?>"
                     placeholder="in-app only until addresses are stored">
              <button class="btn btn-small" type="submit">Save</button>
            </form>
          <?php endif; ?>
        </td>
        <td>
          <?php if (!$isHouse): ?>
            <?php if ($status === 'active'): ?>
            <form method="post" class="inline-form" data-confirm="Suspend <?= e((string)$t['name']) ?>? Sign-in and enrollment will refuse and no cron work will run for it until reactivated.">
              <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
              <input type="hidden" name="action" value="tenant_suspend">
              <input type="hidden" name="id" value="<?= $tid ?>">
              <button class="btn btn-small" type="submit">Suspend</button>
            </form>
            <?php elseif ($status === 'suspended'): ?>
            <form method="post" class="inline-form">
              <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
              <input type="hidden" name="action" value="tenant_reactivate">
              <input type="hidden" name="id" value="<?= $tid ?>">
              <button class="btn btn-small" type="submit">Reactivate</button>
            </form>
            <?php endif; ?>
            <?php if ($status !== 'closed'): ?>
            <form method="post" class="inline-form" data-confirm="Close <?= e((string)$t['name']) ?>? Closing is terminal (the slug is never recycled) and is refused while it still owns devices or active users.">
              <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
              <input type="hidden" name="action" value="tenant_close">
              <input type="hidden" name="id" value="<?= $tid ?>">
              <button class="btn btn-small btn-danger" type="submit">Close</button>
            </form>
            <?php endif; ?>
          <?php else: ?>
            <span class="muted">house — always active</span>
          <?php endif; ?>
        </td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</section>

<section class="card">
  <h3>Create a tenant</h3>
  <p class="muted">The slug is permanent, lowercase, and must match the tenant slug the 8 West ID producer will
  mint in its <code>8west:tenant</code> claim — creating the row here is the Milepost half only. New tenants
  start active with no clients, devices, users, or stored recipients; their alerting is in-app-only until
  recipients are stored above. <b>Not billing</b> — commercial terms are a separate, later concern.</p>
  <form method="post" class="inline-form">
    <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
    <input type="hidden" name="action" value="tenant_create">
    <label>Slug <input type="text" name="slug" maxlength="64" placeholder="acme-msp" required></label>
    <label>Name <input type="text" name="name" maxlength="128" placeholder="Acme MSP, LLC" required></label>
    <button class="btn" type="submit">Create</button>
  </form>
</section>

<script>
document.addEventListener('submit', function (ev) {
  var f = ev.target;
  if (f && f.matches && f.matches('form[data-confirm]')) {
    if (!window.confirm(f.getAttribute('data-confirm'))) ev.preventDefault();
  }
});
</script>
<?php layout_footer();
