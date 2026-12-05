<?php
/**
 * inTusell Connector — READY CART front controller (v1.3.0; identity
 * repair added in v1.6.0).
 *
 * WHY THIS CONTROLLER EXISTS
 * --------------------------
 * When a shopper in a chat channel says "I'll pay by card", the natural
 * answer is a link to the store's HOME PAGE — but a direct order link with
 * the details already filled in is far better.
 *
 * A link like `?controller=cart&add=1&id_product=…` cannot be built from a
 * server: PrestaShop requires a `token` that is derived from the visitor's
 * own session. So the only correct place to build a ready cart is INSIDE the
 * shop — here, in the module that is already installed.
 *
 * WHAT IT DOES
 * ------------
 * Given one signed, time-limited parameter (`t`) it builds a fresh cart with
 * the requested products, binds it to the customer the store already knows
 * when that is safe (see WHO GETS SIGNED IN), then sends the visitor to the
 * shop's own checkout. **inTusell never creates the order**: the order, the
 * payment and the money all stay inside the shop, handled by the shop's own
 * payment modules.
 *
 * SECURITY PROPERTIES
 * -------------------
 * · NOTHING happens without a valid signature. The signing key is derived
 *   from the store's own webservice key (see Intusellconnector::CHECKOUT_LABEL),
 *   so only inTusell — which already holds that key — can mint a link.
 * · Every token carries a MANDATORY `exp`. Expired links do nothing, and a
 *   link claiming more than CHECKOUT_MAX_LIFETIME of life is refused outright.
 * · The payload carries numeric ids (`id_product`, `id_product_attribute`,
 *   quantity, `id_customer`, `id_address`) — plus, since v1.6.0, two OPTIONAL
 *   repair claims (`e`, `n`) described below, and since v1.11.0 a random
 *   one-time id (`j`). The phone and the address lines
 *   are still read from the shop's own records, never from the link.
 * · An address is only used when it BELONGS to the customer in the same
 *   token; a signed token cannot attach a stranger's address to a cart.
 * · The merchant can switch the whole thing off from the module's
 *   configuration screen.
 *
 * IDENTITY REPAIR (v1.6.0)
 * ------------------------------
 * A ready-cart form can arrive FULL but WRONG: a name split at the first
 * space instead of the last, and a synthetic email
 * (`intusell-<digits>@no-reply.invalid`) minted when no email was known. The
 * shopper may have given their real address since, but it could never reach
 * the shop: the module grants NO `customers` PUT permission on purpose, so
 * the webservice cannot write it. The only place the record can be
 * corrected is INSIDE the shop — here.
 *
 * So a token may now carry two OPTIONAL claims, and each is only a CLAIM:
 *
 *   · `e` — the shopper's real email. Applied ONLY when the stored address is
 *     one of OUR OWN synthetic ones (`intusell-<digits>@no-reply.invalid`),
 *     the new value passes `Validate::isEmail`, and no other customer already
 *     uses it. A REAL email is NEVER overwritten, whatever the token says.
 *   · `n` — `{f: first, l: last}`, the correctly split name. Applied ONLY when
 *     it is the SAME name, split differently (same set of words, ignoring
 *     case and order). A DIFFERENT name never renames anybody: a mistaken
 *     token must not be able to turn one customer into another.
 *
 * Both values are the shopper's own data, already known to both sides, and
 * the link is as sensitive as the private message it travels in. Repairs are
 * applied only when a session is opened (see below), and every applied
 * repair is written to the shop's own log.
 *
 * WHO GETS SIGNED IN (v1.11.0)
 * ----------------------------
 * Up to v1.10 opening a link that named a customer signed THAT customer in,
 * whoever they were, for as long as the token lived. A leaked link was
 * therefore a key to a real shopper's account: saved addresses, order
 * history. Since v1.11.0 the decision lives in ONE place, `bindingFor()`:
 *
 *   · A session is opened ONLY for a customer this module may speak for:
 *     one inTusell opened with its own synthetic email, or a guest account
 *     (`canOpenSession()`), and ONLY when the token's one-time id was claimed
 *     just now (see below). Identity repair runs on that branch only.
 *   · A visitor who is ALREADY signed in as the named customer gets the cart
 *     bound to their account and address; no new session is opened.
 *   · Everybody else — a registered customer with a real email, a legacy
 *     token without a one-time id, a visitor signed in as somebody else —
 *     gets an ANONYMOUS basket. The shop's own checkout asks them to sign in
 *     and PrestaShop attaches the basket to the account afterwards.
 *
 * SINGLE USE (v1.11.0)
 * --------------------
 * A token may carry `j`, a random one-time id. The first visit claims it in
 * `Intusellconnector::CHECKOUT_NONCE_TABLE`; any later visit with the same
 * token builds nothing and shows the "expired" page — except the browser that
 * built the basket, which is sent back to it. A malformed `j` refuses the
 * whole token. Link-preview robots (chat apps unfurling the URL) and `HEAD`
 * requests never claim it: they would otherwise spend the link before the
 * shopper taps it.
 *
 * Only `op` = `cart` (or no `op`) and `ping` are honoured here; anything else,
 * in particular a token minted for the order controller, is refused.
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

class IntusellconnectorCheckoutModuleFrontController extends ModuleFrontController
{
    /** A session is being established here — never over plain HTTP. */
    public $ssl = true;
    /** The link itself is the credential; PrestaShop must not ask for a login. */
    public $auth = false;

    /** Set when the token could not be honoured; `initContent` renders it. */
    private $failed = false;

    /** `bindingFor()` answers: open a session for the customer. */
    const BIND_SESSION = 'session';
    /** `bindingFor()` answers: bind the cart, the visitor is already that customer. */
    const BIND_CART = 'cart';
    /** `bindingFor()` answers: anonymous basket, the shop asks for a login. */
    const BIND_NONE = 'none';

    /** `claimNonce()` answers. */
    const CLAIM_OK = 'claimed';
    const CLAIM_SPENT = 'spent';
    const CLAIM_UNAVAILABLE = 'unavailable';

    /**
     * User agents of link-preview robots. A chat app fetches the URL to draw
     * a preview card the moment the link is sent; that fetch must not spend
     * the one-time id or open anything. Matched case-insensitively as
     * substrings. In-app browsers of chat apps are real shoppers and are
     * deliberately NOT listed.
     */
    private static $previewAgents = array(
        'facebookexternalhit',
        'Facebot',
        'meta-externalagent',
        'WhatsApp',
        'TelegramBot',
        'Twitterbot',
        'Slackbot',
        'Discordbot',
        'LinkedInBot',
        'SkypeUriPreview',
        'Googlebot',
        'bingbot',
    );

    /**
     * Everything happens HERE and not in `initContent()` on purpose:
     * `postProcess()` runs BEFORE the theme emits a single byte, so the JSON
     * probe answer is not polluted by header output and the redirect is a
     * real redirect rather than a header sent too late.
     */
    public function postProcess()
    {
        $payload = $this->readToken(Tools::getValue('t'));

        if ($payload === null) {
            $this->failed = true;

            return;
        }

        // ALLOW-LIST: a token signed for some other purpose (an order call,
        // a future operation) must not be read as a ready cart.
        $op = isset($payload['op']) ? $payload['op'] : null;
        if ($op !== null && $op !== 'cart' && $op !== 'ping') {
            $this->failed = true;

            return;
        }

        // A one-time id that is present but malformed refuses the token.
        $nonce = $this->readNonce($payload);
        if ($nonce === false) {
            $this->failed = true;

            return;
        }

        // Capability probe. inTusell asks before it ever offers a ready cart;
        // the answer is signed exactly like a real link, so the module's
        // presence and version are not readable from the open internet.
        if ($op === 'ping') {
            $this->respondJson(array(
                'module' => 'intusellconnector',
                'version' => $this->module->version,
                'checkout' => Intusellconnector::isPrefilledCheckoutEnabled(),
            ));
        }

        if (!Intusellconnector::isPrefilledCheckoutEnabled()) {
            $this->failed = true;

            return;
        }

        // Preview robots see the neutral page: no cart, no session, and the
        // one-time id stays unspent for the shopper.
        if (self::isLinkPreview()) {
            $this->failed = true;

            return;
        }

        // Without a freshly claimed one-time id nobody is signed in.
        $singleUse = false;
        if ($nonce !== null) {
            $claim = $this->claimNonce($nonce, (int) $payload['exp']);
            if ($claim === self::CLAIM_SPENT) {
                // The browser that built the basket may come back to it;
                // everybody else gets the expired page.
                $cartId = $this->cartForNonce($nonce);
                if ($cartId > 0 && $cartId === (int) $this->context->cookie->id_cart) {
                    Tools::redirect($this->context->link->getPageLink('order', true));
                }
                $this->failed = true;

                return;
            }
            // CLAIM_UNAVAILABLE (ledger cannot be written): the basket is
            // still built, but without a session — fail safe, not fail open.
            $singleUse = $claim === self::CLAIM_OK;
        }

        if (!$this->buildCart($payload, $singleUse)) {
            $this->failed = true;

            return;
        }

        if ($singleUse) {
            $this->rememberNonceCart($nonce, (int) $this->context->cart->id);
        }

        // Leaves for good — nothing after this runs.
        Tools::redirect($this->context->link->getPageLink('order', true));
    }

    public function initContent()
    {
        parent::initContent();

        $labels = $this->module->getFrontLabels();
        $this->context->smarty->assign(array(
            'intusell_checkout_title' => $labels['expired_title'],
            'intusell_checkout_message' => $labels['expired_message'],
            'intusell_checkout_home_label' => $labels['expired_home'],
            'intusell_checkout_home' => $this->context->link->getPageLink('index', true),
        ));

        $this->setTemplate('module:intusellconnector/views/templates/front/checkout-expired.tpl');
    }

    /* ── Token ───────────────────────────────────────────────────────── */

    /**
     * Verify `<base64url(payload)>.<base64url(hmac)>` and return the payload.
     *
     * VERIFY BEFORE PARSE: the signature is checked against the raw encoded
     * body, so a malformed or hostile JSON document is never handed to
     * `json_decode` unless inTusell actually signed it.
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

    /* ── Cart ────────────────────────────────────────────────────────── */

    /**
     * Build a FRESH cart from the payload and put it in the visitor's context.
     *
     * A fresh cart — rather than reusing whatever the customer had — is the
     * whole point: the link promises "this product is waiting for you", and an
     * old basket restored by `PS_CART_FOLLOWING` would quietly add items the
     * shopper never asked for at this moment. The previous cart is not
     * deleted, it simply stops being the active one.
     *
     * @param array $payload
     * @param bool  $singleUse the token's one-time id was claimed just now
     *
     * @return bool
     */
    private function buildCart(array $payload, $singleUse)
    {
        $items = isset($payload['items']) && is_array($payload['items']) ? $payload['items'] : array();
        if (count($items) === 0) {
            return false;
        }

        $customer = $this->resolveCustomer($payload);
        $binding = $this->bindingFor($customer, $singleUse);
        if ($binding === self::BIND_NONE) {
            // Anonymous basket: no id, no secure key, no address on the cart.
            $customer = null;
        }

        if ($binding === self::BIND_SESSION) {
            // BEFORE the session is opened: the checkout form is rendered from
            // the customer row, so a repair applied afterwards would only show
            // up on the shopper's NEXT visit.
            $this->repairCustomer($customer, $payload);
            if (!isset($this->context->cart) || !($this->context->cart instanceof Cart)) {
                $this->context->cart = new Cart();
            }
            // Signs the customer in and points the cookie at them; this is
            // what makes their saved address show up at checkout.
            $this->context->updateCustomer($customer);
        }

        $cart = new Cart();
        $cart->id_lang = (int) $this->context->language->id;
        $cart->id_currency = (int) $this->context->currency->id;
        $cart->id_shop = (int) $this->context->shop->id;
        $cart->id_shop_group = (int) $this->context->shop->id_shop_group;
        $cart->recyclable = 0;
        $cart->gift = 0;

        if ($customer !== null) {
            $cart->id_customer = (int) $customer->id;
            // Without the customer's secure key PrestaShop refuses the cart at
            // order validation — the same trap the order-push path hit.
            $cart->secure_key = $customer->secure_key;
            $addressId = $this->resolveAddress($payload, $customer, $binding === self::BIND_SESSION);
            if ($addressId > 0) {
                $cart->id_address_delivery = $addressId;
                $cart->id_address_invoice = $addressId;
            }
        }

        if (!$cart->add()) {
            return false;
        }

        $this->context->cart = $cart;
        $this->context->cookie->id_cart = (int) $cart->id;

        foreach ($items as $item) {
            $this->addItem($cart, $item);
        }

        // Counting the cart itself instead of `updateQty` return values keeps
        // this version-proof: that method has returned `true`, `false` and
        // several negative codes across PrestaShop releases.
        if ((int) $cart->nbProducts() === 0) {
            return false;
        }

        $this->context->cookie->write();

        return true;
    }

    /**
     * @param Cart  $cart
     * @param mixed $item
     */
    private function addItem($cart, $item)
    {
        if (!is_array($item)) {
            return;
        }

        $idProduct = isset($item['p']) ? (int) $item['p'] : 0;
        $idAttribute = isset($item['a']) ? (int) $item['a'] : 0;
        $qty = isset($item['q']) ? (int) $item['q'] : 1;
        if ($idProduct <= 0) {
            return;
        }
        if ($qty < 1) {
            $qty = 1;
        }
        if ($qty > 100) {
            $qty = 100;
        }

        // A disabled or deleted product must not enter the basket: the shopper
        // would reach a checkout that cannot be completed.
        $product = new Product($idProduct, false, (int) $this->context->language->id);
        if (!Validate::isLoadedObject($product) || !$product->active) {
            return;
        }

        $cart->updateQty($qty, $idProduct, $idAttribute > 0 ? $idAttribute : null, false, 'up');
    }

    /**
     * THE ONE PLACE that decides what a ready-cart link may do with the
     * customer it names. Read top to bottom:
     *
     *   1. no customer in the token            → anonymous basket;
     *   2. one-time id claimed just now AND a
     *      customer this module may speak for  → open a session;
     *   3. visitor already signed in as them   → bind the cart, no new session;
     *   4. anything else                       → anonymous basket.
     *
     * @param Customer|null $customer
     * @param bool          $singleUse
     *
     * @return string one of the BIND_* constants
     */
    private function bindingFor($customer, $singleUse)
    {
        if ($customer === null) {
            return self::BIND_NONE;
        }
        if ($singleUse && self::canOpenSession($customer)) {
            return self::BIND_SESSION;
        }
        if ($this->isSignedInAs($customer)) {
            return self::BIND_CART;
        }

        return self::BIND_NONE;
    }

    /**
     * May a link sign this customer in? Only an account inTusell opened with
     * its own synthetic email, or a guest account. Judged on the record AS
     * STORED, before any repair: a real email — typed by the shopper or the
     * shop — means a real account, and real accounts need a real login.
     *
     * @param Customer $customer
     *
     * @return bool
     */
    private static function canOpenSession($customer)
    {
        if (self::isSyntheticEmail($customer->email)) {
            return true;
        }

        return (bool) $customer->is_guest;
    }

    /**
     * Is the visitor already signed in as exactly this customer?
     *
     * @param Customer $customer
     *
     * @return bool
     */
    private function isSignedInAs($customer)
    {
        $current = isset($this->context->customer) ? $this->context->customer : null;
        if (!($current instanceof Customer) || !$current->isLogged(true)) {
            return false;
        }

        return (int) $current->id > 0 && (int) $current->id === (int) $customer->id;
    }

    /* ── One-time id ─────────────────────────────────────────────────── */

    /**
     * The token's one-time id: a string, `null` when the token has none
     * (issued by an older inTusell), or `false` when it is malformed.
     *
     * @param array $payload
     *
     * @return string|null|false
     */
    private function readNonce(array $payload)
    {
        if (!array_key_exists('j', $payload)) {
            return null;
        }
        $nonce = $payload['j'];
        if (!is_string($nonce) || !preg_match('/^[A-Za-z0-9_-]{8,64}$/', $nonce)) {
            return false;
        }

        return $nonce;
    }

    /**
     * Claim the one-time id. Expired rows are purged first (the PHP clock is
     * used on purpose — the same clock `readToken()` judged `exp` with, so a
     * row is never dropped while its token is still accepted).
     *
     * `INSERT IGNORE` + affected rows: a duplicate primary key is the second
     * visit, and it is told apart from a ledger that cannot be written at all.
     *
     * @param string $nonce
     * @param int    $expiresAt the token's `exp`
     *
     * @return string one of the CLAIM_* constants
     */
    private function claimNonce($nonce, $expiresAt)
    {
        $table = _DB_PREFIX_ . Intusellconnector::CHECKOUT_NONCE_TABLE;
        try {
            Intusellconnector::ensureCheckoutNonceTable();
            $db = Db::getInstance();
            $db->execute('DELETE FROM `' . $table . '` WHERE `expires_at` < ' . (int) time());
            $inserted = $db->execute(
                'INSERT IGNORE INTO `' . $table . '`'
                . ' (`id_nonce`, `id_cart`, `expires_at`, `date_add`) VALUES'
                . " ('" . pSQL($nonce) . "', 0, " . (int) $expiresAt . ', NOW())'
            );
            if (!$inserted) {
                return self::CLAIM_UNAVAILABLE;
            }

            return (int) $db->Affected_Rows() === 1 ? self::CLAIM_OK : self::CLAIM_SPENT;
        } catch (Throwable $e) {
            return self::CLAIM_UNAVAILABLE;
        }
    }

    /**
     * The cart the first visit built for this id, or 0.
     *
     * @param string $nonce
     *
     * @return int
     */
    private function cartForNonce($nonce)
    {
        try {
            return (int) Db::getInstance()->getValue(
                'SELECT `id_cart` FROM `' . _DB_PREFIX_ . Intusellconnector::CHECKOUT_NONCE_TABLE . '`'
                . " WHERE `id_nonce` = '" . pSQL($nonce) . "'",
                false
            );
        } catch (Throwable $e) {
            return 0;
        }
    }

    /**
     * @param string $nonce
     * @param int    $cartId
     */
    private function rememberNonceCart($nonce, $cartId)
    {
        try {
            Db::getInstance()->execute(
                'UPDATE `' . _DB_PREFIX_ . Intusellconnector::CHECKOUT_NONCE_TABLE . '`'
                . ' SET `id_cart` = ' . (int) $cartId
                . " WHERE `id_nonce` = '" . pSQL($nonce) . "'"
            );
        } catch (Throwable $e) {
            // Only the "same browser comes back" courtesy is lost.
        }
    }

    /**
     * A `HEAD` request or a known link-preview robot?
     *
     * @return bool
     */
    private static function isLinkPreview()
    {
        $method = isset($_SERVER['REQUEST_METHOD']) ? strtoupper((string) $_SERVER['REQUEST_METHOD']) : '';
        if ($method === 'HEAD') {
            return true;
        }
        $agent = isset($_SERVER['HTTP_USER_AGENT']) ? (string) $_SERVER['HTTP_USER_AGENT'] : '';
        foreach (self::$previewAgents as $needle) {
            if (stripos($agent, $needle) !== false) {
                return true;
            }
        }

        return false;
    }

    /**
     * The customer named in the token, or null.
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
     * customer. This check is what stops a token from pointing a cart at
     * somebody else's doorstep.
     *
     * @param array    $payload
     * @param Customer $customer
     * @param bool     $repair   apply the token's repair claims (session branch only)
     *
     * @return int
     */
    private function resolveAddress(array $payload, $customer, $repair)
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

        if ($repair) {
            // The delivery label is printed from THIS row, so a name repaired on
            // the customer record alone would still ship to the wrong split.
            $this->repairAddressName($address, $payload);
            // Same row again: a province stored as `city` with no `id_state`
            // leaves the shop's "Sehir" dropdown empty (v1.6.0).
            $this->repairAddressState($address, $payload);
        }

        return (int) $address->id;
    }

    /**
     * Fill a MISSING `id_state` from the token's `s` (province name) claim.
     *
     * Turkish PrestaShop installs keep the province in `id_state` and the
     * district in `city`. Addresses inTusell opened before v1.6.0 wrote the
     * province into `city` and never set `id_state`, so the checkout's
     * province dropdown came up empty. The gates:
     *   · only when `id_state` is 0 — a province the shop already knows is
     *     never overwritten;
     *   · the state must belong to the address's own country;
     *   · the name must resolve to EXACTLY one state (accent-insensitive).
     *
     * @param Address $address
     * @param array   $payload
     */
    private function repairAddressState($address, array $payload)
    {
        if ((int) $address->id_state > 0) {
            return;
        }
        if (!isset($payload['s']) || !is_string($payload['s'])) {
            return;
        }
        $claim = trim($payload['s']);
        if ($claim === '' || Tools::strlen($claim) > 64) {
            return;
        }

        $stateId = self::findStateIdByName($claim, (int) $address->id_country);
        if ($stateId <= 0) {
            return;
        }

        $address->id_state = $stateId;
        try {
            if ($address->update()) {
                PrestaShopLogger::addLog(
                    'inTusell: address province filled (id_state ' . $stateId . ')',
                    1,
                    null,
                    'Address',
                    (int) $address->id,
                    true
                );
            }
        } catch (Throwable $e) {
            PrestaShopLogger::addLog(
                'inTusell: address province repair refused by PrestaShop',
                2,
                null,
                'Address',
                (int) $address->id,
                true
            );
        }
    }

    /**
     * Resolve a province name to its `id_state` within one country.
     *
     * Accent- and case-insensitive so "istanbul", "ISTANBUL" and "Istanbul"
     * all meet "Istanbul". Returns 0 unless EXACTLY one state matches:
     * guessing a province is worse than leaving the field empty.
     *
     * @param string $name
     * @param int    $countryId
     *
     * @return int
     */
    private static function findStateIdByName($name, $countryId)
    {
        if ($countryId <= 0) {
            return 0;
        }
        $rows = Db::getInstance()->executeS(
            'SELECT `id_state`, `name` FROM `' . _DB_PREFIX_ . 'state`'
            . ' WHERE `id_country` = ' . (int) $countryId . ' AND `active` = 1'
        );
        if (!is_array($rows)) {
            return 0;
        }
        $needle = self::foldName($name);
        $hit = 0;
        foreach ($rows as $row) {
            if (self::foldName((string) $row['name']) === $needle) {
                if ($hit !== 0) {
                    return 0; // ambiguous
                }
                $hit = (int) $row['id_state'];
            }
        }

        return $hit;
    }

    /**
     * Lower-case, accent-stripped comparison key (Turkish letters included).
     *
     * @param string $value
     *
     * @return string
     */
    private static function foldName($value)
    {
        $value = Tools::strtolower(trim($value));
        $map = array(
            'ı' => 'i', 'İ' => 'i', 'ş' => 's', 'Ş' => 's', 'ğ' => 'g', 'Ğ' => 'g',
            'ü' => 'u', 'Ü' => 'u', 'ö' => 'o', 'Ö' => 'o', 'ç' => 'c', 'Ç' => 'c',
            'â' => 'a', 'î' => 'i', 'û' => 'u',
        );

        return strtr($value, $map);
    }

    /* ── Identity repair (v1.6.0) ──────────────────────────────── */

    /**
     * Apply the token's OPTIONAL repair claims to the customer record.
     *
     * Fails silent and fails SAFE: every gate below refuses rather than
     * guesses, and a refused repair simply leaves today's (wrong but
     * harmless) data in place — the cart still opens either way.
     *
     * @param Customer $customer
     * @param array    $payload
     */
    private function repairCustomer($customer, array $payload)
    {
        $changed = array();

        $email = $this->readEmailClaim($payload);
        if ($email !== null
            // ONLY OUR OWN synthetic address is ever replaced. Anything the
            // shop or the shopper typed is real data and is left alone.
            && self::isSyntheticEmail($customer->email)
            // A duplicate email would make `Customer::add/update` fail anyway,
            // and silently merging two people is worse than doing nothing.
            && !Customer::customerExists($email)
        ) {
            $customer->email = $email;
            $changed[] = 'email';
        }

        $name = $this->readNameClaim($payload);
        if ($name !== null
            && self::sameWordSet($customer->firstname . ' ' . $customer->lastname, $name['f'] . ' ' . $name['l'])
            && ($customer->firstname !== $name['f'] || $customer->lastname !== $name['l'])
        ) {
            $customer->firstname = $name['f'];
            $customer->lastname = $name['l'];
            $changed[] = 'name';
        }

        if (count($changed) === 0) {
            return;
        }

        try {
            if ($customer->update()) {
                PrestaShopLogger::addLog(
                    'inTusell: customer record repaired (' . implode(', ', $changed) . ')',
                    1,
                    null,
                    'Customer',
                    (int) $customer->id,
                    true
                );
            }
        } catch (Throwable $e) {
            // ObjectModel validation can still refuse the row; the cart must
            // not die with it.
            PrestaShopLogger::addLog(
                'inTusell: customer repair refused by PrestaShop',
                2,
                null,
                'Customer',
                (int) $customer->id,
                true
            );
        }
    }

    /**
     * Re-split the name on the address row too — same claim, same gates.
     *
     * @param Address $address
     * @param array   $payload
     */
    private function repairAddressName($address, array $payload)
    {
        $name = $this->readNameClaim($payload);
        if ($name === null) {
            return;
        }
        if (!self::sameWordSet($address->firstname . ' ' . $address->lastname, $name['f'] . ' ' . $name['l'])) {
            return;
        }
        if ($address->firstname === $name['f'] && $address->lastname === $name['l']) {
            return;
        }

        $address->firstname = $name['f'];
        $address->lastname = $name['l'];

        try {
            if ($address->update()) {
                PrestaShopLogger::addLog(
                    'inTusell: address name re-split',
                    1,
                    null,
                    'Address',
                    (int) $address->id,
                    true
                );
            }
        } catch (Throwable $e) {
            PrestaShopLogger::addLog(
                'inTusell: address repair refused by PrestaShop',
                2,
                null,
                'Address',
                (int) $address->id,
                true
            );
        }
    }

    /**
     * The `e` claim, or null.
     *
     * @param array $payload
     *
     * @return string|null
     */
    private function readEmailClaim(array $payload)
    {
        if (!isset($payload['e']) || !is_string($payload['e'])) {
            return null;
        }
        $email = trim($payload['e']);
        if ($email === '' || Tools::strlen($email) > 255 || !Validate::isEmail($email)) {
            return null;
        }
        // Replacing one synthetic address with another would be pointless.
        if (self::isSyntheticEmail($email)) {
            return null;
        }

        return $email;
    }

    /**
     * The `n` claim as `array('f' => …, 'l' => …)`, or null.
     *
     * `Validate::isName` is the same filter PrestaShop applies on save (the
     * core rejects digits), so a claim that would be refused later is
     * dropped here instead of failing the whole update.
     *
     * @param array $payload
     *
     * @return array|null
     */
    private function readNameClaim(array $payload)
    {
        if (!isset($payload['n']) || !is_array($payload['n'])) {
            return null;
        }
        $first = isset($payload['n']['f']) && is_string($payload['n']['f']) ? trim($payload['n']['f']) : '';
        $last = isset($payload['n']['l']) && is_string($payload['n']['l']) ? trim($payload['n']['l']) : '';
        if ($first === '' || $last === '') {
            return null;
        }
        if (Tools::strlen($first) > 255 || Tools::strlen($last) > 255) {
            return null;
        }
        if (!Validate::isName($first) || !Validate::isName($last)) {
            return null;
        }

        return array('f' => $first, 'l' => $last);
    }

    /**
     * Is this one of the addresses inTusell mints when it has no email?
     *
     * The pattern is DELIBERATELY narrow — digits-only local part, exact
     * domain — and it is the same pattern the inTusell server uses to mint
     * them. A hand-typed `musteri@no-reply.invalid` does not match and is
     * therefore never touched.
     *
     * @param string $email
     *
     * @return bool
     */
    private static function isSyntheticEmail($email)
    {
        return (bool) preg_match('/^intusell-\d+@no-reply\.invalid$/i', (string) $email);
    }

    /**
     * Same words, possibly split differently? ("Anna Maria|Jones" vs
     * "Anna|Maria Jones" → true; "Anna Jones" vs "Emma Brown" → false.)
     *
     * Case and order are ignored, the WORD SET is what must match. Anything
     * else — a missing word, an extra one, a different name — means this is
     * not the same person and nothing is rewritten.
     *
     * @param string $a
     * @param string $b
     *
     * @return bool
     */
    private static function sameWordSet($a, $b)
    {
        $left = self::words($a);
        $right = self::words($b);
        if (count($left) === 0 || count($left) !== count($right)) {
            return false;
        }
        sort($left);
        sort($right);

        return $left === $right;
    }

    /**
     * @param string $value
     *
     * @return array
     */
    private static function words($value)
    {
        $clean = trim(preg_replace('/\s+/u', ' ', (string) $value));
        if ($clean === '') {
            return array();
        }
        $out = array();
        foreach (explode(' ', $clean) as $word) {
            // `Tools::strtolower` is multibyte-aware; a plain `strtolower`
            // would leave "Ş" and "ş" as different words.
            $out[] = Tools::strtolower($word);
        }

        return $out;
    }

    /* ── Probe answer ────────────────────────────────────────────────── */

    /**
     * @param array $data
     */
    private function respondJson(array $data)
    {
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store, no-cache, must-revalidate');
        echo json_encode($data);
        exit;
    }
}
