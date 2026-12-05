<?php
/**
 * inTusell Connector — SERVER-SIDE ORDER front controller (v1.4.0;
 * bank-transfer discount added in v1.5.0).
 *
 * WHY THIS CONTROLLER EXISTS
 * --------------------------
 * Until v1.4.0 an AI-closed order was written through the PrestaShop
 * webservice (`POST /api/orders`). That path is not ours to shape, and two of
 * its consequences were observed on PrestaShop 8.2.8:
 *
 *  1. `Order::addWs()` HARDCODES the starting state to
 *     `Configuration::get('PS_OS_WS_PAYMENT')`,
 *     and that state is `logable`.
 *  2. `PaymentModule::validateOrder()` sees that the amount paid (0 — inTusell
 *     never touches the merchant's money) does not match the cart total and
 *     rewrites `$id_order_state` to `PS_OS_ERROR` — but it does NOT reload `$order_status`. The later
 *     `if ($order_status->logable)` still sees the OLD state and
 *     calls `addOrderPayment($amount_paid = 0)`.
 *  3. So every AI order grew a FAKE 0 TL payment row. The back office draws
 *     its red "paid X instead of 0" warning whenever `count($payments) > 0`
 *    , so
 *     the merchant saw that warning on EVERY order inTusell wrote. A normal
 *     bank-transfer order has no payment row at all and no warning.
 *  4. And because the order was born in `PS_OS_ERROR`, PrestaShop mailed that
 *     state's template TO THE CUSTOMER.
 *
 * Neither is a bug we can fix from the outside: both follow from the
 * webservice entry point. INSIDE the shop we can call `validateOrder`
 * ourselves with the RIGHT starting state, and the whole failure disappears —
 * see `assertStateAllowed()`, which is the entire point of this controller.
 *
 * WHAT IT DOES
 * ------------
 * Server-to-server only. It takes one signed, short-lived token, rebuilds the
 * cart from the numeric ids inside it and hands that cart to
 * `Intusellconnector::validateOrder()` with a NON-LOGABLE target state and an
 * amount paid of zero. It ALWAYS answers JSON and NEVER redirects: nobody is
 * looking at a browser here.
 *
 * SECURITY PROPERTIES (identical to the ready-cart controller)
 * -----------------------------------------------------------
 * · NOTHING happens without a valid signature, and the signature is verified
 *   against the RAW encoded body — a hostile JSON document never reaches
 *   `json_decode` unless inTusell actually signed it.
 * · Every token carries a MANDATORY `exp`, bounded above by
 *   `Intusellconnector::CHECKOUT_MAX_LIFETIME`.
 * · NO PERSONAL DATA TRAVELS IN THE TOKEN: numeric ids and a payment label,
 *   nothing else. Name, phone and address are read from the shop's own rows.
 * · An address is used only when it BELONGS to the customer in the same
 *   token.
 * · The target state must exist AND must not be `logable` — the gate that
 *   makes the fake payment row impossible.
 * · The same `n` (nonce) never opens a second order: the first order id is
 *   remembered in `intusell_order_nonce` and replayed back instead.
 * · The merchant can switch the whole thing off from the module's
 *   configuration screen (the same switch as the ready-cart link).
 *
 * THE SHOP'S BANK-TRANSFER DISCOUNT (v1.5.0)
 * ------------------------------------------------
 * A token may carry `r`, the id of the shop's OWN discount cart rule. It is
 * added to the cart before `validateOrder`, so PrestaShop — not inTusell —
 * computes the reduction and an AI order costs exactly what the same basket
 * costs on the website. Every gate around it fails OPEN: a missing, disabled,
 * expired or refused rule simply means a full-price order, never a lost one.
 * See `applyCartRule()`.
 *
 * NO SESSION IS OPENED HERE. The ready-cart controller signs the customer in
 * on purpose (that is what makes their saved address appear in the browser);
 * this one only fills `$this->context->customer` in memory, because
 * `Cart::updateQty()` refuses to keep a delivery address when the context has
 * no customer object (classes/Cart.php:1497).
 *
 * COMPATIBILITY: PHP 7.2.5 – 8.1 (PrestaShop 1.7.6 – 8.x). No PHP 8.0+ syntax.
 *
 * @author    inTusell
 * @copyright 2026 inTusell
 * @license   https://opensource.org/licenses/AFL-3.0 Academic Free License version 3.0 (AFL-3.0)
 */

if (!defined('_PS_VERSION_')) {
    exit;
}

class IntusellconnectorOrderModuleFrontController extends ModuleFrontController
{
    /** Signed credentials travel here — never over plain HTTP. */
    public $ssl = true;
    /** The token itself is the credential; PrestaShop must not ask for a login. */
    public $auth = false;

    /** Longest item list one token may carry. */
    const MAX_ITEMS = 50;
    /** Largest quantity one line may claim. */
    const MAX_QTY = 100;

    /**
     * Everything happens HERE and not in `initContent()`: `postProcess()` runs
     * before the theme emits a single byte, so the JSON answer is never
     * polluted by theme output.
     */
    public function postProcess()
    {
        $payload = $this->readToken(Tools::getValue('t'));
        if ($payload === null) {
            $this->fail('invalid_token', 400);
        }

        $op = isset($payload['op']) ? $payload['op'] : '';
        if ($op !== 'create_order') {
            $this->fail('unsupported_op', 400);
        }

        // Same switch as the ready-cart link: one place for the merchant to
        // say "do not act inside my shop".
        if (!Intusellconnector::isPrefilledCheckoutEnabled()) {
            $this->fail('disabled', 403);
        }

        $this->createOrder($payload);
    }

    /**
     * Unreachable: `postProcess()` always ends the request. Kept as a
     * belt-and-braces guard so that a future change cannot leak a theme page
     * into a server-to-server answer.
     */
    public function initContent()
    {
        $this->fail('unexpected', 500);
    }

    /* ── Token ───────────────────────────────────────────────────────── */

    /**
     * Verify `<base64url(payload)>.<base64url(hmac)>` and return the payload.
     *
     * VERIFY BEFORE PARSE — the same order as the ready-cart controller.
     *
     * @param mixed $raw
     *
     * @return array|null
     */
    private function readToken($raw)
    {
        if (!is_string($raw) || $raw === '' || Tools::strlen($raw) > 8192) {
            return null;
        }

        $parts = explode('.', $raw);
        if (count($parts) !== 2 || $parts[0] === '' || $parts[1] === '') {
            return null;
        }

        $signingKey = $this->module->getCheckoutSigningKey();
        if ($signingKey === null) {
            return null;
        }

        $given = self::base64UrlDecode($parts[1]);
        if ($given === false) {
            return null;
        }
        // `hash_equals` — a plain `===` on a MAC leaks its prefix through
        // timing and turns an unforgeable signature into a guessable one.
        if (!hash_equals(hash_hmac('sha256', $parts[0], $signingKey, true), $given)) {
            return null;
        }

        $json = self::base64UrlDecode($parts[0]);
        if ($json === false) {
            return null;
        }

        $payload = json_decode($json, true);
        if (!is_array($payload)) {
            return null;
        }
        if (!isset($payload['v']) || (int) $payload['v'] !== 1) {
            return null;
        }

        // EXPIRY IS MANDATORY: a payload without `exp` is not "forever", it is
        // invalid. Both ends of the window are checked — see
        // Intusellconnector::CHECKOUT_MAX_LIFETIME for the clock-skew margin.
        $exp = isset($payload['exp']) ? (int) $payload['exp'] : 0;
        $now = time();
        if ($exp <= $now || $exp > $now + Intusellconnector::CHECKOUT_MAX_LIFETIME) {
            return null;
        }

        return $payload;
    }

    /**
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

    /* ── Order ───────────────────────────────────────────────────────── */

    /**
     * The whole job, in the order the gates must run.
     *
     * THE SAME NONCE NEVER OPENS A SECOND ORDER, and the ledger row is
     * RESERVED BEFORE the order is created — never after. See
     * `reserveNonce()` for the window that closes.
     *
     * @param array $payload
     */
    private function createOrder(array $payload)
    {
        $nonce = $this->readNonce($payload);
        if ($nonce === null) {
            $this->fail('invalid_nonce', 400);
        }

        Intusellconnector::ensureOrderNonceTable();
        $ledger = $this->findOrderForNonce($nonce);

        // Finished attempt: the order is known, say it again and stop.
        if ($ledger !== null && $ledger['id_order'] > 0) {
            $this->replay($ledger['id_order']);
        }

        /**
         * RESERVED BUT UNFINISHED attempt. The previous call reserved the row
         * and then died somewhere between here and the answer. Two cases, and
         * NEITHER of them may create a second order:
         *   · the order was actually created → find it through the reserved
         *     cart, finish the ledger row and replay it;
         *   · it was not → REUSE the reserved cart instead of building a new
         *     one, so this attempt can still be recognised if it dies too.
         */
        $reservedCartId = $ledger === null ? 0 : $ledger['id_cart'];
        if ($reservedCartId > 0) {
            $orphan = $this->findOrderForCart($reservedCartId);
            if ($orphan > 0) {
                $this->completeNonce($nonce, $orphan);
                $this->replay($orphan);
            }
        }

        $customer = $this->resolveCustomer($payload);
        if ($customer === null) {
            $this->fail('customer_rejected', 409);
        }

        $addressId = $this->resolveAddress($payload, $customer);
        if ($addressId <= 0) {
            $this->fail('address_rejected', 409);
        }

        $stateId = isset($payload['s']) ? (int) $payload['s'] : 0;
        if (!$this->assertStateAllowed($stateId)) {
            $this->fail('state_not_allowed', 409);
        }

        $cart = $reservedCartId > 0 ? $this->loadReservedCart($reservedCartId, $customer) : null;
        if ($cart === null) {
            $cart = $this->buildCart($payload, $customer, $addressId);
        }
        if ($cart === null) {
            $this->fail('cart_failed', 409);
        }

        /**
         * 🔴 BEFORE `validateOrder`, NEVER AFTER. Writing the ledger row
         * afterwards leaves a window in which the order exists and the row
         * does not: a PHP FATAL (memory exhausted, `max_execution_time`)
         * cannot be caught by the `try` below, and inTusell retries exactly
         * that case with the same token. The retry would then build a fresh
         * cart, find nothing, and open a SECOND order.
         *
         * Idempotent: if the row is already there (a reserved attempt) only
         * its cart id is refreshed.
         */
        $this->reserveNonce($nonce, (int) $cart->id);

        /**
         * THE SHOP'S OWN BANK-TRANSFER DISCOUNT (v1.5.0).
         *
         * AFTER the carrier is bound and BEFORE `validateOrder`: a cart rule
         * may be restricted to a carrier, and `validateOrder` is what turns
         * the cart's rules into `order_cart_rule` rows and subtracts them
         * from the total.
         *
         * Failure here NEVER stops the order — see `applyCartRule()`.
         */
        $ruleApplied = $this->applyCartRule($cart, $payload);

        $this->validateAndAnswer($cart, $customer, $stateId, $nonce, $payload, $ruleApplied);
    }

    /**
     * ADD THE SHOP'S OWN DISCOUNT CART RULE TO THE CART (v1.5.0).
     *
     * WHY THE SHOP'S RULE AND NOT A COMPUTED LINE. The discount a shop grants
     * for bank transfer lives in its payment module and is applied IN THE
     * FRONT OFFICE as a `cart_rule`. An order opened by inTusell never passes
     * through the front office, so the rule was never added and the AI
     * shopper paid MORE than the same basket bought from the website
     * (every bank-transfer order placed on the website carried the discount,
     * every order opened by inTusell carried none).
     *
     * Recomputing the percentage ourselves was rejected: the shop's own
     * preview and its saved orders do not even agree on the base (page shows
     * a percentage of the grand total, saved orders carry a percentage of the
     * products total). Handing the shop's own rule to PrestaShop makes the
     * arithmetic the SHOP'S, so the result matches a website order by
     * definition.
     *
     * NOTHING HERE MAY COST AN ORDER. Every gate returns false and the order
     * is then created at full price — exactly today's behaviour.
     *
     * @param Cart  $cart
     * @param array $payload
     *
     * @return bool whether the rule really went onto the cart
     */
    private function applyCartRule($cart, array $payload)
    {
        $id = isset($payload['r']) ? (int) $payload['r'] : 0;
        if ($id <= 0) {
            return false;
        }

        try {
            $cartRule = new CartRule($id, (int) $this->context->language->id);
            if (!Validate::isLoadedObject($cartRule)) {
                return false;
            }
            if (!$cartRule->active) {
                return false;
            }

            // A zero/empty date is "no bound", not "expired": `strtotime`
            // returns false for '0000-00-00 00:00:00' and a naive comparison
            // would then read as "already over".
            $now = time();
            $from = $cartRule->date_from ? strtotime($cartRule->date_from) : 0;
            $to = $cartRule->date_to ? strtotime($cartRule->date_to) : 0;
            if ($from > 0 && $from > $now) {
                return false;
            }
            if ($to > 0 && $to < $now) {
                return false;
            }

            /**
             * PRESTASHOP'S OWN GATE HAS THE LAST WORD.
             *
             * `checkValidity(Context, $alreadyInCart, $display_error)` —
             * verified against the shop's source (PrestaShop 8.2.8,
             * classes/CartRule.php:703). `$display_error = false` is what
             * makes it answer a BOOLEAN; with the default it returns a
             * translated error STRING, which is truthy and would let every
             * invalid rule through.
             *
             * Only three arguments are passed on purpose: 1.7.6 declares four
             * and 8.x five, so anything beyond the third is version-specific.
             *
             * The gate reads THE CART OUT OF THE CONTEXT (`$context->cart`),
             * so it is set here explicitly. Both cart paths already do it, but
             * an implicit dependency on that is what turns a future refactor
             * into a silently discountless order.
             */
            $this->context->cart = $cart;
            if ($cartRule->checkValidity($this->context, false, false) !== true) {
                return false;
            }

            // The return value is swallowed deliberately: `addCartRule`
            // answers false both for "already on this cart" and for a failed
            // insert, and neither is a reason to lose the order.
            return (bool) $cart->addCartRule((int) $cartRule->id);
        } catch (Throwable $e) {
            return false;
        }
    }

    /**
     * Say "this nonce already has an order" and end the request.
     *
     * @param int $orderId
     */
    private function replay($orderId)
    {
        $this->respondJson(array(
            'ok' => true,
            'id_order' => (int) $orderId,
            'reference' => $this->orderReference($orderId),
            'replayed' => true,
        ));
    }

    /**
     * The cart a previous, unfinished attempt reserved — only when it is
     * still usable for THIS token.
     *
     * Reusing it (rather than building a new one) is what keeps the retry
     * idempotent: the ledger row keeps pointing at a cart that either already
     * produced the order or is about to. If anything about the cart no longer
     * fits, `null` is returned and a fresh cart is built — that is safe,
     * because the caller has already proved the reserved cart produced no
     * order.
     *
     * @param int      $cartId
     * @param Customer $customer
     *
     * @return Cart|null
     */
    private function loadReservedCart($cartId, $customer)
    {
        $cart = new Cart((int) $cartId);
        if (!Validate::isLoadedObject($cart)) {
            return null;
        }
        if ((int) $cart->id_customer !== (int) $customer->id) {
            return null;
        }
        if ((int) $cart->nbProducts() === 0) {
            return null;
        }

        // `Cart::updateQty()` needs a loaded customer in the context, and
        // `validateOrder` reloads the cart from its id anyway.
        $this->context->customer = $customer;
        $this->context->cart = $cart;

        return $cart;
    }

    /**
     * TARGET STATE MUST NOT BE `logable` — THIS GATE IS THE WHOLE FEATURE.
     *
     * `PaymentModule::validateOrder()` writes a payment row only when the
     * starting state is logable (classes/PaymentModule.php:378). Calling it
     * with a non-logable state therefore makes the fake 0 TL payment row
     * IMPOSSIBLE — and, because the amount check above it is also guarded by
     * `$order_status->logable` (line 330), the order is never rewritten into
     * `PS_OS_ERROR` and its e-mail never reaches the customer.
     *
     * DO NOT RELAX THIS. Without it this controller reproduces, from inside
     * the shop, exactly the defect it exists to remove.
     *
     * @param int $stateId
     *
     * @return bool
     */
    private function assertStateAllowed($stateId)
    {
        if ($stateId <= 0) {
            return false;
        }

        $state = new OrderState($stateId, (int) $this->context->language->id);
        if (!Validate::isLoadedObject($state)) {
            return false;
        }

        return !$state->logable;
    }

    /**
     * Hand the cart to the shop's own order pipeline.
     *
     * AMOUNT PAID IS ZERO, ALWAYS: inTusell closes the sale, the money never
     * passes through it. With a non-logable state that zero is simply
     * never compared against anything and never written anywhere.
     *
     * @param Cart     $cart
     * @param Customer $customer
     * @param int      $stateId
     * @param string   $nonce
     * @param array    $payload
     * @param bool     $ruleApplied whether the discount cart rule went on
     */
    private function validateAndAnswer($cart, $customer, $stateId, $nonce, array $payload, $ruleApplied = false)
    {
        $label = $this->readPaymentLabel($payload);
        $module = $this->module;

        // `validateOrder` `die()`s on an inactive module before doing anything
        // else; a JSON answer is friendlier than a half-rendered error page.
        if (!$module->active) {
            $this->fail('module_inactive', 409);
        }

        $orderId = 0;
        try {
            $module->validateOrder(
                (int) $cart->id,
                (int) $stateId,
                0,
                $label,
                null,
                array(),
                null,
                false,
                $customer->secure_key
            );
            $orderId = (int) $module->currentOrder;
        } catch (Throwable $e) {
            // An exception AFTER the order row exists (a mail template, a
            // third-party hook) must not make inTusell open a second order:
            // the cart is asked whether it already produced one.
            $orderId = 0;
        }

        if ($orderId <= 0) {
            $orderId = $this->findOrderForCart((int) $cart->id);
        }
        if ($orderId <= 0) {
            $this->fail('order_failed', 500);
        }

        // The row already exists (reserved before `validateOrder`); this only
        // fills in which order it turned into.
        $this->completeNonce($nonce, $orderId);

        $this->respondJson(array(
            'ok' => true,
            'id_order' => $orderId,
            'reference' => $this->orderReference($orderId),
            'total_paid' => $this->orderTotalPaid($orderId),
            // DIAGNOSTIC ONLY. inTusell never computes a discount from
            // this; it tells an operator whether the shop's own rule made it
            // onto the cart, which is otherwise invisible from outside.
            'cart_rule_applied' => (bool) $ruleApplied,
        ));
    }

    /* ── Cart ────────────────────────────────────────────────────────── */

    /**
     * A FRESH cart carrying exactly the lines in the token.
     *
     * Fresh — never the customer's existing basket: the order must contain
     * what the AI agreed with the shopper and nothing else. The previous cart
     * is not deleted, it simply stays where it was.
     *
     * @param array    $payload
     * @param Customer $customer
     * @param int      $addressId
     *
     * @return Cart|null
     */
    private function buildCart(array $payload, $customer, $addressId)
    {
        $items = isset($payload['items']) && is_array($payload['items']) ? $payload['items'] : array();
        if (count($items) === 0) {
            return null;
        }

        /**
         * `Cart::updateQty()` drops the delivery address when the CONTEXT has
         * no loaded customer (classes/Cart.php:1497) — the cart rows would
         * then carry `id_address_delivery = 0` and the shipping cost would be
         * computed for nobody. Filling the context in memory is enough; no
         * cookie is written, no session is opened.
         */
        $this->context->customer = $customer;

        $cart = new Cart();
        $cart->id_lang = (int) $this->context->language->id;
        $cart->id_currency = (int) $this->context->currency->id;
        $cart->id_shop = (int) $this->context->shop->id;
        $cart->id_shop_group = (int) $this->context->shop->id_shop_group;
        $cart->recyclable = 0;
        $cart->gift = 0;
        $cart->id_customer = (int) $customer->id;
        // Without the customer's secure key `validateOrder` refuses the cart.
        $cart->secure_key = $customer->secure_key;
        $cart->id_address_delivery = (int) $addressId;
        $cart->id_address_invoice = (int) $addressId;

        if (!$cart->add()) {
            return null;
        }

        $this->context->cart = $cart;

        $added = 0;
        foreach (array_slice($items, 0, self::MAX_ITEMS) as $item) {
            if ($this->addItem($cart, $item)) {
                ++$added;
            }
        }

        // Counting the cart itself instead of `updateQty` return values keeps
        // this version-proof: that method has returned `true`, `false` and
        // several negative codes across PrestaShop releases.
        if ($added === 0 || (int) $cart->nbProducts() === 0) {
            return null;
        }

        $this->applyCarrier($cart, $payload);

        return $cart;
    }

    /**
     * @param Cart  $cart
     * @param mixed $item
     *
     * @return bool
     */
    private function addItem($cart, $item)
    {
        if (!is_array($item)) {
            return false;
        }

        $idProduct = isset($item['p']) ? (int) $item['p'] : 0;
        $idAttribute = isset($item['a']) ? (int) $item['a'] : 0;
        $qty = isset($item['q']) ? (int) $item['q'] : 1;
        if ($idProduct <= 0) {
            return false;
        }
        if ($qty < 1) {
            $qty = 1;
        }
        if ($qty > self::MAX_QTY) {
            $qty = self::MAX_QTY;
        }

        // A disabled or deleted product must not enter the order: the shop
        // would hold a line it can no longer price or ship.
        $product = new Product($idProduct, false, (int) $this->context->language->id);
        if (!Validate::isLoadedObject($product) || !$product->active) {
            return false;
        }

        $cart->updateQty(
            $qty,
            $idProduct,
            $idAttribute > 0 ? $idAttribute : null,
            false,
            'up',
            (int) $cart->id_address_delivery
        );

        return true;
    }

    /**
     * Bind the requested carrier, if the shop actually offers it.
     *
     * THE CARRIER BELONGS ON THE CART, not on the order row: PrestaShop
     * computes the shipping COST from the cart's delivery option. A carrier
     * the shop cannot serve for this address is dropped silently —
     * `validateOrder` then picks the first valid option, which is the
     * behaviour of every ordinary checkout.
     *
     * @param Cart  $cart
     * @param array $payload
     */
    private function applyCarrier($cart, array $payload)
    {
        $carrierId = isset($payload['k']) ? (int) $payload['k'] : 0;
        if ($carrierId <= 0) {
            return;
        }

        try {
            $key = $carrierId . ',';
            $options = $cart->getDeliveryOptionList();
            $addressId = (int) $cart->id_address_delivery;
            if (!isset($options[$addressId]) || !isset($options[$addressId][$key])) {
                return;
            }
            $cart->setDeliveryOption(array($addressId => $key));
            $cart->update();
        } catch (Throwable $e) {
            /* carrier could not be bound — the shop's default is used */
        }
    }

    /* ── Customer and address ────────────────────────────────────────── */

    /**
     * The customer named in the token — the SAME three gates the ready-cart
     * controller applies (loadable, active and not deleted, this shop).
     *
     * @param array $payload
     *
     * @return Customer|null
     */
    private function resolveCustomer(array $payload)
    {
        $id = isset($payload['c']) ? (int) $payload['c'] : 0;
        if ($id <= 0) {
            return null;
        }

        $customer = new Customer($id);
        if (!Validate::isLoadedObject($customer)) {
            return null;
        }
        if (!$customer->active || $customer->deleted) {
            return null;
        }
        // Single-shop install: the customer must belong to THIS shop. With
        // multistore on, customer sharing across a group is legitimate and the
        // check is left to PrestaShop.
        if (!Shop::isFeatureActive()
            && (int) $customer->id_shop > 0
            && (int) $customer->id_shop !== (int) $this->context->shop->id) {
            return null;
        }

        return $customer;
    }

    /**
     * The saved address named in the token — only if it really belongs to that
     * customer. This check is what stops a token from shipping somebody
     * else's parcel to a stranger's doorstep.
     *
     * @param array    $payload
     * @param Customer $customer
     *
     * @return int
     */
    private function resolveAddress(array $payload, $customer)
    {
        $id = isset($payload['d']) ? (int) $payload['d'] : 0;
        if ($id <= 0) {
            return 0;
        }

        $address = new Address($id);
        if (!Validate::isLoadedObject($address) || $address->deleted) {
            return 0;
        }
        if ((int) $address->id_customer !== (int) $customer->id) {
            return 0;
        }

        return (int) $address->id;
    }

    /* ── Idempotency ─────────────────────────────────────────────────── */

    /**
     * @param array $payload
     *
     * @return string|null
     */
    private function readNonce(array $payload)
    {
        $nonce = isset($payload['n']) ? (string) $payload['n'] : '';
        if (!preg_match('/^[A-Za-z0-9_-]{8,64}$/', $nonce)) {
            return null;
        }

        return $nonce;
    }

    /**
     * The ledger row for this nonce, or null when the token is brand new.
     *
     * BOTH COLUMNS MATTER. `id_order` finishes a completed attempt;
     * `id_cart` rescues an UNFINISHED one — see `createOrder()`.
     *
     * @param string $nonce
     *
     * @return array|null array('id_order' => int, 'id_cart' => int)
     */
    private function findOrderForNonce($nonce)
    {
        $row = Db::getInstance()->getRow(
            'SELECT `id_order`, `id_cart` FROM `' . _DB_PREFIX_ . Intusellconnector::NONCE_TABLE . '`'
            . " WHERE `id_nonce` = '" . pSQL($nonce) . "'"
        );
        if (!is_array($row) || !isset($row['id_order'])) {
            return null;
        }

        return array(
            'id_order' => (int) $row['id_order'],
            'id_cart' => isset($row['id_cart']) ? (int) $row['id_cart'] : 0,
        );
    }

    /**
     * CLAIM the nonce BEFORE the order is created.
     *
     * WHY NOT AFTERWARDS. Writing the row after `validateOrder` leaves a real
     * window: the order exists in the shop, the row does not. A PHP FATAL —
     * memory exhausted, `max_execution_time` reached — is NOT catchable by the
     * `try` around `validateOrder`, and a server-side timeout is exactly what
     * inTusell treats as "maybe it worked, ask again with the same token".
     * The retry would find no row, build a FRESH cart (so the
     * cart→order lookup finds nothing either) and open a SECOND order. The
     * webservice path has always been protected here (it asks
     * `orders?filter[id_cart]`), so leaving the window open would make the
     * module path a REGRESSION.
     *
     * Storing the cart id is what makes the reservation useful: the retry can
     * ask "did THAT cart already become an order?" and, if not, carry on with
     * the very same cart.
     *
     * `ON DUPLICATE KEY UPDATE` touches only the cart id — a row that already
     * carries an order id never reaches here (the caller replayed it).
     *
     * @param string $nonce
     * @param int    $cartId
     */
    private function reserveNonce($nonce, $cartId)
    {
        Db::getInstance()->execute(
            'INSERT INTO `' . _DB_PREFIX_ . Intusellconnector::NONCE_TABLE . '`'
            . ' (`id_nonce`, `id_order`, `id_cart`, `date_add`) VALUES'
            . " ('" . pSQL($nonce) . "', 0, " . (int) $cartId . ', NOW())'
            . ' ON DUPLICATE KEY UPDATE `id_cart` = VALUES(`id_cart`)'
        );
    }

    /**
     * Fill in which order the reserved nonce turned into.
     *
     * `AND id_order = 0` keeps a racing second call from renaming an order
     * that is already recorded.
     *
     * @param string $nonce
     * @param int    $orderId
     */
    private function completeNonce($nonce, $orderId)
    {
        Db::getInstance()->execute(
            'UPDATE `' . _DB_PREFIX_ . Intusellconnector::NONCE_TABLE . '`'
            . ' SET `id_order` = ' . (int) $orderId
            . " WHERE `id_nonce` = '" . pSQL($nonce) . "' AND `id_order` = 0"
        );
    }

    /**
     * The order this cart already produced, or 0. Read straight from the
     * table so it behaves identically on every supported PrestaShop release.
     *
     * @param int $cartId
     *
     * @return int
     */
    private function findOrderForCart($cartId)
    {
        return (int) Db::getInstance()->getValue(
            'SELECT `id_order` FROM `' . _DB_PREFIX_ . 'orders` WHERE `id_cart` = ' . (int) $cartId
        );
    }

    /* ── Answer ──────────────────────────────────────────────────────── */

    /**
     * @param int $orderId
     *
     * @return string
     */
    private function orderReference($orderId)
    {
        return (string) Db::getInstance()->getValue(
            'SELECT `reference` FROM `' . _DB_PREFIX_ . 'orders` WHERE `id_order` = ' . (int) $orderId
        );
    }

    /**
     * @param int $orderId
     *
     * @return float
     */
    private function orderTotalPaid($orderId)
    {
        return (float) Db::getInstance()->getValue(
            'SELECT `total_paid` FROM `' . _DB_PREFIX_ . 'orders` WHERE `id_order` = ' . (int) $orderId
        );
    }

    /**
     * The label the merchant reads in the order list ("inTusell -
     * Havale/EFT"). It comes from the token because only inTusell knows which
     * payment the shopper agreed to.
     *
     * @param array $payload
     *
     * @return string
     */
    private function readPaymentLabel(array $payload)
    {
        $label = isset($payload['pay']) ? trim((string) $payload['pay']) : '';
        if ($label === '' || !Validate::isGenericName($label)) {
            return 'inTusell';
        }

        return Tools::substr($label, 0, 255);
    }

    /**
     * @param string $error
     * @param int    $status
     */
    private function fail($error, $status)
    {
        $this->respondJson(array('ok' => false, 'error' => $error), $status);
    }

    /**
     * ALWAYS JSON, NEVER HTML, NEVER A REDIRECT — the caller is a server.
     *
     * @param array $data
     * @param int   $status
     */
    private function respondJson(array $data, $status = 200)
    {
        if (!headers_sent()) {
            header('Content-Type: application/json; charset=utf-8');
            header('Cache-Control: no-store, no-cache, must-revalidate');
            http_response_code((int) $status);
        }
        echo json_encode($data);
        exit;
    }
}
