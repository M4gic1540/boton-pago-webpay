# Botón de pago Webpay para WordPress

Plugin que agrega un botón de Webpay Plus (Transbank) con un shortcode. Precio en CLP, o en USD con cobro en CLP.

![Formulario con precio en USD](docs/img/u1-boton.png)

## Implementarlo en un sitio nuevo
1. `./empaquetar.sh` genera el ZIP en `dist/`.
2. En WordPress: Plugins > Añadir nuevo > Subir plugin. Actívalo.
3. Pagos Webpay > Ajustes, un producto por línea:
   ```
   inscripcion | Inscripción general | 10000
   congreso | Congreso internacional | USD 100
   ```
4. En la página: `[boton_pago producto="inscripcion"]`
5. Prueba en integración (aprobar, rechazar, anular) antes de pasar a producción.

Instalación, producción y operación: [LEEME.md](boton-pago-webpay/LEEME.md). Manual con capturas: [docs/manual.pdf](docs/manual.pdf).

## Credenciales
Nunca van en este repositorio. Cada sitio las define en su `wp-config.php`:

```php
define( 'BPW_COMERCIO', '...' );   // Transbank, producción
define( 'BPW_LLAVE', '...' );      // Transbank, producción
define( 'BPW_CMF_LLAVE', '...' );  // CMF, solo para precios en USD
```

La llave que aparece en el código es la de integración que Transbank publica en su SDK. No cobra dinero.

## Estructura
| Ruta | Contenido |
|---|---|
| `boton-pago-webpay/` | El plugin, tal como se instala |
| `tests/` | Pruebas contra un WordPress temporal, con Transbank y la CMF simulados |
| `docs/` | Manual y capturas |
| `AGENTS.md` | Reglas para trabajar el código con IA |

## Pruebas
Con una base de datos vacía y exclusiva para pruebas:

```bash
DB_HOST=127.0.0.1 DB_USER=wp DB_PASS=wp DB_NAME=bpw_pruebas ./tests/correr.sh
```

Son 77 pruebas: `prueba_cobro.py`, `prueba_fallas.py` (producción, errores, instalación) y `prueba_admin.py`.

Con `COBERTURA=1` y la extensión pcov se mide la cobertura de líneas. GitHub la mide en cada push y falla si baja del 90 %. Transbank y la CMF están simulados: la cobertura no reemplaza la prueba en integración real.

## Publicar una versión
1. Cambia `Version:` en la cabecera del plugin y anota el cambio en `CHANGELOG.md`.
2. Si cambias columnas, sube también `TABLA_VERSION`.
3. Corre las pruebas y `./empaquetar.sh`.

## Pendiente
- Probar contra Transbank integración y la API de la CMF reales.
- Límite de intentos contra bots.
- Plazo de borrado de datos de clientes.
- Separar la clase en archivos y revisar con el estándar de código de WordPress.
