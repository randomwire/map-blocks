<?php
/**
 * Parser check for the Route Map: prints what each file turns into. Read-only.
 *
 *   wp eval-file tests/route-data-check.php file1.gpx file2.kml ...
 *
 * Loads includes/route-data.php itself when the plugin isn't active (or is an older version).
 */
if ( ! function_exists( 'map_blocks_route_build' ) ) {
	require_once dirname( __DIR__ ) . '/includes/route-data.php';
}

foreach ( $args as $path ) {
	$t     = microtime( true );
	$built = map_blocks_route_build( $path );
	$ms    = (int) ( ( microtime( true ) - $t ) * 1000 );
	if ( is_wp_error( $built ) ) {
		printf( "%-34s ERROR %s\n", basename( $path ), $built->get_error_message() );
		continue;
	}
	$s      = $built['stats'];
	$coords = 0;
	foreach ( $built['geojson']['features'] as $f ) {
		if ( 'LineString' === $f['geometry']['type'] ) {
			$coords += count( $f['geometry']['coordinates'] );
		}
	}
	printf(
		"%-30s %-7s lines:%-3d routes:%-3d one:%-3s points:%-4d main:%-8s all:%-8s ele:%s up:%d down:%d range:%s-%s drawn-coords:%d json:%dKB (from %dKB) %dms\n",
		basename( $path ),
		$s['format'],
		$s['lines'],
		$s['routes'],
		$s['one_route'] ? 'yes' : 'no',
		$s['points'],
		map_blocks_route_format_km( $s['main']['distance'] ),
		map_blocks_route_format_km( $s['all']['distance'] ),
		$s['main']['has_elevation'] ? 'yes' : 'no',
		$s['main']['ascent'],
		$s['main']['descent'],
		$s['main']['min_ele'] ?? '-',
		$s['main']['max_ele'] ?? '-',
		$coords,
		strlen( wp_json_encode( $built['geojson'] ) ) / 1024,
		filesize( $path ) / 1024,
		$ms
	);
}
