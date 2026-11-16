/**
 * dashboard/1_helper_rupiah.js
 * Helper bersama untuk semua modul dashboard.
 */
var Dashboard = Dashboard || {};

Dashboard.Helpers = (function () {
    function formatRupiah(val) {
        if (!val) return 'Rp 0';
        return 'Rp ' + parseFloat(val).toLocaleString('id-ID', { minimumFractionDigits: 0 });
    }

    function formatShort(val) {
        var v = parseFloat(val) || 0;
        if (v >= 1e9) return 'Rp ' + (v / 1e9).toFixed(1) + 'M';
        if (v >= 1e6) return 'Rp ' + (v / 1e6).toFixed(1) + 'jt';
        if (v >= 1e3) return 'Rp ' + (v / 1e3).toFixed(0) + 'rb';
        return 'Rp ' + v;
    }

    function formatInt(val) {
        return parseInt(val || 0, 10).toLocaleString('id-ID');
    }

    function formatBadge(val) {
        return '<span class="level-badge level-' + val + '">' + val + '</span>';
    }

    function getFilters() {
        return {
            start_date: $('#filter_start_date').val() || null,
            end_date: $('#filter_end_date').val() || null,
            level: $('#filter_level').val(),
            pilar: $('#filter_pilar').val() || [],
            distributor: $('#filter_distributor').val() || [],
            divisi: $('#filter_divisi').val() || [],
            region: $('#filter_region').val() || [],
            pm: $('#filter_pm').val() || [],
            product: $('#filter_product').val() || [],
            employee: $('#filter_employee').val() || [],
        };
    }

    function getRoutes() {
        return (window.DashboardPage && window.DashboardPage.routes) || {};
    }

    function apiGet(routeKey, params) {
        var routes = getRoutes();
        return $.get(routes[routeKey], params);
    }

    function loadingSpinner() {
        return '<div class="text-center py-4"><i class="fas fa-spinner fa-spin fa-2x text-primary"></i></div>';
    }

    function escapeHtml(value) {
        return String(value === null || value === undefined ? '' : value).replace(
            /[&<>"']/g,
            function (ch) {
                return {
                    '&': '&amp;',
                    '<': '&lt;',
                    '>': '&gt;',
                    '"': '&quot;',
                    "'": '&#039;',
                }[ch];
            }
        );
    }

    function renderStockWarnings(trackId, warnings, opts) {
        var track = document.getElementById(trackId);
        if (!track) return;

        var options = opts || {};
        var fmtStockFn = options.formatStock || function (v) {
            return Number(v || 0).toLocaleString('id-ID', { maximumFractionDigits: 2 });
        };
        var fmtIntFn = options.formatInt || formatInt;
        var fmtValFn = options.formatValue || formatShort;

        var AGING_PILL_KEY = {
            '1_3': { background: '#FFF1F2', color: '#BE123C', border: '#FDA4AF', separator: '#E11D48' },
            '4_7': { background: '#FFF7ED', color: '#C2410C', border: '#FDBA74', separator: '#F97316' },
            '8_12': { background: '#F5F3FF', color: '#6D28D9', border: '#C4B5FD', separator: '#8B5CF6' },
        };

        var filtered = (warnings || []).filter(function (w) {
            return Number(w.total_stock) > 0 || Number(w.total_value) > 0 || Number(w.total_sku) > 0;
        });

        var makeItem = function (w) {
            var colors = AGING_PILL_KEY[w.key] || {
                background: '#F8FAFC',
                color: '#475569',
                border: '#CBD5E1',
                separator: '#94A3B8',
            };
            var isCrit = w.key === '1_3';
            var icon = isCrit
                ? '<svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" aria-hidden="true"><path d="M12 9v4m0 4h.01M10.29 3.86L1.82 18a2 2 0 001.71 3h16.94a2 2 0 001.71-3L13.71 3.86a2 2 0 00-3.42 0z"/></svg>'
                : '<svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" aria-hidden="true"><circle cx="12" cy="12" r="10"/><path d="M12 8v4m0 4h.01"/></svg>';

            return '<span style="display:inline-flex; align-items:center; gap:8px; padding-right:32px; font-size:13px; color:#1e293b;">' +
                '<span style="display:inline-flex; align-items:center; gap:5px; background:' + colors.background + '; color:' + colors.color + '; border:1px solid ' + colors.border + '; padding:3px 9px; border-radius:6px; font-size:11px; font-weight:600; white-space:nowrap;">' +
                icon + ' ' + escapeHtml(w.label) + '</span>' +
                '<span style="white-space:nowrap">' +
                '<strong style="color:#0f172a">' + fmtStockFn(w.total_stock) + '</strong> unit &nbsp;&middot;&nbsp; ' +
                '<strong style="color:#0f172a">' + fmtIntFn(w.total_sku) + '</strong> SKU &nbsp;&middot;&nbsp; ' +
                '<strong style="color:' + (isCrit ? '#BE123C' : '#0f172a') + '">' + fmtValFn(w.total_value) + '</strong>' +
                '</span>' +
                '<span style="color:' + colors.separator + '; opacity:0.65; font-size:10px">&#9670;</span>' +
                '</span>';
        };

        var emptyItem = '<span style="display:inline-flex; align-items:center; gap:6px; font-size:13px; color:#64748b; padding-right:32px;">' +
            '<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="#22c55e" stroke-width="2" aria-hidden="true"><path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/><polyline points="22 4 12 13.01 9 10.01"/></svg>' +
            'Tidak ada stock pada kelompok ED 1&ndash;12 bulan sesuai filter.</span>';

        var itemsHtml = filtered.length ? filtered.map(makeItem).join('') : emptyItem;

        var viewport = track.parentElement;
        track.classList.remove('is-running');
        track.removeAttribute('style');
        track.innerHTML = '<div class="sk-warning-group">' + itemsHtml + '</div>';

        var group = track.querySelector('.sk-warning-group');
        if (!group || !viewport) return;

        while (viewport.clientWidth > 0 && group.scrollWidth < viewport.clientWidth + 100) {
            group.insertAdjacentHTML('beforeend', itemsHtml);
        }

        var groupWidth = group.scrollWidth;
        track.insertAdjacentHTML('beforeend', '<div class="sk-warning-group" aria-hidden="true">' + group.innerHTML + '</div>');
        track.style.width = (groupWidth * 2) + 'px';
        track.style.animationDuration = Math.max(18, groupWidth / 45) + 's';

        void track.offsetWidth;
        track.classList.add('is-running');
    }

    return {
        formatRupiah: formatRupiah,
        formatShort: formatShort,
        formatInt: formatInt,
        formatBadge: formatBadge,
        getFilters: getFilters,
        apiGet: apiGet,
        loadingSpinner: loadingSpinner,
        escapeHtml: escapeHtml,
        renderStockWarnings: renderStockWarnings,
    };
})();
