<?php
/**
 * inTusell Connector — SIGNED, READ-ONLY CATALOG front controller (v1.10.0).
 *
 * WHY THIS CONTROLLER EXISTS
 * --------------------------
 * A merchant ticks "Cash on delivery carrier" on a product's Shipping tab and
 * expects the assistant to answer "can I pay at the door?" from that tick.
 * PrestaShop stores the tick in `product_carrier` (id_product,
 * id_carrier_reference, id_shop) — and the webservice never exposes it:
 * `Product::$webserviceParameters['associations']` has no carriers, the only
 * reader is `Product::getCarriers()`. The module already lives on the server,
 * so it is the one place that can read the table.
 *
 * WHAT IT DOES
 * ------------
 * Given one signed, short-lived parameter (`t`) it answers with a FIXED list
 * of fields and nothing else:
 *
 *   {"ok":true,"module_version":…,"id_shop":…,
 *    "cod_module":{"installed":…,"active":…},
 *    "cod_carrier_refs":[…],
 *    "product_carriers":{"<id_product>":[<id_carrier_reference>,…]},
 *    "truncated":true|false}
 *
 * No customer, no order, no address, no price: product ids and carrier
 * reference ids only. Carrier NAMES are read by inTusell from the webservice
 * (`carriers` is already a required read permission).
 *
 * THE MODULE DOES NOT JUDGE. Whether a carrier is a cash-on-delivery carrier
 * is decided on the inTusell side in one place. `cod_module` and `cod_carrier_refs` are diagnostics only.
 *
 * READ-ONLY BY CONSTRUCTION: every statement below is a SELECT through
 * `Db::executeS`. A guard test on the inTusell side fails the build if any write
 * statement or write helper appears in this file.
 *
 * SECURITY PROPERTIES (same as `health.php`)
 * -------------------
 * · NOTHING is answered without a valid signature. The key is derived from
 *   the store's own webservice key under its own label
 *   (Intusellconnector::CATALOG_LABEL): a health token, a ready-cart link or
 *   an order-status signature can never be replayed here, and vice versa.
 * · The payload must say `"p":"catalog"` and carry an `exp` no further than
 *   Intusellconnector::CATALOG_MAX_LIFETIME seconds ahead.
 * · Every refusal is the SAME `403 {"ok":false}`. The reason is not written.
 * · At most MAX_ROWS association rows are returned; beyond that the answer
 *   says `truncated: true` and carries no rows, and inTusell treats the whole
 *   store as "unknown" rather than guess from a partial list.
 *
 * MAINTENANCE MODE: not bypassed (same as `health.php`).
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

class IntusellconnectorCatalogModuleFrontController extends ModuleFrontController
{
    /** The token travels in the URL — never over plain HTTP when SSL is on. */
    public $ssl = true;
    /** The signed token is the credential; PrestaShop must not ask for a login. */
    public $auth = false;

    /** A catalog token is a few dozen bytes; anything longer is not ours. */
    const MAX_TOKEN_LENGTH = 1024;

    /** Ceiling on returned product↔carrier rows. One more is read to detect overflow. */
    const MAX_ROWS = 50000;

    /** Diagnostic ceiling on cash-on-delivery module carrier restrictions. */
    const MAX_COD_REFS = 1000;

    /** Core cash-on-delivery module name (diagnostics only). */
    const COD_MODULE = 'ps_cashondelivery';

    /**
     * Everything happens HERE and the request ends HERE, like the health
     * probe: `postProcess()` runs before the theme emits a byte.
     */
    public function postProcess()
    {
        if (!$this->readToken(Tools::getValue('t'))) {
            $this->respond(403, array('ok' => false));
        }

        $idShop = (int) $this->context->shop->id;
        $rows = $this->readProductCarriers($idShop);
        if ($rows === false) {
            // A failed read is not an answer. Same refusal as a bad token: the
            // caller falls back to "unknown", the reason stays on this side.
            $this->respond(403, array('ok' => false));
        }

        $truncated = count($rows) > self::MAX_ROWS;
        $map = array();
        if (!$truncated) {
            foreach ($rows as $row) {
                $idProduct = (int) $row['id_product'];
                $reference = (int) $row['id_carrier_reference'];
                if ($idProduct <= 0 || $reference <= 0) {
                    continue;
                }
                if (!isset($map[$idProduct])) {
                    $map[$idProduct] = array();
                }
                $map[$idProduct][] = $reference;
            }
        }

        $this->respond(200, array(
            'ok' => true,
            'module_version' => $this->module->version,
            'id_shop' => $idShop,
            'cod_module' => $this->codModuleState(),
            'cod_carrier_refs' => $this->readCodCarrierRefs($idShop),
            // `(object)` keeps an empty map a JSON object (`{}`), not `[]`.
            'product_carriers' => (object) $map,
            'truncated' => $truncated,
        ));
    }

    /**
     * Never reached — `postProcess()` always exits. Kept as a closed door, as
     * in `health.php`.
     */
    public function initContent()
    {
        $this->respond(403, array('ok' => false));
    }

    /* ── Reads (SELECT only) ─────────────────────────────────────────── */

    /**
     * `product_carrier` rows of THIS shop, MAX_ROWS + 1 at most.
     *
     * @param int $idShop
     *
     * @return array|false
     */
    private function readProductCarriers($idShop)
    {
        $rows = Db::getInstance()->executeS(
            'SELECT `id_product`, `id_carrier_reference`'
            . ' FROM `' . _DB_PREFIX_ . 'product_carrier`'
            . ' WHERE `id_shop` = ' . (int) $idShop
            . ' ORDER BY `id_product`, `id_carrier_reference`'
            . ' LIMIT ' . (int) (self::MAX_ROWS + 1)
        );

        return is_array($rows) ? $rows : false;
    }

    /**
     * Carrier references the cash-on-delivery module is restricted to in this
     * shop (`module_carrier`). Diagnostics only — an empty list means "no
     * restriction rows", which PrestaShop reads as "every carrier".
     *
     * @param int $idShop
     *
     * @return int[]
     */
    private function readCodCarrierRefs($idShop)
    {
        $rows = Db::getInstance()->executeS(
            'SELECT mc.`id_reference`'
            . ' FROM `' . _DB_PREFIX_ . 'module_carrier` mc'
            . ' INNER JOIN `' . _DB_PREFIX_ . 'module` m ON m.`id_module` = mc.`id_module`'
            . " WHERE m.`name` = '" . pSQL(self::COD_MODULE) . "'"
            . ' AND mc.`id_shop` = ' . (int) $idShop
            . ' ORDER BY mc.`id_reference`'
            . ' LIMIT ' . (int) self::MAX_COD_REFS
        );

        $out = array();
        if (is_array($rows)) {
            foreach ($rows as $row) {
                $reference = (int) $row['id_reference'];
                if ($reference > 0) {
                    $out[] = $reference;
                }
            }
        }

        return $out;
    }

    /**
     * Is the core cash-on-delivery module installed / enabled? Diagnostics only.
     *
     * @return array
     */
    private function codModuleState()
    {
        $installed = (bool) Module::isInstalled(self::COD_MODULE);

        return array(
            'installed' => $installed,
            'active' => $installed && (bool) Module::isEnabled(self::COD_MODULE),
        );
    }

    /* ── Token ───────────────────────────────────────────────────────── */

    /**
     * Verify `<base64url(payload)>.<base64url(hmac)>` — the SAME format as
     * `controllers/front/health.php › readToken`, under the catalog key.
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

        $signingKey = $this->module->getCatalogSigningKey();
        if ($signingKey === null) {
            return false;
        }

        $given = self::base64UrlDecode($parts[1]);
        if ($given === false) {
            return false;
        }
        // `hash_equals` — a plain `===` on a MAC leaks its prefix through timing.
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
        // Purpose check on top of the label: a token is for THIS endpoint only.
        if (!isset($payload['p']) || $payload['p'] !== 'catalog') {
            return false;
        }

        // EXPIRY IS MANDATORY: no `exp` reads as 0, which is in the past.
        $exp = isset($payload['exp']) ? (int) $payload['exp'] : 0;
        $now = time();
        if ($exp < $now || $exp > $now + Intusellconnector::CATALOG_MAX_LIFETIME) {
            return false;
        }

        return true;
    }

    /**
     * Same decoder as the ready-cart and health controllers.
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
