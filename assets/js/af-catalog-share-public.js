/**
 * Public shared catalog interactions: modal detail panel and client-side filters.
 */
( function () {
	'use strict';

	var i18n = window.afCatalogPublic || {};

	function label( key, fallback ) {
		return typeof i18n[ key ] === 'string' && i18n[ key ] ? i18n[ key ] : fallback;
	}

	function esc( str ) {
		var d = document.createElement( 'div' );
		d.textContent = str || '';
		return d.innerHTML;
	}

	/* -------------------------------------------------------------- Modal */

	function initModal( root ) {
		var modal   = document.getElementById( 'af-cs-modal' );
		var track   = modal && modal.querySelector( '[data-af-cs-modal-track]' );
		var prevBtn = modal && modal.querySelector( '[data-af-cs-modal-prev]' );
		var nextBtn = modal && modal.querySelector( '[data-af-cs-modal-next]' );
		var dotsWrap = modal && modal.querySelector( '[data-af-cs-modal-dots]' );
		var counter = modal && modal.querySelector( '[data-af-cs-modal-counter]' );

		if ( ! modal || ! track ) {
			return;
		}

		var photos = [];
		var photoIndex = 0;

		/* Gallery helpers */
		function totalPhotos() { return track.children.length; }

		function goTo( index ) {
			var n = totalPhotos();
			if ( n < 1 ) { return; }
			photoIndex = ( index + n ) % n;
			var cw = track.clientWidth || track.offsetWidth;
			if ( cw ) {
				if ( 'scrollBehavior' in document.documentElement.style ) {
					track.scrollTo( { left: photoIndex * cw, behavior: 'smooth' } );
				} else {
					track.scrollLeft = photoIndex * cw;
				}
			}
			updateDots();
		}

		function updateDots() {
			var n = totalPhotos();
			if ( counter ) {
				counter.textContent = n > 1 ? ( photoIndex + 1 ) + ' / ' + n : '';
			}
			if ( dotsWrap ) {
				Array.prototype.forEach.call( dotsWrap.children, function ( dot, i ) {
					dot.classList.toggle( 'is-active', i === photoIndex );
				} );
			}
		}

		function buildGallery( photoList ) {
			photos = photoList || [];
			track.innerHTML = '';
			if ( dotsWrap ) { dotsWrap.innerHTML = ''; }

			photos.forEach( function ( url, i ) {
				var img = document.createElement( 'img' );
				img.src = url;
				img.alt = '';
				img.loading = i === 0 ? 'eager' : 'lazy';
				track.appendChild( img );

				if ( dotsWrap ) {
					var dot = document.createElement( 'span' );
					dot.className = 'af-cs-modal__gallery-dot' + ( i === 0 ? ' is-active' : '' );
					dotsWrap.appendChild( dot );
				}
			} );

			photoIndex = 0;
			var multiple = photos.length > 1;
			if ( prevBtn ) { prevBtn.hidden = ! multiple; }
			if ( nextBtn ) { nextBtn.hidden = ! multiple; }
			if ( counter ) { counter.textContent = multiple ? '1 / ' + photos.length : ''; }
		}

		if ( prevBtn ) {
			prevBtn.addEventListener( 'click', function () { goTo( photoIndex - 1 ); } );
		}
		if ( nextBtn ) {
			nextBtn.addEventListener( 'click', function () { goTo( photoIndex + 1 ); } );
		}

		track.addEventListener( 'scroll', function () {
			var cw = track.clientWidth || track.offsetWidth;
			if ( ! cw ) { return; }
			photoIndex = Math.round( track.scrollLeft / cw );
			updateDots();
		}, { passive: true } );

		/* Keyboard left/right when modal is open */
		document.addEventListener( 'keydown', function ( e ) {
			if ( modal.hidden ) { return; }
			if ( e.key === 'ArrowLeft'  || e.keyCode === 37 ) { goTo( photoIndex - 1 ); }
			if ( e.key === 'ArrowRight' || e.keyCode === 39 ) { goTo( photoIndex + 1 ); }
			if ( e.key === 'Escape'     || e.keyCode === 27 ) { closeModal(); }
		} );

		/* Touch swipe on gallery */
		var touchStartX = null;
		track.addEventListener( 'touchstart', function ( e ) {
			touchStartX = e.touches[0].clientX;
		}, { passive: true } );
		track.addEventListener( 'touchend', function ( e ) {
			if ( touchStartX === null ) { return; }
			var delta = touchStartX - e.changedTouches[0].clientX;
			if ( Math.abs( delta ) > 40 ) { goTo( photoIndex + ( delta > 0 ? 1 : -1 ) ); }
			touchStartX = null;
		}, { passive: true } );

		/* Open */
		function openModal( data ) {
			/* Gallery */
			buildGallery( data.photos || [] );

			/* Type / title / address */
			setText( '[data-af-cs-modal-type]',    data.type || '' );
			setText( '[data-af-cs-modal-title]',   data.title || '' );
			setText( '[data-af-cs-modal-address]', data.address || '' );

			/* Badge */
			var badge = modal.querySelector( '[data-af-cs-modal-status]' );
			if ( badge ) {
				badge.textContent = data.status_lbl || '';
				badge.className = 'af-cs-modal__badge af-cs-modal__badge--' + ( data.status || 'available' );
			}

			/* Price */
			var priceEl = modal.querySelector( '[data-af-cs-modal-price]' );
			if ( priceEl ) {
				if ( data.price ) {
					priceEl.innerHTML = '<strong>$' + esc( data.price ) + '</strong>&nbsp;<small>' + label( 'perMonth', '/ mes' ) + '</small>';
				} else {
					priceEl.innerHTML = '<span style="font-size:16px;color:#647579">' + label( 'askPrice', 'A consultar' ) + '</span>';
				}
			}

			/* Specs */
			buildSpecs( data );

			/* Description */
			var descEl = modal.querySelector( '[data-af-cs-modal-description]' );
			if ( descEl ) {
				descEl.textContent = data.excerpt || '';
			}

			/* Facts */
			buildFacts( data.facts || {} );

			/* Amenities */
			buildChips( '[data-af-cs-modal-amenities-wrap]', '[data-af-cs-modal-amenities]', data.amenities || [] );

			/* Utilities */
			buildChips( '[data-af-cs-modal-utilities-wrap]', '[data-af-cs-modal-utilities]', data.utilities || [] );

			/* Map */
			buildMap( data.address || '' );

			/* WhatsApp */
			var waBtn = modal.querySelector( '[data-af-cs-modal-whatsapp]' );
			if ( waBtn ) {
				if ( data.whatsapp ) {
					waBtn.href = data.whatsapp;
					waBtn.hidden = false;
				} else {
					waBtn.hidden = true;
				}
			}

			/* Show */
			modal.hidden = false;
			document.body.style.overflow = 'hidden';

			/* Focus close button */
			var closeBtn = modal.querySelector( '[data-af-cs-modal-close]' );
			if ( closeBtn && closeBtn.tagName === 'BUTTON' ) {
				closeBtn.focus();
			}
		}

		function closeModal() {
			modal.hidden = true;
			document.body.style.overflow = '';
			/* Clear iframe src to stop map tile loading */
			var iframe = modal.querySelector( '[data-af-cs-modal-map-iframe]' );
			if ( iframe ) { iframe.src = ''; }
		}

		/* Close on overlay or close button */
		Array.prototype.forEach.call( modal.querySelectorAll( '[data-af-cs-modal-close]' ), function ( el ) {
			el.addEventListener( 'click', closeModal );
		} );

		/* Open on card "Ver detalles" */
		Array.prototype.forEach.call( root.querySelectorAll( '[data-af-cs-open]' ), function ( btn ) {
			btn.addEventListener( 'click', function () {
				var card = btn.closest( '[data-af-cs-detail]' );
				if ( ! card ) { return; }
				try {
					var data = JSON.parse( card.getAttribute( 'data-af-cs-detail' ) || '{}' );
					openModal( data );
				} catch ( err ) { /* ignore bad JSON */ }
			} );
		} );

		/* Helpers */
		function setText( selector, value ) {
			var el = modal.querySelector( selector );
			if ( el ) { el.textContent = value; }
		}

		function buildSpecs( data ) {
			var list = modal.querySelector( '[data-af-cs-modal-specs]' );
			if ( ! list ) { return; }
			list.innerHTML = '';

			var specs = [];
			if ( data.bedrooms  ) { specs.push( { n: data.bedrooms,  unit: label( 'bedrooms',  'Dorms.' ) } ); }
			if ( data.bathrooms ) { specs.push( { n: data.bathrooms, unit: label( 'bathrooms', 'Baños'  ) } ); }
			if ( data.square_meters > 0 ) {
				specs.push( { n: parseFloat( data.square_meters ).toLocaleString( undefined, { maximumFractionDigits: 0 } ), unit: 'm²' } );
			}
			if ( data.parking > 0 ) { specs.push( { n: data.parking, unit: label( 'parking', 'Parq.' ) } ); }

			specs.forEach( function ( s ) {
				var li = document.createElement( 'li' );
				li.innerHTML = '<strong>' + esc( String( s.n ) ) + '</strong>&nbsp;<span>' + esc( s.unit ) + '</span>';
				list.appendChild( li );
			} );
		}

		function buildFacts( facts ) {
			var dl = modal.querySelector( '[data-af-cs-modal-facts]' );
			if ( ! dl ) { return; }
			dl.innerHTML = '';
			var keys = Object.keys( facts || {} );
			keys.forEach( function ( k ) {
				if ( ! facts[k] ) { return; }
				var div = document.createElement( 'div' );
				div.className = 'af-cs-modal__fact';
				div.innerHTML = '<dt>' + esc( k ) + '</dt><dd>' + esc( String( facts[k] ) ) + '</dd>';
				dl.appendChild( div );
			} );
		}

		function buildChips( wrapSelector, listSelector, items ) {
			var wrap = modal.querySelector( wrapSelector );
			var list = modal.querySelector( listSelector );
			if ( ! wrap || ! list ) { return; }
			list.innerHTML = '';
			if ( ! items || ! items.length ) {
				wrap.hidden = true;
				return;
			}
			wrap.hidden = false;
			items.forEach( function ( item ) {
				var li = document.createElement( 'li' );
				li.textContent = item;
				list.appendChild( li );
			} );
		}

		var leafletMap = null;

		function loadLeaflet( cb ) {
			if ( window.L ) { cb(); return; }

			var css = document.createElement( 'link' );
			css.rel = 'stylesheet';
			css.href = 'https://cdnjs.cloudflare.com/ajax/libs/leaflet/1.9.4/leaflet.min.css';
			document.head.appendChild( css );

			var js = document.createElement( 'script' );
			js.src = 'https://cdnjs.cloudflare.com/ajax/libs/leaflet/1.9.4/leaflet.min.js';
			js.onload = cb;
			js.onerror = cb;
			document.head.appendChild( js );
		}

		function buildMap( address ) {
			var wrap      = modal.querySelector( '[data-af-cs-modal-map-wrap]' );
			var container = modal.querySelector( '[data-af-cs-modal-map-container]' );
			var link      = modal.querySelector( '[data-af-cs-modal-map-link]' );

			if ( ! wrap ) { return; }

			if ( ! address ) {
				wrap.hidden = true;
				return;
			}

			wrap.hidden = false;

			var mapsUrl = 'https://www.google.com/maps/search/?api=1&query=' + encodeURIComponent( address );
			if ( link ) { link.href = mapsUrl; }

			/* Destroy previous Leaflet instance so the container can be reused */
			if ( leafletMap ) {
				try { leafletMap.remove(); } catch ( e ) { /* ignore */ }
				leafletMap = null;
			}

			/* Reset container to loading state */
			if ( container ) {
				container.innerHTML =
					'<div class="af-cs-modal__map-loading" data-af-cs-modal-map-loading>' +
						'<span class="af-cs-modal__map-spinner"></span>' +
					'</div>';
			}

			loadLeaflet( function () {
				if ( ! window.L || ! container ) { return; }

				/* Geocoding via our own WP AJAX proxy (stays within connect-src 'self') */
				var cfg = window.afCatalogPublic || {};
				var url = ( cfg.ajaxUrl || '/wp-admin/admin-ajax.php' )
					+ '?action=af_cs_geocode'
					+ '&nonce=' + encodeURIComponent( cfg.geocodeNonce || '' )
					+ '&address=' + encodeURIComponent( address );

				var xhr = new XMLHttpRequest();
				xhr.open( 'GET', url, true );
				xhr.setRequestHeader( 'Accept', 'application/json' );

				xhr.onload = function () {
					var geocoded = false;

					if ( xhr.status === 200 ) {
						try {
							var resp = JSON.parse( xhr.responseText );
							if ( resp.success && resp.data && resp.data.lat ) {
								geocoded = true;
								renderLeaflet( resp.data.lat, resp.data.lon, address, container );
							}
						} catch ( e ) { /* JSON parse error */ }
					}

					if ( ! geocoded ) {
						showMapFallback( container, address, mapsUrl );
					}
				};

				xhr.onerror = function () {
					showMapFallback( container, address, mapsUrl );
				};

				xhr.send();
			} );
		}

		function renderLeaflet( lat, lon, address, container ) {
			container.innerHTML = '';

			leafletMap = L.map( container, {
				center: [ lat, lon ],
				zoom: 15,
				scrollWheelZoom: false,
				attributionControl: true,
				zoomControl: true,
			} );

			L.tileLayer( 'https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
				attribution: '&copy; <a href="https://www.openstreetmap.org/copyright" target="_blank">OpenStreetMap</a>',
				maxZoom: 19,
			} ).addTo( leafletMap );

			/* Brand green marker */
			var icon = L.divIcon( {
				html: '<svg width="30" height="38" viewBox="0 0 30 38" fill="none" xmlns="http://www.w3.org/2000/svg"><path d="M15 0C6.716 0 0 6.716 0 15c0 11.25 15 23 15 23S30 26.25 30 15C30 6.716 23.284 0 15 0z" fill="#426747"/><circle cx="15" cy="15" r="6" fill="#fff"/></svg>',
				className: 'af-cs-leaflet-marker',
				iconSize: [ 30, 38 ],
				iconAnchor: [ 15, 38 ],
				popupAnchor: [ 0, -38 ],
			} );

			L.marker( [ lat, lon ], { icon: icon } )
				.addTo( leafletMap )
				.bindPopup( '<strong>' + address + '</strong>' );

			/* Force resize after CSS transition completes */
			setTimeout( function () {
				if ( leafletMap ) {
					leafletMap.invalidateSize();
					leafletMap.setView( [ lat, lon ], 15 );
				}
			}, 250 );
		}

		function showMapFallback( container, address, mapsUrl ) {
			/* Address not found by Nominatim — show a branded card instead of gray box */
			container.innerHTML =
				'<a class="af-cs-modal__map-fallback" href="' + mapsUrl + '" target="_blank" rel="noopener noreferrer" aria-label="Abrir en Google Maps">' +
					'<svg class="af-cs-modal__map-fallback-pin" width="32" height="40" viewBox="0 0 32 40" fill="none" xmlns="http://www.w3.org/2000/svg"><path d="M16 0C7.163 0 0 7.163 0 16c0 12 16 24 16 24S32 28 32 16C32 7.163 24.837 0 16 0z" fill="#426747"/><circle cx="16" cy="16" r="7" fill="#fff"/></svg>' +
					'<span class="af-cs-modal__map-fallback-addr">' + address + '</span>' +
					'<span class="af-cs-modal__map-fallback-cta">Ver en Google Maps →</span>' +
				'</a>';
		}
	}

	/* ------------------------------------------------------------ Filter */

	function initFilters( root ) {
		var search = root.querySelector( '#af-cs-q' );
		var status = root.querySelector( '#af-cs-status' );
		var type = root.querySelector( '#af-cs-type' );
		var beds = root.querySelector( '#af-cs-beds' );
		var empty = root.querySelector( '[data-af-cs-empty]' );
		var counter = root.querySelector( '[data-af-cs-count]' );
		var groups = Array.prototype.slice.call( root.querySelectorAll( '[data-af-cs-group]' ) );

		if ( ! groups.length ) {
			return;
		}

		var counterText = function ( n ) {
			var noun = n === 1
				? label( 'countLabel', 'propiedad' )
				: label( 'countLabelPlural', 'propiedades' );

			return n + ' ' + noun;
		};

		var unitText = function ( n ) {
			var noun = n === 1
				? label( 'unitLabel', 'inmueble' )
				: label( 'unitLabelPlural', 'inmuebles' );

			return n + ' ' + noun;
		};

		function apply() {
			var q = ( search && search.value ? search.value : '' )
				.trim()
				.toLowerCase();
			var wantStatus = status && status.value ? status.value : '';
			var wantType = type && type.value ? type.value : '';
			var minBeds = beds && beds.value ? parseInt( beds.value, 10 ) : 0;

			var total = 0;

			groups.forEach( function ( group ) {
				var shownInGroup = 0;

				Array.prototype.forEach.call(
					group.querySelectorAll( '[data-af-cs-card]' ),
					function ( card ) {
						var haystack = card.getAttribute( 'data-af-cs-search' ) || '';
						var ok = true;

						if ( q && haystack.indexOf( q ) === -1 ) {
							ok = false;
						}

						if ( ok && wantStatus && card.getAttribute( 'data-af-cs-status' ) !== wantStatus ) {
							ok = false;
						}

						if ( ok && wantType && card.getAttribute( 'data-af-cs-type' ) !== wantType ) {
							ok = false;
						}

						if ( ok && minBeds ) {
							var cardBeds = parseInt( card.getAttribute( 'data-af-cs-beds' ) || '0', 10 );

							if ( cardBeds < minBeds ) {
								ok = false;
							}
						}

						card.hidden = ! ok;

						if ( ok ) {
							shownInGroup++;
							total++;
						}
					}
				);

				group.hidden = shownInGroup === 0;

				var badge = group.querySelector( '[data-af-cs-group-count]' );

				if ( badge ) {
					badge.textContent = unitText( shownInGroup );
				}
			} );

			if ( empty ) {
				empty.hidden = total !== 0;
			}

			if ( counter ) {
				var filtering = !! q || !! wantStatus || !! wantType || !! minBeds;

				counter.hidden = ! filtering;
				counter.textContent = filtering ? counterText( total ) : '';
			}
		}

		[ search, status, type, beds ].forEach( function ( control ) {
			if ( ! control ) {
				return;
			}

			control.addEventListener( 'input', apply );
			control.addEventListener( 'change', apply );
		} );

		apply();
	}

	/* -------------------------------------------------------------- Boot */

	function boot() {
		var root = document.querySelector( '.af-cs-page' );

		if ( ! root ) {
			return;
		}

		initModal( root );
		initFilters( root );

		var print = root.querySelector( '.af-cs-print' );

		if ( print ) {
			print.addEventListener( 'click', function () {
				window.print();
			} );
		}
	}

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', boot );
	} else {
		boot();
	}
}() );
