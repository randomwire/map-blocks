<?php
/**
 * Route Map block.
 *
 * @var array    $attributes Block attributes.
 * @var string   $content    Block inner HTML (empty).
 * @var WP_Block $block      Block instance.
 */

if ( empty( $attributes['attachmentId'] ) || ! function_exists( 'map_blocks_route_get' ) ) {
	return;
}

$route = map_blocks_route_get( (int) $attributes['attachmentId'] );
if ( is_wp_error( $route ) ) {
	if ( current_user_can( 'edit_posts' ) ) {
		echo '<p class="map-blocks-route__notice">' . esc_html( sprintf( /* translators: %s: error message */ __( 'Route Map: %s', 'map-blocks' ), $route->get_error_message() ) ) . '</p>';
	}
	return;
}

$stats     = $route['stats'];
$height    = max( 200, min( 1200, (int) ( $attributes['height'] ?? 480 ) ) );
$color     = sanitize_hex_color( $attributes['lineColor'] ?? '' ) ?: '#d33';
// Stats and the profile describe one route. "auto" shows them only when the file is essentially
// one route (stats['one_route']: its longest joined-up route is 90%+ of the total), using that route;
// "always" also shows them for several routes, totalled; "never" hides them.
$mode      = in_array( $attributes['statsMode'] ?? 'auto', array( 'auto', 'always', 'never' ), true ) ? $attributes['statsMode'] : 'auto';
$use_main  = ! empty( $stats['one_route'] );
$show_stat = $stats['lines'] > 0 && ( 'always' === $mode || ( 'auto' === $mode && $use_main ) );
$set       = $use_main ? $stats['main'] : $stats['all'];
$profile   = $show_stat && ! empty( $attributes['showElevation'] ) && ! empty( $set['has_elevation'] );
$download  = ! empty( $attributes['allowDownload'] );
$label     = strtoupper( $stats['format'] );

wp_enqueue_script_module( 'map-blocks-route', plugins_url( 'lib/route-map.js', MAP_BLOCKS_FILE ), array(), MAP_BLOCKS_VERSION . '.' . filemtime( dirname( MAP_BLOCKS_FILE ) . '/lib/route-map.js' ) );

$wrapper = get_block_wrapper_attributes(
	array(
		'class'         => 'map-blocks-route',
		'data-geojson'  => $route['geojson_url'],
		'data-leaflet'  => map_blocks_get_leaflet_url(),
		'data-supercluster' => map_blocks_get_supercluster_url(),
		'data-images'   => plugins_url( 'lib/images/', MAP_BLOCKS_FILE ),
		'data-token'    => map_blocks_get_mapbox_token(),
		'data-color'    => $color,
		'data-profile'  => $profile ? ( $use_main ? 'main' : 'all' ) : '',
	)
);
?>
<figure <?php echo $wrapper; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped by get_block_wrapper_attributes(). ?>>
	<div class="map-blocks-route__map" style="height:<?php echo (int) $height; ?>px" role="application" aria-label="<?php esc_attr_e( 'Interactive route map', 'map-blocks' ); ?>"></div>
	<?php if ( $profile ) : ?>
		<div class="map-blocks-route__profile"></div>
	<?php endif; ?>
	<?php if ( $show_stat || $download ) : ?>
		<figcaption class="map-blocks-route__stats">
			<?php if ( $show_stat ) : ?>
				<span><?php esc_html_e( 'Distance', 'map-blocks' ); ?> <strong><?php echo esc_html( map_blocks_route_format_km( $set['distance'] ) ); ?></strong></span>
				<?php if ( ! empty( $set['has_elevation'] ) ) : ?>
					<span><?php esc_html_e( 'Ascent', 'map-blocks' ); ?> <strong><?php echo esc_html( number_format_i18n( $set['ascent'] ) ); ?> m</strong></span>
					<span><?php esc_html_e( 'Descent', 'map-blocks' ); ?> <strong><?php echo esc_html( number_format_i18n( $set['descent'] ) ); ?> m</strong></span>
					<span><?php esc_html_e( 'Highest', 'map-blocks' ); ?> <strong><?php echo esc_html( number_format_i18n( $set['max_ele'] ) ); ?> m</strong></span>
				<?php endif; ?>
			<?php endif; ?>
			<?php if ( $download ) : ?>
				<a class="map-blocks-route__download" href="<?php echo esc_url( $route['file_url'] ); ?>" download>
					<?php
					/* translators: %s: file format, e.g. GPX */
					echo esc_html( sprintf( __( 'Download %s', 'map-blocks' ), $label ) );
					?>
				</a>
			<?php endif; ?>
		</figcaption>
	<?php endif; ?>
	<noscript><p><?php esc_html_e( 'The map needs JavaScript.', 'map-blocks' ); ?></p></noscript>
</figure>
