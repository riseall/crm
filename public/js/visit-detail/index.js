$(document).ready(function() {
    'use strict';

    const config = window.VisitDetailConfig || {
        initialNik: '',
        initialName: '',
        today: new Date().toISOString().slice(0, 10),
        routes: {
            data: '/visit-details/data',
            outletLookup: '/visits/outlet-lookup'
        }
    };

    /**
     * Skala Intensitas Kunjungan (Inverted Sesuai Aturan Pengguna):
     * Kunjungan Semakin BANYAK = Semakin HIJAU
     * Kunjungan Semakin SEDIKIT = Semakin MERAH
     */
    const VISIT_TIERS = [{
            min: 15,
            color: '#16a34a', // Hijau pekat (Kunjungan Banyak)
            badge: 'badge-success',
            label: 'Sangat Sering',
            heat: 1.00
        },
        {
            min: 10,
            color: '#84cc16', // Hijau muda
            badge: 'badge-light-success',
            label: 'Sering Dikunjungi',
            heat: 0.75
        },
        {
            min: 5,
            color: '#eab308', // Kuning
            badge: 'badge-warning',
            label: 'Sedang Dikunjungi',
            heat: 0.50
        },
        {
            min: 2,
            color: '#ea580c', // Orange
            badge: 'badge-light-danger',
            label: 'Jarang Dikunjungi',
            heat: 0.28
        },
        {
            min: 0,
            color: '#dc2626', // Merah (Kunjungan Sedikit)
            badge: 'badge-danger',
            label: 'Minimal Visit',
            heat: 0.12
        },
    ];

    const getVisitTier = (count) => VISIT_TIERS.find(tier => count >= tier.min) || VISIT_TIERS[VISIT_TIERS.length - 1];

    const heatmapGradient = () => ({
        0.05: 'rgba(239, 68, 68, 0.72)',   // Soft Crimson (Merah)
        0.25: 'rgba(249, 115, 22, 0.74)',  // Soft Coral (Orange)
        0.45: 'rgba(250, 204, 21, 0.76)',  // Soft Amber Yellow (Kuning)
        0.70: 'rgba(132, 204, 22, 0.78)',  // Soft Lime Green (Hijau Muda)
        0.95: 'rgba(16, 185, 129, 0.82)',  // Soft Emerald (Hijau Pekat)
        1.00: 'rgba(5, 150, 105, 0.85)'    // Deep Forest Green
    });

    // ===== State Map & DataTables =====
    let map = null;
    let heatLayer = null;
    const markerGroup = L.layerGroup();
    let currentMapMarkers = [];
    let showHeatmap = true;
    let showMarkers = true;
    let tblVisit = null;

    initOutletFilter();
    initMap();
    initDatatable();
    loadVisitData();

    function initOutletFilter() {
        const $outlet = $('#filter_outlet');
        if (!$outlet.length) return;

        $outlet.select2({
            placeholder: 'All',
            allowClear: true,
            width: '100%',
            dropdownAutoWidth: false,
            ajax: {
                url: (config.routes && config.routes.outletLookup) ? config.routes.outletLookup : '/visits/outlet-lookup',
                dataType: 'json',
                delay: 250,
                data: function(params) {
                    return {
                        q: params.term || ''
                    };
                },
                processResults: function(data) {
                    return {
                        results: data.results || []
                    };
                },
                cache: true
            },
            minimumInputLength: 0
        });
    }

    function initMap() {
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
            attribution: '&copy; OpenStreetMap'
        }).addTo(map);

        markerGroup.addTo(map);

        let moveTimer = null;
        map.on('zoomstart', function() {
            $('#visitMap').addClass('map-zooming');
            markerGroup.clearLayers();
            if (map.closePopup) map.closePopup();
        });

        map.on('moveend', function() {
            if (map._popup && map.hasLayer(map._popup)) {
                return;
            }

            clearTimeout(moveTimer);
            moveTimer = setTimeout(function() {
                if (currentMapMarkers && currentMapMarkers.length > 0) {
                    renderLodMarkers();
                }
                requestAnimationFrame(function() {
                    $('#visitMap').removeClass('map-zooming');
                });
            }, 120);
        });

        map.on('popupopen', function(e) {
            const popupEl = e.popup.getElement();
            if (popupEl) {
                L.DomEvent.disableScrollPropagation(popupEl);
            }
        });

        const FullscreenControl = L.Control.extend({
            options: { position: 'topleft' },
            onAdd: function() {
                const container = L.DomUtil.create('div', 'leaflet-bar leaflet-control');
                const btn = L.DomUtil.create('a', 'leaflet-control-fullscreen-btn', container);
                btn.href = '#';
                btn.title = 'Tampilan Layar Penuh (Fullscreen)';
                btn.setAttribute('role', 'button');
                btn.setAttribute('aria-label', 'Fullscreen');
                btn.innerHTML = '<i class="fas fa-expand" id="iconMapFullscreen" style="line-height: inherit; color: #3F4254;"></i>';

                L.DomEvent.disableClickPropagation(container);
                L.DomEvent.on(btn, 'click', function(e) {
                    L.DomEvent.stop(e);
                    toggleMapFullscreen();
                });

                return container;
            }
        });
        map.addControl(new FullscreenControl());

        setTimeout(() => map.invalidateSize(), 300);
    }

    function isMapFullscreen() {
        return !!(document.fullscreenElement || document.webkitFullscreenElement || document.mozFullScreenElement || document.msFullscreenElement);
    }

    function toggleMapFullscreen() {
        const card = document.getElementById('cardVisitMap');
        if (!card) return;

        if (isMapFullscreen()) {
            if (document.exitFullscreen) {
                document.exitFullscreen();
            } else if (document.webkitExitFullscreen) {
                document.webkitExitFullscreen();
            } else if (document.mozCancelFullScreen) {
                document.mozCancelFullScreen();
            } else if (document.msExitFullscreen) {
                document.msExitFullscreen();
            }
        } else {
            if (card.requestFullscreen) {
                card.requestFullscreen();
            } else if (card.webkitRequestFullscreen) {
                card.webkitRequestFullscreen();
            } else if (card.mozRequestFullScreen) {
                card.mozRequestFullScreen();
            } else if (card.msRequestFullscreen) {
                card.msRequestFullscreen();
            }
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
        setTimeout(function() {
            if (map) map.invalidateSize();
        }, 150);
    }

    document.addEventListener('fullscreenchange', updateFullscreenUI);
    document.addEventListener('webkitfullscreenchange', updateFullscreenUI);
    document.addEventListener('mozfullscreenchange', updateFullscreenUI);
    document.addEventListener('MSFullscreenChange', updateFullscreenUI);

    /**
     * Inisialisasi DataTable Detail Kunjungan (Gambar 3)
     */
    function initDatatable() {
        tblVisit = $('#tblVisit').DataTable({
            processing: true,
            serverSide: false,
            responsive: true,
            data: [],
            order: [
                [1, 'desc']
            ],
            pageLength: 10,
            lengthMenu: [[10, 25, 50, 100], [10, 25, 50, 100]],
            columns: [
                {
                    data: null,
                    className: 'text-center font-weight-bolder text-muted',
                    searchable: false,
                    orderable: false,
                    render: (d, t, r, meta) => meta.row + 1
                },
                {
                    data: 'periode',
                    className: 'font-weight-bolder text-dark',
                    render: (d) => `<span class="badge badge-light-primary font-weight-bold px-2 py-1">${d || '-'}</span>`
                },
                {
                    data: 'employee',
                    render: (d, t, r) =>
                        `<div><strong class="font-weight-bolder text-dark">${d || '-'}</strong></div>
                         <span class="badge badge-light-secondary font-weight-bold font-size-xs text-muted">${r.nik || '-'}</span>`
                },
                {
                    data: 'outlet',
                    render: (d, t, r) =>
                        `<div><strong class="font-weight-bolder text-dark">${d || '-'}</strong></div>
                         <span class="badge badge-light-info font-weight-normal font-size-xs text-truncate" style="max-width: 200px;" title="${r.location_code || ''}">${r.location_code || 'Outlet'}</span>`
                },
                {
                    data: 'user',
                    render: (d, t, r) => {
                        const isDoc = r.is_doctor;
                        const badgeClass = isDoc ? 'badge-light-warning' : 'badge-light-success';
                        const specText = r.specialist && r.specialist !== '-' ? r.specialist : (isDoc ? 'User Dokter' : 'Outlet');
                        return `<div><strong class="font-weight-bolder ${isDoc ? 'text-primary' : 'text-dark'}">${d || '-'}</strong></div>
                                <span class="badge ${badgeClass} font-weight-bold font-size-xs">${specText}</span>`;
                    }
                },
                {
                    data: null,
                    className: 'text-center',
                    orderable: false,
                    searchable: false,
                    render: (d, t, r) => {
                        return `<button type="button" class="btn btn-icon btn-xs btn-primary btn-open-visit-modal" title="Lihat detail lengkap kunjungan">
                            <i class="fas fa-plus icon-xs"></i>
                        </button>`;
                    }
                }
            ]
        });

        tblVisit.on('order.dt search.dt draw.dt', function() {
            tblVisit.column(0, {
                search: 'applied',
                order: 'applied'
            }).nodes().each(function(cell, i) {
                cell.innerHTML = i + 1;
            });
        });

        $('#tblVisit tbody').on('click', '.btn-open-visit-modal', function() {
            const tr = $(this).closest('tr');
            const rowData = tblVisit.row(tr).data();
            if (rowData) {
                openVisitDetailModal(rowData);
            }
        });
    }

    /**
     * Buka Modal Detail Kunjungan (#modalVisitDetail di modal.blade.php)
     */
    function openVisitDetailModal(r) {
        if (!r) return;

        $('#modal_sales_name').text(r.employee || '-');
        if ($('#modal_nik span').length) {
            $('#modal_nik span').text(r.nik || '-');
        } else {
            $('#modal_nik').text(r.nik || '-');
        }
        if ($('#modal_branch span').length) {
            $('#modal_branch span').text(r.branch_name || '-');
        } else {
            $('#modal_branch').text(r.branch_name || '-');
        }

        $('#modal_outlet_name').text(r.outlet || '-');
        if ($('#modal_customer_id span').length) {
            $('#modal_customer_id span').text(r.location_code || '-');
        } else {
            $('#modal_customer_id').text(r.location_code || '-');
        }
        if ($('#modal_outlet_code span').length) {
            $('#modal_outlet_code span').text(r.outlet_code || '-');
        } else {
            $('#modal_outlet_code').text(r.outlet_code || '-');
        }

        $('#modal_user_name').text(r.user || '-');
        if ($('#modal_user_specialist span').length) {
            $('#modal_user_specialist span').text(r.specialist && r.specialist !== '-' ? r.specialist : (r.is_doctor ? 'Dokter Spesialis' : 'Outlet'));
        } else {
            $('#modal_user_specialist').text(r.specialist && r.specialist !== '-' ? r.specialist : (r.is_doctor ? 'Dokter Spesialis' : 'Outlet'));
        }
        if (r.is_doctor) {
            $('#modal_user_type').removeClass('badge-light-secondary').addClass('badge-light-primary');
            if ($('#modal_user_type span').length) {
                $('#modal_user_type span').text('User Dokter');
            } else {
                $('#modal_user_type').text('User Dokter');
            }
        } else {
            $('#modal_user_type').removeClass('badge-light-primary').addClass('badge-light-secondary');
            if ($('#modal_user_type span').length) {
                $('#modal_user_type span').text('Outlet');
            } else {
                $('#modal_user_type').text('Outlet');
            }
        }

        $('#modal_visit_date').text(r.periode || '-');
        $('#modal_visit_datetime').text((r.periode || '') + ' ' + (r.start_visit_time || ''));
        const checkinTime = r.start_visit_time ? (r.start_visit_time.includes(' ') ? r.start_visit_time.split(' ')[1] : r.start_visit_time) : '-';
        const checkoutTime = r.end_visit_time ? (r.end_visit_time.includes(' ') ? r.end_visit_time.split(' ')[1] : r.end_visit_time) : '-';
        const inOutlet = r.in_outlet_time ? r.in_outlet_time.split('.')[0] : '-';

        $('#modal_checkin_time').text(checkinTime);
        $('#modal_checkout_time').text(checkoutTime);
        $('#modal_in_outlet_time').text(inOutlet);

        $('#modal_pilar').text(r.pilar || '-');
        $('#modal_status').text(r.status || 'APPROVED');
        const lat = r.latitude;
        const lng = r.longitude;
        if (lat && lng && (lat !== 0 || lng !== 0)) {
            $('#modal_coordinates').text(`${lat}, ${lng}`);
            $('#btn_modal_open_gmaps').attr('href', `https://maps.google.com/?q=${lat},${lng}`).show();
        } else {
            $('#modal_coordinates').text('-');
            $('#btn_modal_open_gmaps').hide();
        }

        $('#modal_visit_resume').text(r.visit_resume ? r.visit_resume : 'Tidak ada ringkasan kunjungan tercatat.');
        $('#modal_customer_discussion').text(r.customer_discussion ? r.customer_discussion : 'Tidak ada catatan diskusi tercatat.');

        let prods = [];
        try {
            if (typeof r.product_detailing === 'string') {
                prods = JSON.parse(r.product_detailing);
            } else if (Array.isArray(r.product_detailing)) {
                prods = r.product_detailing;
            }
        } catch (e) {
            prods = [];
        }

        if (Array.isArray(prods) && prods.length > 0) {
            const prodHtml = prods.map(p => `
                <span class="badge badge-light-primary font-weight-bolder mr-2 mb-2 p-2" style="font-size: 0.85rem;">
                    <i class="fas fa-pills mr-1 text-primary"></i> ${p.name || p.code || 'Produk'} 
                    ${p.code ? `<small class="text-muted font-weight-normal">(${p.code})</small>` : ''}
                </span>
            `).join('');
            $('#modal_product_detailing').html(prodHtml);
        } else {
            $('#modal_product_detailing').html('<span class="text-muted font-italic small">- Tidak ada produk detailing terdata -</span>');
        }

        $('#modalVisitDetail').modal('show');
    }

    /**
     * AJAX Fetch Data Monitoring Detail Kunjungan
     */
    function loadVisitData() {
        const startDate = $('#filter_start_date').val();
        const endDate = $('#filter_end_date').val();
        const divisi = $('#filter_divisi').val();
        const level = $('#filter_level').val();
        const employee = $('#filter_employee').val();
        const outlet = $('#filter_outlet').val();
        const spesialist = $('#filter_spesialist').val();

        if (typeof KTApp !== 'undefined') {
            KTApp.block('#tblVisit', {
                overlayColor: '#000000',
                state: 'primary',
                message: 'Memuat data monitoring detail kunjungan...'
            });
        }

        $.ajax({
            url: (config.routes && config.routes.data) ? config.routes.data : '/visit-details/data',
            type: 'GET',
            data: {
                start_date: startDate,
                end_date: endDate,
                divisi: divisi,
                level: level,
                employee: employee,
                outlet: outlet,
                spesialist: spesialist
            },
            success: function(res) {
                if (typeof KTApp !== 'undefined') KTApp.unblock('#tblVisit');
                if (res.status !== 'success') return;

                updateSummaryCards(res.summary);
                updateMapMarkers(res.map_markers || []);
                tblVisit.clear().rows.add(res.table_data || []).draw();

                if (!res.table_data || res.table_data.length === 0) {
                    toastr.info('Tidak ada data kunjungan pada filter periode yang dipilih.');
                }
            },
            error: function() {
                if (typeof KTApp !== 'undefined') KTApp.unblock('#tblVisit');
                toastr.error('Gagal memuat data monitoring kunjungan.');
            }
        });
    }

    /**
     * Update 10 Summary & Operational KPI Cards
     */
    function updateSummaryCards(summary) {
        if (!summary) return;

        $('#card_total_sam').text((summary.total_sam || 0).toLocaleString('id-ID'));
        $('#card_total_am').text((summary.total_am || 0).toLocaleString('id-ID'));
        $('#card_total_mr_sr').text((summary.total_mr_sr || 0).toLocaleString('id-ID'));

        const target = Math.round(summary.target_kunjungan || 0);
        const leave = Math.round(summary.leave_conversion || 0);
        const total = Number(summary.total_kunjungan) || 0;
        const userVisits = Number(summary.kunjungan_user) || 0;
        const outletVisits = Number(summary.kunjungan_outlet) || 0;

        $('#card_target_kunjungan').text(target.toLocaleString('id-ID'));
        $('#card_leave_conversion').text(leave.toLocaleString('id-ID'));
        $('#card_total_kunjungan').text(total.toLocaleString('id-ID'));
        $('#card_kunjungan_user').text(userVisits.toLocaleString('id-ID'));
        $('#card_kunjungan_outlet').text(outletVisits.toLocaleString('id-ID'));

        const callRate = Number(summary.call_rate) || 0;
        const stdCallRate = Number(summary.standard_call_rate) || 14.0;
        const diff = Number(summary.diff_vs_standar) || 0;

        $('#card_call_rate').text(callRate.toLocaleString('id-ID', { minimumFractionDigits: 1, maximumFractionDigits: 1 }) + ' Kunjungan/hari');
        $('#card_call_rate_std').text('Standar ' + stdCallRate.toLocaleString('id-ID', { minimumFractionDigits: 1, maximumFractionDigits: 1 }) + ' Kunjungan/hari');

        const diffEl = $('#card_call_rate_diff');
        const diffSign = diff >= 0 ? '+' : '';
        const diffText = diffSign + diff.toLocaleString('id-ID', { minimumFractionDigits: 1, maximumFractionDigits: 1 }) + '% vs standar (14,0 Kunjungan/hari)';
        diffEl.text(diffText);
        if (diff >= 0) {
            diffEl.removeClass('text-danger').addClass('text-success');
        } else {
            diffEl.removeClass('text-success').addClass('text-danger');
        }

        const ach = Number(summary.achievement) || 0;
        $('#card_achievement').text(ach.toFixed(2) + '%');
    }

    function buildAqiMarker(item, tier) {
        const isLightBg = tier.color === '#eab308' || tier.color === '#84cc16';
        const contrastClass = isLightBg ? 'text-dark-contrast' : '';
        const count = item.total_kunjungan || 0;

        return L.divIcon({
            className: 'aqi-div-icon',
            iconSize: [30, 30],
            iconAnchor: [15, 15],
            popupAnchor: [0, -16],
            html: `<div class="aqi-marker-badge ${contrastClass}" style="background-color: ${tier.color};">${count}</div>`
        });
    }

    function filterMarkersForLod(items, zoom) {
        if (!items || items.length === 0) return [];

        let candidates = items;
        if (map) {
            try {
                const bounds = map.getBounds().pad(0.10);
                const south = bounds.getSouth();
                const north = bounds.getNorth();
                const west = bounds.getWest();
                const east = bounds.getEast();

                candidates = items.filter(item => {
                    const lat = parseFloat(item.latitude);
                    const lng = parseFloat(item.longitude);
                    return lat >= south && lat <= north && lng >= west && lng <= east;
                });
            } catch (e) {
                candidates = items;
            }
        }

        const cellSize = zoom >= 13 ? 24 : (zoom >= 10 ? 32 : (zoom >= 8 ? 40 : 50));
        const grid = {};

        candidates.forEach(item => {
            const lat = parseFloat(item.latitude);
            const lng = parseFloat(item.longitude);
            if (!lat || !lng || isNaN(lat) || isNaN(lng)) return;

            const pt = map.project([lat, lng], zoom);
            const cellKey = Math.floor(pt.x / cellSize) + '_' + Math.floor(pt.y / cellSize);

            if (!grid[cellKey] || (Number(item.total_kunjungan) > Number(grid[cellKey].total_kunjungan))) {
                grid[cellKey] = item;
            }
        });

        return Object.values(grid);
    }

    function renderLodMarkers() {
        markerGroup.clearLayers();
        if (!showMarkers || !currentMapMarkers || currentMapMarkers.length === 0) return;

        const currentZoom = map.getZoom();
        const visibleItems = filterMarkersForLod(currentMapMarkers, currentZoom);

        visibleItems.forEach(item => {
            const lat = parseFloat(item.latitude);
            const lng = parseFloat(item.longitude);
            if (!lat || !lng || isNaN(lat) || isNaN(lng)) return;

            const tier = getVisitTier(item.total_kunjungan);
            const marker = L.marker([lat, lng], {
                icon: buildAqiMarker(item, tier),
                pane: 'markerPane',
                riseOnHover: true
            });

            marker.bindPopup(function() {
                return buildPopupHtml(item, tier);
            }, {
                autoPan: false
            });

            markerGroup.addLayer(marker);
        });

        if (!map.hasLayer(markerGroup)) {
            markerGroup.addTo(map);
        }
    }

    function formatRupiah(val) {
        return 'Rp ' + Number(val || 0).toLocaleString('id-ID');
    }

    /**
     * Custom Popup HTML persis sama dengan page visit (Kunjungan vs Realisasi)
     */
    function buildPopupHtml(item, tier) {
        const usersList = (item.users || []).map(u =>
            `<div class="mb-1 text-truncate" title="${u}">
                <i class="fas fa-circle text-primary mr-1" style="font-size: 5px; vertical-align: middle;"></i>
                <span>${u}</span>
            </div>`
        ).join('') || '<span class="text-muted font-italic small">- Tidak ada dokter tercatat -</span>';

        const formattedSellingOut = formatRupiah(item.selling_out_total || 0);

        let breakdownHtml = '';
        if (item.selling_breakdown) {
            const bd = item.selling_breakdown;
            if (bd['ETHICOM'] > 0) {
                breakdownHtml += `<div class="d-flex justify-content-between"><span>ETHICOM:</span> <span class="font-weight-bold text-dark">${formatRupiah(bd['ETHICOM'])}</span></div>`;
            }
            if (bd['ETHIPROM'] > 0) {
                breakdownHtml += `<div class="d-flex justify-content-between"><span>ETHIPROM:</span> <span class="font-weight-bold text-dark">${formatRupiah(bd['ETHIPROM'])}</span></div>`;
            }
            if (bd['OGB'] > 0) {
                breakdownHtml += `<div class="d-flex justify-content-between"><span>OGB:</span> <span class="font-weight-bold text-dark">${formatRupiah(bd['OGB'])}</span></div>`;
            }
            if (bd['OTC'] > 0) {
                breakdownHtml += `<div class="d-flex justify-content-between"><span>OTC:</span> <span class="font-weight-bold text-dark">${formatRupiah(bd['OTC'])}</span></div>`;
            }
        }

        return `
            <div class="visit-popup p-2" style="min-width: 250px; max-width: 320px;">
                <div class="font-weight-bolder text-dark font-size-sm mb-2 pb-1 border-bottom d-flex align-items-center">
                    <i class="fas fa-hospital-alt text-primary mr-2"></i>
                    <span class="text-truncate" title="${item.outlet_name}">${item.outlet_name}</span>
                </div>
                <div class="d-flex justify-content-between align-items-center py-1">
                    <span class="text-muted font-size-xs font-weight-bold">TOTAL KUNJUNGAN:</span>
                    <span class="badge ${tier.badge} font-weight-bolder px-2 py-1">${item.total_kunjungan}</span>
                </div>
                <div class="py-1 text-left">
                    <span class="text-muted font-size-xs font-weight-bold d-block mb-1">USER (DOKTER):</span>
                    <div class="pl-2 small text-dark visit-popup-doctor-list">
                        ${usersList}
                    </div>
                </div>
                ${item.selling_out_total !== undefined ? `
                <div class="pt-2 border-top">
                    <div class="d-flex justify-content-between align-items-center mb-1">
                        <span class="text-muted font-size-xs font-weight-bold">SELLING OUT:</span>
                        <span class="font-weight-bolder text-success font-size-xs">${formattedSellingOut}</span>
                    </div>
                    ${breakdownHtml ? `<div class="pl-2 font-size-xs text-muted" style="background:#f8f9fa; padding:4px; border-radius:4px;">${breakdownHtml}</div>` : ''}
                </div>` : ''}
            </div>
        `;
    }

    function updateMapMarkers(markersData) {
        currentMapMarkers = markersData || [];
        renderLodMarkers();

        if (heatLayer && map.hasLayer(heatLayer)) {
            map.removeLayer(heatLayer);
            heatLayer = null;
        }

        const latLngs = [];
        const coordMap = {};

        currentMapMarkers.forEach((item) => {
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
                    gradient: heatmapGradient()
                }).addTo(map);

                if (heatLayer && heatLayer._canvas) {
                    heatLayer._canvas.style.pointerEvents = 'none';
                    const hPane = map.getPane('heatmapPane');
                    if (hPane && heatLayer._canvas.parentNode !== hPane) {
                        hPane.appendChild(heatLayer._canvas);
                    }
                }
            } catch (e) {
                console.warn('Leaflet heat warning:', e);
            }
        }

        if (latLngs.length > 0) {
            setTimeout(function() {
                map.invalidateSize();
                map.fitBounds(L.latLngBounds(latLngs), {
                    padding: [35, 35],
                    maxZoom: 9
                });
            }, 200);
        }
    }

    // ===== Event Bindings =====

    $('#btnFilterVisit').on('click', function() {
        loadVisitData();
    });

    window.addEventListener('filter:reset', function(e) {
        if (!e.detail || e.detail.id === 'btnResetVisit') {
            $('#filter_divisi, #filter_level, #filter_employee, #filter_outlet, #filter_spesialist').selectpicker('deselectAll');
            loadVisitData();
        }
    });

    $('#btnResetVisit').on('click', function() {
        $('#filter_divisi, #filter_level, #filter_employee, #filter_outlet, #filter_spesialist').selectpicker('deselectAll');
        loadVisitData();
    });

    function toggleHeatmap(force) {
        showHeatmap = typeof force === 'boolean' ? force : !showHeatmap;
        $('#btnToggleHeatmap').toggleClass('active', showHeatmap);
        $('#chkAqiHeatmapToggle').prop('checked', showHeatmap);
        if (heatLayer) {
            if (showHeatmap) {
                if (!map.hasLayer(heatLayer)) {
                    heatLayer.addTo(map);
                    if (heatLayer._canvas) {
                        heatLayer._canvas.style.pointerEvents = 'none';
                        const hPane = map.getPane('heatmapPane');
                        if (hPane && heatLayer._canvas.parentNode !== hPane) {
                            hPane.appendChild(heatLayer._canvas);
                        }
                    }
                }
            } else if (map.hasLayer(heatLayer)) {
                map.removeLayer(heatLayer);
            }
        }
    }

    $('#chkAqiHeatmapToggle').change(function() {
        toggleHeatmap($(this).is(':checked'));
    });

    $('#btnToggleHeatmap').click(function() {
        toggleHeatmap();
    });

    $('#btnToggleMarkers').click(function() {
        showMarkers = !showMarkers;
        $(this).toggleClass('active', showMarkers);
        renderLodMarkers();
    });
});
