<?php
/**
 * Whether the sign-in page should say that 8 West ID could not sign the visitor in.
 *
 * Pure: it reads only what the caller already has, so the claims verifier never runs a second time and
 * nothing is logged here. The caller passes the result of the one suite_sso_attempt() it already made.
 * The page then shows one fixed sentence; the refusal reason stays in the audit log only.
 *
 * True only when all of these hold: the visitor is not signed in, suite SSO is switched on, the request
 * carried a non-empty 8 West ID cookie, and that attempt was not admitted.
 *
 * @param bool  $signedIn  current_user() found an existing Milepost session
 * @param mixed $ssoConfig cfg('suite_sso', [])
 * @param array $cookies   $_COOKIE
 * @param bool  $admitted  what suite_sso_attempt() returned for this request
 */
function mp_signin_sso_refused(bool $signedIn, mixed $ssoConfig, array $cookies, bool $admitted): bool
{
    if ($signedIn || $admitted) return false;
    if (!is_array($ssoConfig) || empty($ssoConfig['enabled'])) return false;
    // The same cookie the SSO reader uses: cfg('suite_sso')['cookie_name'] ?? 'ewid_token'.
    $token = $cookies[(string)($ssoConfig['cookie_name'] ?? 'ewid_token')] ?? '';
    return is_string($token) && $token !== '';
}
