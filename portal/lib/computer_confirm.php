<?php
declare(strict_types=1);

require_once __DIR__ . '/endpoint_view.php';   // mp_endpoint_icon()

/**
 * Confirmation before an action that changes a computer: one dialog, built like the computer pages'
 * other slide-overs (.ep-drawer), in place of the browser's own confirm box. The Windows page
 * (agent.php) and the Mac and Linux page (lib/native_workspace.php) both print it, before any form.
 *
 * Its script (assets/js/computer_confirm.js) is loaded here without defer, so it has run before any
 * form below it exists: a form marked data-cp-confirm cannot be sent without the question. The script
 * also gives the page window.mpComputerConfirm() for tools that ask in script. It only asks: the POST
 * handlers and the operation endpoints decide who may do what, exactly as before.
 *
 * The computer's name and client are printed as text. Everything the dialog shows later is set by the
 * script with textContent.
 */
function mp_computer_confirm_dialog(array $agent): void
{
    $name = (string)(($agent['display_name'] ?? '') ?: ($agent['hostname'] ?? ''));
    $client = (string)($agent['client_name'] ?? '');
    ?>
<dialog class="ep-drawer cp-confirm" id="cp-confirm" aria-labelledby="cp-confirm-title">
  <button type="button" class="ep-close" data-cp-confirm-cancel aria-label="Close"><?= mp_endpoint_icon('close') ?></button>
  <h2 id="cp-confirm-title"></h2>
  <p><strong><?= e($name) ?></strong><?php if ($client !== ''): ?><br><?= e($client) ?><?php endif; ?></p>
  <p class="cp-confirm-body" id="cp-confirm-body" hidden></p>
  <div class="cp-confirm-fields" id="cp-confirm-fields" hidden></div>
  <div class="ep-drawer-actions">
    <button type="button" class="btn-ghost" data-cp-confirm-cancel>Cancel</button>
    <button type="button" class="btn-primary" data-cp-confirm-ok></button>
  </div>
</dialog>
<script src="assets/js/computer_confirm.js?v=<?= e(MP_ASSET_VER) ?>-cc1"></script>
<?php
}
