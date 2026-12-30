# PROMPT · Correcciones de seguridad que se pueden hacer en código (29-dic-2026)

Base: versión 14 (commit 9734029). Partes:

- A. Webhook de Mercado Libre: rechazar avisos falsos (application_id, temas sin procesador, límite por IP, cuerpo reducido, sin repetir pendientes).
- B. Encabezados para todo el sitio y no anunciar la versión de PHP.
- C. Entrada y sesiones: bloqueo por usuario e IP, IP real detrás del CDN, sesiones más cortas, reautenticación en acciones de alto impacto, llave de instalación para primer_admin.
- D. Verificación en dos pasos (TOTP) obligatoria para admin y admin_cfo.
- E. Política de contenido (CSP) en modo reporte, con nonce y ajuste csp_modo.
- F. Datos y secretos: config fuera de la carpeta pública, evidencias fuera, bitácora encadenada, rotación de la llave de cifrado, retención de la cola.
- G. Webhooks, API y cron: Delivery-ID de Woo, vencimiento de llaves de API, cron solo por línea de comandos.
- H. Paro de emergencia y freno de ceros del stock; manejo del 500 intermitente (PDOException).
- I. Integración continua (GitHub Actions), manifiesto de archivos y README.md.

Reglas: PHP 8.0; migraciones idempotentes (information_schema + PREPARE, sin DELIMITER; SET time_zone = '-06:00' si cambian fechas); no tocar config.php; las 129 pruebas siguen pasando más las nuevas; un commit por parte.
