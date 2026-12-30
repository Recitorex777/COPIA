# Mercado Libre: cambiar `/items?ids=` por `/items/bulk?ids=` y visitas de una en una

Al conectar la primera cuenta (ADICANO), el Log de llamadas mostró dos endpoints que Mercado Libre ya no acepta:

1. **`GET /items?ids=…` responde `410 Gone`.** Mercado Libre retiró la consulta múltiple de publicaciones; desde octubre
   de 2026 se usa **`/items/bulk?ids=…`**. Por eso la importación de publicaciones se queda en "En curso (0 leídas)":
   `/users/{id}/items/search` sí responde 200, pero el multiget que sigue falla, `ml_api_ok` lanza la excepción y el
   evento se reintenta sin avanzar.
2. **`GET /items/visits?ids=…` responde `400 maximum amount of items to query is 1`.** Ahora solo acepta una
   publicación por llamada.

## Cambios

### 1. Multiget de publicaciones → `/items/bulk`

Hay dos lugares (búscalos con `grep -rn "'/items?'" app`):
- `app/integraciones/mercadolibre.php`, en `ml_procesar_pagina_importacion()` (cerca de la línea 403), con
  `include_attributes=all`.
- `app/integraciones/ml_stock.php` (cerca de la línea 140), con `attributes=id,status,sub_status,available_quantity,variations`.

Haz una sola función nueva, `ml_items_bulk(int $cuenta_id, array $ids, ?array $atributos = null): array`, que:
- Llame a `GET /items/bulk?ids=ID1,ID2,…` en grupos de máximo 20 ids.
- Si recibe `$atributos`, los mande con el prefijo nuevo: `attributes=body.id,body.status,…`. El formato viejo sin
  `body.` ya no aplica en bulk.
- Para el caso de la importación (todo el item), no mandes `attributes`. Si con `include_attributes=all` ML responde
  error en bulk, quítalo y deja un comentario.
- Regrese la misma forma que hoy usa el código: lista de `['code' => 200, 'body' => [...]]`. Si la respuesta de bulk
  trae otra envoltura, normalízala dentro de esta función para que los dos llamadores no cambien.
- Use `ml_api_ok` (un 4xx/5xx de toda la llamada sigue siendo excepción), pero un item individual con `code` distinto
  de 200 se salta, como hoy.

Reemplaza los dos usos por esta función. Revisa que no quede ningún `'/items?'` ni `/users?ids=` en `app/`, `cron/`
ni `integraciones/`. Si hay `/users?ids=`, cámbialo igual a `/users/bulk?ids=`.

### 2. Visitas de una publicación por llamada

En `ml_leer_visitas()` (`app/integraciones/ml_metricas.php`, cerca de la línea 197):
- Llama a `GET /items/visits?ids=UN_ID&date_from=…&date_to=…` por cada publicación, no con 50 juntas.
- Mantén el límite de tiempo `$segundos` y el freno compartido (ya lo pone `ml_api`). Baja el lote de la consulta SQL
  de 50 a 20, para que una vuelta del cron no se coma todo el cupo de llamadas.
- Si una sola publicación falla, marca solo esa con `visitas_actualizadas = NOW()` y sigue con las demás. Hoy un fallo
  marca las 50 y corta.

### 3. Lo que NO cambia

- Los `404 not_found` de `GET /shipments/{id}/sla` son normales: ML solo da SLA a envíos que aún no salen. El código
  ya cae al respaldo; no lo toques.
- El `429` ocasional en `/post-purchase/v2/claims/{id}/returns` lo maneja la pausa global; no hace falta cambio.

### 4. Pruebas (`tests/`)

En el simulador `tests/simuladores/ml_falso.php`:
- Haz que `/items?ids=` responda **410** y que `/items/bulk?ids=` responda la lista con `code`/`body`.
- Haz que `/items/visits` con más de un id responda **400** con ese mensaje.

Pruebas nuevas:
- La importación de una cuenta con 3 publicaciones termina, deja "leídas = 3" y no llama a `/items?ids=`.
- La verificación de stock de `ml_stock.php` usa `/items/bulk` con `attributes=body.…`.
- `ml_leer_visitas()` hace una llamada por publicación y guarda las visitas de cada una; si una falla, las demás sí
  se guardan.

Debe seguir siendo compatible con PHP 8.0 y no necesita migración. Corre todas las pruebas y haz un solo commit:
"ML: /items/bulk en lugar de /items?ids= (410) y visitas de una publicación por llamada".
