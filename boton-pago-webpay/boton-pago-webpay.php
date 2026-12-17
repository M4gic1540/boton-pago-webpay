<?php
/**
 * Plugin Name: Botón de pago Webpay
 * Description: Botón de pago con Webpay Plus (Transbank). Uso: [boton_pago producto="inscripcion"]
 * Version: 1.1.0
 * Requires at least: 6.2
 * Requires PHP: 7.4
 * License: GPL-2.0-or-later
 */

defined( 'ABSPATH' ) || exit;

final class BPW {

	const TABLA_VERSION = '2';
	// Credenciales de integración: son públicas, las publica Transbank en su SDK.
	const PRUEBA_COMERCIO = '597055555532';
	const PRUEBA_LLAVE    = '579B532A7440BB0C9079DED94D31EA1615BACEB56610332264630D42D0A36B1C';
	// Órdenes sin cerrar que la reconciliación vuelve a consultar.
	const ABIERTAS = array( 'pendiente', 'confirmando', 'revision' );

	public static function iniciar() {
		register_activation_hook( __FILE__, array( __CLASS__, 'activar' ) );
		register_deactivation_hook( __FILE__, array( __CLASS__, 'desactivar' ) );
		add_filter( 'cron_schedules', array( __CLASS__, 'intervalo' ) );
		add_action( 'bpw_reconciliar', array( __CLASS__, 'reconciliar' ) );
		add_action( 'init', array( __CLASS__, 'actualizar' ), 5 );
		add_action( 'init', array( __CLASS__, 'rutas' ), 20 );
		add_shortcode( 'boton_pago', array( __CLASS__, 'sc_boton' ) );
		add_shortcode( 'resultado_pago', array( __CLASS__, 'sc_resultado' ) );
		add_action( 'template_redirect', array( __CLASS__, 'sin_cache' ) );
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_init', array( __CLASS__, 'registrar_ajustes' ) );
		add_action( 'admin_notices', array( __CLASS__, 'avisos' ) );
	}

	/* ---------- Instalación ---------- */

	public static function tabla() {
		global $wpdb;
		return $wpdb->prefix . 'bpw_ordenes';
	}

	/** Al subir una versión nueva no se ejecuta la activación: aquí se actualiza la tabla. */
	public static function actualizar() {
		if ( self::TABLA_VERSION !== get_option( 'bpw_tabla_version' ) ) {
			self::crear_tabla();
		}
		self::programar(); // Si la tarea se perdió, nadie revisaría los pagos a medias.
	}

	private static function programar() {
		if ( ! wp_next_scheduled( 'bpw_reconciliar' ) ) {
			wp_schedule_event( time() + 600, 'bpw_10min', 'bpw_reconciliar' );
		}
	}

	private static function crear_tabla() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta(
			'CREATE TABLE ' . self::tabla() . " (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			clave varchar(36) NOT NULL,
			orden varchar(26) NOT NULL,
			token varchar(64) DEFAULT NULL,
			estado varchar(20) NOT NULL,
			ambiente varchar(12) NOT NULL,
			producto varchar(50) NOT NULL,
			descripcion varchar(150) NOT NULL,
			monto bigint(20) unsigned NOT NULL,
			usd_centavos bigint(20) unsigned DEFAULT NULL,
			dolar decimal(10,2) DEFAULT NULL,
			nombre varchar(100) NOT NULL,
			email varchar(100) NOT NULL,
			autorizacion varchar(10) DEFAULT NULL,
			creada datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY clave (clave),
			UNIQUE KEY orden (orden),
			UNIQUE KEY token (token),
			KEY estado (estado)
			) " . $wpdb->get_charset_collate() . ';'
		);
		update_option( 'bpw_tabla_version', self::TABLA_VERSION );
	}

	public static function activar() {
		self::crear_tabla();

		$pagina = (int) get_option( 'bpw_pagina_resultado' );
		if ( ! $pagina || 'publish' !== get_post_status( $pagina ) ) {
			$pagina = wp_insert_post(
				array(
					'post_type'    => 'page',
					'post_status'  => 'publish',
					'post_title'   => 'Resultado del pago',
					'post_content' => '<!-- wp:shortcode -->[resultado_pago]<!-- /wp:shortcode -->',
				)
			);
			update_option( 'bpw_pagina_resultado', (int) $pagina );
		}
		self::programar();
	}

	public static function desactivar() {
		wp_clear_scheduled_hook( 'bpw_reconciliar' );
	}

	public static function intervalo( $s ) {
		$s['bpw_10min'] = array( 'interval' => 600, 'display' => 'Cada 10 minutos' );
		return $s;
	}

	/* ---------- Configuración ---------- */

	public static function ambiente() {
		return 'produccion' === get_option( 'bpw_ambiente' ) ? 'produccion' : 'integracion';
	}

	/** Las constantes de wp-config.php mandan sobre lo guardado en la base de datos. */
	private static function credenciales( $ambiente ) {
		if ( 'produccion' !== $ambiente ) {
			return array( 'https://webpay3gint.transbank.cl', self::PRUEBA_COMERCIO, self::PRUEBA_LLAVE );
		}
		return array(
			'https://webpay3g.transbank.cl',
			defined( 'BPW_COMERCIO' ) ? BPW_COMERCIO : (string) get_option( 'bpw_comercio' ),
			defined( 'BPW_LLAVE' ) ? BPW_LLAVE : (string) get_option( 'bpw_llave' ),
		);
	}

	/** Lista "clave | nombre | precio". El precio es "10000" (CLP) o "USD 100" / "USD 99.50". */
	public static function productos() {
		$lista = array();
		foreach ( preg_split( '/\R/', (string) get_option( 'bpw_productos' ) ) as $linea ) {
			$p = array_map( 'trim', explode( '|', $linea ) );
			if ( 3 !== count( $p ) || '' === $p[0] ) {
				continue;
			}
			if ( ctype_digit( $p[2] ) && (int) $p[2] > 0 ) {
				$lista[ $p[0] ] = array( 'nombre' => $p[1], 'clp' => (int) $p[2], 'usd_centavos' => null );
			} elseif ( preg_match( '/^USD\s*(\d{1,6})(?:[.,](\d{1,2}))?$/i', $p[2], $m ) ) {
				$centavos = (int) $m[1] * 100 + (int) str_pad( isset( $m[2] ) ? $m[2] : '', 2, '0' );
				if ( $centavos > 0 ) {
					$lista[ $p[0] ] = array( 'nombre' => $p[1], 'clp' => null, 'usd_centavos' => $centavos );
				}
			}
		}
		return $lista;
	}

	/* ---------- Dólar ---------- */

	/** Dólar a usar: array( 'valor' => float, 'fecha' => 'Y-m-d' ), o null si no hay uno confiable. */
	public static function dolar() {
		$fijo = (float) get_option( 'bpw_dolar_fijo' );
		if ( $fijo > 0 ) {
			return array( 'valor' => $fijo, 'fecha' => '' );
		}
		$hoy      = wp_date( 'Y-m-d', null, new DateTimeZone( 'America/Santiago' ) );
		$guardado = get_option( 'bpw_dolar' );
		$guardado = is_array( $guardado ) && isset( $guardado['valor'], $guardado['fecha'] ) ? $guardado : null;
		// Fines de semana y feriados no tienen valor propio: se reintenta como máximo cada 30 minutos.
		if ( ( ! $guardado || $guardado['fecha'] !== $hoy ) && ! get_transient( 'bpw_dolar_espera' ) ) {
			set_transient( 'bpw_dolar_espera', 1, 30 * MINUTE_IN_SECONDS );
			$nuevo = self::consultar_cmf();
			if ( $nuevo ) {
				update_option( 'bpw_dolar', $nuevo );
				$guardado = $nuevo;
			}
		}
		// Un valor de más de 7 días ya no sirve para cobrar.
		return $guardado && strtotime( $guardado['fecha'] ) >= strtotime( $hoy ) - 7 * DAY_IN_SECONDS ? $guardado : null;
	}

	/** Último dólar observado publicado por la CMF, hasta 7 días atrás. */
	private static function consultar_cmf() {
		$llave = defined( 'BPW_CMF_LLAVE' ) ? BPW_CMF_LLAVE : (string) get_option( 'bpw_cmf_llave' );
		if ( '' === $llave ) {
			return null;
		}
		$limite = time() + 8;
		$zona   = new DateTimeZone( 'America/Santiago' );
		for ( $i = 0; $i <= 7 && time() < $limite; $i++ ) {
			$dia = time() - $i * DAY_IN_SECONDS;
			$r   = wp_remote_get(
				'https://api.cmfchile.cl/api-sbifv3/recursos_api/dolar/' . wp_date( 'Y/m', $dia, $zona ) . '/dias/' . wp_date( 'd', $dia, $zona ) .
					'?formato=json&apikey=' . rawurlencode( $llave ),
				array( 'timeout' => 4 )
			);
			if ( is_wp_error( $r ) ) {
				self::log( 'CMF no responde: ' . $r->get_error_code() );
				return null;
			}
			$d = json_decode( wp_remote_retrieve_body( $r ), true );
			if ( isset( $d['Dolares'][0]['Valor'] ) ) {
				$valor = (float) str_replace( array( '.', ',' ), array( '', '.' ), $d['Dolares'][0]['Valor'] );
				if ( $valor < 300 || $valor > 3000 ) {
					self::log( 'CMF entregó un dólar fuera de rango: ' . $valor );
					return null;
				}
				return array( 'valor' => $valor, 'fecha' => wp_date( 'Y-m-d', $dia, $zona ) );
			}
			$codigo = isset( $d['CodigoHTTP'] ) ? (int) $d['CodigoHTTP'] : (int) wp_remote_retrieve_response_code( $r );
			// La CMF puede informar el error en XML aunque se pida JSON.
			if ( 404 !== $codigo && ! preg_match( '/CodigoHTTP\D+404\b/', wp_remote_retrieve_body( $r ) ) ) {
				self::log( "CMF respondió HTTP $codigo. Revisa la clave." );
				return null;
			}
		}
		return null;
	}

	/** Agrega a un producto el monto en CLP. Devuelve null si falta el dólar. */
	private static function cotizar( array $producto ) {
		$producto['dolar'] = null;
		if ( null !== $producto['usd_centavos'] ) {
			$dolar = self::dolar();
			if ( ! $dolar ) {
				return null;
			}
			$producto['dolar'] = $dolar;
			$producto['clp']   = (int) round( $producto['usd_centavos'] * $dolar['valor'] / 100 );
		}
		return $producto;
	}

	/** Precio para mostrar: "$10.000" o "USD 100 ($95.050 CLP)". */
	private static function precio( $clp, $usd_centavos ) {
		if ( null === $usd_centavos ) {
			return self::pesos( $clp );
		}
		$usd = number_format( $usd_centavos / 100, $usd_centavos % 100 ? 2 : 0, ',', '.' );
		return "USD $usd (" . self::pesos( $clp ) . ' CLP)';
	}

	/** Motivo por el que no se puede cobrar, o cadena vacía si está todo listo. */
	private static function problema() {
		if ( ! get_option( 'permalink_structure' ) ) {
			return 'Activa los enlaces permanentes en Ajustes > Enlaces permanentes (cualquiera menos "Simple").';
		}
		list( , $comercio, $llave ) = self::credenciales( self::ambiente() );
		if ( '' === $comercio || '' === $llave ) {
			return 'Faltan el código de comercio o la llave secreta de producción.';
		}
		if ( 'produccion' === self::ambiente() && 'https' !== wp_parse_url( home_url(), PHP_URL_SCHEME ) ) {
			return 'En producción el sitio debe usar HTTPS.';
		}
		return '';
	}

	/* ---------- Transbank ---------- */

	/** Devuelve la respuesta como arreglo, o WP_Error. */
	private static function transbank( $metodo, $ruta, $ambiente, $cuerpo = null ) {
		list( $host, $comercio, $llave ) = self::credenciales( $ambiente );
		$r = wp_remote_request(
			$host . '/rswebpaytransaction/api/webpay/v1.2/transactions' . $ruta,
			array(
				'method'  => $metodo,
				'timeout' => 20,
				'headers' => array(
					'Content-Type'       => 'application/json',
					'Tbk-Api-Key-Id'     => $comercio,
					'Tbk-Api-Key-Secret' => $llave,
				),
				'body'    => null === $cuerpo ? '' : wp_json_encode( $cuerpo ),
			)
		);
		if ( is_wp_error( $r ) ) {
			return $r;
		}
		$codigo = (int) wp_remote_retrieve_response_code( $r );
		$datos  = json_decode( wp_remote_retrieve_body( $r ), true );
		if ( $codigo < 200 || $codigo > 299 || ! is_array( $datos ) ) {
			$detalle = is_array( $datos ) && isset( $datos['error_message'] ) ? $datos['error_message'] : 'respuesta no válida';
			return new WP_Error( 'bpw_transbank', "HTTP $codigo: $detalle" );
		}
		return $datos;
	}

	private static function log( $texto ) {
		error_log( '[boton-pago-webpay] ' . $texto ); // phpcs:ignore
	}

	/* ---------- Órdenes ---------- */

	private static function buscar( $campo, $valor ) {
		global $wpdb;
		if ( ! in_array( $campo, array( 'clave', 'orden', 'token' ), true ) || '' === $valor ) {
			return null;
		}
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::tabla() . " WHERE $campo = %s", $valor ) ); // phpcs:ignore
	}

	/** Cambio atómico: entre peticiones simultáneas solo una gana. */
	private static function cambiar( $id, array $desde, $hacia, $autorizacion = null ) {
		global $wpdb;
		$marcas = implode( ',', array_fill( 0, count( $desde ), '%s' ) );
		$sql    = 'UPDATE ' . self::tabla() . " SET estado = %s, autorizacion = COALESCE(NULLIF(%s, ''), autorizacion) WHERE id = %d AND estado IN ($marcas)";
		return 1 === $wpdb->query( $wpdb->prepare( $sql, array_merge( array( $hacia, (string) $autorizacion, $id ), $desde ) ) ); // phpcs:ignore
	}

	private static function aplicar( $orden, array $resp, array $desde ) {
		$aprobada = isset( $resp['response_code'], $resp['status'] ) && 0 === (int) $resp['response_code'] && 'AUTHORIZED' === $resp['status'];
		if ( ! $aprobada ) {
			self::cambiar( $orden->id, $desde, 'rechazada' );
			return;
		}
		if ( ! isset( $resp['buy_order'], $resp['amount'] ) || $resp['buy_order'] !== $orden->orden || (int) $resp['amount'] !== (int) $orden->monto ) {
			self::log( "Orden {$orden->orden}: el monto o la orden no coinciden con Transbank" );
			self::cambiar( $orden->id, $desde, 'revision' );
			return;
		}
		$autorizacion = isset( $resp['authorization_code'] ) ? $resp['authorization_code'] : '';
		if ( self::cambiar( $orden->id, $desde, 'pagada', $autorizacion ) ) {
			self::al_pagar( self::buscar( 'orden', $orden->orden ) );
		}
	}

	/** Se ejecuta una sola vez por orden pagada. */
	private static function al_pagar( $orden ) {
		try {
			$prueba = 'integracion' === $orden->ambiente ? '[PRUEBA] ' : '';
			$texto  = "Pago aprobado\n\n{$orden->descripcion}\nMonto: " . self::precio( $orden->monto, $orden->usd_centavos ) .
				( $orden->dolar ? "\nDólar usado: $" . number_format( (float) $orden->dolar, 2, ',', '.' ) : '' ) .
				"\nOrden: {$orden->orden}\nCódigo de autorización: {$orden->autorizacion}\n\n" . home_url();
			if ( ! wp_mail( $orden->email, $prueba . 'Comprobante de pago: ' . $orden->descripcion, "Hola {$orden->nombre}:\n\n" . $texto ) ) {
				self::log( "Orden {$orden->orden}: no se pudo enviar el comprobante" );
			}
			$admin = get_option( 'bpw_aviso' );
			if ( $admin ) {
				wp_mail( $admin, $prueba . 'Pago recibido: ' . $orden->descripcion, "{$orden->nombre} <{$orden->email}>\n\n" . $texto );
			}
			// Para código propio: add_action( 'bpw_pago_aprobado', function ( $orden ) { ... } );
			do_action( 'bpw_pago_aprobado', $orden );
		} catch ( \Throwable $e ) { // El cobro ya ocurrió: un fallo aquí no lo deshace.
			self::log( "Orden {$orden->orden} pagada, pero falló el aviso: " . $e->getMessage() );
		}
	}

	/** Mantiene el dólar al día desde el cron, para no demorar la página. */
	private static function dolar_al_dia() {
		foreach ( self::productos() as $p ) {
			if ( null !== $p['usd_centavos'] ) {
				self::dolar();
				return;
			}
		}
	}

	public static function reconciliar() {
		global $wpdb;
		self::dolar_al_dia();
		$marcas = implode( ',', array_fill( 0, count( self::ABIERTAS ), '%s' ) );
		// Transbank solo informa el estado durante 7 días: después queda para revisión manual.
		$hace_7_dias = gmdate( 'Y-m-d H:i:s', time() - 7 * DAY_IN_SECONDS );
		$wpdb->query( $wpdb->prepare( 'UPDATE ' . self::tabla() . " SET estado = 'revision' WHERE estado IN ('pendiente','confirmando') AND creada < %s", $hace_7_dias ) ); // phpcs:ignore
		$ordenes = $wpdb->get_results( // phpcs:ignore
			$wpdb->prepare(
				'SELECT * FROM ' . self::tabla() . " WHERE token IS NOT NULL AND creada < %s AND creada > %s AND estado IN ($marcas) ORDER BY id DESC LIMIT 30", // phpcs:ignore
				array_merge( array( gmdate( 'Y-m-d H:i:s', time() - 900 ), $hace_7_dias ), self::ABIERTAS )
			)
		);
		foreach ( $ordenes as $orden ) {
			$resp = self::transbank( 'GET', '/' . rawurlencode( $orden->token ), $orden->ambiente );
			if ( is_wp_error( $resp ) ) {
				self::log( "Orden {$orden->orden}: " . $resp->get_error_message() );
			} elseif ( isset( $resp['status'] ) && 'INITIALIZED' === $resp['status'] ) {
				self::cambiar( $orden->id, self::ABIERTAS, 'expirada' );
			} elseif ( isset( $resp['status'] ) ) {
				self::aplicar( $orden, $resp, self::ABIERTAS );
			}
		}
	}

	/* ---------- Rutas: /pago-webpay/iniciar/ y /pago-webpay/retorno/ ---------- */

	public static function rutas() {
		$uri  = isset( $_SERVER['REQUEST_URI'] ) ? wp_unslash( $_SERVER['REQUEST_URI'] ) : ''; // phpcs:ignore
		$ruta = untrailingslashit( (string) strtok( $uri, '?' ) );
		$base = untrailingslashit( (string) wp_parse_url( home_url(), PHP_URL_PATH ) );
		if ( $ruta === $base . '/pago-webpay/iniciar' ) {
			self::ruta_iniciar();
		} elseif ( $ruta === $base . '/pago-webpay/retorno' ) {
			self::ruta_retorno();
		}
	}

	private static function dato( array $origen, $campo ) {
		return isset( $origen[ $campo ] ) && is_string( $origen[ $campo ] ) ? sanitize_text_field( wp_unslash( $origen[ $campo ] ) ) : '';
	}

	private static function fallar( $mensaje, $codigo ) {
		wp_die( esc_html( $mensaje ), 'Pago', array( 'response' => (int) $codigo, 'back_link' => true ) );
	}

	private static function ruta_iniciar() {
		global $wpdb;
		nocache_headers();
		// Sin nonce a propósito: es un formulario público y una página en caché lo dejaría vencido.
		$metodo = isset( $_SERVER['REQUEST_METHOD'] ) ? $_SERVER['REQUEST_METHOD'] : ''; // phpcs:ignore
		if ( 'POST' !== $metodo ) {
			wp_safe_redirect( home_url( '/' ) );
			exit;
		}
		$clave_producto = self::dato( $_POST, 'bpw_producto' ); // phpcs:ignore
		$nombre         = self::dato( $_POST, 'bpw_nombre' ); // phpcs:ignore
		$email          = sanitize_email( self::dato( $_POST, 'bpw_email' ) ); // phpcs:ignore
		$productos      = self::productos();
		if ( '' !== self::problema() ) {
			self::fallar( 'El pago no está disponible por ahora.', 503 );
		}
		if ( ! isset( $productos[ $clave_producto ] ) ) {
			self::fallar( 'Producto no válido.', 400 );
		}
		if ( '' === $nombre || mb_strlen( $nombre ) > 100 || ! is_email( $email ) || strlen( $email ) > 100 ) {
			self::fallar( 'Revisa tu nombre y correo.', 400 );
		}

		$producto = self::cotizar( $productos[ $clave_producto ] );
		if ( ! $producto ) {
			self::fallar( 'El pago no está disponible por ahora.', 503 );
		}
		// El monto visto solo se compara, nunca se cobra. Si cambió el dólar, el cliente debe aceptarlo.
		if ( null !== $producto['usd_centavos'] && self::dato( $_POST, 'bpw_visto' ) !== (string) $producto['clp'] ) { // phpcs:ignore
			self::pagina_confirmar( $clave_producto, $producto, $nombre, $email );
		}
		$clave    = wp_generate_uuid4();
		$orden    = 'O-' . bin2hex( random_bytes( 12 ) );
		$ambiente = self::ambiente();
		$guardada = $wpdb->insert( // phpcs:ignore
			self::tabla(),
			array(
				'clave'       => $clave,
				'orden'       => $orden,
				'estado'      => 'creada',
				'ambiente'    => $ambiente,
				'producto'    => $clave_producto,
				'descripcion' => $producto['nombre'],
				'monto'       => $producto['clp'],
				'usd_centavos' => $producto['usd_centavos'],
				'dolar'       => $producto['dolar'] ? $producto['dolar']['valor'] : null,
				'nombre'      => $nombre,
				'email'       => $email,
				'creada'      => gmdate( 'Y-m-d H:i:s' ),
			)
		);
		$id = $wpdb->insert_id;
		if ( ! $guardada ) {
			self::log( 'No se pudo guardar la orden: ' . $wpdb->last_error );
			self::fallar( 'No se pudo iniciar el pago. Intenta de nuevo.', 500 );
		}
		$resp = self::transbank(
			'POST',
			'',
			$ambiente,
			array(
				'buy_order'  => $orden,
				'session_id' => $clave,
				'amount'     => $producto['clp'],
				'return_url' => home_url( '/pago-webpay/retorno/' ),
			)
		);
		if ( is_wp_error( $resp ) || empty( $resp['token'] ) || empty( $resp['url'] ) ) {
			self::log( "Orden $orden no creada: " . ( is_wp_error( $resp ) ? $resp->get_error_message() : 'sin token' ) );
			self::cambiar( $id, array( 'creada' ), 'error' );
			self::fallar( 'No se pudo iniciar el pago. Intenta de nuevo.', 502 );
		}
		if ( 1 !== $wpdb->update( self::tabla(), array( 'token' => $resp['token'], 'estado' => 'pendiente' ), array( 'id' => $id ) ) ) { // phpcs:ignore
			self::log( "Orden $orden: no se pudo guardar el token" );
			self::fallar( 'No se pudo iniciar el pago. Intenta de nuevo.', 500 );
		}
		header( 'Content-Type: text/html; charset=utf-8' );
		?><!DOCTYPE html>
<html lang="es"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Conectando con Webpay</title></head>
<body><form id="f" method="post" action="<?php echo esc_url( $resp['url'] ); ?>">
<input type="hidden" name="token_ws" value="<?php echo esc_attr( $resp['token'] ); ?>">
<p>Conectando con Webpay…</p><button type="submit">Continuar al pago</button></form>
<script>document.getElementById('f').submit()</script></body></html>
		<?php
		exit;
	}

	private static function pagina_confirmar( $clave, array $producto, $nombre, $email ) {
		header( 'Content-Type: text/html; charset=utf-8' );
		?><!DOCTYPE html>
<html lang="es"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Confirma el monto</title></head>
<body style="font:16px/1.5 system-ui,sans-serif;max-width:26rem;margin:4rem auto;padding:0 1rem"><h1>Confirma el monto</h1>
<p>El valor del dólar se actualizó. <?php echo esc_html( $producto['nombre'] ); ?>: <strong><?php echo esc_html( self::precio( $producto['clp'], $producto['usd_centavos'] ) ); ?></strong></p>
<form method="post" action="<?php echo esc_url( home_url( '/pago-webpay/iniciar/' ) ); ?>">
<input type="hidden" name="bpw_producto" value="<?php echo esc_attr( $clave ); ?>">
<input type="hidden" name="bpw_visto" value="<?php echo esc_attr( $producto['clp'] ); ?>">
<input type="hidden" name="bpw_nombre" value="<?php echo esc_attr( $nombre ); ?>">
<input type="hidden" name="bpw_email" value="<?php echo esc_attr( $email ); ?>">
<button type="submit">Continuar al pago</button></form></body></html>
		<?php
		exit;
	}

	private static function ruta_retorno() {
		nocache_headers();
		$datos     = array_merge( $_GET, $_POST ); // phpcs:ignore -- Transbank vuelve por GET o POST.
		$token     = self::dato( $datos, 'token_ws' );
		$anulado   = self::dato( $datos, 'TBK_TOKEN' );
		$num_orden = self::dato( $datos, 'TBK_ORDEN_COMPRA' );
		$orden     = null;

		if ( '' !== $anulado ) {          // Anuló, o hubo un error en el formulario.
			$orden = self::buscar( 'token', $anulado );
			if ( $orden ) {
				self::cambiar( $orden->id, array( 'pendiente' ), 'anulada' );
			}
		} elseif ( '' !== $token ) {      // Flujo normal: aprobado o rechazado.
			$orden = self::buscar( 'token', $token );
			if ( $orden && self::cambiar( $orden->id, array( 'pendiente' ), 'confirmando' ) ) {
				$resp = self::transbank( 'PUT', '/' . rawurlencode( $token ), $orden->ambiente );
				if ( is_wp_error( $resp ) ) { // No sabemos si cobró: lo resuelve la reconciliación.
					self::log( "Orden {$orden->orden}, confirmación incierta: " . $resp->get_error_message() );
					self::cambiar( $orden->id, array( 'confirmando' ), 'revision' );
				} else {
					self::aplicar( $orden, $resp, array( 'confirmando' ) );
				}
			}
		} elseif ( '' !== $num_orden ) {  // Se acabó el tiempo en el formulario.
			$orden = self::buscar( 'orden', $num_orden );
			if ( $orden ) {
				self::cambiar( $orden->id, array( 'pendiente' ), 'expirada' );
			}
		}

		$destino = get_permalink( (int) get_option( 'bpw_pagina_resultado' ) );
		$destino = $destino ? $destino : home_url( '/' );
		wp_safe_redirect( $orden ? add_query_arg( 'pago', $orden->clave, $destino ) : $destino, 303 );
		exit;
	}

	/* ---------- Shortcodes ---------- */

	private static function pesos( $monto ) {
		return '$' . number_format( (int) $monto, 0, ',', '.' );
	}

	public static function sc_boton( $atts ) {
		$a         = shortcode_atts( array( 'producto' => '', 'texto' => 'Pagar con Webpay' ), $atts, 'boton_pago' );
		$productos = self::productos();
		$problema  = isset( $productos[ $a['producto'] ] ) ? self::problema() : 'El producto "' . $a['producto'] . '" no existe en Pagos Webpay > Ajustes.';
		$p         = '' === $problema ? self::cotizar( $productos[ $a['producto'] ] ) : null;
		if ( '' === $problema && ! $p ) {
			$problema = 'No hay un valor del dólar vigente. Revisa la clave de la CMF en Pagos Webpay > Ajustes.';
		}
		if ( '' !== $problema ) {
			return current_user_can( 'manage_options' ) ? '<p><strong>Botón de pago (solo lo ven administradores):</strong> ' . esc_html( $problema ) . '</p>' : '';
		}
		wp_enqueue_style( 'bpw', plugins_url( 'estilo.css', __FILE__ ), array(), '1.1.0' );
		ob_start();
		?>
<form class="bpw" method="post" action="<?php echo esc_url( home_url( '/pago-webpay/iniciar/' ) ); ?>">
<?php if ( 'integracion' === self::ambiente() ) : ?><p class="bpw-prueba">Modo de prueba: no se cobra dinero.</p><?php endif; ?>
<p class="bpw-producto"><?php echo esc_html( $p['nombre'] ); ?>: <strong><?php echo esc_html( self::precio( $p['clp'], $p['usd_centavos'] ) ); ?></strong></p>
<?php if ( $p['dolar'] ) : ?><p class="bpw-dolar">Se cobra en pesos chilenos. Dólar<?php echo esc_html( ( $p['dolar']['fecha'] ? ' observado del ' . mysql2date( 'd-m-Y', $p['dolar']['fecha'] ) : '' ) . ': $' . number_format( $p['dolar']['valor'], 2, ',', '.' ) ); ?></p><input type="hidden" name="bpw_visto" value="<?php echo esc_attr( $p['clp'] ); ?>"><?php endif; ?>
<input type="hidden" name="bpw_producto" value="<?php echo esc_attr( $a['producto'] ); ?>">
<label>Nombre <input name="bpw_nombre" autocomplete="name" maxlength="100" required></label>
<label>Correo <input name="bpw_email" type="email" autocomplete="email" maxlength="100" required></label>
<button type="submit" class="wp-element-button"><?php echo esc_html( $a['texto'] ); ?></button>
</form>
		<?php
		return preg_replace( '/\s*\R\s*/', '', ob_get_clean() ); // Sin saltos: wpautop no inserta <br>.
	}

	public static function sin_cache() {
		if ( is_page( (int) get_option( 'bpw_pagina_resultado' ) ) && get_option( 'bpw_pagina_resultado' ) ) {
			defined( 'DONOTCACHEPAGE' ) || define( 'DONOTCACHEPAGE', true );
			nocache_headers();
		}
	}

	public static function sc_resultado() {
		$orden = self::buscar( 'clave', self::dato( $_GET, 'pago' ) ); // phpcs:ignore
		if ( ! $orden ) {
			return '<p>No encontramos el pago.</p>';
		}
		$textos = array(
			'pagada'    => 'Pago aprobado. Guarda el número de orden.',
			'rechazada' => 'Pago rechazado. No se realizó el cobro; puedes intentarlo de nuevo.',
			'anulada'   => 'Anulaste el pago. No se realizó el cobro.',
			'expirada'  => 'Se acabó el tiempo para pagar. Puedes intentarlo de nuevo.',
			'error'     => 'No se pudo iniciar el pago. Puedes intentarlo de nuevo.',
		);
		$texto = isset( $textos[ $orden->estado ] ) ? $textos[ $orden->estado ] : 'Estamos verificando tu pago. No pagues de nuevo todavía: recarga esta página en unos minutos.';
		$html  = '<p><strong>' . esc_html( $texto ) . '</strong></p><p>' . esc_html( $orden->descripcion ) . ': ' . esc_html( self::precio( $orden->monto, $orden->usd_centavos ) ) . '<br>Orden: ' . esc_html( $orden->orden );
		if ( $orden->autorizacion ) {
			$html .= '<br>Código de autorización: ' . esc_html( $orden->autorizacion );
		}
		return $html . '</p>';
	}

	/* ---------- Administración ---------- */

	public static function menu() {
		add_menu_page( 'Pagos Webpay', 'Pagos Webpay', 'manage_options', 'bpw', array( __CLASS__, 'pag_ordenes' ), 'dashicons-money-alt', 58 );
		add_submenu_page( 'bpw', 'Pagos', 'Pagos', 'manage_options', 'bpw', array( __CLASS__, 'pag_ordenes' ) );
		add_submenu_page( 'bpw', 'Ajustes de Webpay', 'Ajustes', 'manage_options', 'bpw-ajustes', array( __CLASS__, 'pag_ajustes' ) );
	}

	public static function registrar_ajustes() {
		$reglas = array(
			'bpw_ambiente'  => function ( $v ) {
				return 'produccion' === $v ? 'produccion' : 'integracion';
			},
			'bpw_comercio'  => function ( $v ) {
				return preg_replace( '/\D/', '', (string) $v );
			},
			'bpw_llave'     => function ( $v ) { // En blanco conserva la llave guardada.
				$v = trim( (string) $v );
				return '' === $v ? (string) get_option( 'bpw_llave' ) : $v;
			},
			'bpw_cmf_llave' => function ( $v ) { // En blanco conserva la clave guardada.
				$v = trim( sanitize_text_field( (string) $v ) );
				delete_transient( 'bpw_dolar_espera' );
				return '' === $v ? (string) get_option( 'bpw_cmf_llave' ) : $v;
			},
			'bpw_dolar_fijo' => function ( $v ) {
				$v = (float) str_replace( ',', '.', trim( (string) $v ) );
				if ( 0.0 !== $v && ( $v < 300 || $v > 3000 ) ) {
					add_settings_error( 'bpw_dolar_fijo', 'rango', 'El dólar fijo debe estar entre 300 y 3000, sin separador de miles.' );
					return get_option( 'bpw_dolar_fijo' );
				}
				return $v > 0 ? (string) round( $v, 2 ) : '';
			},
			'bpw_productos' => 'sanitize_textarea_field',
			'bpw_aviso'     => 'sanitize_email',
		);
		foreach ( $reglas as $opcion => $limpiar ) {
			register_setting( 'bpw', $opcion, array( 'sanitize_callback' => $limpiar ) );
		}
	}

	public static function avisos() {
		$p = self::problema();
		if ( $p && current_user_can( 'manage_options' ) ) {
			echo '<div class="notice notice-warning"><p><strong>Botón de pago Webpay:</strong> ' . esc_html( $p ) . '</p></div>';
		}
	}

	public static function pag_ajustes() {
		$productos = (string) get_option( 'bpw_productos' );
		?>
<div class="wrap"><h1>Ajustes de Webpay</h1>
		<?php settings_errors(); ?>
<form method="post" action="options.php">
		<?php settings_fields( 'bpw' ); ?>
<table class="form-table" role="presentation">
<tr><th><label for="bpw_ambiente">Ambiente</label></th><td><select id="bpw_ambiente" name="bpw_ambiente">
<option value="integracion" <?php selected( self::ambiente(), 'integracion' ); ?>>Integración (pruebas, sin cobro)</option>
<option value="produccion" <?php selected( self::ambiente(), 'produccion' ); ?>>Producción (cobros reales)</option></select></td></tr>
<tr><th><label for="bpw_productos">Productos</label></th><td>
<textarea id="bpw_productos" name="bpw_productos" rows="6" class="large-text code" placeholder="inscripcion | Inscripción general | 10000"><?php echo esc_textarea( $productos ); ?></textarea>
<p class="description">Uno por línea: <code>clave | nombre | precio</code>. El precio va en pesos sin puntos (<code>10000</code>) o en dólares (<code>USD 100</code>). En la página: <code>[boton_pago producto="clave"]</code></p></td></tr>
<tr><th><label for="bpw_cmf_llave">Clave de la CMF</label></th><td>
		<?php if ( defined( 'BPW_CMF_LLAVE' ) ) : ?>Definida en wp-config.php<?php else : ?>
<input id="bpw_cmf_llave" name="bpw_cmf_llave" type="password" class="regular-text" autocomplete="new-password" placeholder="<?php echo get_option( 'bpw_cmf_llave' ) ? 'Guardada. Déjalo en blanco para conservarla' : ''; ?>"><?php endif; ?>
<p class="description">Solo para precios en USD: obtiene el dólar observado del día.
		<?php
		$dolar = get_option( 'bpw_dolar' );
		echo is_array( $dolar ) ? esc_html( 'Último valor: $' . number_format( $dolar['valor'], 2, ',', '.' ) . ' del ' . mysql2date( 'd-m-Y', $dolar['fecha'] ) . '.' ) : '';
		?>
</p></td></tr>
<tr><th><label for="bpw_dolar_fijo">Dólar fijo</label></th><td><input id="bpw_dolar_fijo" name="bpw_dolar_fijo" class="small-text" inputmode="decimal" value="<?php echo esc_attr( get_option( 'bpw_dolar_fijo' ) ); ?>"><p class="description">Opcional. Si lo completas, reemplaza al valor de la CMF hasta que lo borres.</p></td></tr>
<tr><th><label for="bpw_comercio">Código de comercio</label></th><td>
		<?php if ( defined( 'BPW_COMERCIO' ) ) : ?>Definido en wp-config.php<?php else : ?>
<input id="bpw_comercio" name="bpw_comercio" class="regular-text" value="<?php echo esc_attr( get_option( 'bpw_comercio' ) ); ?>"><p class="description">Solo para producción.</p><?php endif; ?></td></tr>
<tr><th><label for="bpw_llave">Llave secreta</label></th><td>
		<?php if ( defined( 'BPW_LLAVE' ) ) : ?>Definida en wp-config.php<?php else : ?>
<input id="bpw_llave" name="bpw_llave" type="password" class="regular-text" autocomplete="new-password" placeholder="<?php echo get_option( 'bpw_llave' ) ? 'Guardada. Déjalo en blanco para conservarla' : ''; ?>"><p class="description">Solo para producción. Es más seguro definir <code>BPW_LLAVE</code> en wp-config.php.</p><?php endif; ?></td></tr>
<tr><th><label for="bpw_aviso">Avisar pagos a</label></th><td><input id="bpw_aviso" name="bpw_aviso" type="email" class="regular-text" value="<?php echo esc_attr( get_option( 'bpw_aviso' ) ); ?>"></td></tr>
</table>
		<?php submit_button(); ?>
</form></div>
		<?php
	}

	public static function pag_ordenes() {
		global $wpdb;
		$por_pagina = 50;
		$pagina     = max( 1, isset( $_GET['paged'] ) ? absint( $_GET['paged'] ) : 1 ); // phpcs:ignore
		$total      = (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . self::tabla() ); // phpcs:ignore
		$ordenes    = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::tabla() . ' ORDER BY id DESC LIMIT %d OFFSET %d', $por_pagina, ( $pagina - 1 ) * $por_pagina ) ); // phpcs:ignore
		echo '<div class="wrap"><h1>Pagos Webpay</h1><table class="widefat striped"><thead><tr><th>Fecha</th><th>Estado</th><th>Producto</th><th>Monto</th><th>Nombre</th><th>Correo</th><th>Orden</th><th>Autorización</th></tr></thead><tbody>';
		if ( ! $ordenes ) {
			echo '<tr><td colspan="8">Todavía no hay pagos.</td></tr>';
		}
		foreach ( $ordenes as $o ) {
			$estado = $o->estado . ( 'integracion' === $o->ambiente ? ' (prueba)' : '' );
			echo '<tr>';
			foreach ( array( get_date_from_gmt( $o->creada, 'd-m-Y H:i' ), $estado, $o->descripcion, self::precio( $o->monto, $o->usd_centavos ), $o->nombre, $o->email, $o->orden, (string) $o->autorizacion ) as $celda ) {
				echo '<td>' . esc_html( $celda ) . '</td>';
			}
			echo '</tr>';
		}
		echo '</tbody></table><p>' . wp_kses_post( (string) paginate_links( array( 'base' => add_query_arg( 'paged', '%#%' ), 'format' => '', 'current' => $pagina, 'total' => max( 1, (int) ceil( $total / $por_pagina ) ) ) ) ) . '</p></div>';
	}
}

BPW::iniciar();
