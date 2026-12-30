# Inventario Xtremechiwas · Guía de instalación y uso

App web para llevar el inventario de la bodega con lectores de código de barras (USB o Bluetooth) y con la cámara del celular.

- **Inventario:** marca, modelo, SKU, UPC, stock y stock mínimo.
- **Escanear:** entrada, salida, devolución, ajuste (conteo físico) y chequeo.
- **Alertas** que crea el equipo. Las que vienen listas son: stock mínimo, agotado, ajuste grande y **baja acelerada**. La baja acelerada avisa antes de llegar al mínimo si un producto se vende más rápido de lo normal.
- **Stock mínimo sugerido** según la venta real.
- **Historial completo:** quién movió qué, cuándo y por qué. El stock nunca se edita a mano.
- **Kits:** al vender un kit se descuenta cada pieza.
- **Complementos sin UPC:** la app genera un código interno (XC0000123) y lo imprime en etiqueta.
- **Precio** de cada producto en pesos o dólares, obligatorio al darlo de alta y editable a mano.
- **Precios y envíos:** tipo de cambio manual, tarifas de paquetería y cálculo del envío por peso y medidas.
- **Excel (.xlsx)** y CSV del inventario.
- **Verificación en 2 pasos** para los administradores.
- **Usuarios con roles:** administrador, compras, bodega y paquetería.

Requisitos: PHP 8.1 o mayor y MySQL 8 o MariaDB 10.6. Funciona en el hosting de Hostinger que ya tienen.

---

## 1. Plan recomendado en Hostinger

Usen un plan **Business** o **Cloud Startup**. Los dos incluyen respaldos diarios automáticos (los planes más baratos solo hacen respaldos semanales), SSL gratis y tareas programadas (cron). El plan Cloud tiene recursos dedicados y no los comparte con otros sitios, así que es la mejor opción si la usarán 20 o más personas al mismo tiempo.

Pónganla en un **subdominio propio**, por ejemplo `inventario.xtremechiwas.com`, separado del WordPress. Así una falla o un plugin del sitio no afecta al inventario.

## 2. Instalación paso a paso

1. **Subdominio:** en hPanel → Dominios → Subdominios, creen `inventario`.
2. **SSL:** en hPanel → Seguridad → SSL, actívenlo para el subdominio. Sin https la cámara no funciona.
3. **Base de datos:** en hPanel → Bases de datos → MySQL, creen una base y un usuario con una contraseña larga. Anoten el nombre de la base, el usuario y la contraseña.
4. **Crear las tablas:** abran phpMyAdmin, elijan la base, vayan a la pestaña **Importar** y suban `sql/schema.sql` (crea 13 tablas). Después importen `sql/proteccion-bitacora.sql`, que impide editar o borrar la bitácora. Si ese segundo archivo da el error 1419 (falta el privilegio SUPER), la app funciona igual pero sin ese candado: pidan a soporte de Hostinger que lo active.
5. **Subir los archivos:** suban todo el contenido de esta carpeta a la carpeta del subdominio (por ejemplo `public_html/inventario` o `domains/inventario.xtremechiwas.com/public_html`). Pueden usar el Administrador de archivos, FTP o Git.
6. **Configuración:** copien `config.example.php` como `config.php` y llenen los datos de la base, la URL, el correo remitente, una `cron_llave` y una `llave_2fa` largas y aleatorias (distintas entre sí). Guarden una copia de `llave_2fa` en un lugar seguro: sin ella nadie con 2 pasos puede entrar.
7. **Correo de alertas:** en hPanel → Correos, creen `alertas@xtremechiwas.com`, que es el remitente de los avisos.
8. **Cron de alertas:** en hPanel → Avanzado → Cron Jobs, agreguen una tarea cada hora (`0 * * * *`) con este comando:
   ```
   /usr/bin/php /home/USUARIO/domains/inventario.xtremechiwas.com/public_html/cron/alertas.php
   ```
   La ruta exacta aparece en el Administrador de archivos. Si su plan no permite correr PHP en el cron, usen la URL:
   `https://inventario.xtremechiwas.com/cron/alertas.php?llave=SU_CRON_LLAVE`
9. **Primer administrador:** abran `https://inventario.xtremechiwas.com`. La primera vez la app pide crear el administrador y, al entrar, enlazar su celular (ver Verificación en 2 pasos).
10. **Usuarios:** creen uno por persona en Usuarios. Nunca compartan cuentas.

## 3. Pasar el inventario desde Google Sheets

1. Abran la hoja "Indice Inventarios XtremeChiwas" y vayan a Extensiones → Apps Script.
2. Peguen el contenido de `herramientas/consolidar-inventarios.gs` y ejecuten la función `consolidar`.
3. Revisen las pestañas nuevas que crea el script:
   - **CONSOLIDADO:** todo junto, con un renglón por SKU.
   - **DUPLICADOS:** SKUs que aparecen en dos hojas. Decidan cuál es el correcto.
   - **SIN_CODIGO:** renglones sin SKU ni UPC. Denles un código antes de importarlos.
   - **REPORTE:** qué se leyó y qué se saltó. Revisen las pestañas marcadas como "Sin encabezado reconocido".
4. Descarguen CONSOLIDADO como CSV y súbanlo en la app → Importar.
5. **Desde ese momento la hoja de Google deja de editarse.** Pueden dejarla en solo lectura como respaldo histórico.

> Importante: el script toma como stock la columna "Cantidad", "Unid" o "Existencias". Si en alguna hoja "Cantidad" era lo que se pidió al proveedor y no lo que hay en bodega, hagan un conteo físico de esa marca con el modo Ajuste después de importar.

## 4. Lectores de código de barras

- **USB o Bluetooth:** configúrenlos en modo teclado (HID) y con **sufijo Enter**. La mayoría ya viene así. Abran Escanear, elijan el modo y escaneen: cada lectura se registra sola.
- **Cámara:** en Escanear, botón 📷 Cámara. Si el navegador tiene lector nativo (Chrome en Android), lo usa porque es muy rápido. Si no lo tiene (por ejemplo Safari en iPhone), usa el lector incluido en la app. Mientras un código siga a la vista cuenta una sola vez; para contar otra pieza igual, retiren la cámara unos 3 segundos y vuelvan a apuntar, o usen "Piezas por escaneo". Si el iPhone está en silencio no suena el pitido: el resultado aparece arriba de la imagen. La primera vez el navegador pide permiso para usar la cámara.
- **Si un código no se encuentra,** la app hace un sonido de error y ofrece crear el producto (solo Compras y Administrador).
- **Si un UPC es de varias variantes,** la app pregunta cuál es.

## 5. Roles

| Rol | Puede |
|---|---|
| Administrador | Todo: importar, usuarios, bitácora, deshacer cualquier movimiento, ajustes |
| Compras | Ver, entradas, chequeo, crear y editar productos, precios y envíos, alertas, mínimos sugeridos |
| Bodega | Entradas, salidas, devoluciones, conteos, chequeo, ver alertas, deshacer lo propio (15 min). No ve precios |
| Paquetería | Ver productos y stock, salidas, chequeo, deshacer lo propio (15 min). No exporta ni ve movimientos ni precios |

Para cambiar permisos, editen solo la lista `PERMISOS` en `app/permisos.php`.

### Precios y envíos

- **Tipo de cambio:** se escribe a mano en Más → Precios y envíos y no cambia hasta que alguien lo actualiza. Queda anotado quién y cuándo. Un precio en dólares se guarda en dólares; su equivalente en pesos se calcula con ese tipo de cambio.
- **Costo de envío:** cada producto puede llevar el peso y las medidas del paquete ya empacado. Se cobra el mayor entre el peso real y el volumétrico (largo × ancho × alto en cm ÷ 5,000; el divisor se puede cambiar). Con ese peso la app busca en las tarifas **al público** que ustedes capturan por paquetería y les baja un 10% (el porcentaje se cambia en la misma página). El envío se calcula al instante mientras se escriben el peso y las medidas. Las tarifas empiezan vacías: captura el total con IVA y combustible.
- **Zonas de destino:** si el precio cambia según a dónde se envía, cada tarifa lleva una zona con el nombre que ustedes quieran (usen el mismo en todas las paqueterías para compararlas). Las tarifas sin zona valen para los destinos que no tengan la suya: por ejemplo, DHL sin zona para todo el país y DHL «Zona extendida» aparte. Al calcular se elige a dónde va, u «Otro destino» para usar las tarifas sin zona. La **zona habitual** sale elegida y es la que usa el Excel; si se queda sin tarifas, la app avisa cuál toma su lugar.
- **Excel:** el botón del inventario descarga lo que se está viendo, con sus filtros. A quien no ve precios le salen sin precios.

### Verificación en 2 pasos

- Es obligatoria para el rol Administrador. Al entrar la primera vez se escanea un QR con Contraseñas (iPhone), Google Authenticator o Microsoft Authenticator. Después, cada entrada pide la contraseña y el código de 6 dígitos. Funciona sin internet, pero el reloj del servidor y el del celular deben estar en hora.
- Se entregan 10 **códigos de respaldo** de un solo uso para cuando no se tenga el celular. En Mi cuenta se enlaza otro celular o se crean códigos nuevos.
- **Si alguien pierde el celular y los códigos,** otro administrador lo restablece en Usuarios. Tengan al menos dos administradores. Si no hay otro, corran esto en phpMyAdmin con su usuario; al entrar volverá a enlazar el celular:
  ```sql
  UPDATE usuarios SET totp_secreto = NULL, sesion = sesion + 1 WHERE usuario = 'SU_USUARIO';
  ```
- 8 códigos incorrectos bloquean 15 minutos. No cambien `llave_2fa`: si se cambia, los administradores ya enlazados no pueden entrar hasta regresar la anterior o restablecerlos con la consulta de arriba.

### Bitácora y acceso

- **Historial** guarda cada movimiento de piezas. **Bitácora** (solo Administrador) guarda lo demás: productos, códigos, kits, mínimos, usuarios, reglas, alertas atendidas, importaciones, exportaciones y accesos, con el valor de antes y el de después. No se puede editar ni borrar.
- **Bloqueo:** 8 contraseñas incorrectas de una persona la bloquean 15 minutos, sin afectar a los demás de la misma conexión.
- **Cambiar una contraseña** o desactivar a alguien cierra sus sesiones abiertas.
- **Si ya tenían la base creada** antes de la bitácora, respáldenla e importen una sola vez `sql/migraciones/001-bitacora-y-sesiones.sql` y luego `sql/proteccion-bitacora.sql`. Las instalaciones nuevas no lo necesitan.
- **Si la base es anterior a los precios y los 2 pasos,** respáldenla, importen una sola vez `sql/migraciones/002-precios-envios-y-2-pasos.sql` y agreguen `llave_2fa` a `config.php`. Luego sigan con el punto de abajo.
- **Si la base ya tiene precios pero no zonas de envío,** respáldenla e importen una sola vez `sql/migraciones/003-zonas-de-envio.sql` antes de subir los archivos nuevos.

## 6. Para que siga funcionando a futuro

1. **Una sola fuente de verdad.** Todo movimiento se registra en la app. Si alguien vuelve a "corregir" en Excel o en Sheets, el inventario deja de servir.
2. **El stock nunca se edita a mano.** Una diferencia se corrige con un Ajuste (conteo), y así queda registro de quién, cuándo y por qué.
3. **Conteos cíclicos.** Cuenten una marca o un anaquel cada día con el modo Ajuste. Con más de 100,000 SKUs es la única manera de que el stock se mantenga real todo el año. La alerta "Ajuste grande" les avisa dónde hay fugas.
4. **Ningún producto entra a bodega sin código.** Si no trae UPC, primero se genera el código interno y se pega su etiqueta.
5. **Usuarios personales y contraseñas de al menos 10 caracteres.** Cuando alguien deja la empresa, desactiven su usuario ese mismo día.
6. **Respaldos.** Hostinger respalda diario (Business o Cloud). Además, una vez al mes descarguen un respaldo de la base desde phpMyAdmin → Exportar y guárdenlo fuera de Hostinger. Prueben restaurarlo de vez en cuando.
7. **Revisen los mínimos cada mes** en "Mínimos sugeridos". Si nadie los ajusta, las alertas se vuelven ruido y la gente las ignora.
8. **Un dueño de la app.** Que una persona reciba fallas y pedidos de cambio, y que el programador guarde el código en GitHub (privado) con un registro de cambios.
9. **Actualizaciones.** Mantengan PHP actualizado en hPanel (8.2 o 8.3) y prueben en un subdominio de pruebas antes de cambiar la app en producción.
10. **Midan.** Anoten cada semana los paquetes con error y las ventas sin stock. Si no bajan, algo del proceso no se está siguiendo.

## 7. Siguientes fases (ya contempladas en la estructura)

- **Conexión con la API de Mercado Libre** para las 11 cuentas: descontar stock con cada venta y mandar el stock a las publicaciones.
- **Amazon, web (WooCommerce) y notas de venta de WhatsApp** sobre el mismo stock.
- **Estudio de mercado para los mínimos:** cruzar las ventas propias con la demanda en Mercado Libre.
- **Guías de mensajería** generadas con los datos de la orden.

## 8. Estructura de archivos

```
index.php              Entrada de la app (todas las páginas)
config.example.php     Plantilla de configuración → copiar como config.php
app/                   Lógica (no accesible desde internet)
  controladores.php    Páginas y acciones
  inventario.php       Movimientos, kits, ritmo de venta
  alertas.php          Motor de alertas y correos
  permisos.php         Roles y permisos
  acceso.php           Límite de intentos y reglas de contraseñas
  bitacora.php         Registro de cambios
  dos_pasos.php        Verificación en 2 pasos
  envios.php           Tipo de cambio, peso volumétrico y tarifas
  excel.php            Archivo .xlsx sin librerías
  views/               Pantallas
assets/                Estilos, scripts y lectores de código (ZXing, JsBarcode)
cron/alertas.php       Revisión de alertas cada hora
sql/schema.sql         Estructura de la base de datos
sql/proteccion-bitacora.sql  Impide editar o borrar la bitácora (se importa después)
sql/migraciones/       Cambios para bases que ya existían
herramientas/          Script para consolidar las hojas de Google
```
