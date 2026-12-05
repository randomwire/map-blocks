/**
 * Route Map block: editor. Pick or upload a GPX, KML or GeoJSON file from the Media Library; the
 * block shows a summary of what the server read from it (the map itself draws on the front end).
 */
import { __, sprintf } from '@wordpress/i18n';
import {
	useBlockProps,
	InspectorControls,
	BlockControls,
	MediaUpload,
	MediaUploadCheck,
	MediaReplaceFlow,
} from '@wordpress/block-editor';
import {
	Placeholder,
	Button,
	PanelBody,
	RangeControl,
	SelectControl,
	ToggleControl,
	ColorPalette,
	BaseControl,
	Notice,
	Spinner,
} from '@wordpress/components';
import { useEffect, useState } from '@wordpress/element';
import apiFetch from '@wordpress/api-fetch';

const ALLOWED_TYPES = [
	'application/gpx+xml',
	'application/vnd.google-earth.kml+xml',
	'application/geo+json',
];
const ACCEPT = '.gpx,.kml,.geojson';
const COLORS = [
	{ name: 'Red', color: '#d33' },
	{ name: 'Blue', color: '#1e6fd9' },
	{ name: 'Green', color: '#2a8a3e' },
	{ name: 'Purple', color: '#7a3fc4' },
	{ name: 'Orange', color: '#e07b00' },
	{ name: 'Black', color: '#222' },
];

function formatKm( m ) {
	const km = m / 1000;
	return km.toFixed( km < 10 ? 1 : 0 ) + ' km';
}

function useRoute( attachmentId ) {
	const [ state, setState ] = useState( { loading: false } );
	useEffect( () => {
		if ( ! attachmentId ) {
			setState( { loading: false } );
			return;
		}
		let live = true;
		setState( { loading: true } );
		apiFetch( { path: `/map-blocks/v1/route/${ attachmentId }` } )
			.then( ( data ) => live && setState( { loading: false, data } ) )
			.catch(
				( e ) =>
					live &&
					setState( { loading: false, data: { error: e.message } } )
			);
		return () => {
			live = false;
		};
	}, [ attachmentId ] );
	return state;
}

function Summary( { route, statsMode } ) {
	const s = route.stats;
	const set = s.one_route ? s.main : s.all;
	const facts = [];
	if ( s.lines ) {
		facts.push(
			s.one_route
				? sprintf(
						/* translators: %s: distance */
						__( 'one route, %s', 'map-blocks' ),
						formatKm( s.main.distance )
					)
				: sprintf(
						/* translators: 1: number of routes, 2: total distance */
						__( '%1$d separate routes, %2$s in all', 'map-blocks' ),
						s.routes,
						formatKm( s.all.distance )
					)
		);
		if ( set.has_elevation ) {
			facts.push(
				sprintf(
					/* translators: 1: ascent, 2: highest point, in metres */
					__( 'ascent %1$s m, highest %2$s m', 'map-blocks' ),
					set.ascent.toLocaleString(),
					set.max_ele.toLocaleString()
				)
			);
		} else {
			facts.push( __( 'no heights', 'map-blocks' ) );
		}
	}
	if ( s.points ) {
		/* translators: %d: number of places */
		facts.push( sprintf( __( '%d place(s)', 'map-blocks' ), s.points ) );
	}
	let shown = __( 'Distance and heights are hidden.', 'map-blocks' );
	if ( s.lines && statsMode === 'always' ) {
		shown = s.one_route
			? __( 'Distance and heights are shown.', 'map-blocks' )
			: __(
					'Distance and heights are shown, totalled over all routes.',
					'map-blocks'
				);
	} else if ( s.lines && statsMode === 'auto' ) {
		shown = s.one_route
			? __(
					'Distance and heights are shown (automatic: one route).',
					'map-blocks'
				)
			: __(
					'Distance and heights are hidden (automatic: several routes).',
					'map-blocks'
				);
	}
	return (
		<div className="map-blocks-route-editor">
			<strong>{ __( 'Route Map', 'map-blocks' ) }</strong>{ ' ' }
			<span className="map-blocks-route-editor__file">
				{ route.file_name }
			</span>
			<div>{ facts.join( ' · ' ) }</div>
			<div className="map-blocks-route-editor__hint">
				{ shown }{ ' ' }
				{ __(
					'The map shows on the published page and in Preview.',
					'map-blocks'
				) }
			</div>
		</div>
	);
}

export default function Edit( { attributes, setAttributes } ) {
	const {
		attachmentId,
		height,
		lineColor,
		statsMode,
		showElevation,
		allowDownload,
	} = attributes;
	const blockProps = useBlockProps();
	const { loading, data } = useRoute( attachmentId );
	const onSelect = ( media ) => setAttributes( { attachmentId: media?.id } );

	const inspector = (
		<InspectorControls>
			<PanelBody title={ __( 'Map', 'map-blocks' ) }>
				<RangeControl
					label={ __( 'Height (px)', 'map-blocks' ) }
					value={ height }
					onChange={ ( v ) => setAttributes( { height: v } ) }
					min={ 200 }
					max={ 1200 }
					step={ 20 }
					__nextHasNoMarginBottom
				/>
				<BaseControl
					id="map-blocks-route-color"
					label={ __( 'Line colour', 'map-blocks' ) }
					__nextHasNoMarginBottom
				>
					<ColorPalette
						colors={ COLORS }
						value={ lineColor }
						onChange={ ( v ) =>
							setAttributes( { lineColor: v || '#d33' } )
						}
						clearable={ false }
					/>
				</BaseControl>
				<SelectControl
					label={ __( 'Distance and heights', 'map-blocks' ) }
					value={ statsMode }
					options={ [
						{
							label: __(
								'Automatic (one route only)',
								'map-blocks'
							),
							value: 'auto',
						},
						{
							label: __( 'Always', 'map-blocks' ),
							value: 'always',
						},
						{ label: __( 'Never', 'map-blocks' ), value: 'never' },
					] }
					onChange={ ( v ) => setAttributes( { statsMode: v } ) }
					help={ __(
						'Automatic shows them when the file is essentially one route, such as a circuit drawn in stages.',
						'map-blocks'
					) }
					__nextHasNoMarginBottom
					__next40pxDefaultSize
				/>
				<ToggleControl
					label={ __( 'Show elevation profile', 'map-blocks' ) }
					help={ __(
						'Only when the file has heights.',
						'map-blocks'
					) }
					checked={ showElevation }
					onChange={ ( v ) => setAttributes( { showElevation: v } ) }
					__nextHasNoMarginBottom
				/>
				<ToggleControl
					label={ __( 'Offer the file for download', 'map-blocks' ) }
					checked={ allowDownload }
					onChange={ ( v ) => setAttributes( { allowDownload: v } ) }
					__nextHasNoMarginBottom
				/>
			</PanelBody>
		</InspectorControls>
	);

	if ( ! attachmentId ) {
		return (
			<div { ...blockProps }>
				<Placeholder
					icon="location-alt"
					label={ __( 'Route Map', 'map-blocks' ) }
					instructions={ __(
						'Choose or upload a GPX, KML or GeoJSON file.',
						'map-blocks'
					) }
				>
					<MediaUploadCheck>
						<MediaUpload
							onSelect={ onSelect }
							allowedTypes={ ALLOWED_TYPES }
							render={ ( { open } ) => (
								<Button variant="primary" onClick={ open }>
									{ __( 'Media Library', 'map-blocks' ) }
								</Button>
							) }
						/>
					</MediaUploadCheck>
				</Placeholder>
			</div>
		);
	}

	return (
		<>
			{ inspector }
			<BlockControls group="other">
				<MediaReplaceFlow
					mediaId={ attachmentId }
					allowedTypes={ ALLOWED_TYPES }
					accept={ ACCEPT }
					onSelect={ onSelect }
					name={ __( 'Replace file', 'map-blocks' ) }
				/>
			</BlockControls>
			<div { ...blockProps }>
				{ loading && <Spinner /> }
				{ ! loading && data?.error && (
					<Notice status="error" isDismissible={ false }>
						{ data.error }
					</Notice>
				) }
				{ ! loading && data?.stats && (
					<Summary route={ data } statsMode={ statsMode } />
				) }
			</div>
		</>
	);
}
