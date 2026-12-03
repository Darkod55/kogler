/**
 * US ZIP centroids for the Find a Distributor nearby lookup.
 *
 * Data: U.S. Census Bureau 2025 Gazetteer, ZCTA national file
 * (2025_Gaz_zcta_national.txt, dated 2025-09-08). Each record is the
 * ZCTA GEOID plus its internal point (INTPTLAT, INTPTLONG), rounded to
 * 1/10000 of a degree. 33,791 ZCTAs.
 * https://www.census.gov/geographies/reference-files/time-series/geo/gazetteer-files.html
 * https://www2.census.gov/geo/docs/maps-data/data/gazetteer/2025_Gazetteer/2025_Gaz_zcta_national.zip
 *
 * Licence: United States government work, public domain (17 U.S.C. § 105).
 *
 * A ZCTA is not a USPS ZIP. PO Box-only and unique ZIPs are absent, so
 * those entries are treated as unknown. Each line is a delta from the
 * previous ZCTA, sorted by ZIP: zip change, latitude change × 10000,
 * longitude change × 10000. The first line is absolute because the
 * running point starts at zero.
 */

let tablePromise = null;

export function parseZipCentroids(packed) {
  const table = new Map();
  let zip = 0;
  let lat = 0;
  let lng = 0;

  String(packed || '').split(/\s+/).forEach((record) => {
    if (!/^-?\d+,-?\d+,-?\d+$/.test(record)) {
      return;
    }

    const [zipDelta, latDelta, lngDelta] = record.split(',').map(Number);
    zip += zipDelta;
    lat += latDelta;
    lng += lngDelta;
    table.set(String(zip).padStart(5, '0'), {
      lat: lat / 10000,
      lng: lng / 10000,
    });
  });

  return table;
}

export function loadZipCentroids() {
  if (!tablePromise) {
    tablePromise = import('./data/zcta-centroids.txt?raw')
      .then((module) => parseZipCentroids(module.default));
  }

  return tablePromise;
}
