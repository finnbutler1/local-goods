# District boundary files

One file per district added with `php artisan districts:add` (ADR 0047 step 7):
`database/districts/<slug>.geojson`. The command stores the file's exact bytes and
their SHA-256 on the new district, as the Golden Triangle migration does.

The file must be a GeoJSON Feature (or a FeatureCollection with exactly one Feature):

- geometry: one `Polygon` with one closed ring (no holes, no MultiPolygon), 4 to
  2,000 points, every point inside the DC area, edges never crossing, between
  0.02 and 15 km²;
- properties, none empty:
  - `description`: one or two sentences about where it is (for a `--demo`
    district it must say it is fictional);
  - `source_name`: who published the boundary;
  - `source_url`: an https link to it;
  - `source_edited_on`: the date the source says it was last edited (YYYY-MM-DD).

A boundary that overlaps another district of the same world (demo or real) is
refused; one that overlaps only the other world is allowed (a real Golden Triangle
program can share the demo boundary). Always run the dry run first.
