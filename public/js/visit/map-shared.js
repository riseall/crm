(function (window, $) {
    'use strict';

    const VISIT_TIERS = [
        { min: 15, color: '#16a34a', badge: 'badge-success', label: 'Sangat Sering', heat: 1.00 },
        { min: 10, color: '#84cc16', badge: 'badge-light-success', label: 'Sering Dikunjungi', heat: 0.75 },
        { min: 5,  color: '#eab308', badge: 'badge-warning', label: 'Sedang Dikunjungi', heat: 0.50 },
        { min: 2,  color: '#ea580c', badge: 'badge-light-danger', label: 'Jarang Dikunjungi', heat: 0.28 },
        { min: 0,  color: '#dc2626', badge: 'badge-danger', label: 'Minimal Visit', heat: 0.12 },
    ];

    function escapeHtml(val) {
        return String(val === null || val === undefined ? '' : val).replace(/[&<>"']/g, function (ch) {
            return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#039;' }[ch];
        });
    }

    function formatRupiah(val) {
        return 'Rp ' + Number(val || 0).toLocaleString('id-ID', { maximumFractionDigits: 0 });
    }

    function getVisitTier(count) {
        return VISIT_TIERS.find(function (t) { return count >= t.min; }) || VISIT_TIERS[VISIT_TIERS.length - 1];
    }

    function heatmapGradient() {
        return {
            0.05: 'rgba(239, 68, 68, 0.72)',
            0.25: 'rgba(249, 115, 22, 0.74)',
            0.45: 'rgba(250, 204, 21, 0.76)',
            0.70: 'rgba(132, 204, 22, 0.78)',
            0.95: 'rgba(16, 185, 129, 0.82)',
            1.00: 'rgba(5, 150, 105, 0.85)',
        };
    }

    function initOutletFilter(lookupUrl) {
        const $outlet = $('#filter_outlet');
        if (!$outlet.length) return;

        $outlet.select2({
            placeholder: 'All',
            allowClear: true,
            width: '100%',
            dropdownAutoWidth: false,
            ajax: {
                url: lookupUrl || '/visits/outlet-lookup',
                dataType: 'json',
                delay: 250,
                data: function (params) {
                    return { q: params.term || '' };
                },
                processResults: function (data) {
                    return { results: data.results || [] };
                },
                cache: true,
            },
            minimumInputLength: 0,
        });
    }

    function createMapController() {
        let map = null;
        let heatLayer = null;
        const markerGroup = L.layerGroup();
        let currentMapMarkers = [];
        let showHeatmap = true;
        let showMarkers = true;

        function isMapFullscreen() {
            return !!(document.fullscreenElement || document.webkitFullscreenElement || document.mozFullScreenElement || document.msFullscreenElement);
        }

        function toggleMapFullscreen() {
            const card = document.getElementById('cardVisitMap');
            if (!card) return;

            if (isMapFullscreen()) {
                (document.exitFullscreen || document.webkitExitFullscreen || document.mozCancelFullScreen || document.msExitFullscreen || function () {}).call(document);
            } else {
                (card.requestFullscreen || card.webkitRequestFullscreen || card.mozRequestFullScreen || card.msRequestFullscreen || function () {}).call(card);
            }
        }

        function updateFullscreenUI() {
            const isFs = isMapFullscreen();
            const icon = $('#iconMapFullscreen');
            const btn = $('.leaflet-control-fullscreen-btn');
            if (isFs) {
                icon.removeClass('fa-expand').addClass('fa-compress');
                btn.attr('title', 'Keluar Layar Penuh (Esc)');
            } else {
                icon.removeClass('fa-compress').addClass('fa-expand');
                btn.attr('title', 'Tampilan Layar Penuh (Fullscreen)');
            }
            setTimeout(function () { if (map) map.invalidateSize(); }, 150);
        }

        function buildAqiMarker(item, tier) {
            const isLightBg = tier.color === '#eab308' || tier.color === '#84cc16';
            const contrastClass = isLightBg ? 'text-dark-contrast' : '';
            const count = Number(item.total_kunjungan || 0);

            return L.divIcon({
                className: 'aqi-div-icon',
                iconSize: [30, 30],
                iconAnchor: [15, 15],
                popupAnchor: [0, -16],
                html: '<div class="aqi-marker-badge ' + contrastClass + '" style="background-color: ' + tier.color + ';">' + count + '</div>',
            });
        }

        function filterMarkersForLod(items, zoom) {
            if (!items || items.length === 0) return [];

            let candidates = items;
            if (map) {
                try {
                    const bounds = map.getBounds().pad(0.10);
                    const s = bounds.getSouth(), n = bounds.getNorth(), w = bounds.getWest(), e = bounds.getEast();
                    candidates = items.filter(function (item) {
                        const lat = parseFloat(item.latitude);
                        const lng = parseFloat(item.longitude);
                        return lat >= s && lat <= n && lng >= w && lng <= e;
                    });
                } catch (err) {
                    candidates = items;
                }
            }

            const cellSize = zoom >= 13 ? 24 : (zoom >= 10 ? 32 : (zoom >= 8 ? 40 : 50));
            const grid = {};

            candidates.forEach(function (item) {
                const lat = parseFloat(item.latitude);
                const lng = parseFloat(item.longitude);
                if (!lat || !lng || isNaN(lat) || isNaN(lng)) return;

                const pt = map.project([lat, lng], zoom);
                const cellKey = Math.floor(pt.x / cellSize) + '_' + Math.floor(pt.y / cellSize);
                if (!grid[cellKey] || Number(item.total_kunjungan) > Number(grid[cellKey].total_kunjungan)) {
                    grid[cellKey] = item;
                }
            });

            return Object.values(grid);
        }

        function buildPopupHtml(item, tier) {
            const usersList = (item.users || []).map(function (u) {
                const safeUser = escapeHtml(u);
                return '<div class="mb-1 text-truncate" title="' + safeUser + '">' +
                    '<i class="fas fa-circle text-primary mr-1" style="font-size: 5px; vertical-align: middle;"></i>' +
                    '<span>' + safeUser + '</span>' +
                    '</div>';
            }).join('') || '<span class="text-muted font-italic small">- Tidak ada dokter tercatat -</span>';

            let breakdownHtml = '';
            if (item.selling_breakdown) {
                const bd = item.selling_breakdown;
                ['ETHICOM', 'ETHIPROM', 'OGB', 'OTC'].forEach(function (pilar) {
                    if (Number(bd[pilar] || 0) > 0) {
                        breakdownHtml += '<div class="d-flex justify-content-between"><span>' + escapeHtml(pilar) + ':</span> <span class="font-weight-bold text-dark">' + escapeHtml(formatRupiah(bd[pilar])) + '</span></div>';
                    }
                });
            }

            const safeOutlet = escapeHtml(item.outlet_name || 'Outlet');
            const selloutSection = item.selling_out_total !== undefined
                ? '<div class="pt-2 border-top">' +
                    '<div class="d-flex justify-content-between align-items-center mb-1">' +
                        '<span class="text-muted font-size-xs font-weight-bold">SELLING OUT:</span>' +
                        '<span class="font-weight-bolder text-success font-size-xs">' + escapeHtml(formatRupiah(item.selling_out_total || 0)) + '</span>' +
                    '</div>' +
                    (breakdownHtml ? '<div class="pl-2 font-size-xs text-muted" style="background:#f8f9fa; padding:4px; border-radius:4px;">' + breakdownHtml + '</div>' : '') +
                  '</div>'
                : '';

            return '<div class="visit-popup p-2" style="min-width: 250px; max-width: 320px;">' +
                '<div class="font-weight-bolder text-dark font-size-sm mb-2 pb-1 border-bottom d-flex align-items-center">' +
                    '<i class="fas fa-hospital-alt text-primary mr-2"></i>' +
                    '<span class="text-truncate" title="' + safeOutlet + '">' + safeOutlet + '</span>' +
                '</div>' +
                '<div class="d-flex justify-content-between align-items-center py-1">' +
                    '<span class="text-muted font-size-xs font-weight-bold">TOTAL KUNJUNGAN:</span>' +
                    '<span class="badge ' + tier.badge + ' font-weight-bolder px-2 py-1">' + Number(item.total_kunjungan || 0) + '</span>' +
                '</div>' +
                '<div class="py-1 text-left">' +
                    '<span class="text-muted font-size-xs font-weight-bold d-block mb-1">USER (DOKTER):</span>' +
                    '<div class="pl-2 small text-dark visit-popup-doctor-list">' + usersList + '</div>' +
                '</div>' +
                selloutSection +
                '</div>';
        }

        function renderLodMarkers() {
            markerGroup.clearLayers();
            if (!map || !showMarkers || !currentMapMarkers || currentMapMarkers.length === 0) return;

            const visibleItems = filterMarkersForLod(currentMapMarkers, map.getZoom());
            visibleItems.forEach(function (item) {
                const lat = parseFloat(item.latitude);
                const lng = parseFloat(item.longitude);
                if (!lat || !lng || isNaN(lat) || isNaN(lng)) return;

                const tier = getVisitTier(item.total_kunjungan);
                const marker = L.marker([lat, lng], {
                    icon: buildAqiMarker(item, tier),
                    pane: 'markerPane',
                    riseOnHover: true,
                });

                marker.bindPopup(function () { return buildPopupHtml(item, tier); }, { autoPan: false });
                markerGroup.addLayer(marker);
            });

            if (!map.hasLayer(markerGroup)) {
                markerGroup.addTo(map);
            }
        }

        function init() {
            map = L.map('visitMap').setView([-6.2088, 106.8456], 6);

            if (!map.getPane('heatmapPane')) {
                const hPane = map.createPane('heatmapPane');
                hPane.style.zIndex = 205;
                hPane.style.pointerEvents = 'none';

                const mPane = map.getPane('markerPane');
                if (mPane && mPane.parentNode) {
                    mPane.parentNode.insertBefore(hPane, mPane);
                }
            }

            L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
                maxZoom: 18,
                attribution: '&copy; OpenStreetMap',
            }).addTo(map);

            markerGroup.addTo(map);

            let moveTimer = null;
            map.on('zoomstart', function () {
                $('#visitMap').addClass('map-zooming');
                markerGroup.clearLayers();
                if (map.closePopup) map.closePopup();
            });

            map.on('moveend', function () {
                if (map._popup && map.hasLayer(map._popup)) return;
                clearTimeout(moveTimer);
                moveTimer = setTimeout(function () {
                    if (currentMapMarkers && currentMapMarkers.length > 0) renderLodMarkers();
                    requestAnimationFrame(function () { $('#visitMap').removeClass('map-zooming'); });
                }, 120);
            });

            map.on('popupopen', function (e) {
                const popupEl = e.popup.getElement();
                if (popupEl) L.DomEvent.disableScrollPropagation(popupEl);
            });

            const FullscreenControl = L.Control.extend({
                options: { position: 'topleft' },
                onAdd: function () {
                    const container = L.DomUtil.create('div', 'leaflet-bar leaflet-control');
                    const btn = L.DomUtil.create('a', 'leaflet-control-fullscreen-btn', container);
                    btn.href = '#';
                    btn.title = 'Tampilan Layar Penuh (Fullscreen)';
                    btn.setAttribute('role', 'button');
                    btn.setAttribute('aria-label', 'Fullscreen');
                    btn.innerHTML = '<i class="fas fa-expand" id="iconMapFullscreen" style="line-height: inherit; color: #3F4254;"></i>';

                    L.DomEvent.disableClickPropagation(container);
                    L.DomEvent.on(btn, 'click', function (e) {
                        L.DomEvent.stop(e);
                        toggleMapFullscreen();
                    });

                    return container;
                },
            });
            map.addControl(new FullscreenControl());

            document.addEventListener('fullscreenchange', updateFullscreenUI);
            document.addEventListener('webkitfullscreenchange', updateFullscreenUI);
            document.addEventListener('mozfullscreenchange', updateFullscreenUI);
            document.addEventListener('MSFullscreenChange', updateFullscreenUI);

            $('#chkAqiHeatmapToggle').on('change', function () { toggleHeatmap($(this).is(':checked')); });
            $('#btnToggleHeatmap').on('click', function () { toggleHeatmap(); });
            $('#btnToggleMarkers').on('click', function () {
                showMarkers = !showMarkers;
                $(this).toggleClass('active', showMarkers);
                renderLodMarkers();
            });

            setTimeout(function () { map.invalidateSize(); }, 300);
        }

        function attachHeatCanvas() {
            if (heatLayer && heatLayer._canvas) {
                heatLayer._canvas.style.pointerEvents = 'none';
                const hPane = map.getPane('heatmapPane');
                if (hPane && heatLayer._canvas.parentNode !== hPane) {
                    hPane.appendChild(heatLayer._canvas);
                }
            }
        }

        function toggleHeatmap(force) {
            showHeatmap = typeof force === 'boolean' ? force : !showHeatmap;
            $('#btnToggleHeatmap').toggleClass('active', showHeatmap);
            $('#chkAqiHeatmapToggle').prop('checked', showHeatmap);
            if (!heatLayer || !map) return;

            if (showHeatmap) {
                if (!map.hasLayer(heatLayer)) {
                    heatLayer.addTo(map);
                    attachHeatCanvas();
                }
            } else if (map.hasLayer(heatLayer)) {
                map.removeLayer(heatLayer);
            }
        }

        function update(markersData) {
            currentMapMarkers = markersData || [];
            renderLodMarkers();

            if (heatLayer && map.hasLayer(heatLayer)) {
                map.removeLayer(heatLayer);
                heatLayer = null;
            }

            const latLngs = [];
            const coordMap = {};
            currentMapMarkers.forEach(function (item) {
                const lat = parseFloat(item.latitude);
                const lng = parseFloat(item.longitude);
                if (!lat || !lng || isNaN(lat) || isNaN(lng)) return;

                latLngs.push([lat, lng]);
                const key = lat.toFixed(4) + '_' + lng.toFixed(4);
                const tier = getVisitTier(item.total_kunjungan);
                if (!coordMap[key] || tier.heat > coordMap[key][2]) {
                    coordMap[key] = [lat, lng, tier.heat];
                }
            });

            const heatPoints = Object.values(coordMap);
            if (showHeatmap && heatPoints.length > 0) {
                try {
                    heatLayer = L.heatLayer(heatPoints, {
                        pane: 'heatmapPane',
                        radius: 28,
                        blur: 32,
                        maxZoom: 12,
                        max: 1.0,
                        minOpacity: 0.20,
                        gradient: heatmapGradient(),
                    }).addTo(map);
                    attachHeatCanvas();
                } catch (e) {
                    console.warn('Leaflet heat warning:', e);
                }
            }

            if (latLngs.length > 0) {
                setTimeout(function () {
                    map.invalidateSize();
                    map.fitBounds(L.latLngBounds(latLngs), { padding: [35, 35], maxZoom: 9 });
                }, 200);
            }
        }

        return { init: init, update: update };
    }

    window.VisitMapShared = {
        escapeHtml: escapeHtml,
        formatRupiah: formatRupiah,
        initOutletFilter: initOutletFilter,
        createMapController: createMapController,
    };
})(window, jQuery);
