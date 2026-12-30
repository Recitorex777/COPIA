# ML: un aviso de User Products no debe re-importar todas las publicaciones de la cuenta

## Qué pasa en producción (23-dic, cuenta ADICANO, 5,604 publicaciones)

`ml_procesar_user_product()` (`app/integraciones/ml_metricas.php`, cerca de la línea 330) llama a
`ml_iniciar_importacion()` con **cada** notificación de los tópicos `user-products`, `user_products` y
`user-products-families`. Esos avisos llegan seguido (cambios de precio, stock, variaciones, familias), así que en cuanto
termina una importación, el siguiente aviso lanza otra.

- Cada importación completa de ADICANO son unas 340 llamadas (57 páginas de `items/search` y 281 lotes de `/items/bulk`).
- En dos horas corrió 6 o 7 veces sin que nadie diera clic, unas 2,000 llamadas para traer lo mismo.
- Con 11 cuentas, ese gasto se multiplica y compite con órdenes, envíos e historial por el freno compartido.

## Cambios

### 1. Aviso de User Products → solo las publicaciones de ese producto

En `ml_procesar_user_product(array $e)`:
1. Saca el id del User Product del recurso (`/user-products/MLMU…`). Si no viene, regresa `'ignorado'`.
2. Busca en `publicaciones` las de esa cuenta con ese `user_product_id`.
   - **Si hay:** relee solo esos items con `ml_items_bulk()` (los que ya importa la app, con `include_attributes=all`) y
     guárdalos con `guardar_publicacion()`, igual que la importación. Si un item ya no existe o quedó `closed`, se
     actualiza su estado, sin borrarlo. Son 1 o 2 llamadas.
   - **Si no hay** (User Product nuevo, por ejemplo una migración UPtin que creó items): intenta
     `GET /users/{seller}/items/search?user_product_id={id}`. Si ML responde con ids, léelos con `ml_items_bulk()` y
     guárdalos. Si ML rechaza el parámetro o no regresa nada, **no lances la importación completa**: anota el id en
     `ajustes_app` (`ml_up_pendientes_{cuenta}`, lista sin repetidos, máximo 500) para que lo cubra la importación
     nocturna, y regresa `'hecho'`.
3. Nunca llama a `ml_iniciar_importacion()`.

### 2. Candado de la importación completa

En `ml_iniciar_importacion(int $cuenta_id, bool $forzar = false)`:
- Si **no** se fuerza y la última importación de esa cuenta terminó hace **menos de 6 horas**
  (`ml_importacion_{id}_fin`), no inicia otra y regresa `null`.
- El botón "Importar publicaciones" de Integraciones y la conexión de una cuenta (`pagina_ml_callback`) llaman con
  `$forzar = true`. El cron nocturno `cron/importar_publicaciones_ml.php` llama sin forzar.
- Al terminar una importación completa, vacía `ml_up_pendientes_{cuenta}`.

### 3. Que se note

- En la tarjeta de la cuenta (Integraciones → Resumen) muestra junto a "Importación" quién la inició:
  "por el botón", "al conectar" o "nocturna". Guárdalo en `ml_importacion_{id}_origen` al iniciarla.
- La tarjeta hoy dice "Terminada" mientras otra corrida sigue procesando, porque las corridas se enciman. Con el candado
  ya no se enciman. Además, que "En curso" gane siempre que exista un evento `importar_publicaciones` pendiente o
  procesando de esa cuenta.

### 4. Pruebas (`tests/`, con el simulador)

- Un aviso `user-products` de un User Product conocido hace a lo más 2 llamadas, actualiza solo sus publicaciones y
  **no** crea eventos `importar_publicaciones`.
- Un aviso de un User Product desconocido intenta la búsqueda por `user_product_id`. Si el simulador la rechaza, anota
  el id en pendientes y tampoco crea la importación.
- 10 avisos seguidos de User Products no crean ninguna importación completa.
- El botón "Importar publicaciones" sí importa aunque haya terminado una hace 1 hora (forzado). El cron no importa si
  terminó hace menos de 6 horas.
- La tarjeta dice "En curso" mientras haya un evento de importación pendiente o procesando.

Debe seguir siendo compatible con PHP 8.0 y no necesita migración (`ajustes_app` ya existe). Un solo commit:
"ML: un aviso de User Products actualiza solo sus publicaciones; la importación completa con candado de 6 h".
