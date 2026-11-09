<?php
/**
 * 1.4.0: la versión nueva aparece también en la pestaña nativa
 * "Actualizaciones" del gestor de módulos (PrestaShop 8.1 o superior).
 *
 * @author josra
 */
if (!defined('_PS_VERSION_')) {
    exit;
}

function upgrade_module_1_4_0($module)
{
    return $module->getUpdater()->registerHooks();
}
