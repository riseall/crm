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

    function escapeHtml(val) {
        return String(val == null ? '' : val).replace(/[&<>"']/g, function (ch) {
            return {
                '&': '&amp;',
                '<': '&lt;',
                '>': '&gt;',
                '"': '&quot;',
                "'": '&#39;'
            }[ch];
        });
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

    var summarySeq = 0;
    var activeSummaryXhrs = [];

    function renderGrowthSubtitle(elId, growthVal) {
        var num = parseFloat(growthVal || 0);
        var sign = num >= 0 ? '+' : '';
        var color = num >= 0 ? '#1BC5BD' : '#F64E60';
        $(elId).html('<span style="color: ' + color + '; font-weight: 700;">' + sign + num.toFixed(1) + '% dari 2025</span>');
    }

    function renderOtrTableAndGrowth(curr, prev) {
        var o26Total = parseInt((curr.cards_curr && curr.cards_curr.otr_2026) || 0, 10);
        var o25Total = parseInt(prev.otr_2025 || 0, 10);
        var r26Total = parseFloat((curr.cards_curr && curr.cards_curr.real_2026) || 0);
        var r25Total = parseFloat(prev.real_2025 || 0);

        var growthOtr = o25Total > 0 ? ((o26Total - o25Total) / o25Total) * 100 : 0;
        var growthReal = r25Total > 0 ? ((r26Total - r25Total) / r25Total) * 100 : 0;

        renderGrowthSubtitle('#kpiOtrGrowth', growthOtr);
        renderGrowthSubtitle('#kpiRealGrowth', growthReal);

        var currMap = (curr.by_segment && !Array.isArray(curr.by_segment)) ? curr.by_segment : {};
        var prevMap = (prev.by_segment && !Array.isArray(prev.by_segment)) ? prev.by_segment : {};
        var segSet = {};
        Object.keys(currMap).forEach(function (k) { segSet[k] = true; });
        Object.keys(prevMap).forEach(function (k) { segSet[k] = true; });

        var rows = [];
        var sumOtr25 = 0;
        var sumOtr26 = 0;

        Object.keys(segSet).forEach(function (seg) {
            var cItem = currMap[seg] || {};
            var pItem = prevMap[seg] || {};
            var o25 = parseInt(pItem.otr || 0, 10);
            var o26 = parseInt(cItem.otr || 0, 10);
            var r25 = parseFloat(pItem.real || 0);
            var r26 = parseFloat(cItem.real || 0);

            rows.push({
                segment: seg,
                otr_2025: o25,
                otr_2026: o26,
                growth_otr: o25 > 0 ? ((o26 - o25) / o25) * 100 : 0,
                real_2025: r25,
                real_2026: r26,
                growth_real: r25 > 0 ? ((r26 - r25) / r25) * 100 : 0
            });
            sumOtr25 += o25;
            sumOtr26 += o26;
        });

        rows.sort(function (a, b) { return b.real_2026 - a.real_2026; });

        var htmlRows = '';
        if (rows.length === 0) {
            htmlRows = '<tr><td colspan="7" class="text-center py-4 text-muted font-weight-bold">Tidak ada data transaksi</td></tr>';
        } else {
            rows.forEach(function (r) {
                htmlRows += '<tr>' +
                    '<td class="font-weight-bold text-dark">' + escapeHtml(r.segment || '-') + '</td>' +
                    '<td class="text-center">' + r.otr_2025.toLocaleString('id-ID') + '</td>' +
                    '<td class="text-center font-weight-bold">' + r.otr_2026.toLocaleString('id-ID') + '</td>' +
                    '<td class="text-center">' + formatGrowth(r.growth_otr) + '</td>' +
                    '<td class="text-right">' + formatRupiah(r.real_2025) + '</td>' +
                    '<td class="text-right font-weight-bold text-primary">' + formatRupiah(r.real_2026) + '</td>' +
                    '<td class="text-center">' + formatGrowth(r.growth_real) + '</td>' +
                    '</tr>';
            });
        }
        $('#tblOtrSegment tbody').html(htmlRows);

        var totalGrowthOtr = sumOtr25 > 0 ? ((sumOtr26 - sumOtr25) / sumOtr25) * 100 : 0;
        var totalHtml = '<td class="font-weight-bolder text-dark">Total</td>' +
            '<td class="text-center font-weight-bolder">' + sumOtr25.toLocaleString('id-ID') + '</td>' +
            '<td class="text-center font-weight-bolder">' + sumOtr26.toLocaleString('id-ID') + '</td>' +
            '<td class="text-center font-weight-bolder">' + formatGrowth(totalGrowthOtr) + '</td>' +
            '<td class="text-right font-weight-bolder">' + formatRupiah(r25Total) + '</td>' +
            '<td class="text-right font-weight-bolder text-primary">' + formatRupiah(r26Total) + '</td>' +
            '<td class="text-center font-weight-bolder">' + formatGrowth(growthReal) + '</td>';
        $('#tfootOtrSegment').html(totalHtml);
    }

    // Muat tiap widget secara paralel agar chart & KPI 2026 tampil langsung tanpa menunggu kalkulasi 2025 Tabel OTR
    function loadSummary() {
        summarySeq += 1;
        var seq = summarySeq;
        activeSummaryXhrs.forEach(function (xhr) {
            if (xhr && xhr.readyState !== 4) xhr.abort();
        });
        activeSummaryXhrs = [];

        var baseParams = getFilterParams();
        var currData = null;
        var prevData = null;

        $('#kpiOtrVal').html('<div class="spinner spinner-primary spinner-sm"></div>');
        $('#kpiRealVal').html('<div class="spinner spinner-primary spinner-sm"></div>');
        $('#kpiOtrGrowth').html('<span class="text-muted font-size-xs">Memuat...</span>');
        $('#kpiRealGrowth').html('<span class="text-muted font-size-xs">Memuat...</span>');
        $('#tblOtrSegment tbody').html('<tr><td colspan="7" class="text-center py-4"><div class="spinner spinner-primary spinner-sm mr-2"></div> Memuat data...</td></tr>');
        $('#tfootOtrSegment').empty();

        var fetchPart = function (part, onSuccess, onError) {
            var xhr = $.ajax({
                url: routes.summary,
                type: 'GET',
                data: $.extend({}, baseParams, { part: part }),
                cache: true,
                global: false,
                dataType: 'json',
                success: function (res) {
                    if (seq === summarySeq && res) onSuccess(res);
                },
                error: function (_xhr, statusText) {
                    if (seq === summarySeq && statusText !== 'abort' && typeof onError === 'function') {
                        onError();
                    }
                }
            });
            activeSummaryXhrs.push(xhr);
        };

        fetchPart('trend', function (res) {
            if (trendChart && res.trend) {
                trendChart.updateOptions({
                    xaxis: { categories: res.trend.labels || [] },
                    series: [{ name: 'Outlet Transaksi', data: res.trend.series || [] }]
                });
            }
        });

        fetchPart('distributor', function (res) {
            if (distChart && res.distributor) {
                distChart.updateOptions({
                    labels: res.distributor.labels || [],
                    series: res.distributor.series || []
                });
            }
        });

        fetchPart('curr', function (res) {
            currData = res;
            var cc = res.cards_curr || {};
            $('#kpiOtrVal').text(parseInt(cc.otr_2026 || 0, 10).toLocaleString('id-ID'));
            $('#kpiRealVal').text(formatShortRupiah(parseFloat(cc.real_2026 || 0)));

            if (segmentChart && res.segment_chart) {
                segmentChart.updateOptions({
                    xaxis: { categories: res.segment_chart.labels || [] },
                    series: [{ name: 'Outlet Transaksi', data: res.segment_chart.series || [] }]
                });
            }

            if (prevData) {
                renderOtrTableAndGrowth(currData, prevData);
            }
        }, function () {
            $('#kpiOtrVal').text('0');
            $('#kpiRealVal').text('Rp 0');
            $('#kpiOtrGrowth').html('<span class="text-danger font-weight-bold">Gagal memuat</span>');
            $('#kpiRealGrowth').html('<span class="text-danger font-weight-bold">Gagal memuat</span>');
            $('#tblOtrSegment tbody').html('<tr><td colspan="7" class="text-center py-4 text-danger font-weight-bold">Gagal memuat data</td></tr>');
        });

        fetchPart('prev', function (res) {
            prevData = res;
            if (currData) {
                renderOtrTableAndGrowth(currData, prevData);
            }
        }, function () {
            $('#kpiOtrGrowth').html('<span class="text-danger font-weight-bold">Gagal memuat</span>');
            $('#kpiRealGrowth').html('<span class="text-danger font-weight-bold">Gagal memuat</span>');
            $('#tblOtrSegment tbody').html('<tr><td colspan="7" class="text-center py-4 text-danger font-weight-bold">Gagal memuat data</td></tr>');
        });
    }

    // Inisialisasi DataTables Class Outlet secara paralel dengan spinner lokal
    function initClassTable() {
        if (classTable) {
            classTable.ajax.reload(null, false);
            return;
        }

        if ($('#tblClassOutlet').length) {
            classTable = $('#tblClassOutlet').DataTable({
                processing: true,
                globalLoading: false,
                serverSide: true,
                responsive: true,
                lengthChange: false,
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
                    global: false,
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
                            return '<span class="font-weight-bold text-dark">' + escapeHtml(data || '-') + '</span>';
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

    function refreshMonitoringData(resetPaging) {
        loadSummary();
        if (classTable) {
            classTable.ajax.reload(null, !!resetPaging);
        } else {
            initClassTable();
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
        refreshMonitoringData(true);
    });

    // Handler native event filter:reset dari <x-filter-bar>
    window.addEventListener('filter:reset', function (event) {
        if (event.detail && event.detail.id && event.detail.id !== 'btnResetMonitoringFilter') {
            return;
        }

        currentClassFilter = 'Existing';
        $('.class-tab-btn').removeClass('active');
        $('.class-tab-btn[data-class="Existing"]').addClass('active');

        refreshMonitoringData(true);
    });

    // Inisialisasi awal paralel: render chart, lalu muat summary dan class table bersamaan
    initCharts();
    refreshMonitoringData(false);
});
