/**
 * Monitoring Outlet Transaksi (YTD)
 * Dashboard interaktif untuk monitoring OTR, Realisasi, Time Series, Distributor, Segment, dan Class Outlet.
 * Menggunakan komponen & style native CRM Metronic dengan alur eksekusi asynchronous bertahap (high performance).
 */
$(document).ready(function () {
    'use strict';

    var cfg = window.MonitoringOutletConfig || {};
    var routes = cfg.routes || {};

    var trendChart = null;
    var distChart = null;
    var segmentChart = null;
    var classTable = null;
    var currentClassFilter = 'Existing';

    // Pastikan seluruh bootstrap selectpicker diinisialisasi
    if ($.fn.selectpicker) {
        $('.selectpicker').selectpicker();
    }

    // Helper format angka & mata uang
    function formatRupiah(val) {
        var num = parseFloat(val || 0);
        return 'Rp ' + num.toLocaleString('id-ID', {
            minimumFractionDigits: 0,
            maximumFractionDigits: 0,
        });
    }

    function formatShortRupiah(val) {
        var num = parseFloat(val || 0);
        if (Math.abs(num) >= 1e12) {
            return 'Rp ' + (num / 1e12).toFixed(2) + ' T';
        }
        if (Math.abs(num) >= 1e9) {
            return 'Rp ' + (num / 1e9).toFixed(2) + ' M';
        }
        if (Math.abs(num) >= 1e6) {
            return 'Rp ' + (num / 1e6).toFixed(1) + ' Jt';
        }
        return 'Rp ' + num.toLocaleString('id-ID');
    }

    function formatGrowth(val) {
        var num = parseFloat(val || 0);
        var sign = num > 0 ? '+' : '';
        var color = num >= 0 ? '#1BC5BD' : '#F64E60';
        return '<span style="color: ' + color + '; font-weight: 800;">' + sign + num.toFixed(2) + '%</span>';
    }

    // Ambil parameter filter saat ini (hanya yang aktif)
    function getFilterParams() {
        var getVal = function (id) {
            var v = $(id).val();
            if (!v || v === 'ALL' || v === 'All' || (Array.isArray(v) && v.length === 0)) {
                return null;
            }
            return v;
        };

        var params = {};
        var dist = getVal('#filter_distributor');
        if (dist) params.distributor = dist;

        var divisi = getVal('#filter_divisi');
        if (divisi) params.divisi = divisi;

        var segment = getVal('#filter_segment');
        if (segment) params.segment = segment;

        var region = getVal('#filter_region');
        if (region) params.region = region;

        var kota = getVal('#filter_kota');
        if (kota) params.kota = kota;

        var product = getVal('#filter_product');
        if (product) params.product = product;

        return params;
    }

    // Inisialisasi ApexCharts
    function initCharts() {
        if (typeof ApexCharts === 'undefined') {
            return;
        }

        // 1. Time Series Chart (Modern Area Gradient)
        var trendEl = document.querySelector('#chartOutletTransaksi');
        if (trendEl) {
            trendEl.innerHTML = '';
            trendChart = new ApexCharts(trendEl, {
                series: [{
                    name: 'Outlet Transaksi',
                    data: []
                }],
                chart: {
                    type: 'area',
                    height: 280,
                    toolbar: { show: false },
                    zoom: { enabled: false },
                    animations: { enabled: true, easing: 'easeinout', speed: 500 }
                },
                colors: ['#218DAE'],
                fill: {
                    type: 'gradient',
                    gradient: {
                        type: 'vertical',
                        shadeIntensity: 1,
                        inverseColors: false,
                        opacityFrom: 0.35,
                        opacityTo: 0.03,
                        stops: [0, 90, 100]
                    }
                },
                stroke: {
                    curve: 'smooth',
                    width: 3,
                    colors: ['#218DAE']
                },
                markers: {
                    size: 4,
                    colors: ['#fff'],
                    strokeColors: '#218DAE',
                    strokeWidth: 2,
                    hover: { size: 6 }
                },
                grid: {
                    borderColor: '#f0f2f5',
                    strokeDashArray: 4
                },
                xaxis: {
                    categories: [],
                    title: {
                        text: 'BULAN',
                        style: { fontWeight: 700, color: '#7E8299' }
                    },
                    labels: {
                        style: { colors: '#7E8299', fontSize: '11px', fontWeight: 600 }
                    }
                },
                yaxis: {
                    title: {
                        text: 'Jumlah Outlet',
                        style: { fontWeight: 700, color: '#7E8299' }
                    },
                    labels: {
                        style: { colors: '#7E8299', fontSize: '11px' },
                        formatter: function (val) {
                            return parseInt(val || 0, 10).toLocaleString('id-ID');
                        }
                    }
                },
                tooltip: {
                    theme: 'light',
                    y: {
                        formatter: function (val) {
                            return parseInt(val || 0, 10).toLocaleString('id-ID') + ' Outlet';
                        }
                    }
                }
            });
            trendChart.render();
        }

        // 2. Donut Chart by Distributor (Harmonious Modern Palette)
        var distEl = document.querySelector('#chartByDistributor');
        if (distEl) {
            distEl.innerHTML = '';
            distChart = new ApexCharts(distEl, {
                series: [],
                labels: [],
                chart: {
                    type: 'donut',
                    height: 280
                },
                colors: ['#218DAE', '#1E3A8A', '#10B981', '#F59E0B', '#8B5CF6'],
                stroke: {
                    show: true,
                    width: 2,
                    colors: ['#ffffff']
                },
                plotOptions: {
                    pie: {
                        donut: {
                            size: '68%',
                            labels: {
                                show: true,
                                total: {
                                    show: true,
                                    label: 'Total OTR',
                                    color: '#7E8299',
                                    fontSize: '12px',
                                    fontWeight: 600,
                                    formatter: function (w) {
                                        return w.globals.seriesTotals.reduce(function (a, b) {
                                            return a + b;
                                        }, 0).toLocaleString('id-ID');
                                    }
                                },
                                value: {
                                    color: '#181C32',
                                    fontSize: '18px',
                                    fontWeight: 800,
                                    formatter: function (val) {
                                        return parseInt(val || 0, 10).toLocaleString('id-ID');
                                    }
                                }
                            }
                        }
                    }
                },
                legend: {
                    position: 'right',
                    offsetY: 40,
                    fontSize: '12px',
                    markers: {
                        width: 10,
                        height: 10,
                        radius: 3
                    },
                    itemMargin: {
                        vertical: 4
                    },
                    formatter: function (seriesName, opts) {
                        var val = opts.w.globals.series[opts.seriesIndex] || 0;
                        var total = opts.w.globals.seriesTotals.reduce(function (a, b) { return a + b; }, 0);
                        var pct = total > 0 ? ((val / total) * 100).toFixed(2) + '%' : '0%';
                        return seriesName + ': ' + val.toLocaleString('id-ID') + ' (' + pct + ')';
                    }
                },
                dataLabels: {
                    enabled: false
                },
                tooltip: {
                    theme: 'light'
                },
                responsive: [{
                    breakpoint: 480,
                    options: {
                        legend: { position: 'bottom' }
                    }
                }]
            });
            distChart.render();
        }

        // 3. Horizontal Bar Chart by Segment (Distributed Modern Palette)
        var segmentEl = document.querySelector('#chartBySegment');
        if (segmentEl) {
            segmentEl.innerHTML = '';
            segmentChart = new ApexCharts(segmentEl, {
                series: [{
                    name: 'Outlet Transaksi',
                    data: []
                }],
                chart: {
                    type: 'bar',
                    height: 280,
                    toolbar: { show: false },
                    animations: { enabled: true, easing: 'easeinout', speed: 500 }
                },
                plotOptions: {
                    bar: {
                        horizontal: true,
                        barHeight: '62%',
                        borderRadius: 4,
                        distributed: true,
                        dataLabels: {
                            position: 'top'
                        }
                    }
                },
                colors: [
                    '#218DAE', '#3699FF', '#10B981', '#6366F1', '#F59E0B',
                    '#EC4899', '#14B8A6', '#8B5CF6', '#F97316', '#64748B'
                ],
                dataLabels: {
                    enabled: true,
                    textAnchor: 'start',
                    offsetX: 6,
                    style: {
                        colors: ['#3F4254'],
                        fontSize: '11px',
                        fontWeight: 700
                    },
                    formatter: function (val) {
                        return parseInt(val || 0, 10).toLocaleString('id-ID');
                    }
                },
                legend: {
                    show: false
                },
                xaxis: {
                    categories: [],
                    title: {
                        text: 'Jumlah Outlet',
                        style: { fontWeight: 700, color: '#7E8299' }
                    },
                    labels: {
                        style: { colors: '#7E8299', fontSize: '11px' },
                        formatter: function (val) {
                            return parseInt(val || 0, 10).toLocaleString('id-ID');
                        }
                    }
                },
                yaxis: {
                    labels: {
                        style: { colors: '#3F4254', fontSize: '11px', fontWeight: 700 }
                    }
                },
                grid: {
                    borderColor: '#f0f2f5',
                    strokeDashArray: 4
                },
                tooltip: {
                    theme: 'light',
                    y: {
                        formatter: function (val) {
                            return parseInt(val || 0, 10).toLocaleString('id-ID') + ' Outlet';
                        }
                    }
                }
            });
            segmentChart.render();
        }
    }

    // Memuat data ringkasan KPI, Charts, & Tabel OTR
    function loadSummary(callback) {
        var params = getFilterParams();

        $('#kpiOtrVal').html('<div class="spinner spinner-primary spinner-sm"></div>');
        $('#kpiRealVal').html('<div class="spinner spinner-primary spinner-sm"></div>');
        $('#tblOtrSegment tbody').html('<tr><td colspan="7" class="text-center py-4"><div class="spinner spinner-primary spinner-sm mr-2"></div> Memuat data...</td></tr>');
        $('#tfootOtrSegment').empty();

        $.ajax({
            url: routes.summary,
            type: 'GET',
            data: params,
            cache: true,
            dataType: 'json',
            success: function (res) {
                if (!res) return;

                // 1. KPI Cards (x-stat-card)
                var c = res.cards || {};
                var otr26 = parseInt(c.otr_2026 || 0, 10);
                var growthOtr = parseFloat(c.growth_otr || 0);
                var real26 = parseFloat(c.real_2026 || 0);
                var growthReal = parseFloat(c.growth_real || 0);

                $('#kpiOtrVal').text(otr26.toLocaleString('id-ID'));
                var signOtr = growthOtr >= 0 ? '+' : '';
                var colorOtr = growthOtr >= 0 ? '#1BC5BD' : '#F64E60';
                $('#kpiOtrGrowth').html('<span style="color: ' + colorOtr + '; font-weight: 700;">' + signOtr + growthOtr.toFixed(1) + '% dari 2025</span>');

                $('#kpiRealVal').text(formatShortRupiah(real26));
                var signReal = growthReal >= 0 ? '+' : '';
                var colorReal = growthReal >= 0 ? '#1BC5BD' : '#F64E60';
                $('#kpiRealGrowth').html('<span style="color: ' + colorReal + '; font-weight: 700;">' + signReal + growthReal.toFixed(1) + '% dari 2025</span>');

                // 2. Time Series Chart
                if (trendChart && res.trend) {
                    trendChart.updateOptions({
                        xaxis: { categories: res.trend.labels || [] },
                        series: [{
                            name: 'Outlet Transaksi',
                            data: res.trend.series || []
                        }]
                    });
                }

                // 3. Donut Chart
                if (distChart && res.distributor) {
                    distChart.updateOptions({
                        labels: res.distributor.labels || [],
                        series: res.distributor.series || []
                    });
                }

                // 4. Bar Chart Segment
                if (segmentChart && res.segment_chart) {
                    segmentChart.updateOptions({
                        xaxis: { categories: res.segment_chart.labels || [] },
                        series: [{
                            name: 'Outlet Transaksi',
                            data: res.segment_chart.series || []
                        }]
                    });
                }

                // 5. Tabel OTR by Segment
                var tbl = res.segment_table || {};
                var rows = tbl.rows || [];
                var total = tbl.total || null;
                var htmlRows = '';

                if (rows.length === 0) {
                    htmlRows = '<tr><td colspan="7" class="text-center py-4 text-muted font-weight-bold">Tidak ada data transaksi</td></tr>';
                } else {
                    rows.forEach(function (r) {
                        htmlRows += '<tr>' +
                            '<td class="font-weight-bold text-dark">' + (r.segment || '-') + '</td>' +
                            '<td class="text-center">' + parseInt(r.otr_2025 || 0, 10).toLocaleString('id-ID') + '</td>' +
                            '<td class="text-center font-weight-bold">' + parseInt(r.otr_2026 || 0, 10).toLocaleString('id-ID') + '</td>' +
                            '<td class="text-center">' + formatGrowth(r.growth_otr) + '</td>' +
                            '<td class="text-right">' + formatRupiah(r.real_2025) + '</td>' +
                            '<td class="text-right font-weight-bold text-primary">' + formatRupiah(r.real_2026) + '</td>' +
                            '<td class="text-center">' + formatGrowth(r.growth_real) + '</td>' +
                            '</tr>';
                    });
                }
                $('#tblOtrSegment tbody').html(htmlRows);

                if (total) {
                    var totalHtml = '<td class="font-weight-bolder text-dark">Total</td>' +
                        '<td class="text-center font-weight-bolder">' + parseInt(total.otr_2025 || 0, 10).toLocaleString('id-ID') + '</td>' +
                        '<td class="text-center font-weight-bolder">' + parseInt(total.otr_2026 || 0, 10).toLocaleString('id-ID') + '</td>' +
                        '<td class="text-center font-weight-bolder">' + formatGrowth(total.growth_otr) + '</td>' +
                        '<td class="text-right font-weight-bolder">' + formatRupiah(total.real_2025) + '</td>' +
                        '<td class="text-right font-weight-bolder text-primary">' + formatRupiah(total.real_2026) + '</td>' +
                        '<td class="text-center font-weight-bolder">' + formatGrowth(total.growth_real) + '</td>';
                    $('#tfootOtrSegment').html(totalHtml);
                }

                if (typeof callback === 'function') {
                    callback();
                }
            },
            error: function () {
                $('#kpiOtrVal').text('0');
                $('#kpiOtrGrowth').html('<span class="text-danger font-weight-bold">Gagal memuat</span>');
                $('#kpiRealVal').text('Rp 0');
                $('#kpiRealGrowth').html('<span class="text-danger font-weight-bold">Gagal memuat</span>');
                $('#tblOtrSegment tbody').html('<tr><td colspan="7" class="text-center py-4 text-danger font-weight-bold">Gagal memuat data</td></tr>');

                if (typeof callback === 'function') {
                    callback();
                }
            }
        });
    }

    // Inisialisasi DataTables Class Outlet secara bertahap
    function initClassTable() {
        if (classTable) {
            classTable.ajax.reload(null, false);
            return;
        }

        if ($('#tblClassOutlet').length) {
            classTable = $('#tblClassOutlet').DataTable({
                processing: true,
                serverSide: true,
                responsive: true,
                lengthChange: false,
                pageLength: 10,
                pageLength: 20,
                searchDelay: 600,
                dom: "<'row mb-2'<'col-12 d-flex justify-content-end'f>>" +
                     "<'row'<'col-12'tr>>" +
                     "<'d-flex flex-wrap align-items-center justify-content-between pt-3 pb-1'<'text-muted font-size-xs'i><'pagination-sm'p>>",
                language: {
                    search: "",
                    searchPlaceholder: "Cari Outlet...",
                    processing: '<div class="spinner spinner-primary spinner-sm mr-2"></div> Memuat outlet...',
                    emptyTable: "Tidak ada outlet pada kategori ini",
                    info: "Menampilkan _START_ - _END_ dari _TOTAL_ outlet",
                    infoEmpty: "Menampilkan 0 outlet",
                    paginate: {
                        previous: "<i class='fa fa-chevron-left font-size-xs'></i>",
                        next: "<i class='fa fa-chevron-right font-size-xs'></i>"
                    }
                },
                ajax: {
                    url: routes.classData,
                    cache: true,
                    data: function (d) {
                        var f = getFilterParams();
                        return $.extend({}, d, f, {
                            class_filter: currentClassFilter
                        });
                    }
                },
                columns: [
                    {
                        data: 'outlet_name',
                        name: 'outlet_name',
                        orderable: false,
                        render: function (data) {
                            return '<span class="font-weight-bold text-dark">' + (data || '-') + '</span>';
                        }
                    },
                    // {
                    //     data: 'class_outlet',
                    //     name: 'class_outlet',
                    //     orderable: false,
                    //     className: 'text-center',
                    //     render: function (data) {
                    //         if (data === 'NO') {
                    //             return '<span class="badge badge-primary font-weight-bold px-3 py-1">NO</span>';
                    //         }
                    //         if (data === 'LO') {
                    //             return '<span class="badge badge-danger font-weight-bold px-3 py-1">LO</span>';
                    //         }
                    //         return '<span class="badge badge-success font-weight-bold px-3 py-1">Existing</span>';
                    //     }
                    // }
                ]
            });
        }
    }

    // Switcher tombol kategori Class Outlet: Existing | NO | LO
    $('.class-tab-btn').on('click', function () {
        var cls = $(this).data('class');
        if (cls === currentClassFilter) return;

        $('.class-tab-btn').removeClass('active');
        $(this).addClass('active');

        currentClassFilter = cls;
        if (classTable) {
            classTable.ajax.reload(null, true);
        }
    });

    // Handler tombol Terapkan Filter
    $('#btnApplyMonitoringFilter').on('click', function (e) {
        e.preventDefault();
        loadSummary(function () {
            if (classTable) {
                classTable.ajax.reload(null, true);
            } else {
                initClassTable();
            }
        });
    });

    // Handler native event filter:reset dari <x-filter-bar>
    window.addEventListener('filter:reset', function (event) {
        if (event.detail && event.detail.id && event.detail.id !== 'btnResetMonitoringFilter') {
            return;
        }

        currentClassFilter = 'Existing';
        $('.class-tab-btn').removeClass('active');
        $('.class-tab-btn[data-class="Existing"]').addClass('active');

        loadSummary(function () {
            if (classTable) {
                classTable.ajax.reload(null, true);
            } else {
                initClassTable();
            }
        });
    });

    // Fallback jika tombol reset diklik langsung
    $('#btnResetMonitoringFilter').on('click', function () {
        setTimeout(function () {
            currentClassFilter = 'Existing';
            $('.class-tab-btn').removeClass('active');
            $('.class-tab-btn[data-class="Existing"]').addClass('active');

            loadSummary(function () {
                if (classTable) {
                    classTable.ajax.reload(null, true);
                } else {
                    initClassTable();
                }
            });
        }, 50);
    });

    // Inisialisasi awal bertahap: render visualisasi chart dulu, muat summary, lalu load table
    initCharts();
    loadSummary(function () {
        initClassTable();
    });
});
