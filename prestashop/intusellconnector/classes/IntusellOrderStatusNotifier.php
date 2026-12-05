<?php
/**
 * inTusell Connector — order-status notifier (v1.8.0).
 *
 * WHY THIS FILE EXISTS
 * --------------------
 * Without it, inTusell would only learn that an order had moved ("payment
 * accepted", "shipped", "delivered", "cancelled") when the next catalogue
 * sync ran — up to SIX HOURS later, and a shopper asking about their parcel
 * in the meantime would get a stale answer.
 *
 * So the STORE tells us, the instant PrestaShop writes the new state. The
 * six-hour sync stays exactly as it is: it is the safety net for the events
 * this call loses (shop offline, our endpoint down, a firewall in between).
 * This notifier is an accelerator, never the only path.
 *
 * FIRE AND FORGET, ON PURPOSE
 * ---------------------------
 * This code runs INSIDE the merchant's order flow — the same request that is
 * writing an order history row, sending the shop's own e-mail and updating
 * stock. Three rules follow from that, and every one of them is a rule about
 * NOT hurting the shop:
 *
 *   1. It never throws. `notify()` wraps everything in `catch (Throwable)`;
 *      a fatal here would abort the merchant's status change.
 *   2. It waits at most 3 seconds (2 to connect). A merchant flipping ten
 *      orders to "shipped" must not sit through ten slow round trips.
 *   3. It does not care about the answer. A 404 or a 500 from our side is
 *      recorded and forgotten; the sync will pick the change up anyway.
 *
 * WHAT IS NEVER LOGGED
 * --------------------
 * The webservice key, the derived signing key and the signature header.
 * PrestaShop's log table is readable by every employee with the right tab
 * and is routinely pasted into support tickets.
 *
 * COMPATIBILITY: PHP 7.2.5 – 8.1 (PrestaShop 1.7.6 – 8.x), same as the rest
 * of the module. No PHP 8.0+ syntax.
 *
 * @author    inTusell
 * @copyright 2026 inTusell
 * @license   https://opensource.org/licenses/AFL-3.0 Academic Free License version 3.0 (AFL-3.0)
 */

if (!defined('_PS_VERSION_')) {
    exit;
}

class IntusellOrderStatusNotifier
{
    /** inTusell route that receives the call (see the wire contract). */
    const PATH = '/api/webhooks/prestashop/order-status';

    /**
     * Wire budget, in seconds.
     *
     * DELIBERATELY TINY. The handoff on the configuration screen may take 20
     * seconds because a human pressed a button and is watching. Here nobody
     * is watching and the shop's own work is blocked meanwhile, so the whole
     * exchange gets 3 seconds or it is abandoned. The six-hour sync is the
     * fallback, which is exactly why abandoning is safe.
     */
    const TIMEOUT = 3;
    const CONNECT_TIMEOUT = 2;

    /** Last attempt, so the configuration screen can show it. No secrets. */
    const CONFIG_LAST_AT = 'INTUSELL_ORDER_STATUS_LAST_AT';
    const CONFIG_LAST_CODE = 'INTUSELL_ORDER_STATUS_LAST_CODE';

    /** Payload format version — the receiver refuses anything it cannot read. */
    const PAYLOAD_VERSION = 1;

    /**
     * Keys already sent in THIS request: "<id_order>:<new_state_id>".
     *
     * `Hook::exec` can be reached twice inside one request (a module that
     * changes the state again in its own hook handler, a BO bulk action that
     * re-saves the order). Two identical notifications would make inTusell
     * write the customer twice about one event — the only thing the shopper
     * would notice is that we look broken.
     *
     * @var array<string, bool>
     */
    private static $sent = array();

    /**
     * Entry point called from `Intusellconnector::hookActionOrderStatusPostUpdate`.
     *
     * NEVER THROWS. The return value is for tests and logs only; the hook
     * ignores it.
     *
     * @param Intusellconnector $module
     * @param array             $params `newOrderStatus`, `oldOrderStatus`, `id_order`
     *
     * @return bool was a request actually put on the wire?
     */
    public static function notify($module, array $params)
    {
        try {
            return self::send($module, $params);
        } catch (Throwable $e) {
            // The shop's order flow outranks our notification, always.
            self::logFailure('inTusell: order status notification failed (' . $e->getMessage() . ')');

            return false;
        }
    }

    /**
     * @param Intusellconnector $module
     *
     * @return bool
     */
    private static function send($module, array $params)
    {
        $idOrder = isset($params['id_order']) ? (int) $params['id_order'] : 0;
        if ($idOrder <= 0) {
            return false;
        }

        $newState = isset($params['newOrderStatus']) ? $params['newOrderStatus'] : null;
        if (!($newState instanceof OrderState) || !Validate::isLoadedObject($newState)) {
            // No state means nothing to tell. PrestaShop always passes one;
            // a third-party module calling the hook by hand might not.
            return false;
        }

        $guard = $idOrder . ':' . (int) $newState->id;
        if (isset(self::$sent[$guard])) {
            return false;
        }

        $signingKey = $module->getOrderStatusSigningKey();
        if ($signingKey === null) {
            // The store was never connected (or the key was deleted). There
            // is nobody to tell, and no secret to sign with.
            return false;
        }

        if (!function_exists('curl_init')) {
            return false;
        }

        $order = new Order($idOrder);
        if (!Validate::isLoadedObject($order)) {
            return false;
        }

        // Claimed BEFORE the wire call: a request that times out must not be
        // retried inside the same PHP process either.
        self::$sent[$guard] = true;

        $payload = self::buildPayload($module, $order, $newState, $params);
        $body = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (!is_string($body)) {
            return false;
        }

        $timestamp = (string) time();
        // The timestamp is signed TOGETHER with the body (`ts . "." . body`)
        // so a captured call cannot be replayed later with a fresh header:
        // moving the timestamp breaks the signature.
        $signature = hash_hmac('sha256', $timestamp . '.' . $body, $signingKey);

        $curl = curl_init();
        curl_setopt($curl, CURLOPT_URL, $module->getBaseUrl() . self::PATH);
        curl_setopt($curl, CURLOPT_POST, true);
        curl_setopt($curl, CURLOPT_POSTFIELDS, $body);
        curl_setopt($curl, CURLOPT_HTTPHEADER, array(
            'Content-Type: application/json',
            'X-Intusell-Store: ' . $payload['store_url'],
            'X-Intusell-Timestamp: ' . $timestamp,
            'X-Intusell-Signature: v1=' . $signature,
        ));
        curl_setopt($curl, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($curl, CURLOPT_TIMEOUT, self::TIMEOUT);
        curl_setopt($curl, CURLOPT_CONNECTTIMEOUT, self::CONNECT_TIMEOUT);
        // A redirect would drop the POST body on most servers and send our
        // signed call somewhere we never addressed.
        curl_setopt($curl, CURLOPT_FOLLOWLOCATION, false);

        $response = curl_exec($curl);
        $status = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
        $transportError = (string) curl_error($curl);
        curl_close($curl);

        self::rememberAttempt($status);

        if ($response === false || $status === 0) {
            self::logFailure(
                'inTusell: order status notification could not be delivered (order '
                . $idOrder . ', ' . ($transportError !== '' ? $transportError : 'no response') . ')'
            );

            return true;
        }

        if ($status < 200 || $status >= 300) {
            self::logFailure(
                'inTusell: order status notification refused (order ' . $idOrder
                . ', HTTP ' . $status . ')'
            );
        }

        return true;
    }

    /**
     * The wire payload. Every field is read from the shop, never guessed.
     *
     * @param Intusellconnector $module
     * @param Order             $order
     * @param OrderState        $newState
     *
     * @return array
     */
    private static function buildPayload($module, $order, $newState, array $params)
    {
        $carrier = self::resolveCarrierName($order);
        $address = self::resolveDeliveryAddress($order);
        $customer = new Customer((int) $order->id_customer);

        return array(
            'v' => self::PAYLOAD_VERSION,
            'event' => 'order_status',
            'store_url' => $module->getStoreUrl(),
            'id_order' => (int) $order->id,
            'reference' => (string) $order->reference,
            'old_state_id' => self::resolveOldStateId($order, $params),
            'new_state_id' => (int) $newState->id,
            'new_state_name' => self::stateName($newState, $order),
            // The four flags PrestaShop itself reasons with. inTusell phrases
            // the customer message from THESE, not from the state name: a
            // merchant who renamed "Kargolandı" to "Yola çıktı" must not
            // silently lose the shipping notice.
            'paid' => (bool) $newState->paid,
            'shipped' => (bool) $newState->shipped,
            'delivery' => (bool) $newState->delivery,
            'logable' => (bool) $newState->logable,
            'tracking_number' => self::resolveTrackingNumber($order),
            'carrier' => $carrier,
            'total_paid' => round((float) $order->total_paid, 2),
            'currency' => (string) Currency::getIsoCodeById((int) $order->id_currency),
            'customer' => array(
                'id' => (int) $order->id_customer,
                'firstname' => Validate::isLoadedObject($customer) ? (string) $customer->firstname : '',
                'lastname' => Validate::isLoadedObject($customer) ? (string) $customer->lastname : '',
                'email' => Validate::isLoadedObject($customer) ? self::orNull($customer->email) : null,
                // The phone lives on the DELIVERY ADDRESS, not on the
                // customer record — PrestaShop has no customer phone column.
                // This is the field the WhatsApp message is actually sent to.
                'phone' => $address === null ? null : self::orNull($address->phone),
                'phone_mobile' => $address === null ? null : self::orNull($address->phone_mobile),
            ),
            'occurred_at' => date('c'),
        );
    }

    /**
     * The state the order is LEAVING.
     *
     * `oldOrderStatus` is the honest source, but PrestaShop passes an
     * OrderState that is NOT loaded when the order has no history yet (a
     * brand-new order going straight to "awaiting payment"). In that case
     * `$order->current_state` is still the old value at hook time — the core
     * writes the new one only after the hook returns — so it is a correct
     * second source. `0` means "there was no previous state".
     *
     * @param Order $order
     *
     * @return int
     */
    private static function resolveOldStateId($order, array $params)
    {
        if (isset($params['oldOrderStatus'])) {
            $old = $params['oldOrderStatus'];
            if ($old instanceof OrderState && Validate::isLoadedObject($old)) {
                return (int) $old->id;
            }
            if (is_numeric($old)) {
                return (int) $old;
            }
        }

        return (int) $order->current_state;
    }

    /**
     * @param OrderState $state
     * @param Order      $order
     *
     * @return string
     */
    private static function stateName($state, $order)
    {
        $name = $state->name;
        if (is_array($name)) {
            // `new OrderState($id)` without a language id yields the whole
            // translation map. The core passes a language-resolved object,
            // but a caller that built its own must not produce "Array".
            $langId = (int) $order->id_lang;
            if (isset($name[$langId])) {
                $name = $name[$langId];
            } else {
                $name = count($name) > 0 ? reset($name) : '';
            }
        }

        return (string) $name;
    }

    /**
     * The tracking number the merchant typed, or null.
     *
     * `order_carrier.tracking_number` is where the back office writes it, so
     * it is checked FIRST.
     *
     * `orders.shipping_number` is the FALLBACK and it is read through
     * `isset()` for a reason: it was a real column on `orders` up to
     * PrestaShop 1.7.x, and in PrestaShop 8 it survives only as a WEBSERVICE
     * alias backed by `getWsShippingNumber()` — the object has no such
     * property any more. Reading it blindly raises
     * "Undefined property: Order::$shipping_number" on PrestaShop 8.2.8,
     * which would write a PHP warning into the merchant's log on every
     * single shipped order. `isset()` on a missing
     * dynamic property is false and silent, so one line covers both eras.
     *
     * @param Order $order
     *
     * @return string|null
     */
    private static function resolveTrackingNumber($order)
    {
        $idOrderCarrier = (int) Db::getInstance()->getValue(
            'SELECT `id_order_carrier` FROM `' . _DB_PREFIX_ . 'order_carrier`
             WHERE `id_order` = ' . (int) $order->id
        );

        if ($idOrderCarrier > 0) {
            $orderCarrier = new OrderCarrier($idOrderCarrier);
            if (Validate::isLoadedObject($orderCarrier)) {
                $tracking = self::orNull($orderCarrier->tracking_number);
                if ($tracking !== null) {
                    return $tracking;
                }
            }
        }

        if (isset($order->shipping_number)) {
            return self::orNull($order->shipping_number);
        }

        return null;
    }

    /**
     * @param Order $order
     *
     * @return string|null
     */
    private static function resolveCarrierName($order)
    {
        $idCarrier = (int) $order->id_carrier;
        if ($idCarrier <= 0) {
            return null;
        }

        $carrier = new Carrier($idCarrier);
        if (!Validate::isLoadedObject($carrier)) {
            return null;
        }

        return self::orNull($carrier->name);
    }

    /**
     * @param Order $order
     *
     * @return Address|null
     */
    private static function resolveDeliveryAddress($order)
    {
        $idAddress = (int) $order->id_address_delivery;
        if ($idAddress <= 0) {
            return null;
        }

        $address = new Address($idAddress);

        return Validate::isLoadedObject($address) ? $address : null;
    }

    /** Empty strings are not data; they become `null` on the wire. */
    private static function orNull($value)
    {
        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }

    /**
     * Remember WHEN we last called and WHAT came back, for the configuration
     * screen. Neither value is a secret; both are what a merchant needs to
     * answer "is this thing on?".
     *
     * @param int $status
     */
    private static function rememberAttempt($status)
    {
        try {
            Configuration::updateValue(self::CONFIG_LAST_AT, date('Y-m-d H:i:s'));
            Configuration::updateValue(self::CONFIG_LAST_CODE, (int) $status);
        } catch (Throwable $e) {
            // A configuration write that fails must not take the order with it.
        }
    }

    /**
     * @param string $message NEVER contains the key, the derived key or the
     *                        signature — PrestaShop's log is read by every
     *                        employee with the right tab.
     */
    private static function logFailure($message)
    {
        if (class_exists('PrestaShopLogger')) {
            PrestaShopLogger::addLog($message, 2);
        }
    }
}
