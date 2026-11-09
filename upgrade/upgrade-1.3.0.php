<?php
/**
 * 1.3.0: aviso al servidor de actualizaciones y actualización desde la tienda.
 *
 * @author josra
 */
if (!defined('_PS_VERSION_')) {
    exit;
}

function upgrade_module_1_3_0($module)
{
    if (!$module->isRegisteredInHook('actionAdminControllerSetMedia')) {
        return (bool) $module->registerHook('actionAdminControllerSetMedia');
    }

    return true;
}
