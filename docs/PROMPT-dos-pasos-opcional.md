# PROMPT · Verificación en dos pasos opcional (apagada de fábrica)

## Contexto

La versión 15 hizo la verificación en dos pasos (TOTP) **obligatoria** para `admin` y `admin_cfo`: sin activarla no se puede abrir ninguna pantalla. El dueño decidió que por ahora no se use, porque el celular no es apto. Hoy los administradores se quedan atorados en `?p=dos_pasos`.

El código de TOTP funciona bien:

- Pasa los vectores de prueba del RFC 6238 (`94287082` y `07081804`).
- La clave base32 va y regresa sin cambios.
- El reloj del servidor coincide con la hora real.

**No borres el código:** déjalo apagado con un ajuste, para poder encenderlo después sin programar de nuevo.

## Lo que hay que hacer

1. **Ajuste nuevo** `dos_pasos_obligatorio` en `ajustes_app`, con valor `0` de fábrica.
   - `dos_pasos_obligatorio()` en `app/dos_pasos.php` regresa `true` solo si el ajuste vale `1` **y** el usuario es `admin` o `admin_cfo`.
   - Con `0`, nadie es mandado a `?p=dos_pasos` al entrar.
2. **Quien ya la activó la sigue usando.** Si `totp_secreto_cifrado` no está vacío, el login sigue pidiendo el código aunque el ajuste esté en `0`. Así no se debilita una cuenta que ya la tiene.
3. **Mi cuenta → Verificación en dos pasos** sigue existiendo para activarla de forma voluntaria.
   - Agrega un botón **"Desactivar"**. Pide la contraseña y un código válido o un código de respaldo, borra `totp_secreto_cifrado` y los códigos de respaldo, y deja registro en la bitácora.
4. **Ajustes → Configuración → Seguridad:** agrega un interruptor "Exigir verificación en dos pasos a los administradores".
   - Solo lo puede cambiar el administrador principal, y pide su contraseña (`exigir_reautenticacion`).
   - Encenderlo o apagarlo deja registro en la bitácora y avisa por Telegram.
5. **No cambies nada más de la versión 15:**
   - el bloqueo por usuario e IP;
   - la contraseña en acciones de alto impacto;
   - las sesiones cortas;
   - la política de contenido (CSP);
   - el webhook de ML;
   - el paro de emergencia.

   La reautenticación con contraseña ya protege las acciones críticas aunque no haya segundo factor.
6. **Pruebas:**
   - Con el ajuste en `0`, un administrador sin TOTP entra directo a Inicio.
   - Con el ajuste en `1`, se le manda a activarla, como hoy.
   - Un usuario con TOTP activo sigue con el segundo paso aunque el ajuste esté en `0`.
   - Desactivar pide la contraseña y un código.
   - Solo el administrador principal cambia el interruptor.
   - Ajusta las pruebas actuales de TOTP obligatorio para que pongan el ajuste en `1` antes.
7. **`LEEME.md`:** explica el interruptor y que la verificación en dos pasos está apagada de fábrica.

## Reglas

- Compatible con PHP 8.0: sin `readonly`, `never`, `enum` ni first-class callables.
- **No requiere migración:** el ajuste vive en `ajustes_app` y se lee con valor por defecto `0`.
- No toques `config.php`.
- Todas las pruebas deben pasar con `INVENTARIO_CONFIG=config.pruebas.php php tests/correr.php`, y también en GitHub Actions con PHP 8.0.
- Haz un solo commit, con el mensaje en español.
