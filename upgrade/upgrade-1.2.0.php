<?php
/**
 * 1.2.0: freno en el controlador del módulo de pago bloqueado (actionDispatcher),
 * para checkouts que no crean el cliente invitado hasta pulsar "Pagar".
 *
 * @author josra
 */
if (!defined('_PS_VERSION_')) {
    exit;
}

function upgrade_module_1_2_0($module)
{
    if (!$module->isRegisteredInHook('actionDispatcher')) {
        return (bool) $module->registerHook('actionDispatcher');
    }

    return true;
}
