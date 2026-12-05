<?php
/**
 * inTusell Connector — one-click PrestaShop ↔ inTusell connection.
 *
 * WHY THIS MODULE EXISTS
 * -----------------------------
 * Connecting a store used to mean: open Advanced Parameters > Webservice,
 * flip a setting, generate a key, tick 18 rows in a permission table and
 * copy 32 characters into another browser tab. Every one of those steps is
 * a place to stop. This module does all of it on install and then hands the
 * key over through an encrypted, short-lived server-to-server handoff, so
 * the shop owner never sees or copies a credential.
 *
 * COMPATIBILITY: PHP 7.2.5 – 8.1 (PrestaShop 1.7.6 – 8.x). No PHP 8.0+
 * syntax (no named arguments, `match`, nullsafe operator, promoted
 * constructor properties, `str_contains`).
 *
 * @author    inTusell
 * @copyright 2026 inTusell
 * @license   https://opensource.org/licenses/AFL-3.0 Academic Free License version 3.0 (AFL-3.0)
 */

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * The order-status notifier (v1.8.0) lives in its own file, and it is
 * pulled in with `require_once` rather than PrestaShop's autoloader: the
 * autoloader only knows `classes/` of the CORE and of overrides, never a
 * module's own folder. A class referenced from a hook that is never loaded
 * would be a fatal error inside the merchant's order flow.
 */
require_once dirname(__FILE__) . '/classes/IntusellOrderStatusNotifier.php';

/**
 * WHY `PaymentModule` AND NOT `Module` (v1.4.0)
 * ---------------------------------------------------
 * `PaymentModule::validateOrder()` is the ONLY supported way to turn a cart
 * into an order inside PrestaShop, and v1.4.0's order controller has to call
 * it with a starting state of our own choosing (see
 * `controllers/front/order.php` for the measurement that forced this).
 * The alternative — borrowing some other installed payment module's
 * `validateOrder` — would stamp THAT module's name on the order's `payment`
 * column, which is simply untrue.
 *
 * THIS MODULE IS STILL NOT A PAYMENT METHOD. `install()` registers no
 * `paymentOptions`/`payment` hook, so it never appears at the shop's
 * checkout, and it never touches money: every call passes an amount paid of
 * zero.
 *
 * `install()`/`uninstall()` deliberately call `Module::…` rather than
 * `parent::…`: `PaymentModuleCore::install()` would additionally write
 * `module_currency`, `module_country` and `module_carrier` restriction rows
 * plus four `CONF_INTUSELLCONNECTOR_*` settings. Those rows only matter for a
 * module that is offered at checkout, and a fresh v1.4.0 install must end in
 * the SAME state as a shop upgraded from v1.3.0 (an upgrade never re-runs
 * `install()`). `Module` is an ancestor of this class, so the call keeps
 * `$this` bound — this is an ordinary inherited-method call, not a static one.
 */
class Intusellconnector extends PaymentModule
{
    /** Configuration key holding the generated webservice key. */
    const CONFIG_KEY = 'INTUSELL_WS_KEY';
    /** Configuration key holding the `webservice_account` row id. */
    const CONFIG_KEY_ID = 'INTUSELL_WS_KEY_ID';
    /** Configuration key holding the inTusell base URL (advanced / testing). */
    const CONFIG_BASE_URL = 'INTUSELL_BASE_URL';
    /** Configuration key: is the ready-cart checkout link switched on? (v1.3.0) */
    const CONFIG_CHECKOUT = 'INTUSELL_PREFILLED_CHECKOUT';

    /**
     * Table remembering which idempotency nonce opened which order (v1.4.0).
     *
     * Without it, an order call that timed out on the wire but SUCCEEDED in
     * the shop would be retried and the merchant would ship twice. The nonce
     * is not stored on the order or in `Configuration` on purpose: an order
     * column would need a schema change on a core table, and `Configuration`
     * is a cached key/value store that would grow without bound.
     */
    const NONCE_TABLE = 'intusell_order_nonce';

    /**
     * Ledger of SPENT ready-cart links (v1.11.0).
     *
     * A ready-cart token is valid for a day and used to be replayable for
     * that whole day; a link that leaked out of the private chat it was sent
     * in could be opened again and again. The token now carries a one-time
     * id (`j`) and the first visit claims it here. Rows live only as long as
     * the token itself (`expires_at` is the token's `exp`) and are purged on
     * every claim, so the table stays tiny.
     */
    const CHECKOUT_NONCE_TABLE = 'intusell_checkout_nonce';

    /**
     * Label the ready-cart signing key is derived from (v1.3.0).
     *
     * The webservice key is NOT used directly as an HMAC secret: without
     * domain separation one secret would serve two purposes and a weakness in
     * either would spill into the other. Both sides derive the same key:
     *
     *   PHP : hash_hmac('sha256', LABEL, $ws_key, true)
     *   Node: createHmac('sha256', ws_key).update(LABEL).digest()
     *
     * The label ends in a version so a future format can be introduced
     * without silently validating old links.
     */
    const CHECKOUT_LABEL = 'intusell-prefilled-checkout-v1';

    /**
     * Label the ORDER STATUS notification key is derived from (v1.8.0).
     *
     * A SECOND label, not a second secret. The store signs what it sends to
     * inTusell with a key derived under this label; ready-cart links it
     * RECEIVES are verified under `CHECKOUT_LABEL`. Same derivation, separate
     * domains — a signature minted for one direction can never be replayed in
     * the other, which is the whole point of domain separation.
     *
     *   PHP : hash_hmac('sha256', LABEL, $ws_key, true)
     *   Node: createHmac('sha256', ws_key).update(LABEL).digest()
     */
    const ORDER_STATUS_LABEL = 'intusell-order-status-v1';

    /**
     * Label the SIGNED HEALTH key is derived from (v1.9.0).
     *
     * A third label, still not a third secret. inTusell signs a short-lived
     * request to `controllers/front/health.php` with a key derived under this
     * label; the store answers with its PHP and PrestaShop versions. Neither a
     * ready-cart link nor an order-status signature can be replayed there,
     * and a health token opens nothing else.
     *
     *   PHP : hash_hmac('sha256', LABEL, $ws_key, true)
     *   Node: deriveModuleSigningKey(ws_key, HEALTH_LABEL)
     *         (the two implementations MUST match)
     */
    const HEALTH_LABEL = 'intusell-health-v1';

    /**
     * Longest life a health token may claim, in seconds (v1.9.0).
     *
     * inTusell mints it at two minutes; the store allows ten so that a clock a
     * few minutes ahead of ours does not refuse a fresh token. A token valid
     * for longer than this is refused outright — a leaked URL dies quickly.
     */
    const HEALTH_MAX_LIFETIME = 600;

    /**
     * Label the SIGNED CATALOG key is derived from (v1.10.0).
     *
     * A fourth label, still not a fourth secret. The PrestaShop webservice
     * exposes no product↔carrier association (`Product::$webserviceParameters`
     * lists none; the link lives only in `product_carrier`), so inTusell asks
     * `controllers/front/catalog.php` for it under a key derived with this
     * label. A health token is NOT a catalog token, and vice versa.
     *
     *   PHP : hash_hmac('sha256', LABEL, $ws_key, true)
     *   Node: deriveModuleSigningKey(ws_key, CATALOG_LABEL)
     *         (the two implementations MUST match)
     */
    const CATALOG_LABEL = 'intusell-catalog-v1';

    /**
     * Longest life a catalog token may claim, in seconds (v1.10.0).
     * Same reasoning and same value as HEALTH_MAX_LIFETIME.
     */
    const CATALOG_MAX_LIFETIME = 600;

    /**
     * The core hook that fires the instant an order's state is written
     * (`OrderHistory::changeIdOrderState`). Declared once, used by
     * `install()`, the upgrade script and the "Reconfigure" recovery — three
     * places that MUST name the same string or a store ends up with the hook
     * half-registered.
     */
    const ORDER_STATUS_HOOK = 'actionOrderStatusPostUpdate';

    /**
     * Longest life a ready-cart link may claim, in seconds.
     *
     * The token carries its own `exp` and inTusell mints it at 24 hours. This
     * constant is the ceiling the STORE enforces on top of that, and it is
     * deliberately DOUBLE the issued lifetime: the two machines do not share a
     * clock, and a store running a few hours behind would otherwise reject
     * perfectly fresh links. Anything beyond 48 hours is refused outright.
     */
    const CHECKOUT_MAX_LIFETIME = 172800;

    const DEFAULT_BASE_URL = 'https://intusell.com';
    const HANDOFF_PATH = '/api/integrations/prestashop/handoff';
    const HANDOFF_TIMEOUT = 20;
    const HANDOFF_CONNECT_TIMEOUT = 10;
    /** PrestaShop stores the key in a `varchar(32)` column. */
    const KEY_LENGTH = 32;

    /**
     * Resources inTusell reads — PERMISSION STANDARD v2.
     *
     * Three tiers, in order:
     *   · the first NINE are REQUIRED — without any of them the sync stops
     *     half-way and the merchant only finds out days later ("my orders
     *     aren't coming in");
     *   · the next FOURTEEN are the STANDARD PACKAGE — each one carries a
     *     customer-facing capability (order breakdown, delivery-address
     *     change, cancellation, a customer-service request, bank-transfer
     *     details, the store's own policy pages, opening hours). Missing one
     *     closes that capability, nothing else;
     *   · the last TEN are optional enrichment (VAT-inclusive prices,
     *     variant names, categories, brands, invoices, the data sheet).
     *
     * This list is mirrored on the inTusell side; the two must stay in step.
     *
     * HEAD is granted alongside GET because PrestaShop treats them as
     * separate permissions and its own back office ticks both.
     */
    public static $readResources = array(
        // required
        'products',
        'combinations',
        'stock_availables',
        'orders',
        'customers',
        'addresses',
        'order_carriers',
        'carriers',
        'order_states',
        // standard package
        'order_details',
        'order_histories',
        'order_payments',
        'countries',
        'states',
        'configurations',
        'currencies',
        'carts',
        'messages',
        'customer_threads',
        'customer_messages',
        'contacts',
        // the store's OWN policy pages (returns, shipping, payment,
        // warranty, terms) live in PrestaShop as CMS pages. Without this the
        // AI has no written source for "how many days do I have to return
        // this?" and a live measurement showed it then INVENTS an answer.
        'content_management_system',
        // physical store details (address, phone, opening hours) for
        // "where are you / are you open today?". `shops` is deliberately NOT
        // requested: it only returns the shop name and theme, no address.
        'stores',
        // optional
        'order_invoices',
        'categories',
        'manufacturers',
        'taxes',
        'tax_rules',
        'image_types',
        'product_option_values',
        'product_options',
        // the product data sheet ("Composition: Cotton"). Without
        // these two the sync runs exactly the same, only the feature table
        // stays empty and the AI cannot answer "what is it made of?".
        'product_features',
        'product_feature_values',
    );

    /**
     * Write access — resource => methods (v1.1.0 — unchanged in v1.2.0).
     *
     * v1.0.0 wrote only `stock_availables` PUT. The standard package needs a
     * few more, and every one of them is there to serve the SHOPPER, not to
     * give inTusell a free hand in the store:
     *
     *   stock_availables PUT  → stock goes down when the AI closes a sale
     *   addresses POST/PUT    → fix a delivery address before the parcel ships
     *   orders PUT            → point the order at the corrected address
     *   orders/customers/carts POST → write an AI-closed order into the store
     *   order_histories POST  → cancel, or move a pending order forward
     *   messages POST         → write the reason as an order note
     *   customer_threads POST + customer_messages POST
     *                         → a return/exchange/invoice request lands in
     *                           PrestaShop's own Customer Service screen
     *
     * DELETE is granted NOWHERE. Nothing in the store is ever removed.
     */
    public static $writeResources = array(
        'stock_availables' => array('PUT'),
        'addresses' => array('POST', 'PUT'),
        'orders' => array('POST', 'PUT'),
        'order_histories' => array('POST'),
        'messages' => array('POST'),
        'customer_threads' => array('POST'),
        'customer_messages' => array('POST'),
        'customers' => array('POST'),
        'carts' => array('POST'),
    );

    public function __construct()
    {
        $this->name = 'intusellconnector';
        $this->tab = 'market_place';
        $this->version = '1.11.0';
        $this->author = 'inTusell';
        $this->need_instance = 0;
        $this->ps_versions_compliancy = array('min' => '1.7.6.0', 'max' => _PS_VERSION_);
        $this->bootstrap = true;
        $this->module_key = '';

        parent::__construct();

        $this->displayName = $this->l('inTusell Connector');
        $this->description = $this->l('Connect this store to inTusell in one click: the module enables the webservice, creates a key with exactly the permissions the sync needs, and hands it over securely — no key to copy.');
        $this->confirmUninstall = $this->l('Delete the inTusell webservice key? inTusell will immediately lose access to this store.');
    }

    /* ── Install / uninstall ─────────────────────────────────────────── */

    public function install()
    {
        // `Module::install()` and NOT `parent::install()` — see the class
        // docblock: the PaymentModule variant would write payment-restriction
        // rows this module has no use for.
        if (!Module::install()) {
            return false;
        }

        // v1.4.0 — the idempotency ledger. Also created lazily by the order
        // controller, because a shop that UPGRADED from v1.3.0 never runs
        // `install()` again.
        self::ensureOrderNonceTable();
        // v1.11.0 — the spent-link ledger, same lazy creation story.
        self::ensureCheckoutNonceTable();

        /**
         * Install must not fail because of the webservice step: a merchant
         * whose install died half-way has a module row and no key, and the
         * only way out is uninstall/reinstall. The configuration page shows
         * exactly what is missing and offers "Reconfigure", so a partial
         * setup is recoverable in one click.
         */
        $this->configureStore(false);

        /**
         * The ready-cart link (v1.3.0) is ON out of the box: a merchant who
         * installed this module already asked inTusell to sell for them, and a
         * capability that is off by default is a capability nobody discovers.
         * The configuration screen turns it off in one click.
         */
        Configuration::updateValue(self::CONFIG_CHECKOUT, 1);

        /**
         * v1.8.0 — tell inTusell the moment an order's state changes.
         *
         * Registered INSIDE `install()` and, for shops that merely dropped
         * new files over an old install, again by `upgrade/upgrade-1.8.0.php`
         * and by "Reconfigure". Three doors into the same idempotent call: a
         * hook that silently failed to register is invisible — orders would
         * keep moving and the customer would keep waiting for the six-hour
         * sync, with nothing in any log to explain why.
         *
         * A failure here does NOT fail the install (see the note above about
         * half-installed modules); the configuration screen reports it.
         */
        $this->registerHook(self::ORDER_STATUS_HOOK);

        return true;
    }

    public function uninstall()
    {
        $this->deleteKey();

        Configuration::deleteByName(self::CONFIG_KEY);
        Configuration::deleteByName(self::CONFIG_KEY_ID);
        Configuration::deleteByName(self::CONFIG_BASE_URL);
        Configuration::deleteByName(self::CONFIG_CHECKOUT);
        Configuration::deleteByName(IntusellOrderStatusNotifier::CONFIG_LAST_AT);
        Configuration::deleteByName(IntusellOrderStatusNotifier::CONFIG_LAST_CODE);

        // Our own table goes with us; it holds nothing the shop needs.
        Db::getInstance()->execute('DROP TABLE IF EXISTS `' . _DB_PREFIX_ . self::NONCE_TABLE . '`');
        Db::getInstance()->execute('DROP TABLE IF EXISTS `' . _DB_PREFIX_ . self::CHECKOUT_NONCE_TABLE . '`');

        /**
         * PS_WEBSERVICE is deliberately LEFT ON. Other modules and the
         * merchant's own tooling may rely on it; turning off a shop-wide
         * setting we did not exclusively own would break them silently.
         * Removing our key is enough to revoke inTusell's access.
         */
        // `Module::uninstall()` mirrors `install()` above — PaymentModuleCore
        // would only delete restriction rows we never wrote.
        return Module::uninstall();
    }

    /**
     * Create the idempotency ledger if it is not there yet (v1.4.0).
     *
     * Called from `install()` AND, on every order call, from the order
     * controller: a shop that upgraded the files from v1.3.0 never re-runs
     * `install()`, and without the table the replay guard would silently stop
     * guarding. `CREATE TABLE IF NOT EXISTS` costs a single cheap round trip
     * and is safe to repeat.
     *
     * COLUMNS. `id_cart` records which cart a nonce claimed BEFORE the order
     * exists; `id_order` is filled in afterwards. The pair is what closes the
     * "order created, row not yet written" window — see `reserveNonce()` in
     * the order controller.
     *
     * @return bool
     */
    public static function ensureOrderNonceTable()
    {
        $db = Db::getInstance();
        $table = _DB_PREFIX_ . self::NONCE_TABLE;

        $ready = (bool) $db->execute(
            'CREATE TABLE IF NOT EXISTS `' . $table . '` ('
            . '`id_nonce` VARCHAR(64) NOT NULL,'
            . '`id_order` INT(11) UNSIGNED NOT NULL DEFAULT 0,'
            . '`id_cart` INT(11) UNSIGNED NOT NULL DEFAULT 0,'
            . '`date_add` DATETIME NOT NULL,'
            . 'PRIMARY KEY (`id_nonce`)'
            . ') ENGINE=' . _MYSQL_ENGINE_ . ' DEFAULT CHARSET=utf8'
        );
        if (!$ready) {
            return false;
        }

        /**
         * MIGRATION PATH, AND IT IS NOT OPTIONAL. This table is created
         * LAZILY, so a shop can already hold a version of it without
         * `id_cart` — `CREATE TABLE IF NOT EXISTS` would then do nothing and
         * every later query would fail on a missing column. The cache is
         * bypassed on purpose: a cached "column list" from earlier in the same
         * request would answer for the old shape.
         */
        $existing = $db->executeS(
            'SHOW COLUMNS FROM `' . $table . '` LIKE \'id_cart\'',
            true,
            false
        );
        if (!is_array($existing) || count($existing) === 0) {
            $db->execute(
                'ALTER TABLE `' . $table . '`'
                . ' ADD COLUMN `id_cart` INT(11) UNSIGNED NOT NULL DEFAULT 0'
            );
        }

        return true;
    }

    /**
     * Create the spent ready-cart link ledger if it is not there yet (v1.11.0).
     *
     * Called from `install()`, from `upgrade/upgrade-1.11.0.php` AND lazily
     * from the checkout controller before every claim: a shop that copied the
     * new files over an old install never runs the other two. Safe to repeat.
     *
     * `id_cart` remembers which cart the first visit built, so the SAME
     * browser coming back to the link lands on its basket again instead of
     * the "expired" page. `expires_at` (unix seconds) is the token's own
     * `exp`; the index keeps the purge cheap.
     *
     * @return bool
     */
    public static function ensureCheckoutNonceTable()
    {
        return (bool) Db::getInstance()->execute(
            'CREATE TABLE IF NOT EXISTS `' . _DB_PREFIX_ . self::CHECKOUT_NONCE_TABLE . '` ('
            . '`id_nonce` VARCHAR(64) NOT NULL,'
            . '`id_cart` INT(11) UNSIGNED NOT NULL DEFAULT 0,'
            . '`expires_at` INT(11) UNSIGNED NOT NULL DEFAULT 0,'
            . '`date_add` DATETIME NOT NULL,'
            . 'PRIMARY KEY (`id_nonce`),'
            . 'KEY `expires_at` (`expires_at`)'
            . ') ENGINE=' . _MYSQL_ENGINE_ . ' DEFAULT CHARSET=utf8'
        );
    }

    /* ── Store configuration ─────────────────────────────────────────── */

    /**
     * Enable the webservice, make sure an inTusell key exists and (re)write
     * its permissions. Idempotent: safe to call on every "Reconfigure".
     *
     * @param bool $regenerate Force a brand-new key (revokes the old one)
     *
     * @return bool
     */
    public function configureStore($regenerate = false)
    {
        // Single-shop installs store this with id_shop NULL (global);
        // multishop installs get a row for the current shop context, which
        // is what a per-shop module configuration should do.
        Configuration::updateValue('PS_WEBSERVICE', 1);
        // PS_WEBSERVICE_CGI_HOST is NOT touched: it changes how PrestaShop
        // reads credentials for EVERY key, and inTusell already falls back
        // to the `ws_key` query parameter when a host strips the
        // Authorization header.

        if ($regenerate) {
            $this->deleteKey();
        }

        $key = $this->ensureKey();
        if ($key === null) {
            return false;
        }

        /**
         * v1.8.0 — "Reconfigure" is the merchant's recovery button and
         * it must recover EVERYTHING, not just permissions. A store upgraded
         * by FTP (files replaced, `upgrade_module_1_8_0` never executed)
         * otherwise keeps a module that says 1.8.0 and a hook table that says
         * nothing. Idempotent: `registerHook` is a no-op when it is there.
         */
        $this->ensureOrderStatusHook();

        return $this->applyPermissions((int) Configuration::get(self::CONFIG_KEY_ID));
    }

    /* ── Order status notifications (v1.8.0) ───────────────────── */

    /**
     * Is the order-status hook actually in the shop's hook table?
     *
     * Asked by the configuration screen, because "the module is installed" and
     * "the hook is registered" are NOT the same fact, and only the second one
     * makes notifications happen.
     *
     * @return bool
     */
    public function isOrderStatusHookRegistered()
    {
        return (bool) $this->isRegisteredInHook(self::ORDER_STATUS_HOOK);
    }

    /**
     * Register the order-status hook if it is missing. Idempotent.
     *
     * @return bool
     */
    public function ensureOrderStatusHook()
    {
        if ($this->isOrderStatusHookRegistered()) {
            return true;
        }

        return (bool) $this->registerHook(self::ORDER_STATUS_HOOK);
    }

    /**
     * PrestaShop wrote a new state on an order — tell inTusell NOW.
     *
     * Everything that matters happens in `IntusellOrderStatusNotifier`, which
     * never throws and never waits more than three seconds. This method is a
     * deliberately thin, defensive shell: it runs inside the merchant's own
     * order flow, and code in that position has exactly one duty above all
     * others — do not take the shop down with you.
     *
     * The notification fires for orders inTusell opened itself too. We are not
     * the only actor on those orders (the merchant confirms the payment, packs
     * and ships them by hand) and "we created it" tells us nothing about where
     * it is now.
     *
     * @param array $params `newOrderStatus`, `oldOrderStatus`, `id_order`
     */
    public function hookActionOrderStatusPostUpdate($params)
    {
        if (!is_array($params)) {
            return;
        }

        try {
            IntusellOrderStatusNotifier::notify($this, $params);
        } catch (Throwable $e) {
            // `notify()` already swallows everything; this is the second belt.
            // An uncaught error HERE would abort the state change itself.
        }
    }

    /**
     * Return the existing inTusell key, or create one.
     *
     * @return string|null the key, or null when creation failed
     */
    private function ensureKey()
    {
        $storedId = (int) Configuration::get(self::CONFIG_KEY_ID);
        $storedKey = (string) Configuration::get(self::CONFIG_KEY);

        if ($storedId > 0 && $storedKey !== '') {
            $existing = new WebserviceKey($storedId);
            // The merchant may have deleted the key by hand in the back
            // office; the Configuration rows would still point at it.
            if (Validate::isLoadedObject($existing) && $existing->key === $storedKey) {
                if (!$existing->active) {
                    $existing->active = true;
                    $existing->update();
                }
                $this->associateKeyToShops($existing);

                return $storedKey;
            }
        }

        $this->ensureEmployeeContext();

        $account = new WebserviceKey();
        // Same generator the back office uses: 32 characters, no digits.
        $account->key = Tools::passwdGen(self::KEY_LENGTH, 'NO_NUMERIC');
        $account->description = 'inTusell Connector';
        $account->active = true;

        if (!$account->add()) {
            return null;
        }

        $this->associateKeyToShops($account);

        Configuration::updateValue(self::CONFIG_KEY, $account->key);
        Configuration::updateValue(self::CONFIG_KEY_ID, (int) $account->id);

        return $account->key;
    }

    /**
     * A key that is not associated with any shop authenticates but sees
     * NOTHING — `webservice_account_shop` is what scopes it.
     *
     * @param WebserviceKey $account
     */
    private function associateKeyToShops($account)
    {
        $shopIds = Shop::getContextListShopID();
        if (!is_array($shopIds) || !count($shopIds)) {
            $shopIds = array((int) Configuration::get('PS_SHOP_DEFAULT'));
        }
        $account->associateTo($shopIds);
    }

    /**
     * Write the permission matrix. `WebserviceKey::setPermissionForAccount`
     * replaces the whole set for the account, so this is idempotent and
     * also repairs a key whose rows were edited by hand.
     *
     * @param int $accountId
     *
     * @return bool
     */
    private function applyPermissions($accountId)
    {
        if ($accountId <= 0) {
            return false;
        }

        $permissions = array();
        foreach (self::$readResources as $resource) {
            $permissions[$resource] = array('GET' => 1, 'HEAD' => 1);
        }
        /**
         * v1.1.0 — the write list is a resource => methods MAP now.
         * `setPermissionForAccount` REPLACES the whole set, so calling
         * "Reconfigure" on a store that still holds a v1.0.0 key upgrades it
         * to the v2 standard in one click; it is idempotent and never
         * removes an inTusell permission that the standard still needs.
         */
        foreach (self::$writeResources as $resource => $methods) {
            if (!isset($permissions[$resource])) {
                $permissions[$resource] = array();
            }
            foreach ($methods as $method) {
                $permissions[$resource][$method] = 1;
            }
        }

        return (bool) WebserviceKey::setPermissionForAccount($accountId, $permissions);
    }

    private function deleteKey()
    {
        $id = (int) Configuration::get(self::CONFIG_KEY_ID);
        if ($id <= 0) {
            return;
        }

        $this->ensureEmployeeContext();

        $account = new WebserviceKey($id);
        if (Validate::isLoadedObject($account)) {
            $account->delete();
        }

        Configuration::updateValue(self::CONFIG_KEY, '');
        Configuration::updateValue(self::CONFIG_KEY_ID, 0);
    }

    /**
     * `WebserviceKey::add()` and `delete()` write a PrestaShopLogger entry
     * that reads `Context::getContext()->employee->id`. On a CLI install
     * (`bin/console prestashop:module install`) there is no employee in the
     * context and PHP 8 raises a warning on the property read — which the
     * dev-mode error handler can promote to a fatal. Filling the context
     * with any active employee keeps the audit log honest AND the install
     * quiet.
     */
    private function ensureEmployeeContext()
    {
        $context = Context::getContext();
        if ($context === null) {
            return;
        }
        if (isset($context->employee) && Validate::isLoadedObject($context->employee)) {
            return;
        }

        $id = (int) Db::getInstance()->getValue(
            'SELECT `id_employee` FROM `' . _DB_PREFIX_ . 'employee` WHERE `active` = 1 ORDER BY `id_employee` ASC'
        );
        if ($id > 0) {
            $context->employee = new Employee($id);
        }
    }

    /* ── Status ──────────────────────────────────────────────────────── */

    private function isWebserviceEnabled()
    {
        return (bool) Configuration::get('PS_WEBSERVICE');
    }

    private function getKey()
    {
        return (string) Configuration::get(self::CONFIG_KEY);
    }

    /* ── Ready-cart checkout link (v1.3.0) ───────────────────────────── */

    /**
     * Is the ready-cart link switched on for this shop?
     *
     * A shop that never had the row (upgraded from v1.2.0 without a fresh
     * install) counts as ON: the upgrade path and the fresh-install path must
     * end in the same state, otherwise the capability silently stays dead on
     * exactly the stores that have been running longest.
     *
     * @return bool
     */
    public static function isPrefilledCheckoutEnabled()
    {
        $value = Configuration::get(self::CONFIG_CHECKOUT);
        if ($value === false || $value === null || $value === '') {
            return true;
        }

        return (bool) (int) $value;
    }

    /**
     * THE ONE PLACE A SIGNING KEY IS DERIVED (v1.8.0).
     *
     * Every signed exchange with inTusell — ready-cart links coming in,
     * order-status notifications going out — hangs off this single function,
     * and it stays single on purpose. The inTusell side reimplements this
     * derivation on the inTusell server; one copy here can be checked against one copy
     * there. Two copies here and a drift between them would not fail any
     * build: links would simply stop validating on one path, months later,
     * with a signature mismatch and no explanation.
     *
     * The raw webservice key is NEVER the HMAC secret. Each purpose gets its
     * own label (`CHECKOUT_LABEL`, `ORDER_STATUS_LABEL`, `HEALTH_LABEL`,
     * `CATALOG_LABEL`), so a signature
     * minted for one purpose is meaningless for the other.
     *
     * @param string $label domain-separation label, version suffix included
     *
     * @return string|null raw 32-byte key, or null when the store has no
     *                     webservice key — no key, no trust anchor
     */
    public function deriveSigningKey($label)
    {
        $key = $this->getKey();
        if ($key === '') {
            return null;
        }

        return hash_hmac('sha256', (string) $label, $key, true);
    }

    /**
     * The HMAC key ready-cart links are verified with (v1.3.0).
     *
     * @return string|null raw 32-byte key
     */
    public function getCheckoutSigningKey()
    {
        return $this->deriveSigningKey(self::CHECKOUT_LABEL);
    }

    /**
     * The HMAC key order-status notifications are signed with (v1.8.0).
     *
     * @return string|null raw 32-byte key
     */
    public function getOrderStatusSigningKey()
    {
        return $this->deriveSigningKey(self::ORDER_STATUS_LABEL);
    }

    /**
     * The HMAC key signed health requests are verified with (v1.9.0).
     *
     * @return string|null raw 32-byte key
     */
    public function getHealthSigningKey()
    {
        return $this->deriveSigningKey(self::HEALTH_LABEL);
    }

    /**
     * The HMAC key signed catalog requests are verified with (v1.10.0).
     *
     * @return string|null raw 32-byte key
     */
    public function getCatalogSigningKey()
    {
        return $this->deriveSigningKey(self::CATALOG_LABEL);
    }

    /**
     * Strings the FRONT controller shows to a shopper.
     *
     * They live here, next to every other `$this->l()` call, on purpose: the
     * translation catalogue keys are recomputed from this file. A string
     * declared inside the controller would key the catalogue by CONTROLLER
     * name and would never be found — the Turkish translation would then fall
     * back to English silently.
     *
     * @return array
     */
    public function getFrontLabels()
    {
        return array(
            'expired_title' => $this->l('This payment link is no longer valid'),
            'expired_message' => $this->l('Your ready cart link has expired or has already been used up. Write to us again and we will send you a fresh one, or continue shopping from the store.'),
            'expired_home' => $this->l('Go to the store'),
        );
    }

    private function countPermissions()
    {
        $id = (int) Configuration::get(self::CONFIG_KEY_ID);
        if ($id <= 0) {
            return 0;
        }

        return (int) Db::getInstance()->getValue(
            'SELECT COUNT(*) FROM `' . _DB_PREFIX_ . 'webservice_permission` WHERE `id_webservice_account` = ' . $id
        );
    }

    /**
     * How many permission rows a fully configured key carries: GET + HEAD for
     * every read resource, plus one row per write method. The
     * configuration screen compares this with the real count so a partially
     * applied upgrade is visible instead of silent.
     *
     * @return int
     */
    private function expectedPermissionCount()
    {
        $writes = 0;
        foreach (self::$writeResources as $methods) {
            $writes += count($methods);
        }

        return (count(self::$readResources) * 2) + $writes;
    }

    /**
     * The public base address of this shop, exactly as inTusell must call
     * it: protocol + domain + base URI, no trailing slash and no `/api`.
     */
    public function getStoreUrl()
    {
        $base = Tools::getShopDomainSsl(true) . __PS_BASE_URI__;

        return rtrim($base, '/');
    }

    public function getBaseUrl()
    {
        $stored = trim((string) Configuration::get(self::CONFIG_BASE_URL));
        // An address saved by an older version may still be plain http; the
        // handoff carries the webservice key, so such a value is ignored
        // rather than trusted.
        if ($stored === '' || stripos($stored, 'https://') !== 0) {
            return self::DEFAULT_BASE_URL;
        }

        return rtrim($stored, '/');
    }

    private function maskKey($key)
    {
        $length = Tools::strlen($key);
        if ($length <= 4) {
            return str_repeat('*', $length);
        }

        return str_repeat('*', $length - 4) . Tools::substr($key, $length - 4, 4);
    }

    /* ── Configuration page ──────────────────────────────────────────── */

    public function getContent()
    {
        $output = '';

        if (Tools::isSubmit('submitIntusellReconfigure')) {
            $output .= $this->configureStore(false)
                ? $this->displayConfirmation($this->l('The webservice is on and the inTusell key permissions were rewritten.'))
                : $this->displayError($this->l('The store could not be configured. Check that the webservice tables are intact and try again.'));
        }

        if (Tools::isSubmit('submitIntusellRegenerate')) {
            $output .= $this->configureStore(true)
                ? $this->displayConfirmation($this->l('A new key was generated. The previous key no longer works — press “Connect to inTusell” to hand the new one over.'))
                : $this->displayError($this->l('The key could not be regenerated. Check that the webservice tables are intact and try again.'));
        }

        if (Tools::isSubmit('submitIntusellBaseUrl')) {
            $output .= $this->saveBaseUrl(Tools::getValue('intusell_base_url'));
        }

        if (Tools::isSubmit('submitIntusellCheckoutToggle')) {
            $on = !self::isPrefilledCheckoutEnabled();
            Configuration::updateValue(self::CONFIG_CHECKOUT, $on ? 1 : 0);
            $output .= $this->displayConfirmation(
                $on
                    ? $this->l('Ready-cart links are on. Customers who ask to pay by card get a link with the product already in the basket.')
                    : $this->l('Ready-cart links are off. Customers are sent to the product page instead.')
            );
        }

        if (Tools::isSubmit('submitIntusellConnect')) {
            $result = $this->requestHandoff();
            if ($result['ok']) {
                if (!headers_sent()) {
                    // Leaves this page for good — nothing after this runs.
                    Tools::redirectAdmin($result['redirect_url']);
                }

                /**
                 * If something upstream already flushed output, a Location
                 * header is silently dropped and the merchant would sit on
                 * an unchanged page thinking nothing happened. A visible
                 * link is worse UX than a redirect but it is HONEST.
                 */
                return $output . $this->displayConfirmation(
                    $this->l('The connection request is ready.')
                    . ' <a href="' . Tools::safeOutput($result['redirect_url']) . '">'
                    . $this->l('Open inTusell to approve it')
                    . '</a>'
                );
            }
            $output .= $this->displayError($result['error']);
        }

        return $output . $this->renderStatus();
    }

    private function saveBaseUrl($value)
    {
        $value = trim((string) $value);

        if ($value === '' || $value === self::DEFAULT_BASE_URL) {
            Configuration::updateValue(self::CONFIG_BASE_URL, '');

            return $this->displayConfirmation($this->l('The inTusell address was reset to the default.'));
        }

        /**
         * This field exists only so the module can be pointed at a test
         * installation. It is still validated: an unchecked value here
         * would send the store's webservice key to an arbitrary host.
         * `Validate::isAbsoluteUrl` alone is not enough — it returns TRUE
         * for an empty string and accepts protocol-relative `//host`.
         */
        // HTTPS ONLY: the handoff sends the webservice key to this address.
        $hasScheme = stripos($value, 'https://') === 0;
        if (!$hasScheme || !Validate::isAbsoluteUrl($value)) {
            return $this->displayError($this->l('The inTusell address must be a full https address.'));
        }

        Configuration::updateValue(self::CONFIG_BASE_URL, rtrim($value, '/'));

        return $this->displayConfirmation($this->l('The inTusell address was saved.'));
    }

    private function renderStatus()
    {
        $key = $this->getKey();
        $baseUrl = $this->getBaseUrl();

        $this->context->smarty->assign(array(
            'intusell_form_action' => $this->getFormAction(),
            'intusell_webservice_enabled' => $this->isWebserviceEnabled(),
            'intusell_has_key' => $key !== '',
            'intusell_key_masked' => $key === '' ? '' : $this->maskKey($key),
            'intusell_permission_count' => $this->countPermissions(),
            'intusell_expected_permission_count' => $this->expectedPermissionCount(),
            'intusell_store_url' => $this->getStoreUrl(),
            'intusell_base_url' => $baseUrl,
            'intusell_base_url_is_default' => $baseUrl === self::DEFAULT_BASE_URL,
            'intusell_module_version' => $this->version,
            'intusell_ready' => $this->isWebserviceEnabled() && $key !== '' && $this->countPermissions() > 0,
            'intusell_checkout_enabled' => self::isPrefilledCheckoutEnabled(),
            // v1.8.0. "Hook registered" and "last delivery" are two
            // DIFFERENT questions and the screen answers both: a registered
            // hook that never delivered means a firewall or a wrong address,
            // an unregistered hook means the upgrade did not run. One line
            // showing only "on" would hide whichever of the two is broken.
            'intusell_order_status_hook' => $this->isOrderStatusHookRegistered(),
            'intusell_order_status_last_at' => (string) Configuration::get(
                IntusellOrderStatusNotifier::CONFIG_LAST_AT
            ),
            'intusell_order_status_last_code' => (int) Configuration::get(
                IntusellOrderStatusNotifier::CONFIG_LAST_CODE
            ),
            'intusell_labels' => $this->getLabels(),
        ));

        return $this->display(__FILE__, 'views/templates/admin/configure.tpl');
    }

    /**
     * Every visible string is translated HERE, in PHP, and passed to the
     * template. Smarty's `{l s='…' mod='…'}` keys the catalogue by TEMPLATE
     * name, so mixing both places means two key namespaces for one screen —
     * and a half-translated page the first time someone forgets which.
     */
    private function getLabels()
    {
        return array(
            'heading' => $this->l('inTusell connection'),
            'intro' => $this->l('This module has already prepared everything on the store side. Press the button below and confirm the request once in your inTusell dashboard.'),
            'status_title' => $this->l('Store status'),
            'webservice' => $this->l('PrestaShop webservice'),
            'webservice_on' => $this->l('On'),
            'webservice_off' => $this->l('Off'),
            'key' => $this->l('inTusell key'),
            'key_missing' => $this->l('Not created'),
            'permissions' => $this->l('Permissions granted'),
            'store_url' => $this->l('Store address'),
            'connect' => $this->l('Connect to inTusell'),
            'connect_hint' => $this->l('Opens your inTusell dashboard with the connection request ready for approval.'),
            'regenerate' => $this->l('Regenerate key'),
            'regenerate_hint' => $this->l('Creates a new key and revokes the old one. Use this if you think the key was exposed.'),
            'reconfigure' => $this->l('Reconfigure'),
            'reconfigure_hint' => $this->l('Turns the webservice back on and rewrites the key permissions.'),
            'not_ready' => $this->l('The store is not ready yet. Press “Reconfigure” first.'),
            'checkout' => $this->l('Ready-cart payment link'),
            'checkout_on' => $this->l('On'),
            'checkout_off' => $this->l('Off'),
            'checkout_hint' => $this->l('When a customer says they want to pay by card, inTusell sends a link that already holds the product — and, for a customer your store knows, their saved address. The order itself is created by your store at its own checkout, with your own payment providers.'),
            'checkout_turn_on' => $this->l('Turn ready-cart links on'),
            'checkout_turn_off' => $this->l('Turn ready-cart links off'),
            /**
             * ORDER STATUS NOTIFICATIONS — v1.8.0.
             *
             * The merchant's real question is not "is the feature on?" but
             * "did the customer get told?". So the screen reports the two
             * facts that answer it: whether the hook is in the shop's hook
             * table at all, and when the last call actually went out with
             * what the other end replied.
             */
            'order_status' => $this->l('Order status notifications'),
            // 'On'/'Off' repeat the webservice row's source strings on
            // purpose: PrestaShop keys the catalogue by SOURCE TEXT, so one
            // Turkish translation already serves every one of them.
            'order_status_on' => $this->l('On'),
            'order_status_off' => $this->l('Off'),
            'order_status_hint' => $this->l('Whenever you move an order — payment accepted, preparing, shipped with a tracking number, delivered, cancelled — this store tells inTusell straight away, and inTusell writes to the customer on WhatsApp. Nothing for you to do: just change the status as you always have.'),
            'order_status_hook' => $this->l('Hook registered'),
            'order_status_yes' => $this->l('Yes'),
            'order_status_no' => $this->l('No'),
            'order_status_hook_missing' => $this->l('The notification hook is not registered. Press “Reconfigure” — it will be added immediately.'),
            'order_status_last' => $this->l('Last notification'),
            'order_status_never' => $this->l('Not sent yet — it goes out the first time you change an order status.'),
            'advanced' => $this->l('Advanced'),
            'base_url' => $this->l('inTusell address'),
            'base_url_hint' => $this->l('Leave this alone unless inTusell support asked you to change it. It only exists for test installations.'),
            'save' => $this->l('Save'),
            'version' => $this->l('Module version'),
            /**
             * FIREWALL / CDN NOTE — v1.7.0.
             *
             * KNOWN FAILURE MODE: the store is healthy and this screen says
             * "ready", yet inTusell is cut off for hours — a firewall or CDN
             * in front of the shop answers our server with a challenge page
             * and HTTP 403. Nothing on this page would hint that a firewall
             * could be the cause, so a merchant may keep pressing
             * "Reconfigure" on a key that is fine.
             *
             * The note is STATIC TEXT on purpose: this module makes NO HTTP
             * call of its own to find out whether a firewall is in the way.
             * A probe from inside the shop would test the wrong direction
             * (shop -> internet), take the admin page hostage while it timed
             * out, and tell the merchant nothing true about our egress.
             */
            'firewall' => $this->l('If your store is behind a firewall or CDN'),
            'firewall_hint' => $this->l('Cloudflare, Sucuri and similar services can block inTusell\'s server even while the store works perfectly in a browser. If the connection is set up here but inTusell reports an error, allow our server: in Cloudflare go to Security > WAF > Tools > IP Access Rules and allow the server IP shown on the inTusell Store Integrations page, or add a WAF custom rule with the Skip action for the /api/ path and for index.php requests carrying module=intusellconnector. Bot Fight Mode cannot be skipped by a WAF rule — switch it off if it is on. The exact text to hand to your hosting provider is on the inTusell Store Integrations page.'),
        );
    }

    /**
     * PrestaShop renders `getContent()` inside the module configuration
     * page, so posting back to the very same URL keeps the admin token and
     * the `configure=` parameter without us rebuilding them.
     *
     * ESCAPED EXACTLY ONCE — in the template (`|escape:'html'`).
     *
     * The first version escaped here as well (`Tools::safeOutput`) and the
     * result was a BROKEN FORM: the query separators became `&amp;amp;`, the
     * browser posted `configure=…&amp;token=…` literally and PrestaShop
     * answered "Invalid security token" (reproduced in the live store). A
     * single HTML-attribute escape is both necessary and sufficient here.
     */
    private function getFormAction()
    {
        return isset($_SERVER['REQUEST_URI']) ? (string) $_SERVER['REQUEST_URI'] : '';
    }

    /* ── Handoff ─────────────────────────────────────────────────────── */

    private function handoffUrl()
    {
        return $this->getBaseUrl() . self::HANDOFF_PATH;
    }

    /**
     * Server-to-server handoff: POST the store address and key to inTusell,
     * get back a one-time URL that carries an ENCRYPTED token, and send the
     * merchant there. The key itself never travels through the browser.
     *
     * @return array{ok: bool, redirect_url?: string, error?: string}
     */
    private function requestHandoff()
    {
        if (!$this->isWebserviceEnabled() || $this->getKey() === '') {
            return array('ok' => false, 'error' => $this->l('The store is not ready yet. Press “Reconfigure” first.'));
        }

        if (!function_exists('curl_init')) {
            return array('ok' => false, 'error' => $this->l('The PHP cURL extension is required for the one-click connection. Ask your hosting provider to enable it, or connect manually from the inTusell dashboard.'));
        }

        $payload = json_encode(array(
            'store_url' => $this->getStoreUrl(),
            'api_key' => $this->getKey(),
            'shop_name' => (string) Configuration::get('PS_SHOP_NAME'),
            'ps_version' => _PS_VERSION_,
            'module_version' => $this->version,
            // v1.9.0: read once at connect time so inTusell can warn
            // about an unpatched PHP before the first health check runs.
            'php_version' => PHP_VERSION,
        ));

        $language = isset($this->context->language) && isset($this->context->language->iso_code)
            ? (string) $this->context->language->iso_code
            : 'en';

        $curl = curl_init();
        curl_setopt($curl, CURLOPT_URL, $this->handoffUrl());
        curl_setopt($curl, CURLOPT_POST, true);
        curl_setopt($curl, CURLOPT_POSTFIELDS, $payload);
        curl_setopt($curl, CURLOPT_HTTPHEADER, array(
            'Content-Type: application/json',
            'Accept: application/json',
            'Accept-Language: ' . $language,
        ));
        curl_setopt($curl, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($curl, CURLOPT_TIMEOUT, self::HANDOFF_TIMEOUT);
        curl_setopt($curl, CURLOPT_CONNECTTIMEOUT, self::HANDOFF_CONNECT_TIMEOUT);
        // The response is a redirect target we hand to the browser
        // ourselves; letting cURL chase redirects would hide where the key
        // actually went.
        curl_setopt($curl, CURLOPT_FOLLOWLOCATION, false);

        $body = curl_exec($curl);
        $status = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
        $transportError = curl_error($curl);
        curl_close($curl);

        if ($body === false || $status === 0) {
            return array(
                'ok' => false,
                'error' => $this->l('inTusell could not be reached.') . ' ' . ($transportError !== '' ? Tools::safeOutput($transportError) : ''),
            );
        }

        $decoded = json_decode((string) $body, true);
        if (!is_array($decoded)) {
            return array('ok' => false, 'error' => $this->l('inTusell returned an unexpected response. Please try again in a few minutes.'));
        }

        if ($status >= 200 && $status < 300 && isset($decoded['redirect_url'])) {
            $redirect = (string) $decoded['redirect_url'];
            /**
             * Never follow a redirect target that is not an absolute https
             * URL. `Validate::isAbsoluteUrl` returns TRUE for an empty
             * string and also accepts protocol-relative `//host`, so the
             * scheme is checked explicitly on top of it.
             */
            $hasScheme = stripos($redirect, 'https://') === 0;
            if (!$hasScheme || !Validate::isAbsoluteUrl($redirect)) {
                return array('ok' => false, 'error' => $this->l('inTusell returned an invalid address. Please try again in a few minutes.'));
            }

            return array('ok' => true, 'redirect_url' => $redirect);
        }

        // inTusell localises its own errors and they say exactly what to do
        // (missing permission rows, webservice off, store unreachable) —
        // showing them verbatim is more useful than a generic message.
        if (isset($decoded['error']) && is_string($decoded['error']) && $decoded['error'] !== '') {
            return array('ok' => false, 'error' => Tools::safeOutput($decoded['error']));
        }

        return array('ok' => false, 'error' => $this->l('inTusell refused the connection request.') . ' (HTTP ' . $status . ')');
    }
}
