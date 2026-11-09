# josrabloqueopago — Bloqueo de financiación denegada

Módulo PrestaShop (1.6, 1.7, 8 y 9.2) que oculta uno o varios métodos de pago (Aplazame u otra financiera) a los clientes cuyo pedido pasa a los estados que marques como "denegado", durante el tiempo configurado (minutos, horas, días o permanente), y les muestra un aviso en el checkout.

- Sin overrides: el método se excluye mediante hooks y funciona con el checkout nativo y con checkouts de un paso (incluido josracheckout).
- Si el cliente llega igualmente al controlador del método bloqueado, se le devuelve al checkout antes de que se cree ningún pedido.
- No modifica, cancela ni borra pedidos.
- Configuración en Módulos > Configurar, con listado de clientes bloqueados para desbloquearlos a mano.

## Instalación

Descarga el zip de la release, súbelo en Módulos > Subir un módulo y configura los estados de "denegado" (con Aplazame: "A la espera del pago de Aplazame" y "Cancelado").

Autor: josra

## Actualizaciones y registro de instalaciones

El módulo puede avisar a un servidor de actualizaciones propio (josra) para que su autor sepa en qué tiendas está instalado y para ofrecer versiones nuevas.

- Se activa al poner `SERVER_URL` y `API_KEY` en `classes/JosrabloqueopagoUpdater.php`. Si están vacíos, el módulo no se conecta a nada.
- Como mucho **una vez al día**, cuando un empleado entra en el back-office, envía solo: nombre y versión del módulo, dominio y carpeta de la tienda, URL de la tienda y versiones de PrestaShop y PHP. **Ningún dato de clientes ni de pedidos.**
- Si hay una versión nueva, se avisa en la configuración del módulo con un botón **Actualizar ahora**. Antes de actualizar se guarda una copia del módulo en `var/cache/.../josraupd/` (`cache/josraupd/` en 1.6) y, tras actualizar, se ejecutan los scripts `upgrade/` pendientes.
