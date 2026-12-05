<?php
/**
 * inTusell Connector — upgrade to v1.8.0.
 *
 * WHAT THIS EXISTS FOR
 * --------------------
 * `install()` runs ONCE, on the very first install. Every store that already
 * has the module and merely receives new files never runs it again — so the
 * order-status hook added in v1.8.0 would be declared in the code and absent
 * from the shop's hook table. The feature would be dead on precisely the
 * stores that have been selling with us the longest, and dead SILENTLY:
 * orders would keep moving, the customer would keep waiting for the six-hour
 * sync, and nothing anywhere would say why.
 *
 * PrestaShop calls `upgrade_module_1_8_0()` when a module whose installed
 * version is below 1.8.0 is installed over. The function name is not a
 * convention we chose — the core derives it from this file's name, so the
 * two must stay in step (`upgrade-1.8.0.php` → `upgrade_module_1_8_0`).
 *
 * NOT THE ONLY DOOR. An FTP upgrade (files replaced by hand, nothing
 * executed) skips this file entirely, which is why "Reconfigure" on the
 * configuration screen registers the hook too. Both paths call the same
 * idempotent method.
 *
 * COMPATIBILITY: PHP 7.2.5 – 8.1, same as the rest of the module.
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
 * @return bool false would leave the module DISABLED, so this returns true
 *              unless the shop's hook table is genuinely unwritable
 */
function upgrade_module_1_8_0($module)
{
    return $module->ensureOrderStatusHook();
}
