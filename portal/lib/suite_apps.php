<?php
/**
 * Milepost — the 8 West IT 365 app drawer (the Office-style "waffle").
 *
 * PURE on purpose: no db(), no cfg(), no bootstrap, no session reads — every function here takes
 * its inputs as arguments, so the hermetic suite proves the entitlement filtering without
 * credentials, a database, or a signed token.
 *
 * WHAT THIS IS. The suite-wide launcher, ported from 8 West ID (id.8westit.com), which owns the
 * canonical implementation (`app/lib/render.php::app_launcher_html()`). Milepost renders the same
 * affordance so an operator can cross to another suite app from any page.
 *
 * ENTITLEMENT IS THE WHOLE POINT. 8 West ID's drawer shows ONLY the products the signed-in person
 * is licensed for — it is driven by the same entitlement list as SSO (`8west:products`, per
 * docs/contracts/…CLAIMS_CONTRACT…). Milepost honours that exactly: it reads the entitlement list
 * out of the verified suite token it already checks on every request, and shows nothing else.
 * Rendering a fixed list of every suite app would advertise apps the viewer may not be licensed
 * for, which is a lie of exactly the kind this codebase's honesty rules exist to prevent.
 *
 * THE LOCAL-LOGIN CASE. Milepost also has its own accounts. A user who signed in directly to
 * Milepost presents no suite token, so there is genuinely NO entitlement list to read. That case
 * renders the drawer with a sign-in prompt — never a guessed or fabricated app list. "We don't
 * know your apps" is the honest answer, and it is not the same as "you have no apps".
 *
 * DRIFT WARNING (read before editing SUITE_APP_REGISTRY). The token carries product KEYS only —
 * not names, URLs, or artwork — so this file must carry its own key => presentation map, mirroring
 * 8 West ID's `products` registry (its server-side config.php, normalised by
 * config/product_overrides.php). The two CAN drift: a product renamed or re-homed there will not
 * follow here. Keep this list small and deliberate; a repo guard pins its shape so adding an entry
 * is a visible change, never an accident. Milepost is a CONSUMER of that registry, never its owner.
 */
declare(strict_types=1);

/**
 * Key => presentation, mirroring 8 West ID's product registry as of 2026-08-06.
 *
 * `url` is each product's SUITE ENTRY POINT, not its app root — several apps only read the shared
 * `ewid_token` cookie on a dedicated route, and linking to the root would bounce the operator to a
 * fresh sign-in. Those are commented individually because getting one wrong is invisible until a
 * user clicks it.
 */
function suite_app_registry(): array
{
    return [
        'milepost' => [
            'name' => 'Milepost',
            'url'  => 'https://support.8westit.com',
            'desc' => 'Client operations & remote management',
            'logo' => 'milepost-logo-square-20260907.png',
        ],
        'safeharbor' => [
            'name' => 'Safeharbor',
            'url'  => 'https://safeharbor.8westit.com',
            'desc' => 'Ticketing & helpdesk for MSPs',
            'logo' => 'safeharbor-logo-square-20260907.png',
        ],
        'coastmark' => [
            'name' => 'Coastmark',
            // Laravel: ONLY /auth/suite reads the ewid_token cookie; every other route sends an
            // unauthenticated visitor to the Microsoft sign-in page.
            'url'  => 'https://coastmark.8westit.com/auth/suite',
            'desc' => 'Billing & accounting for MSPs',
            'logo' => 'coastmark-logo-square-20260907.png',
        ],
        'missioncontrol' => [
            'name' => 'Cloudline',
            // Customer-facing product. Its /auth/suite is the token-reading entry point.
            'url'  => 'https://mc.8westit.com/auth/suite',
            'desc' => 'Microsoft cloud management for every customer',
            'logo' => 'cloudline-logo-square-20260907.png',
        ],
        'coastline_control_panel' => [
            'name' => '8 West IT 365 Control Panel',
            // Different parent domain, so this tile enters the additive authorization-code flow
            // instead of relying on the .8westit.com cookie.
            'url'  => 'https://cp.8westit.com/auth/login',
            'desc' => 'Tenant-isolated server monitoring and advisory operations',
            'logo' => 'controlpanel-logo-square-20260907.png',
        ],
    ];
}

/**
 * Normalise the raw `8west:products` claim into a clean list of known product keys.
 *
 * Fail-closed and closed-world: a non-array claim yields []; non-string members are dropped; and a
 * key absent from the registry is DROPPED rather than rendered, because Milepost has no name, URL
 * or artwork for it — a tile it cannot describe is worse than no tile. (8 West ID gaining a new
 * product therefore shows nothing here until this registry is updated: a visible gap, not a broken
 * link. That is the deliberate trade recorded in the drift warning above.)
 *
 * @param mixed $claim the raw 8west:products value from the verified token
 * @return array<int,string> registry keys, order preserved, de-duplicated
 */
function suite_apps_entitled($claim, array $registry): array
{
    if (!is_array($claim)) {
        return [];
    }
    $out = [];
    foreach ($claim as $value) {
        if (!is_string($value) || $value === '') {
            continue;
        }
        if (!array_key_exists($value, $registry)) {
            continue;
        }
        if (!in_array($value, $out, true)) {
            $out[] = $value;
        }
    }
    return $out;
}

/**
 * The drawer's state for a request. Three honest outcomes, never a fabricated list:
 *
 *   'apps'     — a verified suite session with at least one known entitled product.
 *   'none'     — a verified suite session entitled to nothing this registry knows about.
 *   'no_suite' — no suite session at all (a local Milepost login). We do not know their apps.
 *
 * @param bool  $hasSuiteSession whether the request carries a verified 8 West ID token
 * @param mixed $productsClaim   the raw 8west:products claim (ignored without a suite session)
 * @return array{state:string,apps:array<int,array{key:string,name:string,url:string,desc:string}>}
 */
function suite_apps_drawer($hasSuiteSession, $productsClaim, array $registry): array
{
    if (!$hasSuiteSession) {
        return ['state' => 'no_suite', 'apps' => []];
    }

    $apps = [];
    foreach (suite_apps_entitled($productsClaim, $registry) as $key) {
        $entry = $registry[$key];
        $apps[] = [
            'key'  => $key,
            'name' => (string)($entry['name'] ?? $key),
            'url'  => (string)($entry['url'] ?? ''),
            'desc' => (string)($entry['desc'] ?? ''),
            // Local filename only — never a URL. The drawer prefixes the app's own asset path, so a
            // registry entry can never point the browser at another origin (the CSP is img-src 'self').
            'logo' => (string)($entry['logo'] ?? ''),
        ];
    }

    return ['state' => $apps === [] ? 'none' : 'apps', 'apps' => $apps];
}

/** The one-letter mark shown on a tile — the product's initial, never a fetched remote image. */
function suite_app_initial(string $name): string
{
    $trimmed = trim($name);
    return $trimmed === '' ? '?' : mb_strtoupper(mb_substr($trimmed, 0, 1));
}
