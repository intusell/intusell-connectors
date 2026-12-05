<?php
/**
 * inTusell Connector — upgrade to v1.9.0.
 *
 * WHAT THIS EXISTS FOR
 * --------------------
 * v1.9.0 adds the signed health controller (`controllers/front/health.php`),
 * which tells inTusell the server's PHP and PrestaShop versions so that a
 * merchant on an unpatched PHP can be warned. A front controller needs no
 * registration: PrestaShop finds it by file name the moment the new files
 * are in place, and its key is derived from the webservice key the store
 * already has. Nothing in the database changes.
 *
 * So why a file at all? PrestaShop runs EVERY `upgrade-*.php` above the
 * installed version, in order. A store jumping straight from 1.7.x to 1.9.0
 * still gets `upgrade_module_1_8_0()`; this one re-checks the order-status
 * hook as well, which is cheap and idempotent, and it records in the shop's
 * upgrade history that 1.9.0 was applied rather than merely copied.
 *
 * The function name is not a convention we chose — the core derives it from
 * this file's name, so the two must stay in step
 * (`upgrade-1.9.0.php` → `upgrade_module_1_9_0`).
 *
 * RETURNS TRUE ON PURPOSE. v1.9.0 itself needs nothing from the hook table,
 * and `false` here would leave the whole module DISABLED — the health check,
 * the ready-cart links and the webservice key with it. A store whose hook
 * table refuses a write keeps "Reconfigure" as the recovery, exactly as with
 * an FTP upgrade that executes no upgrade file at all.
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
function upgrade_module_1_9_0($module)
{
    $module->ensureOrderStatusHook();

    return true;
}
