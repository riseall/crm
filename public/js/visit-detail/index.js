$(document).ready(function () {
    'use strict';

    const config = window.VisitDetailConfig || {
        initialNik: '',
        initialName: '',
        today: new Date().toISOString().slice(0, 10),
        routes: {
            data: '/visit-details/data',
            table: '/visit-details/table',
            outletLookup: '/visits/outlet-lookup',
        },
    };

    const Shared = window.VisitMapShared || {};
    const esc = Shared.escapeHtml || function (v) { return String(v == null ? '' : v); };

    let tblVisit = null;
    const mapCtrl = Shared.createMapController ? Shared.createMapController() : null;

    if (Shared.initOutletFilter) {
        Shared.initOutletFilter(config.routes && config.routes.outletLookup);
    }
    if (mapCtrl) {
        mapCtrl.init();
    }
    initDatatable();
    loadVisitData(false);

    function getFilterParams() {
        return {
            start_date: $('#filter_start_date').val(),
            end_date: $('#filter_end_date').val(),
            divisi: $('#filter_divisi').val(),
            level: $('#filter_level').val(),
            employee: $('#filter_employee').val(),
            outlet: $('#filter_outlet').val(),
            spesialist: $('#filter_spesialist').val(),
        };
    }

    function initDatatable() {
        tblVisit = $('#tblVisit').DataTable({
            processing: true,
            serverSide: true,
            responsive: true,
            order: [[1, 'desc']],
            pageLength: 10,
            lengthMenu: [[10, 25, 50, 100], [10, 25, 50, 100]],
            ajax: {
                url: (config.routes && config.routes.table) ? config.routes.table : '/visit-details/table',
                type: 'GET',
                global: false,
                data: function (d) {
                    return Object.assign(d, getFilterParams());
                },
            },
            columns: [
                {
                    data: null,
                    className: 'text-center font-weight-bolder text-muted',
                    searchable: false,
                    orderable: false,
                    render: (d, t, r, meta) => meta.row + meta.settings._iDisplayStart + 1,
                },
                {
                    data: 'periode',
                    className: 'font-weight-bolder text-dark',
                    render: (d) => `<span class="badge badge-light-primary font-weight-bold px-2 py-1">${esc(d || '-')}</span>`,
                },
                {
                    data: 'employee',
                    render: (d, t, r) =>
                        `<div><strong class="font-weight-bolder text-dark">${esc(d || '-')}</strong></div>
                         <span class="badge badge-light-secondary font-weight-bold font-size-xs text-muted">${esc(r.nik || '-')}</span>`,
                },
                {
                    data: 'outlet',
                    render: (d, t, r) =>
                        `<div><strong class="font-weight-bolder text-dark">${esc(d || '-')}</strong></div>
                         <span class="badge badge-light-info font-weight-normal font-size-xs text-truncate" style="max-width: 200px;" title="${esc(r.location_code || '')}">${esc(r.location_code || 'Outlet')}</span>`,
                },
                {
                    data: 'user',
                    render: (d, t, r) => {
                        const isDoc = Boolean(r.is_doctor);
                        const badgeClass = isDoc ? 'badge-light-warning' : 'badge-light-success';
                        const specText = r.specialist && r.specialist !== '-' ? r.specialist : (isDoc ? 'User Dokter' : 'Outlet');
                        return `<div><strong class="font-weight-bolder ${isDoc ? 'text-primary' : 'text-dark'}">${esc(d || '-')}</strong></div>
                                <span class="badge ${badgeClass} font-weight-bold font-size-xs">${esc(specText)}</span>`;
                    },
                },
                {
                    data: null,
                    className: 'text-center',
                    orderable: false,
                    searchable: false,
                    render: () => `<button type="button" class="btn btn-icon btn-xs btn-primary btn-open-visit-modal" title="Lihat detail lengkap kunjungan">
                        <i class="fas fa-plus icon-xs"></i>
                    </button>`,
                },
            ],
        });

        $('#tblVisit tbody').on('click', '.btn-open-visit-modal', function () {
            const rowData = tblVisit.row($(this).closest('tr')).data();
            if (rowData) openVisitDetailModal(rowData);
        });
    }

    function openVisitDetailModal(r) {
        if (!r) return;

        $('#modal_sales_name').text(r.employee || '-');
        $('#modal_nik').text(r.nik || '-');
        $('#modal_branch').text(r.branch_name || '-');
        $('#modal_outlet_name').text(r.outlet || '-');

        if ($('#modal_customer_id span').length) {
            $('#modal_customer_id span').text(r.location_code || '-');
        } else {
            $('#modal_customer_id').text(r.location_code || '-');
        }

        $('#modal_user_name').text(r.user || '-');
        $('#modal_visit_date').text(r.periode || '-');
        $('#modal_visit_datetime').text((r.periode || '') + ' ' + (r.start_visit_time || ''));

        const checkinTime = r.start_visit_time ? (r.start_visit_time.includes(' ') ? r.start_visit_time.split(' ')[1] : r.start_visit_time) : '-';
        const checkoutTime = r.end_visit_time ? (r.end_visit_time.includes(' ') ? r.end_visit_time.split(' ')[1] : r.end_visit_time) : '-';
        const inOutlet = r.in_outlet_time ? r.in_outlet_time.split('.')[0] : '-';

        $('#modal_checkin_time').text(checkinTime);
        $('#modal_checkout_time').text(checkoutTime);
        $('#modal_in_outlet_time').text(inOutlet);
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
            const prodHtml = prods.map((p) => `
                <span class="badge badge-light-primary font-weight-bolder mr-2 mb-2 p-2" style="font-size: 0.85rem;">
                    <i class="fas fa-pills mr-1 text-primary"></i> ${esc(p.name || p.code || 'Produk')}
                </span>
            `).join('');
            $('#modal_product_detailing').html(prodHtml);
        } else {
            $('#modal_product_detailing').html('<span class="text-muted font-italic small">- Tidak ada produk detailing terdata -</span>');
        }

        $('#modalVisitDetail').modal('show');
    }

    function loadVisitData(reloadTable) {
        if (reloadTable && tblVisit) {
            tblVisit.ajax.reload();
        }

        $.ajax({
            url: (config.routes && config.routes.data) ? config.routes.data : '/visit-details/data',
            type: 'GET',
            global: false,
            data: getFilterParams(),
            success: function (res) {
                if (res.status !== 'success') return;
                updateSummaryCards(res.summary);
                if (mapCtrl) {
                    mapCtrl.update(res.map_markers || []);
                }
                if (res.summary && Number(res.summary.total_kunjungan || 0) === 0 && typeof toastr !== 'undefined') {
                    toastr.info('Tidak ada data kunjungan pada filter periode yang dipilih.');
                }
            },
            error: function () {
                if (typeof toastr !== 'undefined') {
                    toastr.error('Gagal memuat data monitoring kunjungan.');
                }
            },
        });
    }

    function updateSummaryCards(summary) {
        if (!summary) return;

        $('#card_total_sam').text((summary.total_sam || 0).toLocaleString('id-ID'));
        $('#card_total_am').text((summary.total_am || 0).toLocaleString('id-ID'));
        $('#card_total_mr_sr').text((summary.total_mr_sr || 0).toLocaleString('id-ID'));

        $('#card_target_kunjungan').text(Math.round(summary.target_kunjungan || 0).toLocaleString('id-ID'));
        $('#card_leave_conversion').text(Math.round(summary.leave_conversion || 0).toLocaleString('id-ID'));
        $('#card_total_kunjungan').text((Number(summary.total_kunjungan) || 0).toLocaleString('id-ID'));
        $('#card_kunjungan_user').text((Number(summary.kunjungan_user) || 0).toLocaleString('id-ID'));
        $('#card_kunjungan_outlet').text((Number(summary.kunjungan_outlet) || 0).toLocaleString('id-ID'));

        const callRate = Number(summary.call_rate) || 0;
        const stdCallRate = Number(summary.standard_call_rate) || 14.0;
        const diff = Number(summary.diff_vs_standar) || 0;

        $('#card_call_rate').text(callRate.toLocaleString('id-ID', { minimumFractionDigits: 1, maximumFractionDigits: 1 }) + ' Kunjungan/hari');

        const diffEl = $('#card_call_rate_diff');
        const diffSign = diff >= 0 ? '+' : '';
        const fmtDiff = diff.toLocaleString('id-ID', { minimumFractionDigits: 1, maximumFractionDigits: 1 });
        const fmtStd = stdCallRate.toLocaleString('id-ID', { minimumFractionDigits: 1, maximumFractionDigits: 1 });
        diffEl.text(`${diffSign}${fmtDiff}% vs standar (${fmtStd} Kunjungan/hari)`);
        diffEl.toggleClass('text-success', diff >= 0).toggleClass('text-danger', diff < 0);

        $('#card_achievement').text((Number(summary.achievement) || 0).toFixed(2) + '%');
    }

    $('#btnFilterVisit').on('click', function () {
        loadVisitData(true);
    });

    window.addEventListener('filter:reset', function (e) {
        if (!e.detail || e.detail.id === 'btnResetVisit') {
            loadVisitData(true);
        }
    });
});
