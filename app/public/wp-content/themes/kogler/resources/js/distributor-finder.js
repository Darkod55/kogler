/**
 * Find a Distributor. Filtering stays in the page. The map loads only when
 * an ACF Google Maps key is present, and the list still works if Maps does not.
 */

/**
 * Keep the popup inside the map box. Prefer above the pin, then below,
 * and shift sideways when the pin is near an edge.
 */
export function popupPlacement(point, size, mapSize, gap = 12) {
  const margin = 8;
  let left = point.x;
  let top = point.y - gap;
  let translateX = -50;
  let translateY = -100;

  if (top - size.height < margin) {
    translateY = 0;
    top = point.y + gap;

    if (top + size.height > mapSize.height - margin) {
      top = Math.max(margin, mapSize.height - size.height - margin);
    }
  }

  const half = size.width / 2;

  if (point.x - half < margin) {
    translateX = 0;
    left = margin;
  } else if (point.x + half > mapSize.width - margin) {
    translateX = -100;
    left = mapSize.width - margin;
  }

  return { left, top, translateX, translateY };
}

/**
 * Fit the map only when the visible set changes. A user zoom or a cluster
 * click must not be pulled back out by a later resize.
 */
export function shouldFitMap(reason) {
  return reason === 'filter';
}

/**
 * Advanced cluster markers ignore clicks unless this is set. Legacy markers
 * do not have the property and are already clickable.
 */
export function enableClusterMarkerClick(marker) {
  if (marker && 'gmpClickable' in marker) {
    marker.gmpClickable = true;
  }

  return marker;
}

export const CARD_BATCH = 10;

/**
 * How many cards to draw. A pin past the current page reveals whole
 * batches until that location is included.
 */
export function cardsToDraw(total, targetIndex = -1, batch = CARD_BATCH) {
  const totalCount = Math.max(0, Number(total) || 0);
  const page = Math.max(1, Number(batch) || CARD_BATCH);
  const base = Math.min(page, totalCount);

  if (targetIndex < 0 || totalCount === 0) {
    return base;
  }

  const index = Math.min(targetIndex, totalCount - 1);
  const throughTarget = Math.ceil((index + 1) / page) * page;

  return Math.min(Math.max(base, throughTarget), totalCount);
}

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
    drawn: CARD_BATCH,
    apiKey: '',
    showMap: false,
    mapReady: false,
    map: null,
    clusterer: null,
    markerById: null,
    popup: null,
    popupLocations: [],
    popupPinned: false,
    popupMarker: null,
    hideTimer: null,
    projector: null,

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

      this.$watch('query', () => {
        this.resetDrawn();
        this.syncMarkers();
      });
      this.$watch('state', () => {
        this.resetDrawn();
        this.syncMarkers();
      });
      this.$watch('distributor', () => {
        this.resetDrawn();
        this.syncMarkers();
      });

      this.$nextTick(() => this.watchListEnd());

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

    get shown() {
      return this.visible.slice(0, this.drawn);
    },

    resetDrawn() {
      this.drawn = cardsToDraw(this.visible.length);
    },

    revealMore() {
      if (this.drawn >= this.visible.length) {
        return;
      }

      this.drawn = Math.min(this.drawn + CARD_BATCH, this.visible.length);
      this.$nextTick(() => {
        const end = this.$refs.more;

        if (! end || this.drawn >= this.visible.length) {
          return;
        }

        const rect = end.getBoundingClientRect();

        if (rect.top <= window.innerHeight + 240) {
          this.revealMore();
        }
      });
    },

    revealUntil(id) {
      const index = this.visible.findIndex((location) => location.id === id);

      if (index < 0) {
        return;
      }

      this.drawn = cardsToDraw(this.visible.length, index);
    },

    watchListEnd() {
      const end = this.$refs.more;

      if (! end || typeof IntersectionObserver === 'undefined') {
        return;
      }

      this.listEnd = new IntersectionObserver((entries) => {
        if (entries.some((entry) => entry.isIntersecting)) {
          this.revealMore();
        }
      }, { root: null, rootMargin: '240px 0px' });

      this.listEnd.observe(end);
    },

    clear() {
      this.query = '';
      this.state = '';
      this.distributor = '';
      this.active = 0;
      this.hidePopup();
    },

    openPopup(location, marker, pinned) {
      this.showLocations([location], marker, pinned);
    },

    openCluster(locations, marker) {
      this.ignoreMapClick = true;
      const ordered = [...locations].sort((a, b) => String(a.name).localeCompare(String(b.name)));
      this.showLocations(ordered, marker, true);
      window.setTimeout(() => {
        this.ignoreMapClick = false;
      }, 0);
    },

    showLocations(locations, marker, pinned) {
      window.clearTimeout(this.hideTimer);
      this.popupLocations = locations;
      this.popup = locations.length === 1 ? locations[0] : null;
      this.popupMarker = marker;
      this.popupPinned = pinned;
      this.$nextTick(() => this.placePopup());
    },

    holdPopup() {
      window.clearTimeout(this.hideTimer);
    },

    scheduleHidePopup() {
      if (this.popupPinned) {
        return;
      }

      window.clearTimeout(this.hideTimer);
      this.hideTimer = window.setTimeout(() => this.hidePopup(), 250);
    },

    hidePopup() {
      window.clearTimeout(this.hideTimer);
      this.popup = null;
      this.popupLocations = [];
      this.popupPinned = false;
      this.popupMarker = null;
    },

    placePopup(retry = true) {
      const el = this.$refs.popup;
      const projection = this.projector?.getProjection?.();
      const marker = this.popupMarker;

      if (!el || !projection || !marker || this.popupLocations.length === 0) {
        return;
      }

      if ((el.offsetWidth === 0 || el.offsetHeight === 0) && retry) {
        window.requestAnimationFrame(() => this.placePopup(false));

        return;
      }

      const position = typeof marker.getPosition === 'function' ? marker.getPosition() : marker.position;
      const point = position ? projection.fromLatLngToContainerPixel(position) : null;

      if (!point) {
        return;
      }

      const placed = popupPlacement(
        point,
        { width: el.offsetWidth, height: el.offsetHeight },
        { width: this.$refs.map?.clientWidth || 0, height: this.$refs.map?.clientHeight || 0 },
      );

      el.style.left = `${placed.left}px`;
      el.style.top = `${placed.top}px`;
      el.style.transform = `translate(${placed.translateX}%, ${placed.translateY}%)`;
    },

    select(id) {
      this.active = id;
      this.panTo(id);
    },

    focusCard(id) {
      this.active = id;
      this.panTo(id);
      this.revealUntil(id);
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
        const { DefaultRenderer, MarkerClusterer } = await import('@googlemaps/markerclusterer');
        const finder = this;

        class ClickableClusterRenderer extends DefaultRenderer {
          render(cluster, stats, map) {
            return enableClusterMarkerClick(super.render(cluster, stats, map));
          }
        }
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
        this.locationByMarker = new Map();
        this.projector = new window.google.maps.OverlayView();
        this.projector.onAdd = () => {};
        this.projector.onRemove = () => {};
        this.projector.draw = () => this.placePopup();
        this.projector.setMap(this.map);
        this.map.addListener('idle', () => this.placePopup());
        this.map.addListener('click', () => {
          if (this.ignoreMapClick) {
            return;
          }

          this.hidePopup();
        });

        this.locations.forEach((location) => {
          if (typeof location.lat !== 'number' || typeof location.lng !== 'number') {
            return;
          }

          const marker = new window.google.maps.Marker({
            position: { lat: location.lat, lng: location.lng },
          });
          marker.addListener('mouseover', () => {
            const keepPinned = this.popupPinned && this.popup?.id === location.id;
            this.openPopup(location, marker, keepPinned);
          });
          marker.addListener('mouseout', () => this.scheduleHidePopup());
          marker.addListener('click', () => {
            this.ignoreMapClick = true;
            this.openPopup(location, marker, true);
            this.focusCard(location.id);
            window.setTimeout(() => {
              this.ignoreMapClick = false;
            }, 0);
          });
          this.markerById.set(location.id, marker);
          this.locationByMarker.set(marker, location);
        });

        this.clusterer = new MarkerClusterer({
          map: this.map,
          markers: [],
          renderer: new ClickableClusterRenderer(),
          onClusterClick: (_event, cluster) => {
            const locations = (cluster.markers || [])
              .map((item) => finder.locationByMarker.get(item))
              .filter(Boolean);

            if (locations.length === 0) {
              return;
            }

            finder.openCluster(locations, cluster.marker);
          },
        });
        this.mapReady = true;
        this.mapWidth = canvas.clientWidth;
        this.mapHeight = canvas.clientHeight;
        this.resizeObserver = new ResizeObserver(() => this.onMapResize());
        this.resizeObserver.observe(canvas);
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

      if (this.popupLocations.length > 0 && ! this.popupLocations.some((location) => this.visible.some((item) => item.id === location.id))) {
        this.hidePopup();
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

      if (shouldFitMap('filter')) {
        this.fit(markers);
      }
    },

    onMapResize() {
      const canvas = this.$refs.map;

      if (! this.map || ! canvas || ! window.google?.maps?.event) {
        return;
      }

      const width = canvas.clientWidth;
      const height = canvas.clientHeight;

      if (width === this.mapWidth && height === this.mapHeight) {
        return;
      }

      this.mapWidth = width;
      this.mapHeight = height;
      window.google.maps.event.trigger(this.map, 'resize');
      this.placePopup();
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
