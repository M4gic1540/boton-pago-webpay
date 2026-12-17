# Reglas para agentes de IA

## Prohibido
- Pedir, leer o escribir credenciales reales, `wp-config.php` o datos de clientes. Usa datos ficticios.
- Ejecutar o entregar operaciones destructivas: borrar tablas, vaciar datos, `push --force`, eliminar ramas o repositorios.
- Probar contra producción. Solo `tests/correr.sh` o el ambiente de integración.

## Invariantes del cobro
- El monto lo define el servidor. Lo que manda el navegador solo se compara.
- Una orden pasa a "pagada" solo si `response_code` es 0, `status` es AUTHORIZED, y monto y orden coinciden.
- Los cambios de estado pasan por `cambiar()`, que es atómico. Así se confirma y avisa una sola vez.
- Ante una respuesta incierta, el estado es "revision". Nunca se asume cobrado ni rechazado.
- Las llaves no se imprimen en pantalla ni en el registro de errores.

## Al cambiar código
- SQL con `$wpdb->prepare()`, salidas con `esc_*`, páginas de administración con `manage_options`.
- Compatible con PHP 7.4 y WordPress 6.2.
- Agrega una prueba en `tests/prueba_*.py` y corre `COBERTURA=1 tests/correr.sh`. No bajes el mínimo de cobertura para que pase.
- Textos en español.
