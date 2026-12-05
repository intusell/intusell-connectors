<?php
/**
 * inTusell Connector — SIGNED HEALTH front controller (v1.9.0).
 *
 * WHY THIS CONTROLLER EXISTS
 * --------------------------
 * PHP2Shell (CVE-2026-109618 / CVE-2026-109619, 2026-10-21) is a remote code
 * execution in PHP itself, fixed only in 8.2.35 / 8.3.36 / 8.4.27 / 8.5.12;
 * 8.1 and older will never be patched upstream. inTusell has to tell a
 * merchant "your server is exposed" — and it cannot, because neither the
 * webservice nor any page of the shop says which PHP is running. The module
 * already lives on that server, so it is the one place that can answer.
 *
 * WHAT IT DOES
 * ------------
 * Given one signed, short-lived parameter (`t`) it answers with FIVE fields
 * and nothing else:
 *
 *   {"ok":true,"php_version":…,"ps_version":…,"module_version":…,
 *    "session_upload_progress":true|false}
 *
 * `session_upload_progress` is there for CVE-2026-115560, which has no patch
 * yet and whose mitigation is `session.upload_progress.enabled = 0`.
 *
 * THE MODULE DOES NOT JUDGE. Deciding whether a version is vulnerable is done
 * on the inTusell side, in one place. A second copy of that rule here would
 * freeze on whatever day this file was installed while the advisories keep
 * moving — and nobody re-installs a module to pick up a new patch level.
 *
 * SECURITY PROPERTIES
 * -------------------
 * · NOTHING is answered without a valid signature. The key is derived from
 *   the store's own webservice key under its own label
 *   (Intusellconnector::HEALTH_LABEL), so a ready-cart link or an order-status
 *   signature can never be replayed here, and vice versa.
 * · The payload must say `"p":"health"` and carry an `exp` no further than
 *   Intusellconnector::HEALTH_MAX_LIFETIME seconds ahead: a leaked URL is
 *   dead within minutes, and a token minted "forever" is refused outright.
 * · Every refusal is the SAME `403 {"ok":false}`. The reason is not written:
 *   "bad signature" vs "expired" vs "no key yet" would tell a stranger which
 *   part of a guess was right.
 * · The answer is a FIXED list. No paths, no extension list, no ini dump —
 *   a version string is already sensitive enough on an exposed server.
 *
 * MAINTENANCE MODE: behaves exactly like the ready-cart controller — it does
 * NOT bypass it. PrestaShop's `FrontController::init()` shows its 503 page
 * before `postProcess()` runs, so a shop in maintenance answers 503 and
 * inTusell records "unknown". Bypassing would mean overriding core
 * behaviour for a whole class of requests to save one reading.
 *
 * COMPATIBILITY: PHP 7.2.5 – 8.x (PrestaShop 1.7.6 – 8.x). No PHP 8.0+ syntax.
 *
 * @author    inTusell
 * @copyright 2026 inTusell
 * @license   https://opensource.org/licenses/AFL-3.0 Academic Free License version 3.0 (AFL-3.0)
 */

if (!defined('_PS_VERSION_')) {
    exit;
}

class IntusellconnectorHealthModuleFrontController extends ModuleFrontController
{
    /** The token travels in the URL — never over plain HTTP when SSL is on. */
    public $ssl = true;
    /** The signed token is the credential; PrestaShop must not ask for a login. */
    public $auth = false;

    /** A health token is a few dozen bytes; anything longer is not ours. */
    const MAX_TOKEN_LENGTH = 1024;

    /**
     * Everything happens HERE and the request ends HERE, like the ready-cart
     * probe: `postProcess()` runs before the theme emits a byte, so the JSON
     * is not polluted and no template is ever rendered.
     */
    public function postProcess()
    {
        if (!$this->readToken(Tools::getValue('t'))) {
            $this->respond(403, array('ok' => false));
        }

        $this->respond(200, array(
            'ok' => true,
            'php_version' => PHP_VERSION,
            'ps_version' => _PS_VERSION_,
            'module_version' => $this->module->version,
            // `ini_get` returns "1"/"0"/"On"/"" — or false when the session
            // extension is absent. The truth value is what inTusell needs.
            'session_upload_progress' => (bool) filter_var(
                ini_get('session.upload_progress.enabled'),
                FILTER_VALIDATE_BOOLEAN
            ),
        ));
    }

    /**
     * Never reached — `postProcess()` always exits. Kept as a closed door in
     * case a future PrestaShop skips `postProcess()` (e.g. `checkAccess()`
     * returning false): the default would render the theme.
     */
    public function initContent()
    {
        $this->respond(403, array('ok' => false));
    }

    /* ── Token ───────────────────────────────────────────────────────── */

    /**
     * Verify `<base64url(payload)>.<base64url(hmac)>` — the SAME format as
     * `controllers/front/checkout.php › readToken`, under the health key.
     *
     * VERIFY BEFORE PARSE: the signature is checked against the raw encoded
     * body, so JSON nobody signed never reaches `json_decode`.
     *
     * @param mixed $raw
     *
     * @return bool
     */
    private function readToken($raw)
    {
        if (!is_string($raw) || $raw === '' || Tools::strlen($raw) > self::MAX_TOKEN_LENGTH) {
            return false;
        }

        $parts = explode('.', $raw);
        if (count($parts) !== 2 || $parts[0] === '' || $parts[1] === '') {
            return false;
        }

        $signingKey = $this->module->getHealthSigningKey();
        if ($signingKey === null) {
            return false;
        }

        $given = self::base64UrlDecode($parts[1]);
        if ($given === false) {
            return false;
        }
        // `hash_equals` — a plain `===` on a MAC leaks its prefix through
        // timing and turns an unforgeable signature into a guessable one.
        if (!hash_equals(hash_hmac('sha256', $parts[0], $signingKey, true), $given)) {
            return false;
        }

        $json = self::base64UrlDecode($parts[0]);
        if ($json === false) {
            return false;
        }

        $payload = json_decode($json, true);
        if (!is_array($payload)) {
            return false;
        }
        // Purpose check on top of the label: a token is for THIS endpoint
        // only, even if a future channel ever shared the health key.
        if (!isset($payload['p']) || $payload['p'] !== 'health') {
            return false;
        }

        // EXPIRY IS MANDATORY: no `exp` reads as 0, which is in the past.
        // Both ends of the window are checked — see
        // Intusellconnector::HEALTH_MAX_LIFETIME for the clock-skew margin.
        $exp = isset($payload['exp']) ? (int) $payload['exp'] : 0;
        $now = time();
        if ($exp < $now || $exp > $now + Intusellconnector::HEALTH_MAX_LIFETIME) {
            return false;
        }

        return true;
    }

    /**
     * Same decoder as the ready-cart controller (kept private there; a copy
     * here keeps that controller untouched).
     *
     * @param string $value
     *
     * @return string|false
     */
    private static function base64UrlDecode($value)
    {
        $normalized = strtr($value, '-_', '+/');
        $padding = Tools::strlen($normalized) % 4;
        if ($padding > 0) {
            $normalized .= str_repeat('=', 4 - $padding);
        }

        return base64_decode($normalized, true);
    }

    /* ── Answer ──────────────────────────────────────────────────────── */

    /**
     * @param int   $status 200 or 403
     * @param array $data
     */
    private function respond($status, array $data)
    {
        http_response_code((int) $status);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        header('X-Robots-Tag: noindex');
        echo json_encode($data);
        exit;
    }
}
