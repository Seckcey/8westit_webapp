<?php
declare(strict_types=1);
require_once __DIR__ . '/../lib/render.php';
require_once __DIR__ . '/../lib/suite_managed_provider.php';
enforce_https();
$user = require_admin();
$flash = ''; $error = ''; $available = false; $brand = ['revision' => 0, 'logo' => null];
try {
    $available = mp_brand_current_provider(db()) !== null;
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
        csrf_check();
        if (!$available) throw new RuntimeException('Company branding is not available for this workspace.');
        $action = $_POST['action'] ?? '';
        if ($action === 'reset') $bytes = null;
        elseif ($action === 'upload') {
            $file = $_FILES['logo'] ?? null;
            if (!is_array($file) || ($file['error'] ?? null) !== UPLOAD_ERR_OK || !is_string($file['tmp_name'] ?? null)
                || !is_uploaded_file($file['tmp_name']) || filesize($file['tmp_name']) > MP_BRAND_MAX_BYTES) {
                throw new InvalidArgumentException('Choose a PNG, JPEG or WebP image no larger than 2 MiB.');
            }
            $bytes = file_get_contents($file['tmp_name']);
            if (!is_string($bytes)) throw new RuntimeException('The image could not be read.');
        } else throw new InvalidArgumentException('Choose upload or reset.');
        mp_brand_write(db(), (int)$user['id'], $bytes);
        $flash = $bytes === null ? 'Default branding restored.' : 'Company logo saved.';
    }
    if ($available) $brand = mp_brand_read(db(), tenant_require());
} catch (InvalidArgumentException $failure) { $error = $failure->getMessage(); }
catch (Throwable $failure) { $error = 'Company branding could not be saved or loaded. Your last saved logo is unchanged.'; }
$csrf = csrf_token();
layout_header('Company branding', $user);
?>
<?php mp_page_head('Company branding', ['summary' => 'The logo your team and your clients see.']); ?>
<?php if ($flash): ?><div class="alert alert-ok" role="status"><?= e($flash) ?></div><?php endif; ?>
<?php if ($error): ?><div class="alert" role="alert"><?= e($error) ?></div><?php endif; ?>
<section class="card brand-editor">
<h3>How it looks</h3>
<?php if (!$available): ?><p>Company branding isn't set up for this workspace yet. Ask 8 West IT to switch it on.</p>
<?php else: ?>
<p id="brand-preview-status" role="status"><?= $brand['logo'] === null ? 'Default branding is in use.' : 'Your company logo is in use.' ?></p>
<div class="brand-previews" aria-label="Logo previews">
  <figure>
    <figcaption>Navy rail</figcaption>
    <div class="brand-preview brand-preview-rail">
      <img src="tenant-brand-logo.php" alt="Company logo on the navy rail" width="180" height="60" data-brand-preview>
      <span class="brand-preview-horizon" aria-hidden="true"></span>
      <span>Home</span>
    </div>
  </figure>
  <figure>
    <figcaption>Client portal · light</figcaption>
    <div class="brand-preview brand-preview-light">
      <img src="tenant-brand-logo.php" alt="Company logo on the light client portal" width="180" height="60" data-brand-preview>
      <span>Support</span>
    </div>
  </figure>
  <figure>
    <figcaption>Client portal · dark</figcaption>
    <div class="brand-preview brand-preview-dark">
      <img src="tenant-brand-logo.php" alt="Company logo on the dark client portal" width="180" height="60" data-brand-preview>
      <span>Support</span>
    </div>
  </figure>
</div>
<form method="post" enctype="multipart/form-data" id="brand-upload">
<input type="hidden" name="csrf" value="<?= e($csrf) ?>"><input type="hidden" name="action" value="upload">
<label for="company-logo">Logo image</label>
<input id="company-logo" name="logo" type="file" accept="image/png,image/jpeg,image/webp" required aria-describedby="logo-help logo-preview-error">
<p id="logo-help" class="muted">PNG, JPEG or WebP, up to 2 MB. Wide logos with a transparent background look best.</p>
<p id="logo-preview-error" class="alert" role="alert" hidden></p>
<button class="btn-primary" type="submit">Save company logo</button>
</form>
<form method="post" class="brand-reset" data-brand-reset data-confirm="Remove your logo and go back to the default?" data-confirm-ok="Use the default logo"><input type="hidden" name="csrf" value="<?= e($csrf) ?>"><input type="hidden" name="action" value="reset"><button type="submit" class="btn-ghost">Go back to the default logo</button></form>
<p class="muted">Changes appear when a page next loads. Your profile picture and personal settings stay separate. Coastmark document logos remain separately managed.</p>
<?php endif; ?>
</section>
<script src="assets/js/branding.js?v=<?= e(MP_ASSET_VER) ?>" defer></script>
<?php layout_footer(); ?>
