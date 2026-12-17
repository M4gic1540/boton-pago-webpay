# Botón de pago Webpay para WordPress

Requiere WordPress 6.2+, PHP 7.4+ y enlaces permanentes activos. No necesita otro backend.

## Instalar y probar
1. Plugins > Añadir nuevo > Subir plugin: sube el ZIP y actívalo. Crea la página "Resultado del pago"; no la borres.
2. Pagos Webpay > Ajustes: deja "Integración" y escribe los productos, uno por línea:
   `inscripcion | Inscripción general | 10000`
3. En la página agrega un bloque Shortcode: `[boton_pago producto="inscripcion"]`
   Texto del botón: `[boton_pago producto="inscripcion" texto="Pagar inscripción"]`
4. Paga con VISA 4051 8856 0044 6623, CVV 123, cualquier vencimiento futuro. Rechazo: 5186 0595 5959 0568, CVV 123. RUT 11.111.111-1, clave 123.
5. Prueba aprobar, rechazar y anular. Revisa Pagos Webpay > Pagos.

## Precio en USD, cobro en CLP
1. Pide una API Key en https://api.cmfchile.cl/api_cmf/contactanos.jsp y guárdala en Ajustes > Clave de la CMF, o en `wp-config.php`:
   define( 'BPW_CMF_LLAVE', 'tu_clave' );
2. Escribe el precio en dólares: `congreso | Congreso internacional | USD 100`
- Se usa el último dólar observado publicado. Si la CMF falla, se usa el último guardado, hasta 7 días. Después el botón se oculta.
- "Dólar fijo" reemplaza al valor de la CMF hasta que lo borres. Sirve para probar sin clave.
- Cada orden guarda el monto en USD, el dólar usado y el monto cobrado en CLP.

## Producción
1. Con las credenciales de Transbank, agrega a `wp-config.php`, antes de "That's all, stop editing!":
   define( 'BPW_COMERCIO', 'tu_codigo' );
   define( 'BPW_LLAVE', 'tu_llave_secreta' );
2. Cambia el ambiente a "Producción". El sitio debe usar HTTPS.
3. Haz una compra real de $50 con un producto temporal.

## Operación
- Si hay caché o firewall, excluye `/pago-webpay/*` y la página de resultado.
- El servidor debe poder conectarse a webpay3g.transbank.cl y webpay3gint.transbank.cl por HTTPS.
- WP-Cron corre con las visitas. Con poco tráfico, usa un cron real: revisa cada 10 minutos los pagos que quedaron a medias.
- Los correos usan `wp_mail`. Configura SMTP para que lleguen.
- Estado "revision": la respuesta de Transbank fue incierta. Se consulta durante 7 días; si persiste, revísalo en el portal de Transbank.
- Al desinstalar, la tabla de pagos se conserva.

## Ejecutar algo propio al aprobarse un pago
add_action( 'bpw_pago_aprobado', function ( $orden ) {
    // $orden->producto, $orden->monto, $orden->nombre, $orden->email, $orden->orden, $orden->ambiente
} );
