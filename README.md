# josrabloqueopago — Bloqueo de financiación denegada

Módulo PrestaShop (1.6, 1.7, 8 y 9.2) que oculta uno o varios métodos de pago (Aplazame u otra financiera) a los clientes cuyo pedido pasa a los estados que marques como "denegado", durante el tiempo configurado (minutos, horas, días o permanente), y les muestra un aviso en el checkout.

- Sin overrides: el método se excluye mediante hooks y funciona con el checkout nativo y con checkouts de un paso (incluido josracheckout).
- Si el cliente llega igualmente al controlador del método bloqueado, se le devuelve al checkout antes de que se cree ningún pedido.
- No modifica, cancela ni borra pedidos.
- Configuración en Módulos > Configurar, con listado de clientes bloqueados para desbloquearlos a mano.

## Instalación

Descarga el zip de la release, súbelo en Módulos > Subir un módulo y configura los estados de "denegado" (con Aplazame: "A la espera del pago de Aplazame" y "Cancelado").

Autor: josra
