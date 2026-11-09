<?php
/**
 * 1.1.0: varios módulos de pago vigilados y opción de bloquear todos.
 * El valor guardado en JOSRABP_MODULE (un solo módulo) sigue siendo válido.
 *
 * @author josra
 */
if (!defined('_PS_VERSION_')) {
    exit;
}

function upgrade_module_1_1_0($module)
{
    if (Configuration::get('JOSRABP_ALL') === false) {
        Configuration::updateValue('JOSRABP_ALL', 0);
    }

    return true;
}
