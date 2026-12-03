<?php
declare(strict_types=1);
require_once __DIR__ . '/../lib/render.php';
require_once __DIR__ . '/../lib/help_page.php';
require_once __DIR__ . '/../lib/tenancy.php';   // Phase 7 / T-1: the scoping seam
require_once __DIR__ . '/../lib/managed_customer.php';
require_once __DIR__ . '/../lib/installer_delivery.php';
require_once __DIR__ . '/../lib/linux_installer.php';
require_once __DIR__ . '/../lib/onboarding.php';
require_once __DIR__ . '/../lib/computer_setup.php';
enforce_https();
$user = require_login();
$canAddClient = ($user['role'] ?? '') === 'admin';
$fromOnboarding = (string)($_POST['onboarding'] ?? $_GET['onboarding'] ?? '') === '1';

$baseUrl = rtrim((string)cfg('base_url', ''), '/');

// Windows setup links carry a signed share token derived from the deployment row ID.
$deliverySettings = cfg('installer_delivery');
$hasCore = is_array($deliverySettings) && array_key_exists('core_catalog_sha256', $deliverySettings);
$immutableDelivery = $hasCore || id_mode_is_immutable($deliverySettings);
$deployShareSubkey = $immutableDelivery ? id_derive_subkey((string)cfg('app_secret', '')) : '';
$deployLink = static function (int $rowId) use ($baseUrl, $immutableDelivery, $deployShareSubkey): string {
    if ($immutableDelivery) {
        return $baseUrl . '/download.php?t=' . id_make_share_token($deployShareSubkey, $rowId);
    }
    return '';
};

// macOS one-liner (Slice 7.1b). Behind the mac_agent kill-switch. Always carries a signed SHARE token
// (never the raw key) regardless of the Windows installer_delivery.mode; the Mac endpoint delivers the
// key over a short-lived ticket. Uses its own subkey derivation so it works even in Windows-legacy mode.
$macRaw     = cfg('mac_agent');
$macEnabled = is_array($macRaw) && !empty($macRaw['enabled'])
    && id_app_secret_ok(cfg('app_secret', ''))
    && id_portal_url_is_cmd_safe($baseUrl);
$macSubkey  = $macEnabled ? id_derive_subkey((string)cfg('app_secret', '')) : '';
$macOneLiner = static function (int $rowId) use ($baseUrl, $macSubkey): string {
    return 'curl -fsSL --proto \'=https\' --proto-redir \'=https\' "'
        . $baseUrl . '/mac-install.php?t=' . id_make_share_token($macSubkey, $rowId) . '" | sudo bash';
};

// Linux L1 delivery is independently default-off and does not inherit the Windows delivery mode.
// The UI appears only when the public endpoint has every release precondition: a hardened app secret,
// a safe HTTPS origin, a package version, and reviewed hashes for both supported architectures.
$linuxRaw = cfg('linux_agent');
$linuxEnabled = mp_linux_delivery_enabled($linuxRaw)
    && id_app_secret_ok(cfg('app_secret', ''))
    && id_portal_url_is_cmd_safe($baseUrl)
    && mp_linux_package_version($linuxRaw) !== null
    && mp_linux_package_sha256($linuxRaw, 'amd64') !== null
    && mp_linux_package_sha256($linuxRaw, 'arm64') !== null;
$linuxSubkey = $linuxEnabled ? id_derive_subkey((string)cfg('app_secret', '')) : '';
$linuxOneLiner = static function (int $rowId) use ($baseUrl, $linuxSubkey): string {
    $share = id_make_share_token($linuxSubkey, $rowId);
    return 'curl --proto \'=https\' --tlsv1.2 --fail --show-error --silent "'
        . $baseUrl . '/linux-install.php?t=' . $share . '" | sudo /bin/bash';
};

// PRG: read + clear the typed flash and any freshly-created key id stashed by the last POST.
$flash    = $_SESSION['mp_flash'] ?? null; unset($_SESSION['mp_flash']);          // ['ok'|'err', msg] or null
$newKeyId = mp_computer_setup_id($_GET['resume'] ?? $_SESSION['mp_deploy_newkey'] ?? null) ?? 0;
unset($_SESSION['mp_deploy_newkey']);

// Setup links are administrators' to list, reopen and switch on or off (Frankie, 2026-11-11: "only
// admin"). A technician may still make a link to add a computer and use it on the screen where it was
// made. That screen reloads itself (Refresh status, the system switch), so this session remembers the
// one link this technician last made, for MP_COMPUTER_SETUP_OWN_LINK_SECS (four hours: as long as a
// downloaded installer stays valid), and only that link opens for them. The rule is the one function
// setup_status.php also uses, so the two can never disagree about whose link it is.
// Every other link, by any address, is refused here on the server, before anything about it is read.
$ownLinkId = mp_computer_setup_own_link($_SESSION['mp_deploy_own'] ?? null, (int)($user['id'] ?? 0), tenant_require(), time());
$reopenRefused = false;
if (!$canAddClient && $newKeyId > 0 && $newKeyId !== $ownLinkId) {
    $reopenRefused = true;
    $newKeyId = 0;
}
$system = mp_computer_setup_system($_POST['system'] ?? $_GET['system'] ?? 'windows', $macEnabled, $linuxEnabled);
$redirectKeyId = 0;

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    csrf_check();
    $action = $_POST['action'] ?? '';

    if ($action === 'create') {
        // Customer identity is created only on clients.php, where the admin reviews the
        // permanent ID slug and report contact. Deployment may only use that existing row.
        $clientId = mp_computer_setup_id($_POST['client_id'] ?? null);
        // OWNERSHIP, not existence: client_id can arrive straight from the form. A client belonging
        // to another tenant must read as invalid BEFORE a machine credential is minted against it —
        // every downstream enrollment gate would faithfully execute that poisoned root (pre-flight
        // finding #3).
        $ownOk = false;
        if ($clientId) {
            $own = tenant_prepare(db(), 'SELECT id, tenant_id, name, notes FROM clients WHERE id = ? AND tenant_id = ?');
            $own->execute([$clientId, tenant_require()]);
            $ownedClient = $own->fetch();
            $ownOk = is_array($ownedClient) && !mp_house_reclaim_client_row_reserved($ownedClient);
        }
        if (array_key_exists('system', $_POST) && $_POST['system'] !== $system) {
            $_SESSION['mp_flash'] = ['err', 'That operating system is not available for setup. Choose one of the available systems.'];
        } elseif (isset($ownedClient) && is_array($ownedClient) && mp_house_reclaim_client_row_reserved($ownedClient)) {
            $_SESSION['mp_flash'] = ['err', 'The reserved reclaim client cannot issue enrollment keys.'];
        } elseif (!$ownOk) {
            $_SESSION['mp_flash'] = ['err', 'Choose a client first. Use Add client if the business is not listed.'];
        } else {
            $site   = mb_substr(trim((string)($_POST['site'] ?? '')), 0, 128);
            $prefix = mb_substr(trim((string)($_POST['name_prefix'] ?? '')), 0, 32);
            $tags   = mb_substr(trim((string)($_POST['tags'] ?? '')), 0, 255);
            $bundle = isset($_POST['bundle']) ? 1 : 0;
            $expDays = (int)($_POST['expires_days'] ?? 0);
            $expires = $expDays > 0 ? gmdate('Y-m-d H:i:s', time() + $expDays * 86400) : null;
            $label  = $site !== '' ? $site : 'Deployment';
            $key    = bin2hex(random_bytes(32));
            try {
                $newId = mp_active_tenant_write(
                    db(),
                    tenant_require(),
                    static function (PDO $pdo) use ($clientId, $label, $site, $prefix, $tags, $bundle, $expires, $key, $user): int {
                        $client = tenant_prepare(
                            $pdo,
                            'SELECT id, tenant_id, name, notes FROM clients
                              WHERE id = ? AND tenant_id = ? FOR UPDATE',
                            tenant_require()
                        );
                        $client->execute([$clientId, tenant_require()]);
                        $row = $client->fetch();
                        if (!is_array($row) || mp_house_reclaim_client_row_reserved($row)) {
                            throw new TenantLifecycleInvalid('client cannot issue enrollment keys');
                        }
                        $insert = $pdo->prepare(
                            'INSERT INTO enrollment_keys
                               (client_id, label, site, name_prefix, tags, bundle_rustdesk, expires_at, key_value)
                             VALUES (?,?,?,?,?,?,?,?)'
                        );
                        $insert->execute([$clientId, $label, $site, $prefix, $tags, $bundle, $expires, $key]);
                        // Capture before audit(), which inserts on this same transaction connection.
                        $keyId = (int)$pdo->lastInsertId();
                        if ($keyId <= 0) throw new RuntimeException('deployment key insert produced no id');
                        audit((int)$user['id'], null, 'deploy_create', "client=$clientId site=$site bundle=$bundle");
                        return $keyId;
                    }
                );
                // Stash the row id, never the key value, for the post-redirect ready card.
                $_SESSION['mp_deploy_newkey'] = $newId;
                // ...and remember it as the one link this person made here (see the top of this file).
                $_SESSION['mp_deploy_own'] = ['id' => $newId, 'at' => time(), 'uid' => (int)$user['id'], 'tenant' => tenant_require()];
                $redirectKeyId = $newId;
                $_SESSION['mp_flash'] = ['ok', 'Your setup link is ready. Follow the steps below to connect the computer.'];
            } catch (Throwable $e) {
                $_SESSION['mp_flash'] = ['err', 'Deployment creation was refused because the tenant or client is no longer active.'];
            }
        }
    } elseif ($action === 'toggle' && !$canAddClient) {
        // Administrators only, both ways: a technician neither re-enables a link nor switches one off.
        $_SESSION['mp_flash'] = ['err', 'Only an administrator can turn a setup link on or off.'];
    } elseif ($action === 'toggle') {
        // Absolute target value (idempotent) rather than a flip, so a refresh/Back can't re-toggle.
        // OWNERSHIP on the write (pre-flight finding #3: this was an unscoped update-by-id).
        // Activation requires a key whose client belongs to the acting tenant; DEACTIVATION is
        // containment and additionally covers the client-less key (retiring the orphan must never
        // be blocked — same principle as every other always-permitted OFF).
        $to  = ((int)($_POST['is_active'] ?? 0) === 1) ? 1 : 0;
        $kid = (int)($_POST['id'] ?? 0);
        if ($to === 1) {
            try {
                mp_enrollment_key_activate_atomic(db(), tenant_require(), $kid);
                $_SESSION['mp_flash'] = ['ok', 'Updated.'];
            } catch (Throwable $e) {
                $_SESSION['mp_flash'] = ['err', 'Key activation was refused because the tenant or client is no longer active.'];
            }
        } else {
            tenant_prepare(db(), 'UPDATE enrollment_keys k LEFT JOIN clients c ON c.id = k.client_id SET k.is_active = 0 WHERE k.id = ? AND (c.tenant_id = ? OR k.client_id IS NULL)')
                ->execute([$kid, tenant_require()]);
            $_SESSION['mp_flash'] = ['ok', 'Updated.'];
        }
    }
    // Post/Redirect/Get — a refresh/Back after this can't re-run the action.
    $redirectQuery = $fromOnboarding ? ['onboarding' => '1'] : [];
    if ($redirectKeyId > 0) {
        $redirectQuery['resume'] = $redirectKeyId;
        $redirectQuery['system'] = $system;
    }
    header('Location: deploy.php' . ($redirectQuery ? '?' . http_build_query($redirectQuery) : ''));
    exit;
}

// GET resume is authenticated and tenant-scoped; only the row ID enters the URL.
$newReady = false;
$readyRow = null;
if ($newKeyId > 0) {
    $readyRow = mp_computer_setup_find(db(), tenant_require(), $newKeyId);
    $newReady = $readyRow !== null;
    if (!$newReady) $flash = ['err', 'This setup link is unavailable. It may have expired or been disabled. Choose a client to start again.'];
}
if ($reopenRefused) $flash = ['err', 'Setup links are reopened by an administrator. Choose a client to make a new link for the computer you are adding.'];
$newUrl = $newReady ? $deployLink($newKeyId) : '';
$windowsSetupUnavailable = 'Windows installer downloads are unavailable until this portal is set up.';
$coreFilename = null;
if ($hasCore && $newReady) {
    $cmdUrl = $newUrl . '&f=cmd';
    require_once __DIR__ . '/../lib/setup_link_page.php';
    $reason = 'Direct MSI slot directory unavailable.';
    try {
        require_once __DIR__ . '/../lib/desktop_transient.php';
        desktop_transient_directory();
        $reason = 'Direct MSI catalog verification failed.';
        require_once __DIR__ . '/../lib/windows_package.php';
        $catalog = mp_wp2_load(APP_ROOT, $deliverySettings);
        if ($catalog !== null) {
            $reason = 'Direct MSI core package verification failed.';
            $core = mp_wp2_open_core(APP_ROOT, $catalog);
            fclose($core['handle']);
            $secret = (string)cfg('app_secret', '');
            $coreFilename = mp_et_filename($secret, $newKeyId, (string)$readyRow['client_name']);
            $enrollToken = mp_et_make($secret, $newKeyId);
        }
    } catch (Throwable) { mp_setup_link_log($reason); }
    if ($coreFilename === null) $newUrl = $cmdUrl;
}

$clients = tenant_query(db(), 'SELECT id, tenant_id, name, notes FROM clients WHERE tenant_id = ? ORDER BY name', [tenant_require()])->fetchAll();
$clients = array_values(array_filter($clients, static fn(array $client): bool => !mp_house_reclaim_client_row_reserved($client)));
$selectedClientId = (int)($readyRow['client_id'] ?? mp_computer_setup_id($_GET['client_id'] ?? null) ?? 0);
$selectedClient = null;
foreach ($clients as $client) if ((int)$client['id'] === $selectedClientId) $selectedClient = $client;
if ($selectedClient === null) $selectedClientId = 0;
$step = $newReady ? 3 : ($selectedClient !== null ? 2 : 1);
require_once __DIR__ . '/../lib/enrollment_evidence.php';
$enrollmentReceipts = $newReady ? mp_enrollment_receipts(db(), tenant_require(), $selectedClientId, $newKeyId) : [];
$onboardingState = ['eligible' => false, 'client_created' => false, 'deployment_created' => false,
    'agent_seen' => false, 'complete' => false];
$onboardingPresentation = mp_onboarding_tutorial_default_state();
$onboardingEligible = false;
if ($fromOnboarding && ($user['role'] ?? '') === 'admin') {
    $onboardingState = mp_onboarding_snapshot(db(), tenant_require());
    $onboardingEligible = $onboardingState['eligible'];
    if ($onboardingEligible) {
        $onboardingPresentation = mp_onboarding_presentation(db(), tenant_require(), (int)($user['id'] ?? 0));
    }
}
// Own keys plus client-less keys (the orphan renders "no client — enrollment refused"); another
// tenant's keys must not appear at all, so the predicate sits in the WHERE, not the join.
// Orphan links remain house-only. This overview reads no enrollment credentials or share tokens.
// Administrators only: a technician's page reads no link at all for this list.
$keys = [];
if ($canAddClient) $keys = tenant_query(db(), 'SELECT k.id, k.client_id, k.site, k.name_prefix, k.bundle_rustdesk,
       k.expires_at, k.use_count, k.is_active, k.created_at, c.name AS client_name FROM enrollment_keys k
       LEFT JOIN clients c ON c.id = k.client_id
      WHERE (c.tenant_id = ? OR (k.client_id IS NULL AND ? = ?))
      ORDER BY k.is_active DESC, k.created_at DESC',
    [tenant_require(), tenant_require(), MP_SINGLE_TENANT_ID]
)->fetchAll();
$csrf = csrf_token();
// The guided tour runs only for a person who started it: a saved position that is still active.
$tourLive = !empty($onboardingPresentation['persisted']) && ($onboardingPresentation['status'] ?? '') === 'active';

// "Keep checking for me": the person starts it, and a small script (assets/js/setup_status.js) then asks
// setup_status.php one yes-or-no question every 10 seconds, at most MP_SETUP_CHECK_MAX times (five
// minutes): has the first computer of this link checked in? The page itself is never reloaded, so
// nothing the person has open or is typing is disturbed, and a guided tour is not started again. The
// address the script asks carries only the link's row number, never the link itself, and the answer
// carries nothing about the link at all. (An older address that still carries watch= opens this same
// page; the number is ignored.)
const MP_SETUP_CHECK_MAX = 30;
// Checking is offered only while there is something to wait for: no computer of this link has been heard
// from yet. Only then does this page load the script and ask for the one thing the script needs, below.
$firstCheckedIn = $newReady && (bool)array_filter($enrollmentReceipts,
    static fn(array $receipt): bool => mp_enrollment_connection_state($receipt, time())['state'] !== 'waiting');
$statusChecking = $newReady && !$firstCheckedIn;
$stepUrl = static function (array $extra = []) use ($newKeyId, $system, $fromOnboarding): string {
    return 'deploy.php?' . http_build_query(['resume' => $newKeyId, 'system' => $system]
        + ($fromOnboarding ? ['onboarding' => '1'] : []) + $extra);
};
/** "2 minutes ago" in plain words, from a UTC timestamp. */
$agoWords = static function (?string $utc): string {
    $at = is_string($utc) && $utc !== '' ? strtotime($utc . ' UTC') : false;
    if ($at === false) return 'not yet';
    $seconds = max(0, time() - $at);
    if ($seconds < 60) return 'just now';
    foreach ([[86400, 'day'], [3600, 'hour'], [60, 'minute']] as [$size, $word]) {
        if ($seconds >= $size) { $n = intdiv($seconds, $size); return $n . ' ' . $word . ($n === 1 ? '' : 's') . ' ago'; }
    }
    return 'just now';
};
$portalHost = (string)(parse_url($baseUrl, PHP_URL_HOST) ?: 'this Milepost address');
// Step 3 shows a setup link, so it is served as a sensitive page: no script on it may connect anywhere.
// While it is waiting for its first computer, and only then, it names the one file the status check
// asks (the last argument), and the page may connect to that file alone: not to the rest of this
// origin, and never to any other.
layout_header('Add a computer', $user, true, $newReady, '', $statusChecking ? 'setup_status.php' : false);
?>
<link rel="stylesheet" href="assets/css/setup.css?v=<?= e(MP_ASSET_VER) ?>">
<div class="setup-page">
  <header class="setup-heading">
    <div><?= mp_crumbs([['Clients & computers', 'clients.php']]) ?><h1>Add a computer</h1>
      <p class="page-sub">Connect it to the right client in three clear steps.</p></div>
    <picture class="setup-coast" aria-hidden="true"><img src="assets/img/experience-coast-day.png" alt=""></picture>
    <?= mp_help_link($user, 'mp-add-computer') ?>
  </header>
  <ol class="setup-steps" aria-label="Computer setup progress">
    <?php foreach ([1 => 'Choose client', 2 => 'Choose system', 3 => 'Connect computer'] as $number => $label): ?>
      <li class="<?= $number < $step ? 'is-complete' : ($number === $step ? 'is-current' : '') ?>" <?= $number === $step ? 'aria-current="step"' : '' ?>>
        <span class="setup-step-number"><?= $number < $step ? '✓' : $number ?></span><span><?= e($label) ?></span>
      </li>
    <?php endforeach; ?>
  </ol>
  <?php if ($fromOnboarding): ?><p><a href="onboarding.php<?= $tourLive ? '?tour=1' : '' ?>">Back to Get set up</a></p><?php endif; ?>
  <?php if ($flash): ?><div class="alert<?= $flash[0] === 'ok' ? ' alert-ok' : '' ?>" role="status"><?= e($flash[1]) ?></div><?php endif; ?>

  <div class="setup-layout">
    <div class="setup-main">
    <?php if ($newReady): $url = $newUrl;
        $systems = ['windows' => 'Windows'] + ($macEnabled ? ['mac' => 'macOS'] : []) + ($linuxEnabled ? ['linux' => 'Linux'] : []);
        $connections = array_map(static fn(array $receipt): array => mp_enrollment_connection_state($receipt, time()), $enrollmentReceipts); ?>
      <section class="card setup-connect" data-mp-tour="deploy-ready">
        <h3>Connect <?= e($selectedClient['name']) ?>’s computer</h3>
        <?php if (count($systems) > 1): /* the same link works for every system: the choice is a filter, not a new setup */ ?>
        <div class="seg setup-system-seg" role="group" aria-label="Which system does the computer use?">
          <?php foreach ($systems as $key => $label): ?>
          <a class="seg-btn<?= $key === $system ? ' is-on' : '' ?>" href="<?= e($stepUrl(['system' => $key])) ?>"<?= $key === $system ? ' aria-current="true"' : '' ?>><?= e($label) ?></a>
          <?php endforeach; ?>
        </div>
        <?php endif; ?>
        <?php if ($system === 'windows' && $url === ''): ?>
        <p class="setup-quiet" role="status"><?= e($windowsSetupUnavailable) ?></p>
        <?php elseif ($system === 'windows'): ?>
        <div class="setup-device-tabs" role="group" aria-label="Where are you installing Milepost?">
          <button type="button" class="is-selected" data-setup-target="this" aria-pressed="true">This computer</button>
          <button type="button" data-setup-target="another" aria-pressed="false">Another computer</button>
          <button type="button" data-setup-target="many" aria-pressed="false">Many computers</button>
        </div>
        <div class="setup-install-body" data-setup-panel="this">
          <ol class="setup-instructions">
            <li><span>Download the installer</span></li>
            <li><span>Open it and choose Yes when Windows asks</span></li>
            <li><span>Come back here. The computer appears below.</span></li>
          </ol>
          <img class="setup-computer-art" src="assets/img/experience-connect.png" alt="">
        </div>
        <div class="setup-install-body" data-setup-panel="another" hidden>
          <ol class="setup-instructions">
            <li><span>Copy the setup link and share it with the person at the computer</span></li>
            <li><span>Ask them to open the link, download the installer, and run it</span></li>
            <li><span>Come back here. The computer appears below.</span></li>
          </ol>
          <div class="qr setup-qr" id="qr-new" data-qr-text="<?= e($url) ?>" aria-label="Setup link QR code"></div>
        </div>
        <?php /* Many computers: the same link, sent to everyone. Nothing new is made and the link is not
                 written here a second time: the code above is moved in by the script, and the Copy button
                 below is the one this step already had. */
              $linkEnds = (string)($readyRow['expires_at'] ?? '');
              $linkEndsAt = $linkEnds !== '' ? strtotime($linkEnds . ' UTC') : false; ?>
        <div class="setup-install-body" data-setup-panel="many" hidden>
          <div>
            <ol class="setup-instructions">
              <li><span>Copy the setup link and send it to everyone who needs Milepost</span></li>
              <li><span>Each person opens it on their own computer, downloads the installer and runs it</span></li>
              <li><span>Come back here. Each computer appears below when it checks in.</span></li>
            </ol>
            <p class="setup-quiet setup-many-note">One link is enough: every computer added with it goes under <?= e($selectedClient['name']) ?>.
              <?= $linkEndsAt !== false ? 'The link stops working on ' . e(gmdate('j M Y', $linkEndsAt)) . ' (UTC).' : 'The link keeps working until an administrator turns it off.' ?>
              <?php if ($coreFilename === null): ?>Each downloaded installer must be run within four hours.<?php endif; ?></p>
<?php if ($coreFilename !== null): ?>
            <p><?= e('For a silent install, use the downloaded file name.') ?></p>
            <pre><code><?= e('msiexec /i "' . $coreFilename . '" /qn') ?></code></pre>
            <p><?= e('Prefer the downloaded file name. If your deployment tool renames it to Milepost.msi, pass the code with ENROLLTOKEN. The code can appear in process listings, deployment logs and a verbose Windows Installer log.') ?></p>
            <pre><code><?= e('msiexec /i "Milepost.msi" /qn ENROLLTOKEN=' . $enrollToken) ?></code></pre>
            <p><?= e('Do not keep verbose logs of an ENROLLTOKEN install. If you shared a log, command line or file containing the code, turn the setup link off.') ?></p>
<?php endif; ?>
          </div>
        </div>
        <div class="setup-actions" data-mp-tour="deploy-windows">
          <a class="btn-primary" href="<?= e($url) ?>" data-setup-download><?= e(
              $coreFilename === null ? 'Download installer' : 'Download MSI installer'
          ) ?></a>
          <button type="button" class="btn-ghost" data-copy="dl-url">Copy setup link</button>
        </div>
<?php if ($coreFilename !== null): ?>
        <p class="setup-quiet"><?= e('Do not remove the code at the end of the file name.') ?></p>
        <details class="setup-details"><summary><?= e('Other options') ?></summary><div class="setup-details-content">
          <a class="btn-ghost" href="<?= e($cmdUrl) ?>"><?= e('Download the .cmd installer') ?></a>
          <p><?= e('Run the .cmd installer within four hours of downloading it.') ?></p>
        </div></details>
<?php endif; ?>
        <?php else: ?>
        <div class="setup-install-body">
          <ol class="setup-instructions">
            <li><span>Open Terminal on the <?= $system === 'mac' ? 'Mac' : 'Linux computer' ?></span></li>
            <li><span>Copy the install command below, paste it, and press Return</span></li>
            <li><span>Enter that computer’s administrator password when asked</span></li>
          </ol>
          <img class="setup-computer-art" src="assets/img/experience-connect.png" alt="">
        </div>
        <div class="setup-actions"><button type="button" class="btn-primary" data-copy="<?= $system === 'mac' ? 'mac-cmd' : 'linux-cmd' ?>">Copy install command</button></div>
        <?php endif; ?>
<?php if ($system === 'windows' && $hasCore && $coreFilename === null): ?>
        <p class="setup-quiet" role="status"><?= e('The MSI download is unavailable. You can still use the .cmd installer.') ?></p>
<?php endif; ?>

        <?php /* The install screen is also the waiting screen. It says only what Milepost knows: which
                 computers have reached it through this link, and when this page last looked. */ ?>
        <div class="setup-status" id="setup-status">
          <div class="setup-status-head">
            <h4>Computers connected with this link</h4>
            <a class="btn-sm btn-ghost" href="<?= e($stepUrl()) ?>#setup-status">Refresh status</a>
          </div>
          <?php /* Shown by the script, in place of what is marked data-setup-before-arrival, the moment the
                   status check says a computer has checked in. The page is not reloaded for it. */ ?>
          <div class="setup-arrived" data-setup-arrived hidden>
            <span class="setup-arrived-mark" aria-hidden="true">✓</span>
            <div><strong>The first computer has checked in.</strong>
              <p>Choose “Show the computer” to see it in this list.</p></div>
          </div>
          <?php if (!$enrollmentReceipts): ?>
          <div class="setup-waiting" data-setup-before-arrival>
            <span class="setup-clock" aria-hidden="true">◷</span>
            <div><strong>Waiting for the first computer.</strong>
              <p>If the installer shows an error, it stays on that computer’s screen.</p></div>
          </div>
          <?php else: $connectedCount = count($enrollmentReceipts); /* the list holds the latest 50 */ ?>
          <p class="setup-count"><strong><?= $connectedCount >= 50 ? '50+' : $connectedCount ?></strong>
            <span><?= $connectedCount === 1 ? 'computer' : 'computers' ?> so far<?= $connectedCount >= 50 ? '. The latest 50 are listed.' : '' ?></span></p>
          <ul class="setup-computers"<?= $firstCheckedIn ? '' : ' data-setup-before-arrival' ?>>
            <?php foreach ($enrollmentReceipts as $index => $receipt): $connection = $connections[$index];
                $tone = ['reporting' => 'tag-done', 'inventory' => 'tag-queued', 'waiting' => 'tag-queued', 'stale' => 'tag-error'][$connection['state']] ?? 'tag-queued';
                $facts = array_filter([(string)$receipt['os_name'], (string)($receipt['site'] ?? ''),
                    $connection['state'] === 'waiting' ? '' : 'checked in ' . $agoWords($receipt['last_seen_at'] ?? null)], static fn(string $fact): bool => $fact !== '');
                $more = 'Agent ' . $receipt['agent_version'] . ' · Last check-in (UTC): ' . ($receipt['last_seen_at'] ?? 'Not received')
                    . ' · Inventory (UTC): ' . ($receipt['inventory_at'] ?? 'Not received'); ?>
            <li title="<?= e($more) ?>">
              <a class="setup-computer-name" href="agent.php?id=<?= (int)$receipt['agent_id'] ?>"><?= e($receipt['display_name'] ?: $receipt['hostname']) ?></a>
              <span class="tag <?= $tone ?>"><?= e($connection['label']) ?></span>
              <span class="setup-computer-facts"><?= e(implode(' · ', $facts)) ?></span>
              <?php if ($connection['state'] !== 'reporting'): ?><span class="setup-computer-help"><?= e($connection['help']) ?></span><?php endif; ?>
            </li>
            <?php endforeach; ?>
          </ul>
          <?php endif; ?>
          <?php /* One line says what the checking is doing, and it is the only thing a check changes. It is
                   announced politely, and only when its words change (start, stop, a computer arrived).
                   The button appears when the script is running: without it, Refresh status above still works. */ ?>
          <div class="setup-checking"<?php if ($statusChecking): ?> data-setup-check data-setup-check-url="setup_status.php?link=<?= (int)$newKeyId ?>"
               data-setup-check-every="10" data-setup-check-times="<?= MP_SETUP_CHECK_MAX ?>" data-setup-check-show="<?= e($stepUrl()) ?>#setup-status"<?php endif; ?>>
            <p class="setup-checking-line" role="status" aria-live="polite" data-setup-check-line>Checked when this page opened.</p>
            <?php if ($statusChecking): ?><button type="button" class="btn-sm btn-ghost" data-setup-check-toggle hidden>Keep checking for me</button><?php endif; ?>
          </div>
<?php if ($url !== '' || $system !== 'windows'): ?>
          <p class="setup-quiet">A link is ready. Creating a link does not connect a computer.</p>
<?php endif; ?>
          <p class="setup-quiet">Older computers are still available in the client’s computer list. <a href="client.php?id=<?= $selectedClientId ?>">View all client computers</a><?php if ($canAddClient): ?> · <a href="customer_monitoring.php?id=<?= $selectedClientId ?>">Set up customer monitoring</a><?php endif; ?></p>
        </div>

        <details class="setup-details setup-not-showing">
          <summary>It didn’t show up?</summary>
          <div class="setup-details-content">
<?php if ($coreFilename !== null && $system === 'windows'): ?>
            <p><?= e('Check that the file name still contains the code and the setup link is active. If the code is missing, download the MSI again.') ?></p>
            <p><?= e('The computer must be able to reach ' . $portalHost . ' to enroll.') ?></p>
<?php else: ?>
            <?php $notShowingSystem = $system; $notShowingHost = $portalHost; $notShowingFresh = $stepUrl() . '#setup-status';
                  $notShowingWhere = 'this page';   // the installer is on this very page
                  require __DIR__ . '/../resources/views/setup_not_showing.php'; ?>
<?php endif; ?>
          </div>
        </details>
        <details class="setup-details">
          <summary>Technical details</summary>
          <div class="setup-details-content">
<?php if ($url !== ''): ?>
            <label>Windows setup link</label><div class="copy-row"><code id="dl-url"><?= e($url) ?></code><button type="button" class="btn-sm btn-ghost" data-copy="dl-url">Copy</button></div>
            <?php if ($coreFilename !== null): ?>
            <p class="muted small"><?= e('Double-click the downloaded MSI and choose Yes when Windows asks. The MSI can enroll computers while the setup link is active.') ?></p>
            <?php else: ?>
            <p class="muted small">Download the <code>.cmd</code> installer and double-click it. It automatically asks for administrator approval; click <strong>Yes</strong> to install. Windows may ask for an administrator's credentials if the client uses a standard account. Milepost then verifies the installer and adds the computer under the selected client.</p>
            <p class="muted small">Keep the installer windows open until Milepost reports completion. If installation fails, the error stays visible and gives the location of a local result log for support.</p>
            <?php endif; ?>
<?php if ($coreFilename === null): ?>
            <p class="muted small">Run a downloaded Windows installer within four hours. If it expires, download a fresh copy from the same active link.</p>
<?php endif; ?>
<?php elseif ($system !== 'windows'): ?>
            <p class="setup-quiet" role="status"><?= e($windowsSetupUnavailable) ?></p>
<?php endif; ?>
            <?php if ($macEnabled): ?><div data-mp-tour="deploy-mac"><label>macOS install command</label><div class="copy-row"><code id="mac-cmd"><?= e($macOneLiner($newKeyId)) ?></code><button type="button" class="btn-sm btn-ghost" data-copy="mac-cmd">Copy</button></div>
              <p class="muted small">Milepost for Mac 0.5 adds health reports, system checks and approved computer actions. Screen control needs its own setup and macOS permissions.</p></div><?php endif; ?>
            <?php if ($linuxEnabled): ?><div data-mp-tour="deploy-linux"><label>Linux install command</label><div class="copy-row"><code id="linux-cmd"><?= e($linuxOneLiner($newKeyId)) ?></code><button type="button" class="btn-sm btn-ghost" data-copy="linux-cmd">Copy</button></div>
              <p class="muted small">Milepost for Linux 0.2 supports Debian/Ubuntu-style systemd computers on amd64 or arm64, with health reports, system checks and approved computer actions.</p></div><?php endif; ?>
            <?php if ($macEnabled || $linuxEnabled): ?><p class="muted small">A computer administrator must run the first upgrade from an older agent locally. Computer actions also require the approved customer scope, local policy and operator permissions.</p><?php endif; ?>
            <p class="muted small">See downloads and reported Windows setup progress in <a href="install_report.php">Install results</a>. <?php
                if ($url !== '' && $coreFilename === null): ?>Refresh an expired installer from this link. <?php endif; ?>Receipts follow the audit retention period.</p>
          </div>
        </details>
      </section>
    <?php elseif ($step === 1): ?>
      <section class="card setup-choice">
        <h3>Who is this computer for?</h3><p class="muted">Choose the business you support. The computer will appear under that client.</p>
        <form method="get" class="setup-form">
          <?php if ($fromOnboarding): ?><input type="hidden" name="onboarding" value="1"><?php endif; ?>
          <div data-mp-tour="deploy-client"><label for="client_id">Client</label>
          <select name="client_id" id="client_id" required><option value="">Choose a client</option>
            <?php foreach ($clients as $c): ?><option value="<?= (int)$c['id'] ?>"><?= e($c['name']) ?></option><?php endforeach; ?>
          </select></div>
          <?php if ($canAddClient): ?>
          <p class="setup-add-client"><a href="clients.php?add=1&amp;return=deploy#add-client">+ Add client</a><span class="muted small">Use this for a business that is not listed yet.</span></p>
          <?php else: ?><p class="setup-add-client muted">Client missing? Ask an administrator to add the business, then return here to connect its computer.</p><?php endif; ?>
          <button class="btn-primary" type="submit" data-mp-tour="deploy-continue">Continue →</button>
        </form>
      </section>
    <?php else: ?>
      <section class="card setup-choice">
        <h3>Which system does the computer use?</h3>
        <p class="muted">Adding a computer for <strong><?= e($selectedClient['name']) ?></strong> · <a href="deploy.php">Change client</a></p>
        <form method="post" class="setup-form deploy-form">
          <input type="hidden" name="csrf" value="<?= e($csrf) ?>"><input type="hidden" name="action" value="create">
          <input type="hidden" name="client_id" value="<?= $selectedClientId ?>">
          <?php if ($fromOnboarding): ?><input type="hidden" name="onboarding" value="1"><?php endif; ?>
          <fieldset class="setup-systems" data-mp-tour="deploy-system"><legend class="sr-only">Operating system</legend>
            <label class="setup-system"><input type="radio" name="system" value="windows" <?= $system === 'windows' ? 'checked' : '' ?>><span class="setup-os-icon" aria-hidden="true">▦</span><strong>Windows</strong><span class="muted small">Guided installer</span></label>
            <?php if ($macEnabled): ?><label class="setup-system"><input type="radio" name="system" value="mac" <?= $system === 'mac' ? 'checked' : '' ?>><span class="setup-os-icon" aria-hidden="true">⌘</span><strong>macOS</strong><span class="muted small">Install using Terminal</span></label><?php endif; ?>
            <?php if ($linuxEnabled): ?><label class="setup-system"><input type="radio" name="system" value="linux" <?= $system === 'linux' ? 'checked' : '' ?>><span class="setup-os-icon" aria-hidden="true">&gt;_</span><strong>Linux</strong><span class="muted small">Install using a terminal</span></label><?php endif; ?>
          </fieldset>
          <?php if (!$macEnabled || !$linuxEnabled): ?><p class="muted small setup-systems-note"><?= !$macEnabled && !$linuxEnabled
              ? 'macOS and Linux setup are not switched on for this Milepost.'
              : (!$macEnabled ? 'macOS setup is not switched on for this Milepost.' : 'Linux setup is not switched on for this Milepost.') ?></p><?php endif; ?>
          <details class="setup-details" data-mp-tour="deploy-options"><summary>Optional setup details</summary><div class="setup-details-content form-grid">
            <label>Site / location <span class="opt">(optional)</span><input name="site" maxlength="128" placeholder="Main office"></label>
            <label>Computer name prefix <span class="opt">(optional)</span><input name="name_prefix" maxlength="32" placeholder="OFFICE-"></label>
            <label>Tags <span class="opt">(optional)</span><input name="tags" maxlength="255" placeholder="reception, workstation"></label>
            <label>Setup link expires<select name="expires_days"><option value="0">Never</option><option value="7">In 7 days</option><option value="30">In 30 days</option><option value="90">In 90 days</option></select></label>
            <label class="check setup-bundle"><input type="checkbox" name="bundle" checked> Include remote-support client in the Windows installer <span class="opt">Recommended. Uncheck only if you need a smaller installer that fetches the support client later.</span></label>
          </div></details>
          <p class="muted small">The next step creates a setup link. Installation starts only when someone runs the installer on the computer.</p>
          <button class="btn-primary" data-mp-tour="deploy-submit">Create setup link →</button>
        </form>
      </section>
    <?php endif; ?>
    <nav class="setup-footer" aria-label="Setup navigation"><a href="<?= $step === 3 ? 'deploy.php?client_id=' . $selectedClientId : 'clients.php' ?>">← Back</a><a href="clients.php">View clients →</a></nav>
    </div>
    <aside class="setup-helper">
      <img src="assets/img/westy/westy-wave.png" alt="Westy, your Milepost guide">
      <h3>I’ll walk you through it.</h3>
      <details><summary class="btn-ghost">Need help with this step?</summary><div class="setup-help-copy">
        <?php if ($step === 1): ?><p>A client is a business you support. Choose its name, then continue. If it is missing, an admin can add it with <strong>Add client</strong>.</p>
        <?php elseif ($step === 2): ?><p>Choose the system on the computer you are adding. Most office PCs use Windows. The optional details can stay as they are.</p>
        <?php elseif ($coreFilename !== null && $system === 'windows'): ?><p><?= e('Keep this page open while you install. If the computer does not appear, check that it is online and that its setup link is active.') ?></p><?php else: ?><p>Keep this page open while you install. If Windows asks whether to let the installer make changes, approve it only on the computer you intend to manage.</p><p>If the computer does not appear: look at that computer first. If the installer shows an error, read it there; it names a log file you can send to us. If the installer was downloaded more than four hours ago, download a fresh one from this page. You can return to this same setup link later.</p><?php endif; ?>
      </div></details>
    </aside>
  </div>

  <?php if ($onboardingEligible): ?>
  <p data-mp-tour="deploy-navigate"><a class="btn-sm btn-ghost" href="onboarding.php<?= $tourLive ? '?tour=1' : '' ?>">I ran the installer. Back to Get set up</a></p>
  <div id="mp-westy-onboarding" data-page="deploy" data-autostart="<?= $tourLive ? '1' : '0' ?>"
       data-status="<?= e($onboardingPresentation['status']) ?>" data-scene="<?= e($onboardingPresentation['last_scene']) ?>"
       data-state-url="onboarding_state.php" data-csrf="<?= e($csrf) ?>" data-client-created="<?= $onboardingState['client_created'] ? '1' : '0' ?>"
       data-deployment-created="<?= $onboardingState['deployment_created'] ? '1' : '0' ?>" data-agent-seen="<?= $onboardingState['agent_seen'] ? '1' : '0' ?>"
       data-new-ready="<?= $newReady ? '1' : '0' ?>" data-setup-step="<?= $step ?>" data-mac-enabled="<?= $macEnabled ? '1' : '0' ?>" data-linux-enabled="<?= $linuxEnabled ? '1' : '0' ?>"></div>
  <?php endif; ?>
  <?php if ($canAddClient): /* the list, Continue setup and Disable/Enable are administrators' */ ?>
  <details class="card setup-existing" data-mp-tour="deploy-existing" <?= !$newReady && $keys ? 'open' : '' ?>>
    <summary>Setup links <span class="muted small"><?= count($keys) ?></span></summary>
    <p class="muted small">Continue a setup without making another link. Turning a link off stops future installs; it does not remove computers already added.</p>
    <div class="setup-table-scroll"><table class="grid" data-phone="stack">
      <thead><tr><th>Client</th><th>Site</th><th>Status</th><th>Computers added</th><th>Next step</th></tr></thead><tbody>
      <?php foreach ($keys as $k): $expired = !empty($k['expires_at']) && strtotime($k['expires_at'] . ' UTC') <= time(); $usable = $k['is_active'] && !$expired && $k['client_id'] !== null;
          $linkFor = (string)($k['client_name'] ?? 'no client') . (!empty($k['site']) ? ', ' . $k['site'] : ''); ?>
        <tr><td><strong><?= e($k['client_name'] ?? 'No client') ?></strong></td>
          <td><?php if (!empty($k['site'])): ?><?= e($k['site']) ?><?php else: ?><span class="muted">None</span><?php endif; ?></td>
          <td><?php if ($k['client_id'] === null): ?><span class="tag tag-error">No client. This link can’t be used.</span>
              <?php elseif (!$k['is_active']): ?><span class="tag">Turned off</span>
              <?php elseif ($expired): ?><span class="tag tag-queued">Expired</span>
              <?php else: ?><span class="tag tag-done">Ready to use</span><?php endif; ?></td>
          <td><?= (int)$k['use_count'] ?></td>
          <?php /* One button to carry on, and the on/off switch behind Manage. The form is the form it was. */ ?>
          <td><div class="setup-link-actions"><?php if ($usable): ?><a class="btn-sm btn-ghost" href="deploy.php?resume=<?= (int)$k['id'] ?>">Continue setup →</a><?php endif; ?>
            <details class="setup-link-manage"><summary class="btn-sm btn-ghost" aria-label="Manage the setup link for <?= e($linkFor) ?>">Manage</summary>
              <form method="post"><input type="hidden" name="csrf" value="<?= e($csrf) ?>"><input type="hidden" name="action" value="toggle"><input type="hidden" name="id" value="<?= (int)$k['id'] ?>"><input type="hidden" name="is_active" value="<?= $k['is_active'] ? 0 : 1 ?>"><button class="btn-sm btn-ghost"><?= $k['is_active'] ? 'Turn off' : 'Turn on' ?></button></form>
            </details></div></td>
        </tr>
      <?php endforeach; ?>
      <?php if (!$keys): ?><tr><td colspan="5">No setup links yet. Choose a client above to begin.</td></tr><?php endif; ?>
      </tbody></table></div>
  </details>
  <?php endif; ?>
</div>
<script src="assets/js/qrcode.min.js?v=<?= e(MP_ASSET_VER) ?>"></script>
<script src="assets/js/setup.js?v=<?= e(MP_ASSET_VER) ?>"></script>
<?php if ($statusChecking): ?><script src="assets/js/setup_status.js?v=<?= e(MP_ASSET_VER) ?>"></script><?php endif; ?>
<?php layout_footer($newReady);
