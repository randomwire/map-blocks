/**
 * Route Map front end: draws a route's GeoJSON with Leaflet 2 and, when the route has heights,
 * an SVG elevation profile whose hover point follows along the map.
 *
 * Each `.map-blocks-route` element carries its settings as data attributes (see render.php):
 *   data-geojson  converted route URL       data-leaflet  Leaflet module URL
 *   data-images   marker image folder       data-token    Mapbox token
 *   data-color    line colour               data-profile  "main" or "all": which lines the profile follows ('' = none)
 *   data-supercluster  Supercluster module URL (places are clustered where dense)
 * Leaflet is imported dynamically from the same URL the other Map Blocks use, so a page with
 * several maps loads it once.
 */

const SVG_NS = 'http://www.w3.org/2000/svg';

/**
 * Distance between two [lng, lat] positions in metres (haversine).
 *
 * @param {number[]} a First position.
 * @param {number[]} b Second position.
 * @return {number} Metres.
 */
function distance( a, b ) {
	const rad = Math.PI / 180;
	const dLat = ( b[ 1 ] - a[ 1 ] ) * rad;
	const dLng = ( b[ 0 ] - a[ 0 ] ) * rad;
	const h =
		Math.sin( dLat / 2 ) ** 2 +
		Math.cos( a[ 1 ] * rad ) *
			Math.cos( b[ 1 ] * rad ) *
			Math.sin( dLng / 2 ) ** 2;
	return 6371000 * 2 * Math.atan2( Math.sqrt( h ), Math.sqrt( 1 - h ) );
}

function formatKm( m ) {
	const km = m / 1000;
	return km.toFixed( km < 10 ? 1 : 0 ) + ' km';
}

function formatM( m ) {
	return Math.round( m ).toLocaleString( 'en' ) + ' m';
}

/**
 * The profile's samples: every line's positions with heights, end to end. Separate lines are
 * joined without counting the gap between them as distance.
 *
 * @param {Object} geojson Route FeatureCollection.
 * @param {string} which   "main": only the longest route's lines; "all": every line.
 * @return {Object[]} Samples {d, e, lat, lng}.
 */
function profileSamples( geojson, which ) {
	const samples = [];
	let total = 0;
	for ( const f of geojson.features ) {
		if (
			f.geometry.type !== 'LineString' ||
			( which === 'main' && ! f.properties?.main )
		) {
			continue;
		}
		let prev = null;
		for ( const p of f.geometry.coordinates ) {
			if ( p.length < 3 ) {
				prev = null;
				continue;
			}
			if ( prev ) {
				total += distance( prev, p );
			}
			samples.push( { d: total, e: p[ 2 ], lat: p[ 1 ], lng: p[ 0 ] } );
			prev = p;
		}
	}
	return samples;
}

function svgEl( name, attrs ) {
	const el = document.createElementNS( SVG_NS, name );
	for ( const k in attrs ) {
		el.setAttribute( k, attrs[ k ] );
	}
	return el;
}

/**
 * Draws the profile into `box`; hovering moves a marker along the route.
 *
 * @param {HTMLElement} box          Container.
 * @param {Object[]}    samples      From profileSamples().
 * @param {string}      color        Line colour.
 * @param {Object}      map          Leaflet map.
 * @param {Function}    CircleMarker Leaflet CircleMarker class.
 */
function drawProfile( box, samples, color, map, CircleMarker ) {
	const W = 1000;
	const H = 160;
	const PAD_TOP = 8;
	const maxD = samples[ samples.length - 1 ].d || 1;
	let minE = Infinity;
	let maxE = -Infinity;
	for ( const s of samples ) {
		minE = Math.min( minE, s.e );
		maxE = Math.max( maxE, s.e );
	}
	const span = Math.max( maxE - minE, 50 );
	const x = ( d ) => ( d / maxD ) * W;
	const y = ( e ) => PAD_TOP + ( 1 - ( e - minE ) / span ) * ( H - PAD_TOP );

	// Downsample to ~1 point per SVG unit: plenty for the eye, light for the DOM.
	const step = Math.max( 1, Math.floor( samples.length / W ) );
	let line = '';
	for ( let i = 0; i < samples.length; i += step ) {
		line +=
			( line ? 'L' : 'M' ) +
			x( samples[ i ].d ).toFixed( 1 ) +
			',' +
			y( samples[ i ].e ).toFixed( 1 );
	}
	const last = samples[ samples.length - 1 ];
	line += 'L' + x( last.d ).toFixed( 1 ) + ',' + y( last.e ).toFixed( 1 );

	const svg = svgEl( 'svg', {
		viewBox: `0 0 ${ W } ${ H }`,
		preserveAspectRatio: 'none',
		class: 'map-blocks-route__chart',
		role: 'img',
		'aria-label': `Elevation profile: ${ formatM( minE ) } to ${ formatM( maxE ) } over ${ formatKm( maxD ) }`,
	} );
	svg.appendChild(
		svgEl( 'path', {
			d: `${ line }L${ W },${ H }L0,${ H }Z`,
			fill: color,
			'fill-opacity': '0.15',
			stroke: 'none',
		} )
	);
	svg.appendChild(
		svgEl( 'path', {
			d: line,
			fill: 'none',
			stroke: color,
			'stroke-width': '2',
			'vector-effect': 'non-scaling-stroke',
		} )
	);
	const cursor = svgEl( 'line', {
		y1: 0,
		y2: H,
		stroke: '#333',
		'stroke-width': '1',
		'vector-effect': 'non-scaling-stroke',
		visibility: 'hidden',
	} );
	svg.appendChild( cursor );

	const labels = document.createElement( 'div' );
	labels.className = 'map-blocks-route__chart-labels';
	labels.innerHTML = `<span>${ formatM( maxE ) }</span><span>${ formatM( minE ) }</span>`;
	const readout = document.createElement( 'div' );
	readout.className = 'map-blocks-route__readout';
	readout.setAttribute( 'aria-live', 'polite' );

	box.append( labels, svg, readout );

	let marker = null;
	const show = ( clientX ) => {
		const r = svg.getBoundingClientRect();
		const d =
			Math.min( Math.max( ( clientX - r.left ) / r.width, 0 ), 1 ) * maxD;
		// Binary search for the nearest sample by distance.
		let lo = 0;
		let hi = samples.length - 1;
		while ( lo < hi ) {
			const mid = Math.floor( ( lo + hi ) / 2 );
			if ( samples[ mid ].d < d ) {
				lo = mid + 1;
			} else {
				hi = mid;
			}
		}
		const s = samples[ lo ];
		cursor.setAttribute( 'x1', x( s.d ) );
		cursor.setAttribute( 'x2', x( s.d ) );
		cursor.setAttribute( 'visibility', 'visible' );
		readout.textContent = `${ formatKm( s.d ) } · ${ formatM( s.e ) }`;
		if ( ! marker ) {
			marker = new CircleMarker( [ s.lat, s.lng ], {
				radius: 6,
				color: '#fff',
				weight: 2,
				fillColor: color,
				fillOpacity: 1,
			} ).addTo( map );
		} else {
			marker.setLatLng( [ s.lat, s.lng ] );
		}
	};
	const hide = () => {
		cursor.setAttribute( 'visibility', 'hidden' );
		readout.textContent = '';
		if ( marker ) {
			marker.remove();
			marker = null;
		}
	};
	svg.addEventListener( 'pointermove', ( e ) => show( e.clientX ) );
	svg.addEventListener( 'pointerdown', ( e ) => show( e.clientX ) );
	svg.addEventListener( 'pointerleave', hide );
}

/**
 * Popup content for a place or line: name (plain text) and description (filtered HTML, cleaned
 * on the server). Null when there is nothing to show.
 *
 * @param {Object} props Feature properties.
 * @return {HTMLElement|null} Popup content.
 */
function popupContent( props ) {
	const p = props || {};
	if ( ! p.name && ! p.description ) {
		return null;
	}
	const box = document.createElement( 'div' );
	if ( p.name ) {
		const strong = document.createElement( 'strong' );
		strong.textContent = p.name;
		box.appendChild( strong );
	}
	if ( p.description ) {
		const desc = document.createElement( 'div' );
		desc.className = 'map-blocks-route__desc';
		desc.innerHTML = p.description;
		box.appendChild( desc );
	}
	return box;
}

/**
 * Show places as markers that group into numbered clusters where they're dense, using the same
 * settings and styles as Category Map and Archive Map. Markers are rebuilt on every 'moveend', so
 * popups are opened on the map, not bound to a marker (a bound popup near the edge would autoPan,
 * fire 'moveend' and be destroyed as it opened).
 *
 * @param {Object}   L            Leaflet module.
 * @param {Object}   map          Leaflet map.
 * @param {Function} Supercluster Supercluster class.
 * @param {Object[]} points       Point features.
 */
function clusterPoints( L, map, Supercluster, points ) {
	const { Marker, DivIcon, FeatureGroup, Popup } = L;
	const index = new Supercluster( { radius: 60, maxZoom: 16, minPoints: 2 } );
	index.load( points );
	const layer = new FeatureGroup().addTo( map );
	const sizeClass = ( n ) => {
		if ( n < 10 ) {
			return 'map-blocks-cluster-small';
		}
		return n < 100
			? 'map-blocks-cluster-medium'
			: 'map-blocks-cluster-large';
	};

	const update = () => {
		layer.clearLayers();
		const b = map.getBounds();
		const zoom = Math.floor( map.getZoom() );
		const clusters = index.getClusters(
			[ b.getWest(), b.getSouth(), b.getEast(), b.getNorth() ],
			zoom
		);
		for ( const feature of clusters ) {
			const [ lng, lat ] = feature.geometry.coordinates;
			if ( feature.properties.cluster ) {
				const id = feature.properties.cluster_id;
				const marker = new Marker( [ lat, lng ], {
					icon: new DivIcon( {
						html: `<div class="map-blocks-cluster ${ sizeClass(
							feature.properties.point_count
						) }">${
							feature.properties.point_count_abbreviated
						}</div>`,
						className: '',
						iconSize: [ 40, 40 ],
						iconAnchor: [ 20, 20 ],
					} ),
				} );
				marker.on( 'click', () =>
					map.setView(
						[ lat, lng ],
						index.getClusterExpansionZoom( id )
					)
				);
				marker.addTo( layer );
			} else {
				const marker = new Marker( [ lat, lng ] );
				const box = popupContent( feature.properties );
				if ( box ) {
					marker.on( 'click', () =>
						new Popup( {
							offset: [ 1, -34 ],
							autoPanPadding: [ 40, 40 ],
							maxWidth: 280,
						} )
							.setLatLng( [ lat, lng ] )
							.setContent( box )
							.openOn( map )
					);
				}
				marker.addTo( layer );
			}
		}
	};
	map.on( 'moveend', update );
	update();
}

async function init( el ) {
	el.dataset.mbReady = '1';
	const d = el.dataset;
	const mapEl = el.querySelector( '.map-blocks-route__map' );
	try {
		const [ L, geojson ] = await Promise.all( [
			import( d.leaflet ),
			fetch( d.geojson ).then( ( r ) => {
				if ( ! r.ok ) {
					throw new Error( `route data: HTTP ${ r.status }` );
				}
				return r.json();
			} ),
		] );
		const { Map, TileLayer, GeoJSON, Icon, CircleMarker } = L;
		Icon.Default.prototype.options.imagePath = d.images;

		const map = new Map( mapEl, { scrollWheelZoom: false } );
		new TileLayer(
			'https://api.mapbox.com/styles/v1/{id}/tiles/{z}/{x}/{y}?access_token={accessToken}',
			{
				attribution:
					'Map data &copy; <a href="https://www.openstreetmap.org/">OpenStreetMap</a> contributors, <a href="https://creativecommons.org/licenses/by-sa/2.0/">CC-BY-SA</a>, Imagery &copy; <a href="https://www.mapbox.com/">Mapbox</a>',
				maxZoom: 20,
				id: 'mapbox/streets-v11',
				tileSize: 512,
				zoomOffset: -1,
				accessToken: d.token,
			}
		).addTo( map );

		// Lines: one layer, in the block's colour. Line names (if any) open on click.
		const lines = geojson.features.filter(
			( f ) => f.geometry.type === 'LineString'
		);
		new GeoJSON(
			{ type: 'FeatureCollection', features: lines },
			{
				style: () => ( { color: d.color, weight: 4, opacity: 0.85 } ),
				onEachFeature: ( feature, lyr ) => {
					const box = popupContent( feature.properties );
					if ( box ) {
						lyr.bindPopup( box, { maxWidth: 280 } );
					}
				},
			}
		).addTo( map );

		// Fit everything: lines and places.
		let west = 180,
			south = 90,
			east = -180,
			north = -90;
		for ( const f of geojson.features ) {
			const coords =
				f.geometry.type === 'Point'
					? [ f.geometry.coordinates ]
					: f.geometry.coordinates;
			for ( const [ lng, lat ] of coords ) {
				west = Math.min( west, lng );
				east = Math.max( east, lng );
				south = Math.min( south, lat );
				north = Math.max( north, lat );
			}
		}
		map.fitBounds(
			[
				[ south, west ],
				[ north, east ],
			],
			{ padding: [ 20, 20 ], maxZoom: 16 }
		);

		// Places: clustered with Supercluster, the same way as Category Map and Archive Map.
		const points = geojson.features.filter(
			( f ) => f.geometry.type === 'Point'
		);
		if ( points.length ) {
			const { default: Supercluster } = await import( d.supercluster );
			clusterPoints( L, map, Supercluster, points );
		}

		// Wheel zoom only once the reader has clicked into the map, so the page scrolls past it.
		map.once( 'click', () => map.scrollWheelZoom.enable() );

		const profileBox = el.querySelector( '.map-blocks-route__profile' );
		if ( profileBox && d.profile ) {
			const samples = profileSamples( geojson, d.profile );
			if ( samples.length > 1 ) {
				drawProfile( profileBox, samples, d.color, map, CircleMarker );
			} else {
				profileBox.remove();
			}
		}
	} catch ( error ) {
		// eslint-disable-next-line no-console
		console.error( 'Map Blocks: route map failed', error );
		mapEl.classList.add( 'is-error' );
		mapEl.textContent = 'The map could not be loaded.';
	}
}

document
	.querySelectorAll( '.map-blocks-route:not([data-mb-ready])' )
	.forEach( init );
