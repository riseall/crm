$(document).ready(function () {
    'use strict';

    const config = window.VisitPageConfig || {
        initialNik: '',
        initialName: '',
        today: new Date().toISOString().slice(0, 10),
        routes: {
            data: '/visits/data',
            table: '/visits/table',
            detailDoctors: '/visits/detail-doctors',
            outletLookup: '/visits/outlet-lookup',
        },
    };

    const Shared = window.VisitMapShared || {};
    const esc = Shared.escapeHtml || function (v) { return String(v == null ? '' : v); };
    const formatRupiah = Shared.formatRupiah || function (v) { return 'Rp ' + Number(v || 0).toLocaleString('id-ID'); };

    const formatShortRupiah = (val) => {
        if (!val || val === 0) return 'Rp 0';
        const absVal = Math.abs(val);
        if (absVal >= 1000000000) {
            return 'Rp ' + (val / 1000000000).toLocaleString('id-ID', { minimumFractionDigits: 1, maximumFractionDigits: 1 }) + ' M';
        }
        if (absVal >= 1000000) {
            return 'Rp ' + (val / 1000000).toLocaleString('id-ID', { minimumFractionDigits: 1, maximumFractionDigits: 1 }) + ' Jt';
        }
        return formatRupiah(val);
    };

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

    function getSelectedDateRange() {
        return [
            $('#filter_start_date').val() || config.today,
            $('#filter_end_date').val() || config.today,
        ];
    }

    function getFilterParams() {
        return {
            start_date: $('#filter_start_date').val(),
            end_date: $('#filter_end_date').val(),
            divisi: $('#filter_divisi').val(),
            level: $('#filter_level').val(),
            employee: $('#filter_employee').val(),
            outlet: $('#filter_outlet').val(),
        };
    }

    function initDatatable() {
        tblVisit = $('#tblVisit').DataTable({
            processing: true,
            serverSide: true,
            responsive: true,
            order: [[3, 'desc']],
            pageLength: 10,
            lengthMenu: [[10, 25, 50, 100], [10, 25, 50, 100]],
            ajax: {
                url: (config.routes && config.routes.table) ? config.routes.table : '/visits/table',
                type: 'GET',
                global: false,
                data: function (d) {
                    return Object.assign(d, getFilterParams());
                },
            },
            columns: [
                {
                    data: null,
                    className: 'text-center font-weight-bolder',
                    searchable: false,
                    orderable: false,
                    render: (d, t, r, meta) => meta.row + meta.settings._iDisplayStart + 1,
                },
                {
                    data: 'employee',
                    render: (d, t, r) =>
                        `<div><strong class="font-weight-bolder text-dark">${esc(d || '-')}</strong></div>
                         <span class="badge badge-light-primary font-weight-bold">${esc(r.nik || '-')}</span>`,
                },
                {
                    data: 'outlet',
                    render: (d, t, r) =>
                        `<div><strong class="font-weight-bolder text-dark">${esc(d || '-')}</strong></div>
                         <span class="badge badge-light-secondary font-weight-normal text-muted">${esc(r.location_code || 'Outlet')}</span>`,
                },
                {
                    data: 'total_kunjungan',
                    className: 'text-center font-weight-bolder text-dark',
                    render: (d) => `<span class="badge badge-light-info font-weight-bolder font-size-sm px-3 py-2">${Number(d || 0)}</span>`,
                },
                {
                    data: 'realisasi_selling_out',
                    orderable: false,
                    className: 'text-right font-weight-bolder text-success font-size-sm',
                    render: (d, t, r) =>
                        `<span title="Realisasi Selling Out Outlet: ${esc(r.outlet || '-')}">${esc(formatRupiah(d || 0))}</span>`,
                },
                {
                    data: null,
                    className: 'text-center',
                    orderable: false,
                    searchable: false,
                    render: (d, t, r) => {
                        const countUsers = r.doctor_count !== undefined ? Number(r.doctor_count) : (r.users_visited || []).length;
                        return `<button type="button" class="btn btn-icon btn-xs btn-light-primary btn-expand-row" title="Lihat ${countUsers} dokter/user">
                            <i class="fas fa-plus icon-xs"></i>
                        </button>`;
                    },
                },
            ],
            footerCallback: function () {
                const json = this.api().ajax.json();
                if (!json || !json.totals) return;

                $('#foot_total_kunjungan').text(Number(json.totals.total_kunjungan || 0).toLocaleString('id-ID'));
                $('#foot_total_selling_out').text(formatRupiah(json.totals.total_selling_out || 0));
            },
        });

        $('#tblVisit tbody').on('click', '.btn-expand-row', function () {
            const btn = $(this);
            const tr = btn.closest('tr');
            const row = tblVisit.row(tr);

            if (row.child.isShown()) {
                row.child.hide();
                tr.removeClass('shown');
                btn.removeClass('expanded');
                return;
            }

            const rowData = row.data();
            if (rowData.users_visited && rowData.users_visited.length > 0) {
                row.child(formatChildRow(rowData)).show();
                tr.addClass('shown');
                btn.addClass('expanded');
            } else if (config.routes && config.routes.detailDoctors && rowData.location_code) {
                row.child(`<div class="table-child-row-wrapper m-2 p-3 text-center text-muted font-size-sm">
                    <i class="fas fa-spinner fa-spin mr-2 text-primary"></i> Memuat rincian dokter/user...
                </div>`).show();
                tr.addClass('shown');
                btn.addClass('expanded');

                const [startDate, endDate] = getSelectedDateRange();
                $.ajax({
                    url: config.routes.detailDoctors,
                    type: 'GET',
                    global: false,
                    data: {
                        location_code: rowData.location_code,
                        start_date: startDate,
                        end_date: endDate,
                        employee: rowData.nik || '',
                    },
                    success: function (res) {
                        rowData.users_visited = (res.status === 'success' && res.data) ? res.data : [];
                        if (row.child.isShown()) {
                            row.child(formatChildRow(rowData)).show();
                        }
                    },
                    error: function () {
                        if (row.child.isShown()) {
                            row.child(`<div class="table-child-row-wrapper m-2 p-3 text-danger small">
                                <i class="fas fa-exclamation-triangle mr-1"></i> Gagal memuat rincian dokter.
                            </div>`).show();
                        }
                    },
                });
            } else {
                row.child(formatChildRow(rowData)).show();
                tr.addClass('shown');
                btn.addClass('expanded');
            }
        });
    }

    function formatChildRow(d) {
        const users = d.users_visited || [];
        if (users.length === 0) {
            return `<div class="table-child-row-wrapper m-2">
                <span class="text-muted font-italic small">
                    <i class="fas fa-info-circle mr-1"></i> Tidak ada dokter / user spesifik yang tercatat pada kunjungan ini.
                </span>
            </div>`;
        }

        const rowsHtml = users.map((u, i) => `
            <tr>
                <td class="text-center font-weight-bold text-muted">${i + 1}</td>
                <td class="font-weight-bolder text-dark">
                    <i class="fas fa-user-md text-primary mr-2"></i>${esc(u.user_name)}
                </td>
                <td><span class="badge badge-light-info font-weight-bold">${esc(u.specialist || '-')}</span></td>
                <td class="text-center font-weight-bolder text-success">${Number(u.visit_count || 0)}x Kunjungan</td>
                <td class="text-center text-muted small">${esc(u.last_visit_date || '-')}</td>
            </tr>
        `).join('');

        return `<div class="table-child-row-wrapper m-2">
            <div class="d-flex align-items-center justify-content-between mb-2">
                <span class="font-weight-bolder text-dark font-size-sm">
                    <i class="fas fa-hospital-user text-primary mr-1"></i> Rincian Dokter / User Terkunjungi di <u>${esc(d.outlet)}</u>
                </span>
                <span class="badge badge-primary font-weight-bolder">${users.length} Dokter Terdata</span>
            </div>
            <div style="max-height: 320px; overflow-y: auto;" class="border rounded bg-white shadow-xs">
                <table class="table table-sm table-bordered table-hover mb-0">
                    <thead class="thead-light" style="position: sticky; top: 0; z-index: 2;">
                        <tr>
                            <th style="width: 40px;" class="text-center">No</th>
                            <th>Nama User / Dokter</th>
                            <th>Spesialisasi</th>
                            <th style="width: 140px;" class="text-center">Total Kunjungan</th>
                            <th style="width: 130px;" class="text-center">Tgl Terakhir</th>
                        </tr>
                    </thead>
                    <tbody>${rowsHtml}</tbody>
                </table>
            </div>
        </div>`;
    }

    function loadVisitData(reloadTable) {
        if (reloadTable && tblVisit) {
            tblVisit.ajax.reload();
        }

        $.ajax({
            url: (config.routes && config.routes.data) ? config.routes.data : '/visits/data',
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
                    toastr.info('Tidak ada data kunjungan pada periode yang dipilih.');
                }
            },
            error: function () {
                if (typeof toastr !== 'undefined') {
                    toastr.error('Gagal memuat data kunjungan & realisasi.');
                }
            },
        });
    }

    function updateSummaryCards(summary) {
        if (!summary) return;
        $('#card_user_terkunjungi').text((summary.jumlah_user_terkunjungi || 0).toLocaleString('id-ID'));
        $('#card_total_realisasi').text(formatShortRupiah(summary.total_realisasi || 0));
        $('#card_produktivitas_level').text(formatShortRupiah(summary.produktivitas_per_level || 0) + '/bln');
        $('#card_produktivitas_ff').text(formatShortRupiah(summary.total_produktivitas_ff || 0) + '/bln');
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
