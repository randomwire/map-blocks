# Changelog

## 2.4.1

- Updated the bundled Plugin Update Checker library to 6.0 (newer Markdown parser for release notes, a security precaution).
- Tested with WordPress 7.1.
- Packaging uses the current shared build script.

## 2.4.0

- New **Route Map** block: choose or upload a GPX, KML or GeoJSON file in the editor and it draws the routes and places on a Mapbox map, with places that cluster where dense (as in Category Map and Archive Map), popups for named places, distance and height stats, an elevation profile (when the file has heights) that follows along the map as you hover, and an optional download link.
- China: places in Google My Maps exports inside mainland China are moved from Google's GCJ-02 grid to WGS-84 so they line up with the map.
- Uploads: allow `.gpx`, `.kml` and `.geojson` files in the Media Library, checking that their content matches.
- The plugin converts each route file once into a lighter GeoJSON copy kept beside the upload (lines simplified to about 3 m) and caches its stats.
- Development: the blocks' source now lives in `src/` and is built with `@wordpress/scripts` into `build/`.
- Requires WordPress 6.5 or later (for script modules).

## 2.3.2

- Category Map: auto-focus the initial view on the densest area of pins (outlier-robust), replacing the category `map`/`zoom_level` fields. A single far-flung related post no longer zooms the whole map out; all pins remain on the map.
- All maps: increase the maximum zoom-in level from 18 to 20.
- Category Map and Archive Map: fix marker popups failing to open when the pin sits near the edge of the map.

## 2.3.1

- Revert the Category Map auto-fit change from 2.3.0, which had unintended consequences. Category Map again uses the category-level `map` (center) and `zoom_level` ACF fields.

## 2.3.0

- Category Map: auto-fit the view to the bounds of the category's posts, matching Archive Map. Removes the requirement for category-level `map` (center) and `zoom_level` ACF fields.

## 2.2.2

- Add a Donate link to the plugin's row on the Plugins admin page, matching other Randomwire plugins.

## 2.2.1

- Archive Map: fit the initial view to the actual marker bounds instead of a fixed Rome center, eliminating a thin grey strip that appeared above the tiles at low zoom. Adds `maxBounds` and `minZoom` to keep the viewport inside Mercator tile coverage when panning or zooming out.

## 2.2.0

- Append plugin version to bundled Leaflet and Supercluster URLs so cache-busting works on upgrade.
- Show an admin notice when the Mapbox access token has not been configured.
- Archive Map: render nothing when there are no geocoded posts (matches Post Map and Category Map behaviour).
- Category Map: honour a stored `zoom_level` of 0.
- Post Map: add `rel="noopener noreferrer"` to the popup link.
- Fall back to an empty marker set if JSON encoding of post data fails.

## 2.1.1

- Update bundled KDBush from 4.0.2 to 4.1.0 (performance improvements in radius search).
- Tested with WordPress 7.0.

## 2.1.0

- Category Map now uses marker clustering (Supercluster), matching Archive Map behaviour.

## 2.0.0

- Remove ACF Pro dependency: blocks now register via WordPress core's native server-side render and work with the free Advanced Custom Fields plugin.
- In-editor preview replaced with a static placeholder; frontend output is unchanged.

## 1.2.1 - 2026-02-14

- Fix map tiles not rendering by moving border-radius to CSS stylesheet

## 1.2.0 - 2026-01-25

- Add marker clustering support with Supercluster.js library
- Fix block.json align property to use proper `supports` wrapper

## 1.1.0 - 2026-01-24

- Archive Map: Use cluster-style icons for individual markers at low zoom levels (≤ 2) for visual consistency

## 1.0.0 - 2026-01-23

- Initial public release
- Post Map block for single post locations
- Category Map block for category-based maps
- Archive Map block for all posts with locations
- Mapbox integration with token stored in Settings
- Leaflet.js 2.0.0-alpha.1 bundled
- ACF Google Map field integration
- Proper output escaping for security
- Accessibility: role and aria-label attributes
- Noscript fallback with Google Maps link
- Filterable post limit via `map_blocks_posts_limit`
