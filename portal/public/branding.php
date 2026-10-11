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
<div class="page-head"><h2>Company branding</h2></div>
<p class="page-sub">Choose the company logo shown in your workspace and connected customer portals.</p>
<?php if ($flash): ?><div class="alert alert-ok" role="status"><?= e($flash) ?></div><?php endif; ?>
<?php if ($error): ?><div class="alert" role="alert"><?= e($error) ?></div><?php endif; ?>
<section class="card" style="max-width:640px">
<h3>Company logo</h3>
<?php if (!$available): ?><p>Company branding is available for an enrolled MSP workspace.</p>
<?php else: ?>
<p><?= $brand['logo'] === null ? 'Default branding is in use.' : 'Your company logo is in use.' ?></p>
<img src="tenant-brand-logo.php" alt="Current company logo" width="360" height="120" style="max-width:100%;object-fit:contain">
<form method="post" enctype="multipart/form-data">
<input type="hidden" name="csrf" value="<?= e($csrf) ?>"><input type="hidden" name="action" value="upload">
<label for="company-logo">Logo image</label>
<input id="company-logo" name="logo" type="file" accept="image/png,image/jpeg,image/webp" required aria-describedby="logo-help">
<p id="logo-help" class="muted">PNG, JPEG or WebP. Up to 2 MiB; 64 × 32 to 2400 × 1200 pixels. A wide logo with a transparent background usually fits best.</p>
<button class="btn-primary" type="submit">Save company logo</button>
</form>
<form method="post" style="margin-top:1rem"><input type="hidden" name="csrf" value="<?= e($csrf) ?>"><input type="hidden" name="action" value="reset"><button type="submit" class="btn-ghost">Use default branding</button></form>
<p class="muted">Changes appear when a page next loads. Your profile picture and personal settings stay separate. Coastmark document logos remain separately managed.</p>
<?php endif; ?>
</section>
<?php layout_footer(); ?>
