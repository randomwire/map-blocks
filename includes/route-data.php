<?php
/**
 * Route Map data: accept GPX, KML and GeoJSON uploads, turn them into one simple GeoJSON shape,
 * work out stats, and cache the result beside the upload.
 *
 * The converted file ("<upload>.map-blocks.geojson") holds only what the map draws:
 *   - LineString features: coordinates [lng, lat] or [lng, lat, ele], simplified to ~3 m; optional name.
 *   - Point features: properties name and description (description is filtered HTML).
 * Stats are kept in the attachment's `_map_blocks_route` meta, keyed on the upload's size and mtime.
 *
 * @package MapBlocks
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const MAP_BLOCKS_ROUTE_META      = '_map_blocks_route';
const MAP_BLOCKS_ROUTE_FORMAT    = 5; // Bump to rebuild every cached route after a parser change.
const MAP_BLOCKS_ROUTE_TOLERANCE = 3; // Metres; line simplification for drawing.

/**
 * File types the Route Map accepts.
 *
 * @return array<string,string> Extension => MIME type.
 */
function map_blocks_route_mimes() {
	return array(
		'gpx'     => 'application/gpx+xml',
		'kml'     => 'application/vnd.google-earth.kml+xml',
		'geojson' => 'application/geo+json',
	);
}

/**
 * Allow the route file types in the Media Library.
 *
 * @param array $mimes Allowed MIME types.
 * @return array
 */
function map_blocks_route_upload_mimes( $mimes ) {
	foreach ( map_blocks_route_mimes() as $ext => $type ) {
		if ( ! isset( $mimes[ $ext ] ) ) {
			$mimes[ $ext ] = $type;
		}
	}
	return $mimes;
}

/**
 * Work out which route format a file holds from its first bytes, whatever its name.
 *
 * @param string $path File path.
 * @return string 'gpx', 'kml', 'geojson' or '' when it is none of them.
 */
function map_blocks_route_sniff( $path ) {
	$head = is_readable( $path ) ? (string) file_get_contents( $path, false, null, 0, 2000 ) : '';
	$head = ltrim( preg_replace( '/^\xEF\xBB\xBF/', '', $head ) );
	if ( '' === $head ) {
		return '';
	}
	if ( '<' === $head[0] ) {
		if ( false !== stripos( $head, '<gpx' ) ) {
			return 'gpx';
		}
		if ( false !== stripos( $head, '<kml' ) ) {
			return 'kml';
		}
		return '';
	}
	if ( '{' === $head[0] && preg_match( '/"type"\s*:/', $head ) ) {
		return 'geojson';
	}
	return '';
}

/**
 * WordPress checks an upload's real content type and rejects XML or JSON files that claim to be GPX,
 * KML or GeoJSON. Accept them when the content matches the extension.
 *
 * @param array       $data     Result so far: ext, type, proper_filename.
 * @param string      $file     Full path to the uploaded file.
 * @param string      $filename The file's name.
 * @param array|null  $mimes    Allowed MIME types.
 * @return array
 */
function map_blocks_route_check_filetype( $data, $file, $filename, $mimes ) {
	if ( ! empty( $data['ext'] ) && ! empty( $data['type'] ) ) {
		return $data; // Already accepted (e.g. Mapthread validated a GPX).
	}
	$ext   = strtolower( pathinfo( $filename, PATHINFO_EXTENSION ) );
	$types = map_blocks_route_mimes();
	if ( isset( $types[ $ext ] ) && map_blocks_route_sniff( $file ) === $ext ) {
		$data['ext']             = $ext;
		$data['type']            = $types[ $ext ];
		$data['proper_filename'] = false;
	}
	return $data;
}

/**
 * Read a route file into lines and points.
 *
 * @param string $path File path.
 * @return array|WP_Error { lines: list<list<float[]>>, line_names: string[], points: list<array{0:float,1:float,2:string,3:string}> }
 */
function map_blocks_route_read( $path ) {
	$format = map_blocks_route_sniff( $path );
	if ( '' === $format ) {
		return new WP_Error( 'map_blocks_route_format', __( 'This file is not a GPX, KML or GeoJSON file.', 'map-blocks' ) );
	}
	$text = file_get_contents( $path );
	if ( false === $text ) {
		return new WP_Error( 'map_blocks_route_read', __( 'The file could not be read.', 'map-blocks' ) );
	}
	$text = preg_replace( '/^\xEF\xBB\xBF/', '', $text );

	if ( 'geojson' === $format ) {
		$out = map_blocks_route_read_geojson( $text );
	} else {
		$doc      = new DOMDocument();
		$previous = libxml_use_internal_errors( true );
		// LIBXML_NONET: never fetch anything; entities are not substituted (no LIBXML_NOENT).
		$ok = $doc->loadXML( $text, LIBXML_NONET | LIBXML_COMPACT | LIBXML_PARSEHUGE );
		libxml_clear_errors();
		libxml_use_internal_errors( $previous );
		if ( ! $ok ) {
			return new WP_Error( 'map_blocks_route_xml', __( 'The file is not valid XML.', 'map-blocks' ) );
		}
		$out = 'gpx' === $format ? map_blocks_route_read_gpx( $doc ) : map_blocks_route_read_kml( $doc );
	}
	if ( is_wp_error( $out ) ) {
		return $out;
	}
	if ( ! $out['lines'] && ! $out['points'] ) {
		return new WP_Error( 'map_blocks_route_empty', __( 'The file has no tracks, routes or places to show.', 'map-blocks' ) );
	}
	$out['format'] = $format;
	return $out;
}

/**
 * First direct-or-nested child element with this local name, as text.
 *
 * @param DOMElement $el   Parent element.
 * @param string     $name Local name.
 * @return string
 */
function map_blocks_route_child_text( $el, $name ) {
	foreach ( $el->childNodes as $child ) {
		if ( $child instanceof DOMElement && $child->localName === $name ) {
			return trim( $child->textContent );
		}
	}
	return '';
}

/**
 * A plausible height in metres, or null. Apps write placeholders such as Gaia's -19999 for "unknown".
 *
 * @param mixed $ele Height.
 * @return float|null
 */
function map_blocks_route_ele( $ele ) {
	if ( ! is_numeric( $ele ) ) {
		return null;
	}
	$ele = (float) $ele;
	return ( $ele < -500 || $ele > 9000 ) ? null : round( $ele, 1 );
}

/**
 * A valid latitude/longitude pair, or null.
 *
 * @param mixed $lat Latitude.
 * @param mixed $lng Longitude.
 * @return float[]|null [lng, lat]
 */
function map_blocks_route_ll( $lat, $lng ) {
	if ( ! is_numeric( $lat ) || ! is_numeric( $lng ) ) {
		return null;
	}
	$lat = (float) $lat;
	$lng = (float) $lng;
	if ( $lat < -90 || $lat > 90 || $lng < -180 || $lng > 180 ) {
		return null;
	}
	return array( $lng, $lat );
}

/**
 * GPX: tracks (each trkseg is a line); routes only when there is no track, so a file holding both
 * the recorded track and the planned route doesn't draw the line twice; waypoints as places.
 *
 * @param DOMDocument $doc Parsed file.
 * @return array
 */
function map_blocks_route_read_gpx( $doc ) {
	$out = array( 'lines' => array(), 'line_names' => array(), 'route_ids' => array(), 'points' => array() );

	$collect = function ( $parent, $tag ) {
		$line = array();
		foreach ( $parent->getElementsByTagNameNS( '*', $tag ) as $pt ) {
			$c = map_blocks_route_ll( $pt->getAttribute( 'lat' ), $pt->getAttribute( 'lon' ) );
			if ( ! $c ) {
				continue;
			}
			$ele = map_blocks_route_ele( map_blocks_route_child_text( $pt, 'ele' ) );
			if ( null !== $ele ) {
				$c[] = $ele;
			}
			$line[] = $c;
		}
		return $line;
	};

	foreach ( $doc->getElementsByTagNameNS( '*', 'trk' ) as $t => $trk ) {
		$name = map_blocks_route_child_text( $trk, 'name' );
		foreach ( $trk->getElementsByTagNameNS( '*', 'trkseg' ) as $seg ) {
			$line = $collect( $seg, 'trkpt' );
			if ( count( $line ) > 1 ) {
				$out['lines'][]      = $line;
				$out['line_names'][] = $name;
				$out['route_ids'][]  = "trk$t"; // A track's segments are one route.
			}
		}
	}
	if ( ! $out['lines'] ) {
		foreach ( $doc->getElementsByTagNameNS( '*', 'rte' ) as $r => $rte ) {
			$line = $collect( $rte, 'rtept' );
			if ( count( $line ) > 1 ) {
				$out['lines'][]      = $line;
				$out['line_names'][] = map_blocks_route_child_text( $rte, 'name' );
				$out['route_ids'][]  = "rte$r";
			}
		}
	}
	foreach ( $doc->getElementsByTagNameNS( '*', 'wpt' ) as $wpt ) {
		$c = map_blocks_route_ll( $wpt->getAttribute( 'lat' ), $wpt->getAttribute( 'lon' ) );
		if ( $c ) {
			$desc = map_blocks_route_child_text( $wpt, 'desc' );
			if ( '' === $desc ) {
				$desc = map_blocks_route_child_text( $wpt, 'cmt' );
			}
			$out['points'][] = array( $c[0], $c[1], map_blocks_route_child_text( $wpt, 'name' ), $desc );
		}
	}
	return $out;
}

/**
 * KML "lng,lat[,alt] lng,lat[,alt] ..." -> list of [lng, lat(, alt)].
 *
 * @param string $text Coordinates text.
 * @return list<float[]>
 */
function map_blocks_route_kml_coords( $text ) {
	$line = array();
	foreach ( preg_split( '/\s+/', trim( $text ) ) as $tuple ) {
		$p = explode( ',', $tuple );
		if ( count( $p ) < 2 ) {
			continue;
		}
		$c = map_blocks_route_ll( $p[1], $p[0] );
		if ( ! $c ) {
			continue;
		}
		$ele = isset( $p[2] ) ? map_blocks_route_ele( $p[2] ) : null;
		if ( null !== $ele && 0.0 !== $ele ) { // My Maps writes 0 for "no height".
			$c[] = $ele;
		}
		$line[] = $c;
	}
	return $line;
}

/**
 * Google My Maps writes its own style IDs ("icon-1899-0288D1-nodesc-normal", "line-000000-1200-...").
 *
 * @param DOMDocument $doc Parsed KML.
 * @return bool
 */
function map_blocks_route_is_my_maps( $doc ) {
	foreach ( $doc->getElementsByTagNameNS( '*', 'Style' ) as $style ) {
		if ( preg_match( '/^(icon|line|poly)-[0-9A-F]{4,6}-/i', $style->getAttribute( 'id' ) ) || preg_match( '/^(icon|line|poly)-\d+-[0-9A-F]{6}/i', $style->getAttribute( 'id' ) ) ) {
			return true;
		}
	}
	return false;
}

/**
 * Inside mainland China, where Google's maps use the GCJ-02 grid (offset by up to ~500 m from GPS
 * and from OpenStreetMap/Mapbox). A coarse outline made of boxes, minus Taiwan, Hong Kong, Macau and
 * neighbouring countries that the boxes clip; good enough to decide whether a place needs moving.
 *
 * @param float $lng Longitude.
 * @param float $lat Latitude.
 * @return bool
 */
function map_blocks_route_in_mainland_china( $lng, $lat ) {
	// [north, west, south, east]
	$inside  = array(
		array( 49.2204, 79.4462, 42.8899, 96.3300 ),
		array( 54.1415, 109.6872, 39.3742, 135.0002 ),
		array( 42.8899, 73.1246, 29.5297, 124.1433 ),
		array( 29.5297, 82.9684, 26.7186, 97.0352 ),
		array( 29.5297, 97.0253, 20.4141, 124.3674 ),
		array( 20.4141, 107.9758, 17.8715, 111.7441 ),
	);
	$outside = array(
		array( 25.3986, 119.9213, 21.7850, 122.4976 ), // Taiwan
		array( 22.5100, 113.8300, 22.1500, 114.4400 ), // Hong Kong
		array( 22.2200, 113.5200, 22.1000, 113.6100 ), // Macau
		array( 22.2840, 101.8652, 20.0988, 106.6650 ), // Laos, Vietnam
		array( 21.5422, 106.4525, 20.4878, 108.0510 ), // Vietnam
		array( 55.8175, 109.0323, 50.3257, 119.1270 ), // Mongolia, Russia
		array( 55.8175, 127.4568, 49.5574, 137.0227 ), // Russia
		array( 44.8922, 131.2662, 42.5692, 137.0227 ), // Russia, North Korea
	);
	$in = function ( $boxes ) use ( $lng, $lat ) {
		foreach ( $boxes as $b ) {
			if ( $lat <= $b[0] && $lat >= $b[2] && $lng >= $b[1] && $lng <= $b[3] ) {
				return true;
			}
		}
		return false;
	};
	return $in( $inside ) && ! $in( $outside );
}

/**
 * WGS-84 -> GCJ-02, the standard published transform (the same one the Chongqing walking map uses).
 *
 * @param float $lng Longitude.
 * @param float $lat Latitude.
 * @return float[] [lng, lat]
 */
function map_blocks_route_wgs_to_gcj( $lng, $lat ) {
	$a   = 6378245.0;
	$ee  = 0.00669342162296594323;
	$x   = $lng - 105.0;
	$y   = $lat - 35.0;
	$pi  = M_PI;
	$dlat = -100.0 + 2.0 * $x + 3.0 * $y + 0.2 * $y * $y + 0.1 * $x * $y + 0.2 * sqrt( abs( $x ) );
	$dlat += ( 20.0 * sin( 6.0 * $x * $pi ) + 20.0 * sin( 2.0 * $x * $pi ) ) * 2.0 / 3.0;
	$dlat += ( 20.0 * sin( $y * $pi ) + 40.0 * sin( $y / 3.0 * $pi ) ) * 2.0 / 3.0;
	$dlat += ( 160.0 * sin( $y / 12.0 * $pi ) + 320 * sin( $y * $pi / 30.0 ) ) * 2.0 / 3.0;
	$dlng = 300.0 + $x + 2.0 * $y + 0.1 * $x * $x + 0.1 * $x * $y + 0.1 * sqrt( abs( $x ) );
	$dlng += ( 20.0 * sin( 6.0 * $x * $pi ) + 20.0 * sin( 2.0 * $x * $pi ) ) * 2.0 / 3.0;
	$dlng += ( 20.0 * sin( $x * $pi ) + 40.0 * sin( $x / 3.0 * $pi ) ) * 2.0 / 3.0;
	$dlng += ( 150.0 * sin( $x / 12.0 * $pi ) + 300.0 * sin( $x / 30.0 * $pi ) ) * 2.0 / 3.0;
	$rad   = $lat / 180.0 * $pi;
	$magic = 1 - $ee * sin( $rad ) * sin( $rad );
	$sqrt  = sqrt( $magic );
	$dlat  = ( $dlat * 180.0 ) / ( ( $a * ( 1 - $ee ) ) / ( $magic * $sqrt ) * $pi );
	$dlng  = ( $dlng * 180.0 ) / ( $a / $sqrt * cos( $rad ) * $pi );
	return array( $lng + $dlng, $lat + $dlat );
}

/**
 * GCJ-02 -> WGS-84 by iterating the forward transform (accurate to well under a metre).
 *
 * @param float[] $p [lng, lat(, ele)].
 * @return float[]
 */
function map_blocks_route_gcj_to_wgs( $p ) {
	$w = array( $p[0], $p[1] );
	for ( $i = 0; $i < 5; $i++ ) {
		$g    = map_blocks_route_wgs_to_gcj( $w[0], $w[1] );
		$w[0] -= $g[0] - $p[0];
		$w[1] -= $g[1] - $p[1];
	}
	$p[0] = round( $w[0], 7 );
	$p[1] = round( $w[1], 7 );
	return $p;
}

/**
 * KML: every Placemark's Points, LineStrings and gx:Tracks (MultiGeometry included). Polygons are skipped.
 * Google My Maps files have places in mainland China on Google's GCJ-02 grid; those are moved back
 * to WGS-84 so they sit right on the Mapbox map. (GPX from a GPS is WGS-84 already and is left alone.)
 *
 * @param DOMDocument $doc Parsed file.
 * @return array
 */
function map_blocks_route_read_kml( $doc ) {
	$out = map_blocks_route_read_kml_raw( $doc );
	if ( map_blocks_route_is_my_maps( $doc ) ) {
		$moved = 0;
		$fix   = function ( $p ) use ( &$moved ) {
			if ( map_blocks_route_in_mainland_china( $p[0], $p[1] ) ) {
				$moved++;
				return map_blocks_route_gcj_to_wgs( $p );
			}
			return $p;
		};
		foreach ( $out['lines'] as $i => $line ) {
			$out['lines'][ $i ] = array_map( $fix, $line );
		}
		foreach ( $out['points'] as $i => $pt ) {
			$out['points'][ $i ] = $fix( $pt );
		}
		$out['china_corrected'] = $moved;
	}
	return $out;
}

/**
 * KML reader (no grid correction).
 *
 * @param DOMDocument $doc Parsed file.
 * @return array
 */
function map_blocks_route_read_kml_raw( $doc ) {
	$out = array( 'lines' => array(), 'line_names' => array(), 'route_ids' => array(), 'points' => array() );
	foreach ( $doc->getElementsByTagNameNS( '*', 'Placemark' ) as $k => $pm ) {
		$name = map_blocks_route_child_text( $pm, 'name' );
		$desc = map_blocks_route_child_text( $pm, 'description' );

		foreach ( $pm->getElementsByTagNameNS( '*', 'Point' ) as $pt ) {
			$c = map_blocks_route_kml_coords( map_blocks_route_child_text( $pt, 'coordinates' ) );
			if ( $c ) {
				$out['points'][] = array( $c[0][0], $c[0][1], $name, $desc );
			}
		}
		foreach ( $pm->getElementsByTagNameNS( '*', 'LineString' ) as $ls ) {
			$line = map_blocks_route_kml_coords( map_blocks_route_child_text( $ls, 'coordinates' ) );
			if ( count( $line ) > 1 ) {
				$out['lines'][]      = $line;
				$out['line_names'][] = $name;
				$out['route_ids'][]  = "pm$k"; // One placemark is one route, even as a MultiGeometry.
			}
		}
		foreach ( $pm->getElementsByTagNameNS( '*', 'Track' ) as $track ) { // gx:Track
			$line = array();
			foreach ( $track->getElementsByTagNameNS( '*', 'coord' ) as $coord ) {
				$p = preg_split( '/\s+/', trim( $coord->textContent ) );
				$c = isset( $p[1] ) ? map_blocks_route_ll( $p[1], $p[0] ) : null;
				if ( $c ) {
					$ele = isset( $p[2] ) ? map_blocks_route_ele( $p[2] ) : null;
					if ( null !== $ele ) {
						$c[] = $ele;
					}
					$line[] = $c;
				}
			}
			if ( count( $line ) > 1 ) {
				$out['lines'][]      = $line;
				$out['line_names'][] = $name;
				$out['route_ids'][]  = "pm$k";
			}
		}
	}
	return $out;
}

/**
 * GeoJSON: a FeatureCollection, a Feature or a bare geometry. Points and lines only.
 *
 * @param string $text File contents.
 * @return array|WP_Error
 */
function map_blocks_route_read_geojson( $text ) {
	$data = json_decode( $text, true );
	if ( ! is_array( $data ) || empty( $data['type'] ) ) {
		return new WP_Error( 'map_blocks_route_json', __( 'The file is not valid GeoJSON.', 'map-blocks' ) );
	}
	$out      = array( 'lines' => array(), 'line_names' => array(), 'route_ids' => array(), 'points' => array() );
	$features = array();
	if ( 'FeatureCollection' === $data['type'] && isset( $data['features'] ) && is_array( $data['features'] ) ) {
		$features = $data['features'];
	} elseif ( 'Feature' === $data['type'] ) {
		$features = array( $data );
	} else {
		$features = array( array( 'type' => 'Feature', 'geometry' => $data, 'properties' => array() ) );
	}

	$pos = function ( $p ) {
		if ( ! is_array( $p ) || count( $p ) < 2 ) {
			return null;
		}
		$c = map_blocks_route_ll( $p[1], $p[0] );
		$ele = ( $c && isset( $p[2] ) ) ? map_blocks_route_ele( $p[2] ) : null;
		if ( null !== $ele ) {
			$c[] = $ele;
		}
		return $c;
	};
	$feature  = 0;
	$add_line = function ( $coords, $name ) use ( &$out, $pos, &$feature ) {
		$line = array_values( array_filter( array_map( $pos, is_array( $coords ) ? $coords : array() ) ) );
		if ( count( $line ) > 1 ) {
			$out['lines'][]      = $line;
			$out['line_names'][] = $name;
			$out['route_ids'][]  = "f$feature"; // A MultiLineString feature is one route.
		}
	};

	$walk = function ( $geom, $name, $desc ) use ( &$walk, &$out, $pos, $add_line ) {
		if ( ! is_array( $geom ) || empty( $geom['type'] ) ) {
			return;
		}
		$coords = isset( $geom['coordinates'] ) ? $geom['coordinates'] : array();
		switch ( $geom['type'] ) {
			case 'Point':
				$c = $pos( $coords );
				if ( $c ) {
					$out['points'][] = array( $c[0], $c[1], $name, $desc );
				}
				break;
			case 'MultiPoint':
				foreach ( (array) $coords as $p ) {
					$c = $pos( $p );
					if ( $c ) {
						$out['points'][] = array( $c[0], $c[1], $name, $desc );
					}
				}
				break;
			case 'LineString':
				$add_line( $coords, $name );
				break;
			case 'MultiLineString':
				foreach ( (array) $coords as $part ) {
					$add_line( $part, $name );
				}
				break;
			case 'GeometryCollection':
				foreach ( (array) ( $geom['geometries'] ?? array() ) as $g ) {
					$walk( $g, $name, $desc );
				}
				break;
		}
	};

	foreach ( $features as $feature => $f ) {
		if ( ! is_array( $f ) ) {
			continue;
		}
		$props = isset( $f['properties'] ) && is_array( $f['properties'] ) ? $f['properties'] : array();
		$name  = (string) ( $props['name'] ?? $props['title'] ?? '' );
		$desc  = (string) ( $props['description'] ?? $props['desc'] ?? '' );
		$walk( $f['geometry'] ?? null, $name, $desc );
	}
	return $out;
}

/**
 * Distance between two [lng, lat] positions in metres (haversine, as Mapthread).
 *
 * @param float[] $a First position.
 * @param float[] $b Second position.
 * @return float
 */
function map_blocks_route_distance( $a, $b ) {
	$r    = 6371000;
	$dlat = deg2rad( $b[1] - $a[1] );
	$dlng = deg2rad( $b[0] - $a[0] );
	$h    = sin( $dlat / 2 ) ** 2 + cos( deg2rad( $a[1] ) ) * cos( deg2rad( $b[1] ) ) * sin( $dlng / 2 ) ** 2;
	return $r * 2 * atan2( sqrt( $h ), sqrt( 1 - $h ) );
}

/**
 * Total ascent and descent, as Mapthread works them out: a median filter (7) to drop GPS spikes, a
 * moving average (11) to smooth noise, then a 10 m dead band so small wobbles don't add up.
 *
 * @param float[] $ele Heights in metres, in order.
 * @return int[] [ascent, descent]
 */
function map_blocks_route_gain_loss( $ele ) {
	$n = count( $ele );
	if ( $n < 2 ) {
		return array( 0, 0 );
	}
	$despiked = array();
	for ( $i = 0; $i < $n; $i++ ) {
		$win = array_slice( $ele, max( 0, $i - 3 ), min( $n - 1, $i + 3 ) - max( 0, $i - 3 ) + 1 );
		sort( $win );
		$despiked[] = $win[ intdiv( count( $win ), 2 ) ];
	}
	$smooth = array();
	for ( $i = 0; $i < $n; $i++ ) {
		$win      = array_slice( $despiked, max( 0, $i - 5 ), min( $n - 1, $i + 5 ) - max( 0, $i - 5 ) + 1 );
		$smooth[] = array_sum( $win ) / count( $win );
	}
	$gain = 0;
	$loss = 0;
	$ref  = $smooth[0];
	for ( $i = 1; $i < $n; $i++ ) {
		$d = $smooth[ $i ] - $ref;
		if ( $d > 10 ) {
			$gain += $d;
			$ref   = $smooth[ $i ];
		} elseif ( $d < -10 ) {
			$loss -= $d;
			$ref   = $smooth[ $i ];
		}
	}
	return array( (int) round( $gain ), (int) round( $loss ) );
}

/**
 * Douglas–Peucker line simplification in metres (iterative, so long tracks can't overflow the stack).
 * Elevations ride along with the points that are kept.
 *
 * @param list<float[]> $line      Positions [lng, lat(, ele)].
 * @param float         $tolerance Metres.
 * @return list<float[]>
 */
function map_blocks_route_simplify( $line, $tolerance ) {
	$n = count( $line );
	if ( $n < 3 ) {
		return $line;
	}
	// Project to local metres (equirectangular around the line's mid latitude): accurate enough at this scale.
	$mid = deg2rad( $line[ intdiv( $n, 2 ) ][1] );
	$kx  = 111320 * cos( $mid );
	$ky  = 110540;
	$xy  = array();
	foreach ( $line as $p ) {
		$xy[] = array( $p[0] * $kx, $p[1] * $ky );
	}
	$keep               = array_fill( 0, $n, false );
	$keep[0]            = true;
	$keep[ $n - 1 ]     = true;
	$stack              = array( array( 0, $n - 1 ) );
	$tol2               = $tolerance * $tolerance;
	while ( $stack ) {
		list( $first, $last ) = array_pop( $stack );
		$ax = $xy[ $first ][0];
		$ay = $xy[ $first ][1];
		$dx = $xy[ $last ][0] - $ax;
		$dy = $xy[ $last ][1] - $ay;
		$len2 = $dx * $dx + $dy * $dy;
		$max  = 0;
		$idx  = 0;
		for ( $i = $first + 1; $i < $last; $i++ ) {
			$px = $xy[ $i ][0] - $ax;
			$py = $xy[ $i ][1] - $ay;
			if ( $len2 > 0 ) {
				$t  = max( 0, min( 1, ( $px * $dx + $py * $dy ) / $len2 ) );
				$px -= $t * $dx;
				$py -= $t * $dy;
			}
			$d2 = $px * $px + $py * $py;
			if ( $d2 > $max ) {
				$max = $d2;
				$idx = $i;
			}
		}
		if ( $max > $tol2 ) {
			$keep[ $idx ] = true;
			$stack[]      = array( $first, $idx );
			$stack[]      = array( $idx, $last );
		}
	}
	$out = array();
	foreach ( $line as $i => $p ) {
		if ( $keep[ $i ] ) {
			$out[] = $p;
		}
	}
	return $out;
}

/**
 * When most of a line's points have a height, fill the few that don't from their neighbours, so a
 * handful of bad readings doesn't hide the whole profile. Otherwise drop the line's heights.
 *
 * @param list<float[]> $line Positions.
 * @return list<float[]>
 */
function map_blocks_route_fill_heights( $line ) {
	$known = array();
	foreach ( $line as $i => $p ) {
		if ( isset( $p[2] ) ) {
			$known[] = $i;
		}
	}
	$n = count( $line );
	if ( count( $known ) === $n ) {
		return $line;
	}
	if ( count( $known ) < 2 || count( $known ) < 0.9 * $n ) {
		return array_map(
			function ( $p ) {
				return array( $p[0], $p[1] );
			},
			$line
		);
	}
	$k = 0;
	foreach ( $line as $i => $p ) {
		if ( isset( $p[2] ) ) {
			continue;
		}
		while ( $k + 1 < count( $known ) && $known[ $k + 1 ] < $i ) {
			$k++;
		}
		$a = $known[ $k ];
		$b = $known[ min( $k + 1, count( $known ) - 1 ) ];
		if ( $a > $i ) { // Before the first known height.
			$ele = $line[ $a ][2];
		} elseif ( $b < $i || $a === $b ) { // After the last.
			$ele = $line[ $b ][2];
		} else {
			$ele = $line[ $a ][2] + ( $line[ $b ][2] - $line[ $a ][2] ) * ( $i - $a ) / ( $b - $a );
		}
		$line[ $i ][2] = round( $ele, 1 );
	}
	return $line;
}

/**
 * A place's description as safe HTML for its popup: plain text keeps its line breaks, bare web
 * addresses become links (showing just the site name, e.g. "yamareco.com"), and every link opens
 * in a new tab. HTML descriptions (e.g. from Google My Maps) keep their allowed markup.
 *
 * @param string $text Description from the file.
 * @return string
 */
function map_blocks_route_description( $text ) {
	$text = trim( (string) $text );
	if ( '' === $text ) {
		return '';
	}
	$html = wp_strip_all_tags( $text ) === $text ? nl2br( esc_html( $text ) ) : $text;
	$html = make_clickable( $html );
	// Links whose text is their own address: show the site name instead.
	$html = preg_replace_callback(
		'~<a ([^>]*)href="([^"]+)"([^>]*)>\s*(https?://[^<]+)</a>~i',
		function ( $m ) {
			$host = wp_parse_url( html_entity_decode( $m[2] ), PHP_URL_HOST );
			if ( ! $host || html_entity_decode( trim( $m[4] ) ) !== html_entity_decode( $m[2] ) ) {
				return $m[0];
			}
			return '<a ' . $m[1] . 'href="' . $m[2] . '"' . $m[3] . '>' . esc_html( preg_replace( '/^www\./', '', $host ) ) . '</a>';
		},
		$html
	);
	$html = wp_kses_post( $html );
	// Open links in a new tab (after kses, which keeps target and rel on links).
	return preg_replace_callback(
		'~<a\s([^>]*)>~i',
		function ( $m ) {
			$attrs = preg_replace( '~\s*(target|rel)="[^"]*"~i', '', $m[1] );
			return '<a ' . trim( $attrs ) . ' target="_blank" rel="noopener nofollow">';
		},
		$html
	);
}

/**
 * Group lines into routes: lines from the same track, placemark or feature belong together, and
 * so do lines whose ends meet (within 50 m), e.g. a pilgrimage drawn as one line per stage.
 *
 * @param array $lines     Lines from map_blocks_route_read().
 * @param array $route_ids Each line's track/placemark/feature key.
 * @return list<int[]> Line indexes per route, longest route first is not guaranteed.
 */
function map_blocks_route_networks( $lines, $route_ids ) {
	$n      = count( $lines );
	$parent = range( 0, max( 0, $n - 1 ) );
	$find   = function ( $x ) use ( &$parent ) {
		while ( $parent[ $x ] !== $x ) {
			$parent[ $x ] = $parent[ $parent[ $x ] ];
			$x            = $parent[ $x ];
		}
		return $x;
	};
	$join = function ( $a, $b ) use ( &$parent, $find ) {
		$parent[ $find( $a ) ] = $find( $b );
	};
	for ( $i = 0; $i < $n; $i++ ) {
		$ends_i = array( $lines[ $i ][0], end( $lines[ $i ] ) );
		for ( $j = $i + 1; $j < $n; $j++ ) {
			if ( ( $route_ids[ $i ] ?? '' ) === ( $route_ids[ $j ] ?? '' ) && '' !== ( $route_ids[ $i ] ?? '' ) ) {
				$join( $i, $j );
				continue;
			}
			foreach ( $ends_i as $a ) {
				foreach ( array( $lines[ $j ][0], end( $lines[ $j ] ) ) as $b ) {
					if ( map_blocks_route_distance( $a, $b ) <= 50 ) {
						$join( $i, $j );
						continue 3;
					}
				}
			}
		}
	}
	$groups = array();
	for ( $i = 0; $i < $n; $i++ ) {
		$groups[ $find( $i ) ][] = $i;
	}
	return array_values( $groups );
}

/**
 * Parse a file into the GeoJSON the map draws, plus stats.
 *
 * Stats come in two sets: "main" for the longest route (lines joined as in
 * map_blocks_route_networks()) and "all" for every line together. `one_route` is true when the
 * main route is at least 90% of the total length, so a circuit with a short spur still counts as
 * one route; the block shows stats automatically only then.
 *
 * @param string $path File path.
 * @return array|WP_Error { geojson: array, stats: array }
 */
function map_blocks_route_build( $path ) {
	$data = map_blocks_route_read( $path );
	if ( is_wp_error( $data ) ) {
		return $data;
	}

	$bounds = array( 180, 90, -180, -90 ); // west, south, east, north
	$extend = function ( $p ) use ( &$bounds ) {
		$bounds = array( min( $bounds[0], $p[0] ), min( $bounds[1], $p[1] ), max( $bounds[2], $p[0] ), max( $bounds[3], $p[1] ) );
	};

	// Per line: length, heights and climb (per line, so a jump between two lines never counts).
	$info = array();
	foreach ( $data['lines'] as $i => $line ) {
		$line   = map_blocks_route_fill_heights( $line );
		$length = 0;
		$ele    = array();
		$prev   = null;
		foreach ( $line as $p ) {
			$extend( $p );
			if ( $prev ) {
				$length += map_blocks_route_distance( $prev, $p );
			}
			if ( isset( $p[2] ) ) {
				$ele[] = $p[2];
			}
			$prev = $p;
		}
		list( $up, $down )      = map_blocks_route_gain_loss( $ele );
		$data['lines'][ $i ]    = $line;
		$info[ $i ]             = array(
			'length'  => $length,
			'ele'     => $ele,
			'has_ele' => count( $ele ) === count( $line ),
			'up'      => $up,
			'down'    => $down,
		);
	}

	$networks = $data['lines'] ? map_blocks_route_networks( $data['lines'], $data['route_ids'] ) : array();
	$total    = array_sum( array_column( $info, 'length' ) );
	$main     = array();
	$main_len = -1;
	foreach ( $networks as $group ) {
		$len = 0;
		foreach ( $group as $i ) {
			$len += $info[ $i ]['length'];
		}
		if ( $len > $main_len ) {
			$main_len = $len;
			$main     = $group;
		}
	}

	$summary = function ( $idxs ) use ( $info ) {
		$has_ele = (bool) $idxs;
		$ele     = array();
		$out     = array( 'distance' => 0, 'ascent' => 0, 'descent' => 0 );
		foreach ( $idxs as $i ) {
			$out['distance'] += $info[ $i ]['length'];
			$out['ascent']   += $info[ $i ]['up'];
			$out['descent']  += $info[ $i ]['down'];
			$has_ele          = $has_ele && $info[ $i ]['has_ele'];
			$ele              = array_merge( $ele, $info[ $i ]['ele'] );
		}
		$out['distance']      = (int) round( $out['distance'] );
		$out['has_elevation'] = $has_ele;
		$out['min_ele']       = $has_ele ? (int) round( min( $ele ) ) : null;
		$out['max_ele']       = $has_ele ? (int) round( max( $ele ) ) : null;
		if ( ! $has_ele ) {
			$out['ascent']  = 0;
			$out['descent'] = 0;
		}
		return $out;
	};

	$in_main  = array_flip( $main );
	$features = array();
	foreach ( $data['lines'] as $i => $line ) {
		$coords     = array_map(
			function ( $p ) {
				$q = array( round( $p[0], 6 ), round( $p[1], 6 ) );
				if ( isset( $p[2] ) ) {
					$q[] = $p[2];
				}
				return $q;
			},
			map_blocks_route_simplify( $line, MAP_BLOCKS_ROUTE_TOLERANCE )
		);
		$features[] = array(
			'type'       => 'Feature',
			'geometry'   => array( 'type' => 'LineString', 'coordinates' => $coords ),
			'properties' => array(
				'name' => sanitize_text_field( $data['line_names'][ $i ] ?? '' ),
				'main' => isset( $in_main[ $i ] ), // Part of the longest route (for the profile).
			),
		);
	}
	foreach ( $data['points'] as $pt ) {
		$extend( $pt );
		$features[] = array(
			'type'       => 'Feature',
			'geometry'   => array( 'type' => 'Point', 'coordinates' => array( round( $pt[0], 6 ), round( $pt[1], 6 ) ) ),
			'properties' => array(
				'name'        => sanitize_text_field( $pt[2] ),
				'description' => map_blocks_route_description( $pt[3] ),
			),
		);
	}

	return array(
		'geojson' => array( 'type' => 'FeatureCollection', 'features' => $features ),
		'stats'   => array(
			'format'    => $data['format'],
			'lines'     => count( $data['lines'] ),
			'routes'    => count( $networks ),
			'one_route' => $networks && $main_len >= 0.9 * $total,
			'points'    => count( $data['points'] ),
			'china_corrected' => (int) ( $data['china_corrected'] ?? 0 ), // Positions moved from GCJ-02 to WGS-84.
			'main'      => $summary( $main ),
			'all'       => $summary( array_keys( $data['lines'] ) ),
			'bounds'    => $bounds,
		),
	);
}

/**
 * Path of the converted copy kept beside an attachment's file.
 *
 * @param string $file Attachment file path.
 * @return string
 */
function map_blocks_route_sidecar( $file ) {
	return $file . '.map-blocks.geojson';
}

/**
 * The route for an attachment: builds and caches it when missing or when the file changed.
 *
 * @param int $attachment_id Attachment ID.
 * @return array|WP_Error { stats: array, geojson_url: string, file_url: string, file_name: string }
 */
function map_blocks_route_get( $attachment_id ) {
	$attachment_id = (int) $attachment_id;
	$file          = $attachment_id ? get_attached_file( $attachment_id ) : '';
	if ( ! $file || ! is_readable( $file ) ) {
		return new WP_Error( 'map_blocks_route_missing', __( 'The route file is missing.', 'map-blocks' ) );
	}
	$key     = array( MAP_BLOCKS_ROUTE_FORMAT, filesize( $file ), filemtime( $file ) );
	$sidecar = map_blocks_route_sidecar( $file );
	$meta    = get_post_meta( $attachment_id, MAP_BLOCKS_ROUTE_META, true );

	if ( ! is_array( $meta ) || ( $meta['key'] ?? null ) !== $key || ( empty( $meta['error'] ) && ! is_readable( $sidecar ) ) ) {
		$built = map_blocks_route_build( $file );
		if ( is_wp_error( $built ) ) {
			$meta = array( 'key' => $key, 'error' => $built->get_error_message() );
		} else {
			$json = wp_json_encode( $built['geojson'] );
			if ( false === $json || false === file_put_contents( $sidecar, $json ) ) {
				return new WP_Error( 'map_blocks_route_write', __( 'The converted route could not be saved.', 'map-blocks' ) );
			}
			$meta = array( 'key' => $key, 'stats' => $built['stats'] );
		}
		update_post_meta( $attachment_id, MAP_BLOCKS_ROUTE_META, $meta );
	}
	if ( ! empty( $meta['error'] ) ) {
		return new WP_Error( 'map_blocks_route_invalid', $meta['error'] );
	}

	$url = wp_get_attachment_url( $attachment_id );
	return array(
		'stats'       => $meta['stats'],
		'file_url'    => $url,
		'file_name'   => wp_basename( $file ),
		// Versioned by the converted copy's own time, so a rebuild (new file or a parser change) gets a
		// new address and Cloudflare/browsers, which keep these files for 30 days, fetch it again.
		'geojson_url' => $url . '.map-blocks.geojson?v=' . (int) @filemtime( $sidecar ),
	);
}

/**
 * Remove the converted copy when its attachment is deleted.
 *
 * @param int $attachment_id Attachment ID.
 */
function map_blocks_route_delete_sidecar( $attachment_id ) {
	$file = get_attached_file( $attachment_id );
	if ( $file && file_exists( map_blocks_route_sidecar( $file ) ) ) {
		wp_delete_file( map_blocks_route_sidecar( $file ) );
	}
}

/**
 * GET map-blocks/v1/route/<id>: stats or the parse error, for the editor.
 */
function map_blocks_route_register_rest() {
	register_rest_route(
		'map-blocks/v1',
		'/route/(?P<id>\d+)',
		array(
			'methods'             => 'GET',
			'permission_callback' => function () {
				return current_user_can( 'edit_posts' );
			},
			'callback'            => function ( WP_REST_Request $request ) {
				$route = map_blocks_route_get( (int) $request['id'] );
				if ( is_wp_error( $route ) ) {
					return new WP_REST_Response( array( 'error' => $route->get_error_message() ), 200 );
				}
				return rest_ensure_response( $route );
			},
		)
	);
}

/**
 * Human-readable distance and height.
 *
 * @param int $metres Distance in metres.
 * @return string
 */
function map_blocks_route_format_km( $metres ) {
	$km = $metres / 1000;
	return number_format_i18n( $km, $km < 10 ? 1 : 0 ) . ' km';
}

add_filter( 'upload_mimes', 'map_blocks_route_upload_mimes' );
add_filter( 'wp_check_filetype_and_ext', 'map_blocks_route_check_filetype', 10, 4 );
add_action( 'delete_attachment', 'map_blocks_route_delete_sidecar' );
add_action( 'rest_api_init', 'map_blocks_route_register_rest' );
