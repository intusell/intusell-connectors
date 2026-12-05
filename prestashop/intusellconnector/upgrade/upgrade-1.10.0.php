<?php
/**
 * inTusell Connector — upgrade to v1.10.0.
 *
 * WHAT THIS EXISTS FOR
 * --------------------
 * v1.10.0 adds the signed, read-only catalog controller
 * (`controllers/front/catalog.php`), which tells inTusell which carriers each
 * product is assigned to, so the assistant can say whether cash on delivery
 * is offered for that product. Like the health controller of v1.9.0 it needs
 * no registration and no database change: PrestaShop finds it by file name,
 * and its key is derived from the webservice key the store already has.
 *
 * The file exists for the same reason `upgrade-1.9.0.php` does: the shop's
 * upgrade history records that 1.10.0 was applied, and the cheap, idempotent
 * order-status hook check runs once more.
 *
 * The function name is derived by the core from this file's name
 * (`upgrade-1.10.0.php` → `upgrade_module_1_10_0`).
 *
 * RETURNS TRUE ON PURPOSE — see `upgrade-1.9.0.php`: `false` would leave the
 * whole module disabled.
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
function upgrade_module_1_10_0($module)
{
    $module->ensureOrderStatusHook();

    return true;
}
