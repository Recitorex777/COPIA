# Notificaciones de ML de temas sin procesador

En el DevCenter quedaron suscritos estos tópicos: orders_v2, messages (created), items, questions, stock-locations,
shipments, fbm_stock_operations, user-products (created/updated/purged), user-products-families, claims,
claims_actions e invoices.

**Problema:** `procesar_eventos()` (app/integraciones/eventos.php, cerca de la línea 58) deja un evento de un tema
sin procesador como `pendiente` y lo reintenta cada 5 minutos **para siempre**. Hoy `messages` no tiene procesador,
y Mercado Libre puede mandar nombres de tema con otra escritura (por ejemplo `user_products_families` o subtemas).
Esos eventos se juntarían sin fin en la cola y harían ruido en Integraciones → Resumen.

**Cambios:**

1. Registra `messages` como ignorado, igual que `invoices`. La app lee los mensajes cuando los necesita (ml_metricas.php,
   cerca de la línea 282). Registra también la variante `user_products_families` con el mismo procesador que
   `user-products-families`.
2. En `procesar_eventos()`, si un evento de un tema sin procesador ya lleva **más de 24 horas** en cola (por su fecha de
   creación), márcalo `ignorado` con `error = 'Tema sin procesador: <tema>'` en lugar de reintentarlo. Si tiene menos
   de 24 horas, déjalo como hoy, por si llega un despliegue con el procesador nuevo.
3. En Integraciones → Resumen, muestra los temas ignorados por no tener procesador en los últimos 7 días (tema y
   cantidad). Así se detecta si Mercado Libre manda un nombre de tema que no esperábamos.
4. Pruebas: un evento `messages` queda ignorado; un tema inventado de 25 horas queda ignorado con el mensaje; uno de
   1 hora sigue pendiente; `user_products_families` llega al procesador de user products.

---

Hazlo después del commit de PKCE (docs/PROMPT-pkce-ml.md), si ese sigue en curso. Debe seguir siendo compatible
con PHP 8.0 y no necesita migración. Corre todas las pruebas y haz un solo commit:
"Notificaciones de ML: messages ignorado y temas sin procesador se descartan a las 24 h"
