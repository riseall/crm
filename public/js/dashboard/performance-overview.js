(function () {
    'use strict';

    var cfg = window.PerformanceOverviewConfig || {};
    var H = (window.Dashboard && window.Dashboard.Helpers) || {};

    var charts = {
        soYtd: null,
        soMtd: null,
        siYtd: null,
        siMtd: null,
        stockMonthly: null,
    };

    var DEFAULT_PERIOD = {
        tahun: cfg.defaultYear || new Date().getFullYear(),
        bulan: cfg.defaultMonth || (new Date().getMonth() + 1),
    };

    function fmtShort(val) {
        return typeof H.formatShort === 'function'
            ? H.formatShort(val)
            : 'Rp ' + Number(val || 0).toLocaleString('id-ID');
    }

    function fmtRupiah(val) {
        return typeof H.formatRupiah === 'function'
            ? H.formatRupiah(val)
            : 'Rp ' + Number(val || 0).toLocaleString('id-ID');
    }

    function fmtInt(val) {
        return typeof H.formatInt === 'function'
            ? H.formatInt(val)
            : parseInt(val || 0, 10).toLocaleString('id-ID');
    }

    function fmtNum2(val) {
        return Number(val || 0).toLocaleString('id-ID', {
            minimumFractionDigits: 2,
            maximumFractionDigits: 2,
        });
    }

    function esc(val) {
        return typeof H.escapeHtml === 'function'
            ? H.escapeHtml(val)
            : String(val === null || val === undefined ? '' : val);
    }

    function setSectionStatus(statusId, isLoading) {
        var $el = $('#' + statusId);
        if (!$el.length) return;

        if (isLoading) {
            $el.removeClass('d-none')
                .html('<span class="spinner-border spinner-border-sm text-primary mr-1" role="status" aria-hidden="true"></span>Memuat...');
        } else {
            $el.addClass('d-none').empty();
        }
    }

    function setSectionError(alertId, message) {
        var $el = $('#' + alertId);
        if (!$el.length) return;

        if (message) {
            $el.text(message).removeClass('d-none');
        } else {
            $el.addClass('d-none').empty();
        }
    }

    function updateCards(prefix, cards) {
        var c = cards || {};
        $('#' + prefix + '_netto_ytd')
            .text(fmtShort(c.netto_ytd || 0))
            .attr('title', fmtRupiah(c.netto_ytd || 0));
        $('#' + prefix + '_ach_ytd')
            .text(fmtNum2(c.ach_ytd || 0) + '%')
            .attr('title', 'TOP YTD: ' + fmtRupiah(c.top_ytd || 0));
        $('#' + prefix + '_netto_mtd')
            .text(fmtShort(c.netto_mtd || 0))
            .attr('title', fmtRupiah(c.netto_mtd || 0));
        $('#' + prefix + '_ach_mtd')
            .text(fmtNum2(c.ach_mtd || 0) + '%')
            .attr('title', 'TOP MTD: ' + fmtRupiah(c.top_mtd || 0));
    }

    function renderDualLineChart(key, elId, chartData, seriesAName, seriesBName, xAxisTitle, dataA, dataB) {
        var el = document.getElementById(elId);
        if (!el || typeof ApexCharts === 'undefined') {
            return;
        }

        if (charts[key]) {
            charts[key].destroy();
            charts[key] = null;
        }

        var labels = (chartData && chartData.labels) || [];
        var hasSeriesB = Array.isArray(dataB) && dataB.length > 0;
        var series = [{ name: seriesAName, data: dataA || [] }];
        var colors = ['#5B7CFA'];
        var strokeWidth = [2.5];

        if (hasSeriesB) {
            series.push({ name: seriesBName, data: dataB });
            colors.push('#0A1D56');
            strokeWidth.push(2.5);
        }

        var options = {
            chart: {
                type: 'line',
                height: 250,
                toolbar: { show: false },
                zoom: { enabled: false },
                fontFamily: 'inherit',
            },
            series: series,
            colors: colors,
            stroke: {
                curve: 'smooth',
                width: strokeWidth,
            },
            markers: {
                size: labels.length > 15 ? 0 : 3.5,
                hover: { size: 5 },
            },
            dataLabels: { enabled: false },
            grid: {
                borderColor: '#f0f0f0',
                strokeDashArray: 4,
            },
            legend: {
                position: 'top',
                horizontalAlign: 'left',
                fontSize: '11px',
                fontWeight: 700,
                markers: { width: 8, height: 8, radius: 8 },
            },
            xaxis: {
                categories: labels,
                title: {
                    text: xAxisTitle,
                    style: { fontSize: '10px', fontWeight: 700, color: '#7E8299' },
                },
                labels: {
                    rotate: labels.length > 15 ? -30 : 0,
                    style: { fontSize: '10px', colors: '#7E8299' },
                },
            },
            yaxis: {
                min: 0,
                labels: {
                    style: { fontSize: '10px', colors: '#7E8299' },
                    formatter: function (val) {
                        return fmtShort(val);
                    },
                },
            },
            tooltip: {
                shared: true,
                intersect: false,
                y: {
                    formatter: function (val) {
                        return val === null || val === undefined ? '-' : fmtRupiah(val);
                    },
                },
            },
        };

        charts[key] = new ApexCharts(el, options);
        charts[key].render();
    }

    function achBadgeClass(val) {
        var num = Number(val || 0);
        if (num >= 100) return 'badge-light-success text-success';
        if (num >= 80) return 'badge-light-warning text-warning';
        return 'badge-light-danger text-danger';
    }

    function renderSalesTable(tableId, footId, tableData) {
        var $tbody = $('#' + tableId + ' tbody');
        var $tfoot = $('#' + footId);
        if (!$tbody.length) return;

        var rows = (tableData && tableData.rows) || [];
        var total = (tableData && tableData.total) || { realisasi: 0, top: 0, ach: 0 };

        if (!rows.length) {
            $tbody.html('<tr><td colspan="4" class="text-center text-muted py-3">Tidak ada data</td></tr>');
        } else {
            var html = rows.map(function (r) {
                return '<tr>' +
                    '<td class="font-weight-bold text-left text-dark">' + esc(r.pilar) + '</td>' +
                    '<td class="text-right">' + esc(fmtRupiah(r.realisasi)) + '</td>' +
                    '<td class="text-right">' + esc(fmtInt(Math.round(Number(r.top || 0)))) + '</td>' +
                    '<td class="text-right"><span class="badge ' + achBadgeClass(r.ach) + ' font-weight-bolder">' + fmtNum2(r.ach) + '%</span></td>' +
                    '</tr>';
            }).join('');
            $tbody.html(html);
        }

        $tfoot.html(
            '<td class="text-left">Total</td>' +
            '<td class="text-right">' + esc(fmtRupiah(total.realisasi)) + '</td>' +
            '<td class="text-right">' + esc(fmtInt(Math.round(Number(total.top || 0)))) + '</td>' +
            '<td class="text-right">' + fmtNum2(total.ach) + '%</td>'
        );
    }

    function renderStockTable(tableData) {
        var $tbody = $('#stockTableMtd tbody');
        var $tfoot = $('#stockTableMtdFoot');
        if (!$tbody.length) return;

        var rows = (tableData && tableData.rows) || [];
        var total = (tableData && tableData.total) || { unit: 0, value_hjp: 0, idx: 0 };

        if (tableData && tableData.last_updated) {
            $('#stockLastUpdatedNote').text('(Update terakhir: ' + tableData.last_updated + ')');
        } else {
            $('#stockLastUpdatedNote').text('');
        }

        if (!rows.length) {
            $tbody.html('<tr><td colspan="4" class="text-center text-muted py-3">Tidak ada data stock</td></tr>');
        } else {
            var html = rows.map(function (r) {
                return '<tr>' +
                    '<td class="font-weight-bold text-left">' + esc(r.distributor) + '</td>' +
                    '<td class="text-right">' + fmtNum2(r.unit) + '</td>' +
                    '<td class="text-right">' + esc(fmtRupiah(r.value_hjp)) + '</td>' +
                    '<td class="text-right font-weight-bold">' + fmtNum2(r.idx) + '</td>' +
                    '</tr>';
            }).join('');
            $tbody.html(html);
        }

        $tfoot.html(
            '<td class="text-left">Total</td>' +
            '<td class="text-right">' + fmtNum2(total.unit) + '</td>' +
            '<td class="text-right">' + esc(fmtRupiah(total.value_hjp)) + '</td>' +
            '<td class="text-right">' + fmtNum2(total.idx) + '</td>'
        );
    }

    function renderWarningBadges(warnings) {
        var $wrap = $('#poWarningBadges');
        if (!$wrap.length) return;

        var list = (warnings || []).filter(function (w) {
            return Number(w.total_stock) > 0 || Number(w.total_value) > 0 || Number(w.total_sku) > 0;
        });

        if (!list.length) {
            $wrap.html('<span class="text-muted font-size-sm">Tidak ada stok mendekati ED (1&ndash;12 bulan).</span>');
            return;
        }

        var badgeClass = {
            '1_3': 'badge badge-light-danger text-danger',
            '4_7': 'badge badge-light-warning text-warning',
            '8_12': 'badge badge-light-info text-info',
        };

        var html = list.map(function (w) {
            var cls = (badgeClass[w.key] || 'badge badge-light-secondary text-dark') +
                ' font-weight-bold font-size-sm mr-2 mb-2 px-3 py-2';
            return '<span class="' + cls + '">' +
                '<strong>' + esc(w.label) + ':</strong> ' +
                fmtInt(w.total_stock) + ' unit &middot; ' +
                fmtInt(w.total_sku) + ' SKU &middot; ' +
                '<strong>' + esc(fmtShort(w.total_value)) + '</strong>' +
                '</span>';
        }).join('');

        $wrap.html(html);
    }

    function renderSalesSection(prefix, section) {
        var s = section || {};
        updateCards(prefix, s.cards);

        var ytdChart = s.chart_ytd || {};
        var mtdChart = s.chart_mtd || {};

        renderDualLineChart(
            prefix + 'Ytd',
            prefix + 'ChartYtd',
            ytdChart,
            'REALISASI',
            'TOP',
            'BULAN',
            ytdChart.realisasi || [],
            ytdChart.top || []
        );

        renderDualLineChart(
            prefix + 'Mtd',
            prefix + 'ChartMtd',
            mtdChart,
            'REALISASI',
            'TOP',
            'TANGGAL',
            mtdChart.realisasi || [],
            mtdChart.top || []
        );

        renderSalesTable(prefix + 'TableYtd', prefix + 'TableYtdFoot', s.table_ytd);
        renderSalesTable(prefix + 'TableMtd', prefix + 'TableMtdFoot', s.table_mtd);
    }

    function renderStockSection(stock) {
        var s = stock || {};
        var monthly = s.chart_monthly || {};

        renderDualLineChart(
            'stockMonthly',
            'stockChartMonthly',
            monthly,
            'STOCK GPJ',
            'STOCK CABANG',
            'BULAN',
            monthly.gpj || [],
            monthly.cabang || []
        );

        renderStockTable(s.table_mtd);

        var warnings = s.warnings || [];
        if (typeof H.renderStockWarnings === 'function') {
            H.renderStockWarnings('stockWarningTrack', warnings, {
                formatInt: fmtInt,
                formatValue: fmtShort,
            });
        }
        renderWarningBadges(warnings);
    }

    function fetchSection(sectionName, payloadKey, statusId, alertId, renderFn, fallbackLabel) {
        if (!cfg.routes || !cfg.routes.data) return;

        setSectionStatus(statusId, true);
        setSectionError(alertId, '');

        $.ajax({
            url: cfg.routes.data,
            method: 'GET',
            global: false,
            data: {
                tahun: DEFAULT_PERIOD.tahun,
                bulan: DEFAULT_PERIOD.bulan,
                section: sectionName,
            },
        })
            .done(function (res) {
                var data = (res && res[payloadKey]) || {};
                renderFn(data);
                if (data.error) {
                    setSectionError(alertId, data.error);
                }
            })
            .fail(function (xhr) {
                var msg = (xhr.responseJSON && xhr.responseJSON.message) || ('Gagal memuat data ' + fallbackLabel + '.');
                setSectionError(alertId, msg);
            })
            .always(function () {
                setSectionStatus(statusId, false);
            });
    }

    function fetchAllSections() {
        fetchSection('selling_out', 'selling_out', 'soSectionStatus', 'soErrorAlert', function (data) {
            renderSalesSection('so', data);
        }, 'Selling Out');

        fetchSection('selling_in', 'selling_in', 'siSectionStatus', 'siErrorAlert', function (data) {
            renderSalesSection('si', data);
        }, 'Selling In');

        fetchSection('stock', 'stock', 'stockSectionStatus', 'stockErrorAlert', renderStockSection, 'Stock GPJ-Cabang');
    }

    $(document).ready(function () {
        fetchAllSections();
    });
})();
