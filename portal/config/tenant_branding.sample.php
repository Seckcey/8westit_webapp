<?php
/** Merge this top-level namespace into server config.php only during the coordinated release.
 * Empty means unconfigured. Each independent secret is 64 lowercase hex characters, used as
 * literal UTF-8/ASCII HMAC key bytes (never hex-decoded). Never commit actual secrets.
 */
return ['tenant_branding' => ['read_keys' => ['id' => '', 'safeharbor' => '', 'coastmark' => '']]];
