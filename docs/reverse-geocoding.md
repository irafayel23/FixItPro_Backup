# Address suggestions in Bacolod

The booking and worker maps and the default customer profile map use a local index in `assets/data/bacolod-streets.json`. The browser downloads the same citywide file for every pin. It finds a named street within 100 metres, an optional nearby landmark within 80 metres, and the nearest barangay reference point. These estimates are editable. A barangay reference point does not establish an administrative boundary. House numbers require manual entry.

The index contains © [OpenStreetMap contributors](https://www.openstreetmap.org/copyright) data under [ODbL 1.0](https://opendatacommons.org/licenses/odbl/1-0/), distributed via [OpenFreeMap](https://openfreemap.org/) and [OpenMapTiles](https://openmaptiles.org/). It uses the 20261122_124456_pt snapshot at zoom 14. Roads store a name followed by alternating longitude and latitude values, landmarks use a name and one longitude/latitude pair, and barangay centres use latitude/longitude.

## Optional private provider for customer profiles

The customer profile address map can suggest returned house, street/sitio/purok, and barangay details after a map click or marker drag ends. It does not infer unavailable components, overwrite fields the customer has edited, or save the address until the customer submits the profile form and confirms the pin.

The private provider is disabled by default. To enable it, configure `PRIVATE_REVERSE_GEOCODER_URL` in `includes/config.local.php` or set `FIXITPRO_PRIVATE_REVERSE_GEOCODER_URL` in the PHP process environment. The endpoint must be a private/self-hosted Nominatim-compatible reverse-geocoding endpoint returning JSON with an `address` object. The configured URL must have no credentials, query string, or fragment, and its hostname must resolve exclusively to loopback or private-network IP addresses. The application rejects public destinations, mixed public/private DNS results, redirects, provider city mismatches, and pins outside the existing Bacolod boundary.

The application sends only the selected coordinates to that configured private endpoint. If no endpoint is configured or a lookup fails, customers can continue by entering the address manually. Do not configure a public geocoder for private residential pins.

The PHP integration test starts a synthetic loopback provider and does not access the application database. The browser-side test uses mocked responses.
