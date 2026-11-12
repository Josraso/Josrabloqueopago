<?php
/**
 * Bloqueo de financiación denegada
 *
 * Cuando un pedido pagado con un método de financiación (por defecto Aplazame)
 * pasa a un estado de "crédito denegado", el cliente queda bloqueado para ese
 * método durante el tiempo configurado: en el checkout no le aparece y se le
 * muestra un aviso para que use otro método de pago.
 *
 * - Sin overrides: el método de pago se oculta mediante hooks.
 * - No modifica, cancela ni borra pedidos.
 *
 * @author    josra
 * @copyright josra
 */

if (!defined('_PS_VERSION_')) {
    exit;
}

require_once dirname(__FILE__) . '/classes/JosrabloqueopagoUpdater.php';

class Josrabloqueopago extends Module
{
    const TABLE = 'josrabloqueopago';

    /** Hooks de pago en los que se oculta el módulo bloqueado */
    protected static $paymentHookNames = array(
        'paymentOptions',
        'advancedPaymentOptions',
        'displayPaymentEU',
        'displayPayment',
        'payment',
    );

    protected static $blockCache = array();
    protected static $processed = array();
    protected static $noticeShown = false;
    protected static $paymentHookIds = null;

    public function __construct()
    {
        $this->name = 'josrabloqueopago';
        $this->tab = 'front_office_features';
        $this->version = '1.4.6';
        $this->author = 'josra';
        $this->need_instance = 0;
        $this->bootstrap = true;
        $this->ps_versions_compliancy = array('min' => '1.6', 'max' => _PS_VERSION_);

        parent::__construct();

        $this->displayName = $this->l('Bloqueo de financiación denegada');
        $this->description = $this->l('Si a un cliente le deniegan la financiación (Aplazame u otro), le oculta ese método de pago durante el tiempo que configures y le avisa en el checkout para que use otro.');
        $this->confirmUninstall = $this->l('Se borrará el listado de clientes bloqueados. ¿Continuar?');
    }

    /* ------------------------------------------------------------------ */
    /* Instalación                                                         */
    /* ------------------------------------------------------------------ */

    public function install()
    {
        if (!parent::install()) {
            return false;
        }

        if (!$this->createTable()) {
            $this->_errors[] = $this->l('No se pudo crear la tabla del módulo en la base de datos. Revisa que el usuario MySQL tenga permiso CREATE.');
            return false;
        }

        foreach ($this->getExpectedHooks() as $hook) {
            if (!$this->registerHook($hook)) {
                $this->_errors[] = sprintf($this->l('No se pudo registrar el hook %s.'), $hook);
                return false;
            }
        }

        Configuration::updateValue('JOSRABP_ENABLED', 1);
        Configuration::updateValue('JOSRABP_MODULE', 'aplazame');
        Configuration::updateValue('JOSRABP_ALL', 0);
        Configuration::updateValue('JOSRABP_STATES', '');
        Configuration::updateValue('JOSRABP_DUR_VALUE', 30);
        Configuration::updateValue('JOSRABP_DUR_UNIT', 'day');

        $messages = array();
        foreach (Language::getLanguages(false) as $lang) {
            $messages[(int) $lang['id_lang']] = $this->getDefaultMessage();
        }
        Configuration::updateValue('JOSRABP_MESSAGE', $messages);

        return true;
    }

    public function uninstall()
    {
        // Aviso al servidor de actualizaciones (no impide desinstalar si no responde)
        $this->getUpdater()->notifyUninstall();

        Db::getInstance()->execute('DROP TABLE IF EXISTS `' . _DB_PREFIX_ . self::TABLE . '`');

        foreach (array('JOSRABP_ENABLED', 'JOSRABP_MODULE', 'JOSRABP_ALL', 'JOSRABP_STATES', 'JOSRABP_DUR_VALUE', 'JOSRABP_DUR_UNIT', 'JOSRABP_MESSAGE', 'JOSRABLOQUEOPAGO_UPD_TS', 'JOSRABLOQUEOPAGO_UPD_INFO', 'JOSRABLOQUEOPAGO_UPD_SU', 'JOSRABLOQUEOPAGO_UPD_LT') as $key) {
            Configuration::deleteByName($key);
        }

        return parent::uninstall();
    }

    protected function createTable()
    {
        $sql = 'CREATE TABLE IF NOT EXISTS `' . _DB_PREFIX_ . self::TABLE . '` (
            `id_block` INT(10) UNSIGNED NOT NULL AUTO_INCREMENT,
            `id_shop` INT(10) UNSIGNED NOT NULL DEFAULT 1,
            `id_customer` INT(10) UNSIGNED NOT NULL DEFAULT 0,
            `email` VARCHAR(255) NOT NULL DEFAULT \'\',
            `id_order` INT(10) UNSIGNED NOT NULL DEFAULT 0,
            `module_name` VARCHAR(64) NOT NULL DEFAULT \'\',
            `denials` INT(10) UNSIGNED NOT NULL DEFAULT 1,
            `active` TINYINT(1) UNSIGNED NOT NULL DEFAULT 1,
            `date_add` DATETIME NOT NULL,
            `date_upd` DATETIME NOT NULL,
            `date_end` DATETIME NULL DEFAULT NULL,
            PRIMARY KEY (`id_block`),
            KEY `shop_email` (`id_shop`, `email`(100)),
            KEY `id_customer` (`id_customer`)
        ) ENGINE=' . _MYSQL_ENGINE_ . ' DEFAULT CHARSET=utf8';

        return Db::getInstance()->execute($sql);
    }

    /**
     * Hooks según versión: cada hook registrado tiene su método.
     */
    protected function getExpectedHooks()
    {
        $hooks = array(
            'actionDispatcher',
            'actionOrderStatusPostUpdate',
            'actionObjectOrderHistoryAddAfter',
            'actionFrontControllerSetMedia',
            'displayPaymentTop',
        );

        // 1.7+: displayPaymentEU se ejecuta justo antes que paymentOptions
        if (version_compare(_PS_VERSION_, '1.7.0.0', '>=')) {
            $hooks[] = 'displayPaymentEU';
        }

        // 8.0+: filtro oficial de opciones de pago (no existe en 1.7)
        if (version_compare(_PS_VERSION_, '8.0.0', '>=')) {
            $hooks[] = 'actionPresentPaymentOptions';
        }

        // Actualizaciones: aviso diario y, en 8.1+, pestaña nativa "Actualizaciones"
        return array_merge($hooks, $this->getUpdater()->getHooks());
    }

    /**
     * Autorreparación: si se ha actualizado por FTP sin reinstalar.
     */
    protected function selfRepair()
    {
        $this->createTable();

        foreach ($this->getExpectedHooks() as $hook) {
            if (!$this->isRegisteredInHook($hook)) {
                $this->registerHook($hook);
            }
        }

        if (Configuration::get('JOSRABP_DUR_UNIT') === false) {
            Configuration::updateValue('JOSRABP_DUR_UNIT', 'day');
            Configuration::updateValue('JOSRABP_DUR_VALUE', 30);
        }

        if (Configuration::get('JOSRABP_ALL') === false) {
            Configuration::updateValue('JOSRABP_ALL', 0);
        }
    }

    protected function getDefaultMessage()
    {
        return 'Tu solicitud de financiación no fue aprobada, por eso este método de pago no está disponible ahora mismo. Por favor, elige otro método de pago para completar tu pedido.';
    }

    /* ------------------------------------------------------------------ */
    /* Registro de denegaciones                                            */
    /* ------------------------------------------------------------------ */

    public function hookActionOrderStatusPostUpdate($params)
    {
        if (empty($params['id_order']) || !isset($params['newOrderStatus'])) {
            return;
        }

        $state = $params['newOrderStatus'];
        $idState = is_object($state) ? (int) $state->id : (int) $state;

        $this->processDenied((int) $params['id_order'], $idState);
    }

    public function hookActionObjectOrderHistoryAddAfter($params)
    {
        if (!isset($params['object']) || !is_object($params['object'])) {
            return;
        }

        $history = $params['object'];
        $this->processDenied((int) $history->id_order, (int) $history->id_order_state);
    }

    /**
     * Si el pedido es del módulo vigilado y el estado es de "denegado",
     * bloquea al cliente (o renueva su bloqueo). No toca el pedido.
     */
    protected function processDenied($idOrder, $idState)
    {
        if (!$idOrder || !$idState || !Configuration::get('JOSRABP_ENABLED')) {
            return;
        }

        $key = $idOrder . '-' . $idState;
        if (isset(self::$processed[$key])) {
            return;
        }
        self::$processed[$key] = true;

        if (!in_array($idState, $this->getDeniedStates())) {
            return;
        }

        $order = new Order($idOrder);
        if (!Validate::isLoadedObject($order)) {
            return;
        }

        $moduleName = Tools::strtolower(trim((string) $order->module));
        if ($moduleName === '' || !in_array($moduleName, $this->getWatchedModules())) {
            return;
        }

        $customer = new Customer((int) $order->id_customer);
        $email = Validate::isLoadedObject($customer) ? Tools::strtolower(trim($customer->email)) : '';
        if ($email === '' && !(int) $order->id_customer) {
            return;
        }

        $idShop = (int) $order->id_shop ? (int) $order->id_shop : (int) $this->context->shop->id;
        $now = date('Y-m-d H:i:s');
        $dateEnd = $this->computeDateEnd();
        $db = Db::getInstance();

        $existing = $db->getRow('
            SELECT * FROM `' . _DB_PREFIX_ . self::TABLE . '`
            WHERE `id_shop` = ' . (int) $idShop . '
              AND `module_name` = \'' . pSQL($moduleName) . '\'
              AND (' . ($email !== '' ? '`email` = \'' . pSQL($email) . '\' OR ' : '') . '(`id_customer` = ' . (int) $order->id_customer . ' AND `id_customer` > 0))
            ORDER BY `id_block` DESC');

        $data = array(
            'id_customer' => (int) $order->id_customer,
            'id_order' => (int) $idOrder,
            'module_name' => pSQL($moduleName),
            'active' => 1,
            'date_upd' => pSQL($now),
            'date_end' => $dateEnd === null ? null : pSQL($dateEnd),
        );

        // Con $null_values = true una cadena vacía se guardaría como NULL: el email solo se pone si existe
        if ($email !== '') {
            $data['email'] = pSQL($email);
        }

        if ($existing) {
            // El mismo pedido ya registrado (los dos hooks saltan a la vez): no contar dos veces
            if ((int) $existing['id_order'] === (int) $idOrder && (int) $existing['active'] === 1) {
                return;
            }
            $data['denials'] = (int) $existing['denials'] + 1;
            $db->update(self::TABLE, $data, '`id_block` = ' . (int) $existing['id_block'], 0, true);
        } else {
            $data['id_shop'] = (int) $idShop;
            $data['denials'] = 1;
            $data['date_add'] = pSQL($now);
            $db->insert(self::TABLE, $data, true);
        }

        unset(self::$blockCache[$idShop . '-' . (int) $order->id_customer]);
    }

    /**
     * Fecha de fin según la configuración, en la zona horaria de la tienda.
     * null = permanente.
     */
    protected function computeDateEnd()
    {
        $unit = Configuration::get('JOSRABP_DUR_UNIT');
        $value = (int) Configuration::get('JOSRABP_DUR_VALUE');

        $seconds = array('minute' => 60, 'hour' => 3600, 'day' => 86400);
        if ($unit === 'permanent' || !isset($seconds[$unit]) || $value < 1) {
            return null;
        }

        return date('Y-m-d H:i:s', time() + ($value * $seconds[$unit]));
    }

    protected function getDeniedStates()
    {
        $raw = (string) Configuration::get('JOSRABP_STATES');
        if ($raw === '') {
            return array();
        }

        return array_values(array_filter(array_map('intval', explode(',', $raw))));
    }

    /**
     * Módulos de pago vigilados (en 1.0.0 era uno solo: el valor sigue siendo compatible).
     */
    protected function getWatchedModules()
    {
        $list = array();
        foreach (explode(',', (string) Configuration::get('JOSRABP_MODULE')) as $name) {
            $name = Tools::strtolower(trim($name));
            if ($name !== '' && !in_array($name, $list)) {
                $list[] = $name;
            }
        }

        return $list;
    }

    /* ------------------------------------------------------------------ */
    /* Checkout: ocultar el método y avisar                                */
    /* ------------------------------------------------------------------ */

    /**
     * Módulos de pago bloqueados ahora mismo para el cliente del carrito.
     * Array vacío si no tiene ningún bloqueo vigente.
     */
    protected function getBlockedModules()
    {
        $idCustomer = 0;
        if (isset($this->context->cart) && Validate::isLoadedObject($this->context->cart)) {
            $idCustomer = (int) $this->context->cart->id_customer;
        }
        if (!$idCustomer && isset($this->context->customer) && Validate::isLoadedObject($this->context->customer)) {
            $idCustomer = (int) $this->context->customer->id;
        }

        return $this->getBlockedModulesForCustomer($idCustomer);
    }

    /**
     * Módulos bloqueados para un cliente concreto (por id y por su email).
     */
    protected function getBlockedModulesForCustomer($idCustomer)
    {
        $idCustomer = (int) $idCustomer;
        $watched = $this->getWatchedModules();
        if (!$idCustomer || !Configuration::get('JOSRABP_ENABLED') || !$watched) {
            return array();
        }

        $idShop = (int) $this->context->shop->id;
        $cacheKey = $idShop . '-' . $idCustomer;
        if (array_key_exists($cacheKey, self::$blockCache)) {
            return self::$blockCache[$cacheKey];
        }

        $email = '';
        if (isset($this->context->customer) && is_object($this->context->customer) && (int) $this->context->customer->id === $idCustomer) {
            $email = $this->context->customer->email;
        } else {
            $customer = new Customer($idCustomer);
            if (Validate::isLoadedObject($customer)) {
                $email = $customer->email;
            }
        }
        $email = Tools::strtolower(trim((string) $email));

        $rows = Db::getInstance()->executeS('
            SELECT DISTINCT `module_name` FROM `' . _DB_PREFIX_ . self::TABLE . '`
            WHERE `id_shop` = ' . (int) $idShop . '
              AND `active` = 1
              AND (`date_end` IS NULL OR `date_end` > \'' . pSQL(date('Y-m-d H:i:s')) . '\')
              AND (`id_customer` = ' . (int) $idCustomer . ($email !== '' ? ' OR `email` = \'' . pSQL($email) . '\'' : '') . ')');

        $blocked = array();
        if ($rows) {
            foreach ($rows as $row) {
                $name = Tools::strtolower((string) $row['module_name']);
                // Solo cuentan los módulos que siguen vigilados en la configuración
                if (in_array($name, $watched) && !in_array($name, $blocked)) {
                    $blocked[] = $name;
                }
            }
        }

        // Opción: una denegación en cualquiera bloquea todos los vigilados
        if ($blocked && Configuration::get('JOSRABP_ALL')) {
            $blocked = $watched;
        }

        self::$blockCache[$cacheKey] = $blocked;

        return $blocked;
    }

    /**
     * Excluye los módulos bloqueados de los hooks de pago SOLO en esta petición.
     *
     * Usa las excepciones por controlador que PrestaShop ya consulta en
     * Hook::exec() (caché en memoria "exceptionsCache"). No escribe nada en
     * la base de datos y funciona igual en 1.6, 1.7, 8 y 9.
     */
    protected function excludeBlockedModuleFromPaymentHooks()
    {
        $blocked = $this->getBlockedModules();
        if (!$blocked) {
            return;
        }

        $moduleIds = array();
        foreach ($blocked as $name) {
            $idModule = (int) Module::getModuleIdByName($name);
            if ($idModule) {
                $moduleIds[] = $idModule;
            }
        }
        if (!$moduleIds) {
            return;
        }

        $controllers = $this->getCurrentControllerNames();

        // Carga la caché de excepciones si aún no está en memoria
        Module::getExceptionsStatic($moduleIds[0], 0);
        $cache = Cache::retrieve('exceptionsCache');
        if (!is_array($cache)) {
            $cache = array();
        }

        $shopIds = Shop::getContextListShopID();
        foreach ($this->getPaymentHookIds() as $idHook) {
            foreach ($moduleIds as $idModule) {
                $key = (int) $idHook . '-' . $idModule;
                if (!isset($cache[$key])) {
                    $cache[$key] = array();
                }
                foreach ($shopIds as $idShop) {
                    if (!isset($cache[$key][$idShop])) {
                        $cache[$key][$idShop] = array();
                    }
                    foreach ($controllers as $controllerName) {
                        if (!in_array($controllerName, $cache[$key][$idShop])) {
                            $cache[$key][$idShop][] = $controllerName;
                        }
                    }
                }
            }
        }

        Cache::store('exceptionsCache', $cache);
    }

    /**
     * Nombres del controlador actual tal y como los compara Hook::exec().
     *
     * En 1.7, 8 y 9 el núcleo usa controller_name y, si no existe, php_self, y en los
     * controladores de módulo le antepone "module-<módulo>-". Un ModuleFrontController
     * no tiene ni controller_name ni php_self, así que el núcleo compara literalmente
     * "module-<módulo>-" (con el final vacío): es el caso de checkouts propios como
     * josracheckout. En 1.6 se usa el nombre del Dispatcher. Se añaden todas las formas.
     */
    protected function getCurrentControllerNames()
    {
        $names = array();
        $controller = $this->context->controller;

        // Valor exacto que calcula Hook::exec() en 1.7, 8 y 9 (puede ser vacío)
        $exact = '';
        if ($controller) {
            if (isset($controller->controller_name)) {
                $exact = (string) $controller->controller_name;
            } elseif (isset($controller->php_self)) {
                $exact = (string) $controller->php_self;
            }
        }
        $names[] = $exact;

        if ($controller) {
            if (isset($controller->controller_name) && $controller->controller_name) {
                $names[] = (string) $controller->controller_name;
            }
            if (isset($controller->php_self) && $controller->php_self) {
                $names[] = (string) $controller->php_self;
            }
        }

        // 1.6
        $dispatched = Dispatcher::getInstance()->getController();
        if ($dispatched) {
            $names[] = (string) $dispatched;
        }

        $names = array_values(array_unique($names));

        if ($controller && isset($controller->module) && is_object($controller->module) && Validate::isLoadedObject($controller->module)) {
            foreach ($names as $name) {
                $names[] = 'module-' . $controller->module->name . '-' . $name;
            }
        }

        return array_values(array_unique($names));
    }

    protected function getPaymentHookIds()
    {
        if (self::$paymentHookIds === null) {
            $quoted = array();
            foreach (self::$paymentHookNames as $name) {
                $quoted[] = '\'' . pSQL($name) . '\'';
            }
            $rows = Db::getInstance()->executeS('
                SELECT `id_hook` FROM `' . _DB_PREFIX_ . 'hook`
                WHERE `name` IN (' . implode(',', $quoted) . ')');

            self::$paymentHookIds = array();
            if ($rows) {
                foreach ($rows as $row) {
                    self::$paymentHookIds[] = (int) $row['id_hook'];
                }
            }
        }

        return self::$paymentHookIds;
    }

    protected function getMessage()
    {
        $message = Configuration::get('JOSRABP_MESSAGE', (int) $this->context->language->id);
        if (!$message) {
            $message = $this->getDefaultMessage();
        }

        return $message;
    }

    /**
     * Freno final, válido con cualquier checkout (nativo, de un paso, josracheckout...):
     * si el navegador llega a un controlador de un módulo de pago bloqueado para el
     * cliente del carrito, se le devuelve al checkout ANTES de que ese módulo haga nada
     * (Aplazame crea el pedido en su controlador "redirect", en postProcess).
     *
     * Hace falta porque algunos checkouts de un paso no crean el cliente invitado hasta
     * pulsar "Pagar": hasta ese momento no se sabe quién es y no se puede ocultar el método.
     *
     * Solo actúa con un carrito con productos y sin pedido, así que no afecta a las
     * notificaciones servidor a servidor del módulo de pago (no llevan la cookie del cliente)
     * ni a la vuelta del cliente tras un pedido ya creado.
     */
    protected function guardBlockedModuleController($moduleName, $cart)
    {
        $moduleName = Tools::strtolower(trim((string) $moduleName));
        if ($moduleName === '' || !in_array($moduleName, $this->getWatchedModules())) {
            return;
        }

        if (!is_object($cart) || !Validate::isLoadedObject($cart) || !(int) $cart->id_customer) {
            return;
        }

        if ($cart->orderExists() || !$cart->nbProducts()) {
            return;
        }

        if (!in_array($moduleName, $this->getBlockedModulesForCustomer((int) $cart->id_customer))) {
            return;
        }

        $link = (isset($this->context->link) && is_object($this->context->link)) ? $this->context->link : new Link();
        Tools::redirect($link->getPageLink('order', true));
    }

    /**
     * Se ejecuta antes de arrancar el controlador. Aquí aún no está el carrito en el
     * contexto, así que se lee de la cookie.
     */
    public function hookActionDispatcher($params)
    {
        if (empty($params['is_module']) || !Configuration::get('JOSRABP_ENABLED')) {
            return;
        }
        if (isset($params['controller_type']) && (int) $params['controller_type'] !== (int) Dispatcher::FC_FRONT) {
            return;
        }

        $moduleName = (string) Tools::getValue('module');
        if (!in_array(Tools::strtolower($moduleName), $this->getWatchedModules())) {
            return;
        }

        $cookie = isset($this->context->cookie) ? $this->context->cookie : null;
        if (!$cookie || empty($cookie->id_cart)) {
            return;
        }

        $this->guardBlockedModuleController($moduleName, new Cart((int) $cookie->id_cart));
    }

    public function hookActionFrontControllerSetMedia($params)
    {
        // Respaldo del freno por si actionDispatcher no llegó a ejecutarse
        $controller = $this->context->controller;
        if ($controller && isset($controller->module) && is_object($controller->module) && !empty($controller->module->name)) {
            $this->guardBlockedModuleController($controller->module->name, $this->context->cart);
        }

        $blocked = $this->getBlockedModules();
        if (!$blocked) {
            return;
        }

        $this->excludeBlockedModuleFromPaymentHooks();

        // Respaldo en el navegador para checkouts de terceros que pintan los pagos a su manera
        Media::addJsDef(array(
            'josrabp' => array(
                'modules' => $blocked,
                'message' => $this->getMessage(),
            ),
        ));

        if (method_exists($this->context->controller, 'registerJavascript')) {
            $this->context->controller->registerJavascript(
                'module-josrabloqueopago-front',
                'modules/' . $this->name . '/views/js/front.js',
                array('position' => 'bottom', 'priority' => 200)
            );
        } else {
            $this->context->controller->addJS($this->_path . 'views/js/front.js');
        }
    }

    /**
     * 1.7, 8 y 9: PaymentOptionsFinder ejecuta displayPaymentEU justo antes
     * que paymentOptions. Se aprovecha para excluir el módulo en el último
     * momento (cubre también peticiones AJAX). Devuelve un array vacío, que
     * el núcleo descarta sin añadir ninguna opción de pago.
     */
    public function hookDisplayPaymentEU($params)
    {
        $this->excludeBlockedModuleFromPaymentHooks();

        return array();
    }

    /**
     * 8 y 9: filtro oficial de opciones de pago.
     */
    public function hookActionPresentPaymentOptions($params)
    {
        $blocked = $this->getBlockedModules();
        if (!$blocked || !isset($params['paymentOptions']) || !is_array($params['paymentOptions'])) {
            return;
        }

        foreach (array_keys($params['paymentOptions']) as $key) {
            if (in_array(Tools::strtolower((string) $key), $blocked)) {
                unset($params['paymentOptions'][$key]);
            }
        }
    }

    /**
     * Aviso en el paso de pago. En 1.6 este hook se ejecuta antes que
     * displayPayment, así que también excluye el módulo ahí.
     */
    public function hookDisplayPaymentTop($params)
    {
        if (!$this->getBlockedModules()) {
            return '';
        }

        $this->excludeBlockedModuleFromPaymentHooks();

        if (self::$noticeShown) {
            return '';
        }
        self::$noticeShown = true;

        $this->context->smarty->assign(array(
            'josrabp_message' => $this->getMessage(),
        ));

        return $this->display(__FILE__, 'views/templates/hook/payment_notice.tpl');
    }

    /* ------------------------------------------------------------------ */
    /* Configuración                                                       */
    /* ------------------------------------------------------------------ */

    /* ------------------------------------------------------------------ */
    /* Actualizaciones                                                     */
    /* ------------------------------------------------------------------ */

    public function getUpdater()
    {
        return new JosrabloqueopagoUpdater($this);
    }

    /**
     * Aviso diario al servidor de actualizaciones (solo en el back-office).
     */
    public function hookActionAdminControllerSetMedia($params)
    {
        $this->getUpdater()->maybePing();
    }

    /**
     * PS 8.1+: la versión nueva aparece en Módulos > Gestor de módulos > Actualizaciones.
     */
    public function hookActionListModules($params)
    {
        return $this->getUpdater()->getNativeModuleList();
    }

    public function getContent()
    {
        $this->selfRepair();

        $updater = $this->getUpdater();
        $output = $updater->processRequest();
        $table = self::TABLE;
        $baseUrl = $this->getConfigUrl();

        // Activar / desactivar un bloqueo desde el listado
        if (Tools::isSubmit('status' . $table) && (int) Tools::getValue('id_block')) {
            Db::getInstance()->execute('
                UPDATE `' . _DB_PREFIX_ . $table . '`
                SET `active` = 1 - `active`, `date_upd` = \'' . pSQL(date('Y-m-d H:i:s')) . '\'
                WHERE `id_block` = ' . (int) Tools::getValue('id_block'));
            Tools::redirectAdmin($baseUrl . '&josrabp_msg=status');
        }

        // Borrar un registro
        if (Tools::isSubmit('delete' . $table) && (int) Tools::getValue('id_block')) {
            Db::getInstance()->delete($table, '`id_block` = ' . (int) Tools::getValue('id_block'));
            Tools::redirectAdmin($baseUrl . '&josrabp_msg=deleted');
        }

        if (Tools::isSubmit('submitJosrabpPurge')) {
            $count = $this->purgeExpired();
            Tools::redirectAdmin($baseUrl . '&josrabp_msg=purged&josrabp_n=' . (int) $count);
        }

        if (Tools::isSubmit('submitJosrabpConfig')) {
            $output .= $this->processConfig();
        }

        switch (Tools::getValue('josrabp_msg')) {
            case 'status':
                $output .= $this->displayConfirmation($this->l('Estado del bloqueo actualizado.'));
                break;
            case 'deleted':
                $output .= $this->displayConfirmation($this->l('Registro eliminado: ese cliente ya puede volver a usar el método de pago.'));
                break;
            case 'purged':
                $output .= $this->displayConfirmation(sprintf($this->l('Limpieza hecha: %d registros caducados o desbloqueados eliminados.'), (int) Tools::getValue('josrabp_n')));
                break;
        }

        $updateInfo = $updater->getInfo();
        $updatePanel = $updater->renderPanel();

        $output .= $this->renderWarnings();
        if (!empty($updateInfo['update_available'])) {
            $output .= $updatePanel;
        }
        $output .= $this->renderHelp();
        $output .= $this->renderConfigForm();
        $output .= $this->renderBlockList();
        $output .= $this->renderPurgeForm();
        if (empty($updateInfo['update_available'])) {
            $output .= $updatePanel;
        }

        return $output;
    }

    /**
     * URL completa de la configuración del módulo en el back-office.
     *
     * En PS 8/9 la configuración se abre por ruta Symfony
     * (…/index.php/improve/modules/manage/action/configure/<módulo>), así que una
     * dirección relativa o AdminController::$currentIndex acaba en
     * …/configure/index.php y da 404. Por eso siempre URL completa:
     * dominio + __PS_BASE_URI__ + carpeta admin + index.php?controller=AdminModules.
     */
    public function getAdminModuleUrl($withToken = true)
    {
        $adminDir = defined('_PS_ADMIN_DIR_') ? basename(_PS_ADMIN_DIR_) : '';
        $url = Tools::getShopDomainSsl(true) . __PS_BASE_URI__ . ($adminDir !== '' ? $adminDir . '/' : '')
            . 'index.php?controller=AdminModules&configure=' . $this->name;

        return $withToken ? $url . '&token=' . Tools::getAdminTokenLite('AdminModules') : $url;
    }

    protected function getConfigUrl()
    {
        return $this->getAdminModuleUrl(true);
    }

    protected function processConfig()
    {
        $errors = array();

        $enabled = (int) Tools::getValue('JOSRABP_ENABLED');
        $all = (int) Tools::getValue('JOSRABP_ALL');
        $postedModules = Tools::getValue('JOSRABP_MODULE');
        if (!is_array($postedModules)) {
            $postedModules = array();
        }
        $modules = array();
        foreach ($postedModules as $name) {
            $name = Tools::strtolower(trim((string) $name));
            if ($name !== '' && Validate::isModuleName($name) && !in_array($name, $modules)) {
                $modules[] = $name;
            }
        }
        $unit = (string) Tools::getValue('JOSRABP_DUR_UNIT');
        $value = trim((string) Tools::getValue('JOSRABP_DUR_VALUE'));

        $states = Tools::getValue('JOSRABP_STATES');
        if (!is_array($states)) {
            $states = array();
        }
        $states = array_values(array_unique(array_filter(array_map('intval', $states))));

        if (!$modules) {
            $errors[] = $this->l('Elige al menos un módulo de pago para vigilar.');
        }

        if (!in_array($unit, array('minute', 'hour', 'day', 'permanent'))) {
            $errors[] = $this->l('La unidad de duración no es válida.');
        }

        if ($unit !== 'permanent' && (!ctype_digit($value) || (int) $value < 1)) {
            $errors[] = $this->l('La duración del bloqueo debe ser un número entero mayor que 0 (o elige "Permanente").');
        }

        if ($errors) {
            return $this->displayError(implode('<br>', $errors));
        }

        Configuration::updateValue('JOSRABP_ENABLED', $enabled ? 1 : 0);
        Configuration::updateValue('JOSRABP_MODULE', implode(',', $modules));
        Configuration::updateValue('JOSRABP_ALL', $all ? 1 : 0);
        Configuration::updateValue('JOSRABP_STATES', implode(',', $states));
        Configuration::updateValue('JOSRABP_DUR_UNIT', $unit);
        if ($unit !== 'permanent') {
            Configuration::updateValue('JOSRABP_DUR_VALUE', (int) $value);
        }

        $messages = array();
        foreach (Language::getLanguages(false) as $lang) {
            $text = trim((string) Tools::getValue('JOSRABP_MESSAGE_' . (int) $lang['id_lang']));
            $messages[(int) $lang['id_lang']] = $text !== '' ? $text : $this->getDefaultMessage();
        }
        Configuration::updateValue('JOSRABP_MESSAGE', $messages);

        return $this->displayConfirmation($this->l('Configuración guardada. Los cambios de duración se aplican a los bloqueos nuevos; los ya existentes conservan su fecha de fin.'));
    }

    protected function renderWarnings()
    {
        $warnings = array();

        if (!$this->getDeniedStates()) {
            $warnings[] = $this->l('No has elegido ningún estado de "crédito denegado": el módulo no bloqueará a nadie hasta que marques al menos uno.');
        }

        foreach ($this->getWatchedModules() as $module) {
            if (!Module::getModuleIdByName($module)) {
                $warnings[] = sprintf($this->l('El módulo "%s" no está instalado. Su bloqueo no tendrá efecto hasta que lo esté.'), $module);
            } elseif (!Module::isEnabled($module)) {
                $warnings[] = sprintf($this->l('El módulo "%s" está desactivado en esta tienda, así que ahora mismo no aparece en el checkout para nadie.'), $module);
            }
        }

        if (!Configuration::get('JOSRABP_ENABLED')) {
            $warnings[] = $this->l('El bloqueo está desactivado: no se registran denegaciones nuevas y nadie queda bloqueado.');
        }

        return $warnings ? $this->displayWarning(implode('<br>', $warnings)) : '';
    }

    protected function renderHelp()
    {
        $html = '<div class="alert alert-info">'
            . '<p><strong>' . $this->l('Cómo funciona') . '</strong></p>'
            . '<p>' . $this->l('1. Cuando un pedido pagado con uno de los módulos vigilados pasa a uno de los estados de "denegado" que marques, el cliente queda bloqueado para ese método de pago (o para todos los vigilados, si activas esa opción). Se identifica por cliente y por email, así que también funciona si compra como invitado.') . '</p>'
            . '<p>' . $this->l('2. Mientras el bloqueo esté vigente, en el paso de pago no le aparece ese método y ve el aviso que escribas aquí. El resto de métodos de pago siguen igual.') . '</p>'
            . '<p>' . $this->l('Funciona con cualquier checkout. Si el checkout no crea el cliente invitado hasta pulsar "Pagar" (algunos de un paso), al pagar con el método bloqueado se le devuelve al checkout antes de que se cree ningún pedido, ya con el método oculto y el aviso.') . '</p>'
            . '<p>' . $this->l('3. Al terminar el plazo, el método vuelve a aparecer solo, sin cron. Si le vuelven a denegar, el bloqueo se renueva desde ese momento.') . '</p>'
            . '<p>' . $this->l('4. El módulo no toca los pedidos: no los cancela, no los borra ni les cambia el estado.') . '</p>'
            . '</div>';

        return $html;
    }

    protected function renderConfigForm()
    {
        $idLang = (int) $this->context->language->id;

        $states = array();
        foreach (OrderState::getOrderStates($idLang) as $state) {
            $states[] = array(
                'id' => (int) $state['id_order_state'],
                'name' => $state['name'] . ' (ID ' . (int) $state['id_order_state'] . ')',
            );
        }

        $modules = array();
        foreach ($this->getPaymentModulesList() as $name) {
            $modules[] = array('id' => $name, 'name' => $name);
        }

        $units = array(
            array('id' => 'minute', 'name' => $this->l('Minutos')),
            array('id' => 'hour', 'name' => $this->l('Horas')),
            array('id' => 'day', 'name' => $this->l('Días')),
            array('id' => 'permanent', 'name' => $this->l('Permanente (hasta que lo desbloquees a mano)')),
        );

        $switchValues = array(
            array('id' => 'active_on', 'value' => 1, 'label' => $this->l('Sí')),
            array('id' => 'active_off', 'value' => 0, 'label' => $this->l('No')),
        );

        $form = array(
            'form' => array(
                'legend' => array(
                    'title' => $this->l('Configuración'),
                    'icon' => 'icon-cogs',
                ),
                'input' => array(
                    array(
                        'type' => 'switch',
                        'label' => $this->l('Activar bloqueo'),
                        'name' => 'JOSRABP_ENABLED',
                        'is_bool' => true,
                        'values' => $switchValues,
                        'desc' => $this->l('Desactivado, el módulo no registra denegaciones ni oculta nada.'),
                    ),
                    array(
                        'type' => 'select',
                        'label' => $this->l('Módulos de pago a vigilar y bloquear'),
                        'name' => 'JOSRABP_MODULE[]',
                        'multiple' => true,
                        'size' => 8,
                        'options' => array('query' => $modules, 'id' => 'id', 'name' => 'name'),
                        'desc' => $this->l('Puedes marcar varios (Aplazame, otras financieras...). Usa Ctrl (o Cmd en Mac) para marcar varios.'),
                    ),
                    array(
                        'type' => 'switch',
                        'label' => $this->l('Una denegación bloquea todos los marcados'),
                        'name' => 'JOSRABP_ALL',
                        'is_bool' => true,
                        'values' => $switchValues,
                        'desc' => $this->l('No: solo se oculta el método que le denegó. Sí: si le deniega uno, se le ocultan todos los módulos marcados arriba.'),
                    ),
                    array(
                        'type' => 'select',
                        'label' => $this->l('Estados que cuentan como "crédito denegado"'),
                        'name' => 'JOSRABP_STATES[]',
                        'multiple' => true,
                        'size' => 10,
                        'options' => array('query' => $states, 'id' => 'id', 'name' => 'name'),
                        'desc' => $this->l('Marca el estado o estados a los que pasa el pedido cuando se deniega la financiación. Usa Ctrl (o Cmd en Mac) para marcar varios.'),
                    ),
                    array(
                        'type' => 'text',
                        'label' => $this->l('Duración del bloqueo'),
                        'name' => 'JOSRABP_DUR_VALUE',
                        'class' => 'fixed-width-sm',
                        'desc' => $this->l('Cantidad. Se ignora si eliges "Permanente".'),
                    ),
                    array(
                        'type' => 'select',
                        'label' => $this->l('Unidad'),
                        'name' => 'JOSRABP_DUR_UNIT',
                        'options' => array('query' => $units, 'id' => 'id', 'name' => 'name'),
                        'desc' => $this->l('Ejemplos: 30 minutos, 12 horas, 90 días o permanente.'),
                    ),
                    array(
                        'type' => 'textarea',
                        'label' => $this->l('Aviso para el cliente en el checkout'),
                        'name' => 'JOSRABP_MESSAGE',
                        'lang' => true,
                        'rows' => 4,
                        'cols' => 60,
                        'desc' => $this->l('Se muestra en el paso de pago mientras el cliente esté bloqueado.'),
                    ),
                ),
                'submit' => array(
                    'title' => $this->l('Guardar'),
                ),
            ),
        );

        $fieldsValue = array(
            'JOSRABP_ENABLED' => (int) Configuration::get('JOSRABP_ENABLED'),
            'JOSRABP_MODULE[]' => $this->getWatchedModules(),
            'JOSRABP_ALL' => (int) Configuration::get('JOSRABP_ALL'),
            'JOSRABP_STATES[]' => $this->getDeniedStates(),
            'JOSRABP_DUR_VALUE' => (int) Configuration::get('JOSRABP_DUR_VALUE'),
            'JOSRABP_DUR_UNIT' => (string) Configuration::get('JOSRABP_DUR_UNIT'),
            'JOSRABP_MESSAGE' => array(),
        );
        foreach (Language::getLanguages(false) as $lang) {
            $fieldsValue['JOSRABP_MESSAGE'][(int) $lang['id_lang']] = (string) Configuration::get('JOSRABP_MESSAGE', (int) $lang['id_lang']);
        }

        // Si se ha enviado con errores, se mantienen los valores enviados
        if (Tools::isSubmit('submitJosrabpConfig')) {
            $fieldsValue['JOSRABP_ENABLED'] = (int) Tools::getValue('JOSRABP_ENABLED');
            $postedModules = Tools::getValue('JOSRABP_MODULE');
            $fieldsValue['JOSRABP_MODULE[]'] = is_array($postedModules) ? $postedModules : array();
            $fieldsValue['JOSRABP_ALL'] = (int) Tools::getValue('JOSRABP_ALL');
            $posted = Tools::getValue('JOSRABP_STATES');
            $fieldsValue['JOSRABP_STATES[]'] = is_array($posted) ? array_map('intval', $posted) : array();
            $fieldsValue['JOSRABP_DUR_VALUE'] = (string) Tools::getValue('JOSRABP_DUR_VALUE');
            $fieldsValue['JOSRABP_DUR_UNIT'] = (string) Tools::getValue('JOSRABP_DUR_UNIT');
            foreach (Language::getLanguages(false) as $lang) {
                $fieldsValue['JOSRABP_MESSAGE'][(int) $lang['id_lang']] = (string) Tools::getValue('JOSRABP_MESSAGE_' . (int) $lang['id_lang']);
            }
        }

        $helper = new HelperForm();
        $helper->module = $this;
        $helper->name_controller = $this->name;
        $helper->show_toolbar = false;
        $helper->table = $this->name;
        $helper->token = Tools::getAdminTokenLite('AdminModules');
        $helper->currentIndex = $this->getAdminModuleUrl(false);
        $helper->default_form_language = (int) Configuration::get('PS_LANG_DEFAULT');
        $helper->allow_employee_form_lang = (int) Configuration::get('PS_BO_ALLOW_EMPLOYEE_FORM_LANG');
        $helper->submit_action = 'submitJosrabpConfig';
        $helper->tpl_vars = array(
            'fields_value' => $fieldsValue,
            'languages' => $this->context->controller->getLanguages(),
            'id_language' => $idLang,
        );

        return $helper->generateForm(array($form));
    }

    /**
     * Módulos enganchados a algún hook de pago (activos o no), más los configurados.
     */
    protected function getPaymentModulesList()
    {
        $quoted = array();
        foreach (self::$paymentHookNames as $name) {
            $quoted[] = '\'' . pSQL($name) . '\'';
        }

        $rows = Db::getInstance()->executeS('
            SELECT DISTINCT m.`name`
            FROM `' . _DB_PREFIX_ . 'module` m
            INNER JOIN `' . _DB_PREFIX_ . 'hook_module` hm ON hm.`id_module` = m.`id_module`
            INNER JOIN `' . _DB_PREFIX_ . 'hook` h ON h.`id_hook` = hm.`id_hook`
            WHERE h.`name` IN (' . implode(',', $quoted) . ')
              AND m.`name` <> \'' . pSQL($this->name) . '\'
            ORDER BY m.`name` ASC');

        $list = array();
        if ($rows) {
            foreach ($rows as $row) {
                $list[] = Tools::strtolower($row['name']);
            }
        }

        foreach (array_merge(array('aplazame'), $this->getWatchedModules()) as $extra) {
            if ($extra !== '' && !in_array($extra, $list)) {
                array_unshift($list, $extra);
            }
        }

        return array_values(array_unique($list));
    }

    protected function renderBlockList()
    {
        $table = self::TABLE;
        $rows = Db::getInstance()->executeS('
            SELECT * FROM `' . _DB_PREFIX_ . $table . '`
            WHERE `id_shop` = ' . (int) $this->context->shop->id . '
            ORDER BY `date_upd` DESC
            LIMIT 500');

        $now = time();
        $list = array();
        if ($rows) {
            foreach ($rows as $row) {
                $end = $row['date_end'] ? strtotime($row['date_end']) : null;

                if (!(int) $row['active']) {
                    $status = $this->l('Desbloqueado a mano');
                } elseif ($end === null) {
                    $status = $this->l('Vigente');
                } elseif ($end > $now) {
                    $status = $this->l('Vigente');
                } else {
                    $status = $this->l('Caducado');
                }

                $list[] = array(
                    'id_block' => (int) $row['id_block'],
                    'customer' => $this->getCustomerLabel((int) $row['id_customer']),
                    'email' => $row['email'],
                    'module_name' => $row['module_name'],
                    'id_order' => (int) $row['id_order'],
                    'denials' => (int) $row['denials'],
                    'date_add' => $this->formatDate($row['date_add']),
                    'date_upd' => $this->formatDate($row['date_upd']),
                    'date_end' => $end === null ? $this->l('Permanente') : $this->formatDate($row['date_end']),
                    'status_txt' => $status,
                    'active' => (int) $row['active'],
                );
            }
        }

        $fields = array(
            'id_block' => array('title' => $this->l('ID'), 'class' => 'fixed-width-xs', 'search' => false, 'orderby' => false),
            'customer' => array('title' => $this->l('Cliente'), 'search' => false, 'orderby' => false),
            'email' => array('title' => $this->l('Email'), 'search' => false, 'orderby' => false),
            'module_name' => array('title' => $this->l('Método'), 'search' => false, 'orderby' => false),
            'id_order' => array('title' => $this->l('Último pedido denegado'), 'search' => false, 'orderby' => false),
            'denials' => array('title' => $this->l('Denegaciones'), 'class' => 'fixed-width-xs', 'search' => false, 'orderby' => false),
            'date_add' => array('title' => $this->l('Primer bloqueo'), 'search' => false, 'orderby' => false),
            'date_upd' => array('title' => $this->l('Última actualización'), 'search' => false, 'orderby' => false),
            'date_end' => array('title' => $this->l('Fin del bloqueo'), 'search' => false, 'orderby' => false),
            'status_txt' => array('title' => $this->l('Estado'), 'search' => false, 'orderby' => false),
            'active' => array('title' => $this->l('Bloqueo activo'), 'active' => 'status', 'type' => 'bool', 'align' => 'center', 'search' => false, 'orderby' => false),
        );

        $helper = new HelperList();
        $helper->module = $this;
        $helper->shopLinkType = '';
        $helper->simple_header = true;
        $helper->show_toolbar = false;
        $helper->no_link = true;
        $helper->actions = array('delete');
        $helper->identifier = 'id_block';
        $helper->table = $table;
        $helper->title = $this->l('Clientes bloqueados') . ' (' . count($list) . ')';
        $helper->token = Tools::getAdminTokenLite('AdminModules');
        $helper->currentIndex = $this->getAdminModuleUrl(false);
        $helper->listTotal = count($list);

        $intro = '<div class="alert alert-info">'
            . $this->l('Pulsa el icono de "Bloqueo activo" para desbloquear (o volver a bloquear) a un cliente. Eliminar el registro también lo desbloquea.')
            . '</div>';

        return $intro . $helper->generateList($list, $fields);
    }

    protected function renderPurgeForm()
    {
        $form = array(
            'form' => array(
                'legend' => array(
                    'title' => $this->l('Mantenimiento'),
                    'icon' => 'icon-trash',
                ),
                'input' => array(),
                'description' => $this->l('Elimina del listado los bloqueos caducados y los desbloqueados a mano. Los bloqueos vigentes no se tocan.'),
                'submit' => array(
                    'title' => $this->l('Limpiar caducados y desbloqueados'),
                    'icon' => 'process-icon-eraser',
                ),
            ),
        );

        $helper = new HelperForm();
        $helper->module = $this;
        $helper->name_controller = $this->name . '_purge';
        $helper->show_toolbar = false;
        $helper->table = $this->name . '_purge';
        $helper->token = Tools::getAdminTokenLite('AdminModules');
        $helper->currentIndex = $this->getAdminModuleUrl(false);
        $helper->submit_action = 'submitJosrabpPurge';
        $helper->tpl_vars = array(
            'fields_value' => array(),
            'languages' => $this->context->controller->getLanguages(),
            'id_language' => (int) $this->context->language->id,
        );

        return $helper->generateForm(array($form));
    }

    protected function purgeExpired()
    {
        $db = Db::getInstance();
        $where = '`id_shop` = ' . (int) $this->context->shop->id . '
            AND (`active` = 0 OR (`date_end` IS NOT NULL AND `date_end` <= \'' . pSQL(date('Y-m-d H:i:s')) . '\'))';

        $count = (int) $db->getValue('SELECT COUNT(*) FROM `' . _DB_PREFIX_ . self::TABLE . '` WHERE ' . $where);
        if ($count) {
            $db->delete(self::TABLE, $where);
        }

        return $count;
    }

    protected function getCustomerLabel($idCustomer)
    {
        if (!$idCustomer) {
            return '-';
        }

        $row = Db::getInstance()->getRow('
            SELECT `firstname`, `lastname`, `is_guest` FROM `' . _DB_PREFIX_ . 'customer`
            WHERE `id_customer` = ' . (int) $idCustomer);

        if (!$row) {
            return '#' . (int) $idCustomer;
        }

        $label = trim($row['firstname'] . ' ' . $row['lastname']) . ' (#' . (int) $idCustomer . ')';
        if ((int) $row['is_guest']) {
            $label .= ' - ' . $this->l('invitado');
        }

        return $label;
    }

    protected function formatDate($date)
    {
        if (!$date || $date === '0000-00-00 00:00:00') {
            return '-';
        }

        return date('d/m/Y H:i', strtotime($date));
    }
}
