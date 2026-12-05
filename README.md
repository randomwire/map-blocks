# Map Blocks

Gutenberg blocks for displaying maps using Advanced Custom Fields and Leaflet.

## Requirements

- WordPress 6.5+
- PHP 7.4+
- Advanced Custom Fields (Pro or Free), 6.0+
- Mapbox API token (free at [mapbox.com](https://mapbox.com))
- Google Maps JavaScript API key (free tier at [Google Cloud Console](https://console.cloud.google.com/google/maps-apis))

## Blocks Included

- **Post Map** — display a map with a single pin for an individual post
- **Category Map** — show all posts in a category on a clustered map (renders on category archive pages; auto-focuses on the densest cluster of pins)
- **Archive Map** — show every post that has a location on a single clustered map
- **Route Map** — draw routes and places from a GPX, KML or GeoJSON file in the Media Library: popups for named places, distance and height stats, an elevation profile (when the file has heights) and a download link. Doesn't use ACF; needs only the Mapbox token.

### Route Map notes

- GPX: tracks are drawn; routes are used only when the file has no track (so a file holding both doesn't draw the line twice); waypoints become places.
- KML (e.g. a Google My Maps export from `https://www.google.com/maps/d/kml?mid=MAP_ID&forcekml=1`): every placemark's points, lines and `gx:Track`s. Polygons, styles and KMZ files aren't supported; all lines use the block's colour.
- GeoJSON: Point, MultiPoint, LineString and MultiLineString features, with `name`/`title` and `description` properties.
- China: Google My Maps KML files (recognised by their style IDs) have places in mainland China on Google's GCJ-02 grid, which sits up to ~500 m off GPS and Mapbox. Those positions are converted back to WGS-84 automatically. GPX/GeoJSON and other KML files, and Hong Kong, Macau and Taiwan, are left as they are.
- Places cluster where dense, using the same Supercluster settings and styles as Category Map and Archive Map.
- Distance, heights and the elevation profile describe one route. Lines from the same track/placemark/feature, or whose ends meet within 50 m (e.g. a pilgrimage drawn stage by stage), are joined into routes. With the block's **Distance and heights** setting on *Automatic*, they show only when the longest route is at least 90% of the total length (its own figures are used, so a short spur doesn't count); *Always* shows them for several routes, totalled; *Never* hides them.
- The first time a file is shown, the plugin writes a lighter copy beside it (`<file>.map-blocks.geojson`) and caches its stats in the attachment's `_map_blocks_route` meta. Both are rebuilt when the file changes and removed with the attachment.

## Setup

All three blocks render their pins from a single ACF field, so the bulk of setup is wiring up ACF correctly.
The blocks read a **specific field name** (`map`) — it must match exactly, or the blocks render nothing.

### 1. Prerequisites: two API keys

| Key | Used for | Where to add it |
|-----|----------|-----------------|
| **Mapbox access token** | Map tiles on the front end | Settings → General → "Mapbox Access Token" |
| **Google Maps API key** | The map picker inside the ACF Google Map field (admin only) | A small code snippet, see below |

The Mapbox token is configured in the WordPress admin; an admin notice will remind you if it is missing.

The Google Maps API key is an ACF requirement, not a Map Blocks one — **without it the Google Map field
in the editor shows a blank box and you can't place pins.** Add it with a snippet in your theme's
`functions.php` or a code-snippets plugin:

```php
add_action('acf/init', function () {
    acf_update_setting('google_api_key', 'YOUR_GOOGLE_MAPS_API_KEY');
});
```

Your Google Maps API key needs the **Maps JavaScript API** and **Geocoding API** enabled in the
Google Cloud Console.

### 2. Required ACF fields

Create these fields (field group setup is walked through below, or import the ready-made groups —
see [Quick start with the ACF import](#quick-start-with-the-acf-import)):

| Block | ACF field name | Field type | Assign the field group to | Notes |
|-------|----------------|-----------|---------------------------|-------|
| Post Map | `map` | Google Map | Post type → Post | One pin per post |
| Archive Map | `map` | Google Map | Post type → Post | Shows all posts that have a `map` value |
| Category Map | `map` | Google Map | Post type → Post | Plots every post in the category that has a `map` value |

All three blocks read the same per-post `map` field, so there is just **one field to set up**. Category Map
and Archive Map have no configuration of their own: Category Map only displays on a **category archive page**
and automatically focuses the opening view on the densest cluster of its posts' pins (a single far-flung
post won't zoom the whole map out), while Archive Map fits the view to all pins. Earlier versions required
category-level `map`/`zoom_level` fields — these are no longer used.

### 3. Step-by-step walkthrough

1. Install and activate **Advanced Custom Fields** (free or Pro) and **Map Blocks**.
2. Go to **Settings → General**, paste your **Mapbox Access Token**, and save.
3. Add the **Google Maps API key** snippet (see [Prerequisites](#1-prerequisites-two-api-keys)).
4. **Create the post field group** (e.g. "Post Location") — this one group powers all three blocks:
   - Add a field, type **Google Map**, field name **`map`**.
   - Set Location rule: **Post Type** is equal to **Post**.
   - Publish.
   - Category Map and Archive Map need no extra fields or configuration — they read this same per-post `map` field.
5. **Geocode your content** — Edit a post, find the **Map** field, search an address to drop a pin, and update.
6. **Add a block** — In the editor, insert a block and search "map". Choose Post Map (single post),
   Category Map (on a category archive), or Archive Map (anywhere you want all locations).

> **Nothing showing up?** Confirm the field name is exactly `map`, that posts actually have a pin saved,
> and that both API keys are set. The Category Map only renders on a category archive URL.

### Quick start with the ACF import

To skip manual field creation, import the bundled field groups:

1. Go to **ACF → Tools → Import Field Groups**.
2. Upload [`acf-export.json`](acf-export.json) from this repo.
3. Click **Import File**.

This creates the "Post Location" group (post `map` field) the blocks expect. You still need to set both
API keys (walkthrough steps 2–3 above).

## Installation

See [readme.txt](readme.txt) for end-user installation instructions.

## License

GPL-2.0-or-later
