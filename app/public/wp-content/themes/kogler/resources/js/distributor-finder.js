/**
 * Find a Distributor. Filtering stays in the page. The map loads only when
 * an ACF Google Maps key is present, and the list still works if Maps does not.
 */

export function filterLocations(locations, query, state, distributor) {
  const q = String(query || '').trim().toLowerCase();
  const digits = q.replace(/\D/g, '');

  return locations.filter((location) => {
    if (state && location.state !== state) {
      return false;
    }

    const groups = Array.isArray(location.groups) && location.groups.length
      ? location.groups
      : [location.distributor];

    if (distributor && ! groups.includes(distributor)) {
      return false;
    }

    if (q === '') {
      return true;
    }

    const haystack = [
      location.distributor,
      location.name,
      location.street,
      location.city,
      location.state,
      location.zip,
    ].join('\n').toLowerCase();

    if (haystack.includes(q)) {
      return true;
    }

    return digits !== '' && String(location.zip || '').startsWith(digits);
  });
}

let mapsPromise = null;

function loadGoogleMaps(key) {
  if (window.google?.maps?.Map) {
    return Promise.resolve();
  }

  if (mapsPromise) {
    return mapsPromise;
  }

  mapsPromise = new Promise((resolve, reject) => {
    const callback = 'koglerGoogleMapsReady';
    window[callback] = () => resolve();

    const script = document.createElement('script');
    script.src = `https://maps.googleapis.com/maps/api/js?key=${encodeURIComponent(key)}&v=weekly&callback=${callback}&loading=async`;
    script.async = true;
    script.onerror = () => {
      mapsPromise = null;
      reject(new Error('Google Maps failed to load'));
    };
    document.head.appendChild(script);
  });

  return mapsPromise;
}

export function registerDistributorFinder(Alpine) {
  Alpine.data('distributorFinder', () => ({
    locations: [],
    states: [],
    distributors: [],
    query: '',
    state: '',
    distributor: '',
    active: 0,
    apiKey: '',
    showMap: false,
    mapReady: false,
    map: null,
    clusterer: null,
    markerById: null,

    boot(node) {
      let data = {};

      try {
        data = JSON.parse(node?.textContent || '{}');
      } catch (error) {
        data = {};
      }

      this.locations = Array.isArray(data.locations) ? data.locations : [];
      this.states = Array.isArray(data.states) ? data.states : [];
      this.distributors = Array.isArray(data.distributors) ? data.distributors : [];
      this.apiKey = typeof data.key === 'string' ? data.key : '';

      this.$watch('query', () => this.syncMarkers());
      this.$watch('state', () => this.syncMarkers());
      this.$watch('distributor', () => this.syncMarkers());

      if (this.apiKey !== '') {
        this.showMap = true;
        this.$nextTick(() => this.initMap());
      }
    },

    get visible() {
      return filterLocations(this.locations, this.query, this.state, this.distributor);
    },

    get countLabel() {
      const count = this.visible.length;

      return count === 1 ? '1 location' : `${count} locations`;
    },

    clear() {
      this.query = '';
      this.state = '';
      this.distributor = '';
      this.active = 0;
    },

    select(id) {
      this.active = id;
      this.panTo(id);
    },

    focusCard(id) {
      this.active = id;
      this.panTo(id);
      this.$nextTick(() => {
        const card = document.getElementById(`distributor-card-${id}`);

        if (! card) {
          return;
        }

        const reduce = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
        card.scrollIntoView({ block: 'nearest', behavior: reduce ? 'auto' : 'smooth' });
      });
    },

    panTo(id) {
      if (! this.mapReady || ! this.markerById?.has(id)) {
        return;
      }

      const marker = this.markerById.get(id);
      const position = marker.getPosition();

      if (! position) {
        return;
      }

      this.map.panTo(position);
      this.map.setZoom(Math.max(this.map.getZoom() || 0, 14));
    },

    async initMap() {
      try {
        await loadGoogleMaps(this.apiKey);
        const { MarkerClusterer } = await import('@googlemaps/markerclusterer');
        const canvas = this.$refs.map;

        if (! canvas || ! window.google?.maps?.Map) {
          throw new Error('Google Maps is unavailable');
        }

        this.map = new window.google.maps.Map(canvas, {
          center: { lat: 39.8, lng: -98.6 },
          zoom: 4,
          mapTypeControl: false,
          streetViewControl: false,
          fullscreenControl: true,
        });
        this.markerById = new Map();

        this.locations.forEach((location) => {
          if (typeof location.lat !== 'number' || typeof location.lng !== 'number') {
            return;
          }

          const marker = new window.google.maps.Marker({
            position: { lat: location.lat, lng: location.lng },
            title: location.name || location.distributor,
          });
          marker.addListener('click', () => this.focusCard(location.id));
          this.markerById.set(location.id, marker);
        });

        this.clusterer = new MarkerClusterer({ map: this.map, markers: [] });
        this.mapReady = true;
        this.syncMarkers();
      } catch (error) {
        this.showMap = false;
        this.mapReady = false;
      }
    },

    syncMarkers() {
      if (! this.mapReady || ! this.clusterer) {
        return;
      }

      if (this.active && ! this.visible.some((location) => location.id === this.active)) {
        this.active = 0;
      }

      const markers = [];

      this.visible.forEach((location) => {
        const marker = this.markerById.get(location.id);

        if (marker) {
          markers.push(marker);
        }
      });

      this.clusterer.clearMarkers();

      if (markers.length > 0) {
        this.clusterer.addMarkers(markers);
      }

      this.fit(markers);
    },

    fit(markers) {
      if (! this.map) {
        return;
      }

      if (markers.length === 0) {
        this.map.setCenter({ lat: 39.8, lng: -98.6 });
        this.map.setZoom(4);

        return;
      }

      if (markers.length === 1) {
        this.map.setCenter(markers[0].getPosition());
        this.map.setZoom(12);

        return;
      }

      const bounds = new window.google.maps.LatLngBounds();
      markers.forEach((marker) => bounds.extend(marker.getPosition()));
      this.map.fitBounds(bounds, 48);
    },
  }));
}
