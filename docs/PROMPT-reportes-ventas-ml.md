# Reportes con las ventas reales de Mercado Libre (historial y nuevas) sin tocar inventario

## Problema

"¿Cómo nos fue?" (`app/reportes.php`) solo lee la tabla `ventas`. Hoy:
- Las cuentas en **modo sombra** no crean ventas. Sus órdenes solo se anotan en `ml_sombra`, que es para comparar y los
  reportes no leen.
- Al conectar una cuenta no se traen sus órdenes pasadas; solo publicaciones.
- Resultado: con Canal = Mercado Libre y Cuenta = ADICANO, el reporte sale en ceros aunque la cuenta venda todos los días.

Se quiere que los reportes muestren las métricas de ventas de cada cuenta de ML en cualquier periodo (Hoy, Semana,
Mes, Año), con sus órdenes pasadas y nuevas, **sin mover inventario**. El inventario solo se mueve con ventas reales,
cuando la cuenta pasa a modo real, como hoy.

## 1. Migración 014 · tablas de métricas (solo lectura para reportes)

`sql/migraciones/014_ventas_ml_metricas.sql` (idempotente, sin DELIMITER) y lo mismo en `sql/schema.sql`:

- **`ml_ordenes`**: una fila por orden de ML.
  - Campos: `cuenta_ml_id`, `order_id` (BIGINT), `pack_id` NULL, `fecha_venta` (DATETIME, en hora local de la app como
    el resto), `estado` (paid, cancelled, etc.), `total` DECIMAL(12,2), `comision` DECIMAL(12,2) (suma de `sale_fee` ×
    cantidad de sus partidas), `es_full` TINYINT, `venta_id` NULL (la venta de la app si existe), `actualizado` DATETIME.
  - UNIQUE (`cuenta_ml_id`, `order_id`); índice por (`fecha_venta`) y (`cuenta_ml_id`, `fecha_venta`).
- **`ml_ordenes_partidas`**: `cuenta_ml_id`, `order_id`, `item_id`, `variacion_id` (VARCHAR, '' si no hay), `sku`,
  `titulo`, `cantidad`, `precio_unitario`, `producto_id` NULL.
  - PK (`cuenta_ml_id`, `order_id`, `item_id`, `variacion_id`).
  - `producto_id` sale de `publicaciones` (por item y variación) al guardar; se recalcula al ligar una publicación.
- En `cuentas_ml`: `historial_desde` DATE NULL (la orden más vieja que ML devolvió) y `historial_estado` VARCHAR(40) NULL.

Estas tablas **nunca** tocan `productos.stock`, `reservado`, `movimientos` ni apartados.

## 2. Llenarlas

- **Toda orden que procese la app se guarda o actualiza en `ml_ordenes`**, en sombra y en real: `ml_procesar_orden`,
  la reconciliación de cada 15 min y las notificaciones `orders_v2`. Una cancelación actualiza `estado`. En modo real,
  cuando la orden crea su venta, llena `venta_id`.
- **Historial:** en la tarjeta de la cuenta (Integraciones → Resumen) agrega el botón **"Traer historial de ventas"**
  con un selector "desde" (por omisión, 12 meses atrás). Se procesa por eventos, como la importación de publicaciones:
  - Tema nuevo `importar_ordenes`, por tramos de **7 días**:
    `GET /orders/search?seller={id}&order.date_created.from=…&order.date_created.to=…&sort=date_asc&limit=50&offset=…`.
  - Si un tramo trae más órdenes de las que permite paginar con offset, pártelo a la mitad.
  - Usa el freno compartido de llamadas.
  - Si ML responde error para tramos viejos (por ejemplo, porque no da órdenes tan antiguas), detén el historial ahí,
    guarda `historial_desde` con la fecha más vieja que sí llegó y `historial_estado` = "ML no da órdenes antes de X".
    **No inventes un límite: descúbrelo.**
  - Muestra el avance: "Historial: 3,240 órdenes · desde 14/01/2026 · terminado".
- El cron nocturno no necesita traer historial; las órdenes nuevas ya entran por notificación y reconciliación.

## 3. Reportes

En `app/reportes.php` (y sus vistas y CSV):
- **Fuente de las métricas de ventas** (piezas vendidas, ventas en dinero, utilidad, margen, top de productos,
  gráfica "Vendidas"):
  - Canales que no son ML, y cuentas de ML **no conectadas**: `ventas`, como hoy.
  - **Cuentas de ML conectadas**: `ml_ordenes` + `ml_ordenes_partidas` (estado distinto de `cancelled`), en sombra y en
    real.
- **Cómo opera el negocio:** las ventas que se capturan a mano en la app son solo del **canal propio**, que se envía por
  paquetería externa. Las ventas de Mercado Libre **no** se capturan a mano. Por eso las dos fuentes no se enciman,
  salvo en un caso:
- **Sin doble conteo en modo real:** cuando una cuenta pasa a modo real, cada orden de ML crea su venta en `ventas`
  (con `venta_id` en `ml_ordenes`). Esas ventas creadas por la API **no se suman** en las métricas de ventas, porque ya
  cuentan desde `ml_ordenes`. Siguen moviendo inventario y viéndose en Pedidos, como hoy. Implementa el filtro como
  "`ventas` cuyo id no aparece en `ml_ordenes.venta_id`". Así cubre también cualquier venta de ML ligada por número.
  Si el filtro es "todos los canales", suma: `ventas` (sin esas) + `ml_ordenes`.
- **Esta parte es solo de reportes.** No cambies nada de cómo se registran ventas, apartados, bajas, salidas ni
  movimientos. Ninguna consulta de reportes escribe en la base.
- **Utilidad y margen:** costo = `productos.costo` (el campo que ya usa el reporte) × cantidad, solo en partidas con
  `producto_id`. Las partidas sin producto ligado cuentan en piezas y dinero, pero no en utilidad. Muestra debajo:
  "Utilidad sin N piezas que aún no están ligadas a un producto".
  Si se puede, resta `comision` de ML en la utilidad y dilo en la etiqueta ("después de comisión de ML").
- **Filtro Vendedor:** las órdenes de ML no tienen vendedor. Si se elige un vendedor, las métricas de ML quedan fuera y
  se dice en la nota de filtros.
- Una etiqueta pequeña junto a los totales: "Mercado Libre: datos de las órdenes de ML · historial desde 14/01/2026".
- Devoluciones, dañados y entradas no cambian: siguen saliendo de movimientos de bodega.

## 4. Al ligar una publicación

Cuando se liga una publicación de ML a un producto (a mano o por sugerido), actualiza `producto_id` en
`ml_ordenes_partidas` de ese item y variación, para que la utilidad pasada se complete sola.

## 5. Pruebas (`tests/`), con el simulador de ML

- Una cuenta en **sombra** con 3 órdenes pagadas y 1 cancelada: el reporte del mes muestra 3 ventas, sus piezas y su
  dinero; **el stock no cambia** y no se crea ningún movimiento.
- En **modo real**, la orden crea su venta (`venta_id` lleno) y el reporte la cuenta **una sola vez**.
- Una venta del canal propio capturada a mano se sigue contando igual que hoy, junto con las de ML en "todos los canales".
- Ninguna consulta de reportes modifica `productos`, `movimientos` ni `ventas` (prueba que comparen conteos antes y después).
- Historial por tramos: un rango con más órdenes que el límite de offset se parte y no pierde ninguna. Un tramo que ML
  rechaza detiene el historial y deja `historial_desde` y el mensaje.
- Utilidad: una partida sin `producto_id` cuenta en piezas pero no en utilidad, y aparece en la nota "sin N piezas".
- Ligar la publicación después completa la utilidad de esas órdenes.

Debe seguir siendo compatible con PHP 8.0. Corre todas las pruebas. Dos commits:
1. "Órdenes de ML para métricas: tablas, guardado de cada orden e historial por tramos"
2. "Reportes: ventas de ML desde sus órdenes, sin doble conteo y sin tocar inventario"
