# Reportes: la utilidad neta de ML resta comisión de piezas que no tienen costo

## Qué se ve en producción (ADICANO, diciembre 2026)

- Ventas: 816 piezas, 783 órdenes, $1,955,538.40.
- Utilidad bruta: $0.00, porque 351 piezas ligadas no tienen costo capturado y 465 no están ligadas a un producto.
- Comisión de ML: $330,184.92, de **todas** las órdenes.
- **Utilidad neta: −$330,184.92.** Es engañosa: resta la comisión de piezas cuya ganancia no se contó.

## Cambio

En `app/reportes.php` (tarjetas, comparativo vs periodo anterior y CSV):
- **Utilidad neta** = utilidad bruta − comisión − envíos pagados, **solo de las partidas que sí entran en la utilidad**
  (con `producto_id` y costo mayor a 0). Reparte la comisión de cada orden entre sus partidas, en proporción a
  `cantidad × precio_unitario`.
- La tarjeta "Comisión de ML" sigue mostrando la comisión **total** del periodo, sin cambios.
- Si ninguna partida tiene costo, la utilidad neta y el margen neto muestran "—" con la nota "Sin costos capturados",
  no un número negativo.
- Deja la nota que ya existe ("No cuentan en la utilidad N piezas sin costo…", "Utilidad sin N piezas que aún no están
  ligadas…") y agrega: "La utilidad neta solo descuenta la comisión de las piezas que sí tienen costo."

## Pruebas

- 2 órdenes: una con costo y otra sin costo. La neta descuenta solo la comisión de la que tiene costo, y la tarjeta de
  comisión muestra las dos.
- Ninguna con costo: neta y margen neto en "—", nunca negativos por la comisión.
- Orden con 2 partidas (una con costo, otra sin costo): la comisión se reparte por importe.

Compatible con PHP 8.0, sin migración. Un commit: "Reportes: la utilidad neta de ML solo descuenta la comisión de las
piezas con costo".
