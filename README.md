# InventarioXtreme

Sistema de inventario de Xtremechiwas en PHP 8.0 y MySQL/MariaDB (Hostinger): productos y existencias, ventas y notas,
bodega y paquetería, compras, conteos físicos, reportes, y las integraciones con Mercado Libre (11 cuentas) y WooCommerce.

- **Instalación, despliegue, migraciones, cron y seguridad:** [LEEME.md](LEEME.md)
- **Pruebas:** `INVENTARIO_CONFIG=config.pruebas.php php tests/correr.php` (también corren en GitHub Actions en cada push y pull request).
- **Zip de despliegue con manifiesto:** `php herramientas/manifiesto.php --zip`
