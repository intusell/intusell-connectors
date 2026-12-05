<?php
/**
 * inTusell Connector — upgrade to v1.11.0.
 *
 * WHAT THIS EXISTS FOR
 * --------------------
 * v1.11.0 makes a ready-cart link single-use: the token carries a one-time
 * id and the checkout controller claims it in a small ledger table
 * (`Intusellconnector::CHECKOUT_NONCE_TABLE`). The controller also creates
 * that table lazily, so a shop whose files were replaced by hand still works;
 * this script creates it up front for shops upgraded the normal way.
 *
 * The cheap, idempotent order-status hook check runs once more, exactly as in
 * `upgrade-1.10.0.php`.
 *
 * The function name is derived by the core from this file's name
 * (`upgrade-1.11.0.php` → `upgrade_module_1_11_0`).
 *
 * RETURNS TRUE ON PURPOSE — see `upgrade-1.9.0.php`: `false` would leave the
 * whole module disabled. A table that could not be created here is created
 * again on the first ready-cart visit.
 *
 * COMPATIBILITY: PHP 7.2.5 – 8.x, same as the rest of the module.
 *
 * @author    inTusell
 * @copyright 2026 inTusell
 * @license   https://opensource.org/licenses/AFL-3.0 Academic Free License version 3.0 (AFL-3.0)
 */

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * @param Intusellconnector $module
 *
 * @return bool always true — see above
 */
function upgrade_module_1_11_0($module)
{
    Intusellconnector::ensureCheckoutNonceTable();
    $module->ensureOrderStatusHook();

    return true;
}
