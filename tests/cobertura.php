<?php
// Guarda las líneas del plugin ejecutadas en cada proceso o petición.
if ( function_exists( 'pcov\\start' ) && getenv( 'BPW_COBERTURA' ) ) {
	\pcov\start();
	register_shutdown_function( function () {
		register_shutdown_function( function () { // Después de los cierres de WordPress.
			\pcov\stop();
			$archivos = array_filter( \pcov\waiting(), function ( $f ) {
				return 'boton-pago-webpay.php' === basename( $f );
			} );
			$lineas = $archivos ? \pcov\collect( \pcov\inclusive, array_values( $archivos ) ) : array();
			if ( $lineas ) {
				file_put_contents( getenv( 'BPW_COBERTURA' ) . '/' . uniqid( '', true ) . getmypid(), json_encode( reset( $lineas ) ) );
			}
		} );
	} );
}
