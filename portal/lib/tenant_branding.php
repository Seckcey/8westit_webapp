<?php
/** Tenant-owned logo storage. No bootstrap, remote requests or authentication side effects. */
declare(strict_types=1);

const MP_BRAND_MAX_BYTES = 2097152;
const MP_BRAND_MAX_REVISION = 9007199254740991;
const MP_BRAND_DEFAULT = '/assets/brand/milepost-logo-horizontal-transparent-20260909.png';

function mp_brand_slug($slug): bool
{
    return is_string($slug) && preg_match('/\A[a-z0-9][a-z0-9-]{0,62}\z/D', $slug) === 1;
}

/** Validate actual bytes, ignoring the upload name and client MIME. SVG is never accepted. */
function mp_brand_image(string $bytes): array
{
    $length = strlen($bytes);
    if ($length < 1 || $length > MP_BRAND_MAX_BYTES) throw new InvalidArgumentException('Choose an image no larger than 2 MiB.');
    $image = @getimagesizefromstring($bytes);
    $types = [IMAGETYPE_PNG => 'image/png', IMAGETYPE_JPEG => 'image/jpeg', IMAGETYPE_WEBP => 'image/webp'];
    $mime = is_array($image) ? ($types[$image[2]] ?? null) : null;
    if ($mime === null || (new finfo(FILEINFO_MIME_TYPE))->buffer($bytes) !== $mime) {
        throw new InvalidArgumentException('Choose a PNG, JPEG or WebP image.');
    }
    if ($image[0] < 64 || $image[1] < 32 || $image[0] > 2400 || $image[1] > 1200) {
        throw new InvalidArgumentException('Use an image between 64 × 32 and 2400 × 1200 pixels.');
    }
    return ['mime' => $mime, 'bytes' => $length, 'width' => $image[0], 'height' => $image[1],
        'sha256' => hash('sha256', $bytes), 'data_base64' => base64_encode($bytes)];
}

function mp_brand_read(PDO $pdo, int $tenantId): array
{
    if ($tenantId < 1 || $tenantId !== tenant_require()) throw new InvalidArgumentException('Invalid tenant scope.');
    $q = tenant_prepare($pdo, 'SELECT brand_revision,brand_logo,brand_logo_mime,brand_logo_sha256,brand_logo_width,brand_logo_height
        FROM tenant_settings WHERE tenant_id=?', $tenantId);
    $q->execute([$tenantId]);
    $row = $q->fetch(PDO::FETCH_ASSOC);
    if (!$row) return ['revision' => 0, 'logo' => null];
    $revision = filter_var($row['brand_revision'], FILTER_VALIDATE_INT);
    if ($revision === false || $revision < 0 || $revision > MP_BRAND_MAX_REVISION) throw new RuntimeException('Invalid brand revision.');
    if ($row['brand_logo'] === null) {
        foreach (['brand_logo_mime', 'brand_logo_sha256', 'brand_logo_width', 'brand_logo_height'] as $key) {
            if ($row[$key] !== null) throw new RuntimeException('Invalid empty logo.');
        }
        return ['revision' => $revision, 'logo' => null];
    }
    $bytes = is_resource($row['brand_logo']) ? stream_get_contents($row['brand_logo']) : $row['brand_logo'];
    if (!is_string($bytes)) throw new RuntimeException('Invalid logo bytes.');
    $logo = mp_brand_image($bytes);
    if ($logo['mime'] !== $row['brand_logo_mime'] || $logo['sha256'] !== $row['brand_logo_sha256']
        || $logo['width'] !== (int)$row['brand_logo_width'] || $logo['height'] !== (int)$row['brand_logo_height']) {
        throw new RuntimeException('Invalid logo metadata.');
    }
    return ['revision' => $revision, 'logo' => $logo];
}

/** Only the current enrolled tenant may present a logo; absence always preserves the original. */
function mp_brand_current_provider(PDO $pdo, bool $lock = false): ?array
{
    $tenantId = tenant_require();
    $q = $pdo->prepare('SELECT id,slug,status FROM tenants WHERE id=?' . ($lock && $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR SHARE' : ''));
    $q->execute([$tenantId]);
    $tenant = $q->fetch(PDO::FETCH_ASSOC);
    if (!$tenant || $tenant['status'] !== 'active' || !mp_brand_slug($tenant['slug'])) return null;
    $provider = suite_managed_provider($pdo, $tenant['slug'], $lock);
    return $provider && (int)$provider['tenant_id'] === $tenantId ? $tenant : null;
}

/** Atomic replace/reset, including an audit row. Existing alert settings are never overwritten. */
function mp_brand_write(PDO $pdo, int $actorId, ?string $bytes): int
{
    $logo = $bytes === null ? null : mp_brand_image($bytes);
    $tenantId = tenant_require();
    if ($pdo->inTransaction()) throw new RuntimeException('Branding owns its transaction.');
    $mysql = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
    $pdo->beginTransaction();
    try {
        $q = tenant_prepare($pdo, 'SELECT id FROM users WHERE tenant_id=? AND id=? AND role=\'admin\' AND is_active=1' . ($mysql ? ' FOR UPDATE' : ''), $tenantId);
        $q->execute([$tenantId, $actorId]);
        if ((int)$q->fetchColumn() !== $actorId || $actorId < 1 || mp_brand_current_provider($pdo, true) === null) {
            throw new RuntimeException('Current company administrator required.');
        }
        // The unique tenant PK serializes concurrent replacements, including an absent row.
        $q = $mysql ? tenant_prepare($pdo, 'INSERT INTO tenant_settings (tenant_id) VALUES (?) ON DUPLICATE KEY UPDATE tenant_id=tenant_id', $tenantId)
            : tenant_prepare($pdo, 'INSERT INTO tenant_settings (tenant_id) VALUES (?) ON CONFLICT(tenant_id) DO NOTHING', $tenantId);
        $q->execute([$tenantId]);
        $q = tenant_prepare($pdo, 'SELECT brand_revision FROM tenant_settings WHERE tenant_id=?' . ($mysql ? ' FOR UPDATE' : ''), $tenantId);
        $q->execute([$tenantId]);
        $revision = filter_var($q->fetchColumn(), FILTER_VALIDATE_INT);
        if ($revision === false || $revision < 0 || $revision >= MP_BRAND_MAX_REVISION) throw new RuntimeException('Brand revision exhausted.');
        ++$revision;
        $q = tenant_prepare($pdo, 'UPDATE tenant_settings SET brand_revision=?,brand_logo=?,brand_logo_mime=?,brand_logo_sha256=?,brand_logo_width=?,brand_logo_height=? WHERE tenant_id=?', $tenantId);
        $q->execute([$revision, $bytes, $logo['mime'] ?? null, $logo['sha256'] ?? null, $logo['width'] ?? null, $logo['height'] ?? null, $tenantId]);
        $detail = ['revision' => $revision];
        if ($logo !== null) foreach (['mime', 'bytes', 'width', 'height', 'sha256'] as $key) $detail[$key] = $logo[$key];
        mp_audit_write($pdo, $tenantId, $actorId, null, $logo === null ? 'tenant_brand_reset' : 'tenant_brand_replace',
            json_encode($detail, JSON_THROW_ON_ERROR), function_exists('client_ip') ? client_ip() : null, true);
        $pdo->commit();
        return $revision;
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $error;
    }
}

/** Descriptor only: no image/database read beyond provider admission and no network. */
function mp_brand_descriptor(?array $user): array
{
    $default = ['src' => ltrim(MP_BRAND_DEFAULT, '/'), 'alt' => 'Milepost — 8 West IT 365'];
    if ($user === null) return $default;
    try {
        return mp_brand_current_provider(db()) === null ? $default
            : ['src' => '/tenant-brand-logo.php', 'alt' => 'Company logo'];
    } catch (Throwable $error) { return $default; }
}
