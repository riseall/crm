<!DOCTYPE html>
<html lang="en">
<!--begin::Head-->

<head>
    <meta charset="utf-8" />
    <title>CRM | {{ $title }}</title>
    <meta name="description" content="Updates and statistics" />
    <meta name="viewport" content="width=device-width, initial-scale=1, shrink-to-fit=no" />
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <!--begin::Fonts-->
    <link rel="stylesheet" href="https://fonts.googleapis.com/css?family=Poppins:300,400,500,600,700" />
    <!--end::Fonts-->
    <!--end::Page Vendors Styles-->
    <!--begin::Global Theme Styles(used by all pages)-->
    <link href="{{ asset('plugins/plugins.bundle.css') }}" rel="stylesheet" type="text/css" />
    <link href="{{ asset('css/style.bundle.css') }}" rel="stylesheet" type="text/css" />
    <!--end::Global Theme Styles-->
    <!--begin::Layout Themes(used by all pages)-->
    <link href="{{ asset('css/header/light.css') }}" rel="stylesheet" type="text/css" />
    <link href="{{ asset('css/header/menu/light.css') }}" rel="stylesheet" type="text/css" />
    <link href="{{ asset('css/brand/dark.css') }}" rel="stylesheet" type="text/css" />
    <link href="{{ asset('css/aside/dark.css') }}" rel="stylesheet" type="text/css" />
    <!--end::Layout Themes-->
    <link rel="shortcut icon" href="{{ asset('images/logo/crm-favicon.png') }}" />
    <link href="{{ asset('css/datatables.bundle.css') }}" rel="stylesheet" type="text/css" />
    <style>
        /* Global Custom Scrollbar (Always visible on laptops, trackpads, and Windows 10/11) */
        ::-webkit-scrollbar {
            width: 7px;
            height: 7px;
        }

        ::-webkit-scrollbar-track {
            background: #f1f5f9;
            border-radius: 4px;
        }

        ::-webkit-scrollbar-thumb {
            background: #cbd5e1;
            border-radius: 4px;
        }

        ::-webkit-scrollbar-thumb:hover {
            background: #94a3b8;
        }

        * {
            scrollbar-width: thin;
            scrollbar-color: #cbd5e1 #f1f5f9;
        }

        /* Keep page filter popups under fixed header (97) and aside (98), while keeping modal popups above .modal (1050) */
        .select2-dropdown,
        .daterangepicker,
        .bootstrap-select>.dropdown-menu {
            z-index: 95;
        }

        .modal-open .select2-dropdown,
        .modal .select2-dropdown,
        .modal-open .daterangepicker,
        .modal .bootstrap-select>.dropdown-menu {
            z-index: 1051;
        }

        /* Global card border */
        .card.card-custom {
            border: 1px solid #E4E6EF;
        }

        /* Global tidy datatable card */
        .datatable-card-responsive .table-responsive {
            margin-bottom: 0;
        }

        .datatable-card-responsive .table th,
        .datatable-card-responsive .table td {
            padding: 0.65rem 0.85rem;
        }

        .datatable-card-responsive .table th:first-child,
        .datatable-card-responsive .table td:first-child {
            padding-left: 1rem !important;
        }

        .datatable-card-responsive .table th:last-child,
        .datatable-card-responsive .table td:last-child {
            padding-right: 1rem !important;
        }

        .datatable-card-responsive .table thead th {
            background-color: #F3F6F9;
            color: #3F4254;
            font-size: 0.78rem;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.03em;
            border-top: 0;
            border-bottom: 1px solid #E4E6EF;
            vertical-align: middle;
            white-space: nowrap;
        }

        .datatable-card-responsive .table tbody td {
            font-size: 0.85rem;
            vertical-align: middle;
            border-color: #EBEDF3;
            font-variant-numeric: tabular-nums;
        }

        .datatable-card-responsive .table tfoot th,
        .datatable-card-responsive .table tfoot td {
            background-color: #F7F8FA;
            color: #181C32;
            font-weight: 700;
            border-top: 2px solid #D1D5DB;
            vertical-align: middle;
            font-variant-numeric: tabular-nums;
            white-space: nowrap;
        }

        /* Section header with horizontal bar */
        .section-divider {
            display: flex;
            align-items: center;
            gap: 12px;
            margin: 1.25rem 0 1rem;
        }

        .section-divider-title {
            font-size: 1rem;
            font-weight: 800;
            letter-spacing: 0.04em;
            text-transform: uppercase;
            color: #181C32;
            white-space: nowrap;
        }

        .section-divider-bar {
            flex: 1;
            height: 14px;
            background-color: #5E6278;
            border-radius: 2px;
        }
    </style>

    @stack('styles')
</head>
<!--end::Head-->
<!--begin::Body-->

<body id="kt_body"
    class="header-fixed header-mobile-fixed subheader-enabled subheader-fixed aside-enabled aside-fixed aside-minimize-hoverable page-loading">
    <script>
        if (window.innerWidth >= 992 && (window.innerWidth <= 1536 || window.innerHeight <= 850)) {
            document.body.classList.add('aside-minimize');
        }
    </script>

    <div class="page-loader page-loader-logo">
        <h1 style="font-size:7rem">CRM</h1>
        <h4>Customer Relationship Management</h4>
        <div class="spinner spinner-primary"></div>
    </div>

    <!--begin::Main-->
    <!--begin::Header Mobile-->
    @include('layouts.partial.header-mobile')
    <!--end::Header Mobile-->
    <div class="d-flex flex-column flex-root">
        <!--begin::Page-->
        <div class="d-flex flex-row flex-column-fluid page">
            <!--begin::Aside-->
            @include('layouts.partial.aside')
            <!--end::Aside-->
            <!--begin::Wrapper-->
            <div class="d-flex flex-column flex-row-fluid wrapper" id="kt_wrapper">
                <!--begin::Header-->
                @include('layouts.partial.header')
                <!--end::Header-->
                <!--begin::Content-->
                <div class="content d-flex flex-column flex-column-fluid" id="kt_content">
                    <!--begin::Subheader-->
                    {{-- @include('layouts.partial.subheader') --}}
                    <!--end::Subheader-->
                    <!--begin::Entry-->
                    <div class="d-flex flex-column-fluid">
                        <!--begin::Container-->
                        <div class="{{ $containerClass ?? 'container-fluid' }}">
                            @if (session()->has('simulated_role'))
                                @php
                                    $simCov =
                                        auth()->check() && auth()->user()->coverages->first()
                                            ? auth()->user()->coverages->first()
                                            : null;
                                    $simScopeText = $simCov
                                        ? ($simCov->cov_ket_cbg
                                            ? $simCov->cov_ket_cbg . ' (' . $simCov->id_coverage . ')'
                                            : ($simCov->cov_desc
                                                ? $simCov->cov_desc . ' (' . $simCov->id_coverage . ')'
                                                : $simCov->id_coverage))
                                        : 'Nasional';
                                @endphp
                                <div class="alert alert-custom alert-light-warning fade show mb-4 p-3 d-flex align-items-center justify-content-between shadow-sm"
                                    role="alert">
                                    <div class="d-flex align-items-center">
                                        <div class="mr-2">
                                            <i class="fas fa-info-circle icon-lg text-warning"></i>
                                        </div>
                                        <div class="alert-text font-size-sm">
                                            <strong>Mode Simulasi Aktif:</strong> Anda sedang melihat CRM dari sudut
                                            pandang role <span
                                                class="badge badge-warning font-weight-bolder">{{ session('simulated_role') }}</span>
                                            (Scope Data: <strong>{{ $simScopeText }}</strong>).
                                        </div>
                                    </div>
                                    <form action="{{ route('simulation.reset') }}" method="POST" class="m-0">
                                        @csrf
                                        <button type="submit"
                                            class="btn btn-xs btn-outline-warning font-weight-bold">Kembalikan ke Role
                                            Asli</button>
                                    </form>
                                </div>
                            @endif
                            @php
                                $coverageAlertService = app(\App\Services\CoverageReplacementAlertService::class);
                                $coverageNotificationPayload = collect();
                                $coverageAlertSignature = null;
                                $shouldShowCoverageAlert = false;

                                if (auth()->check()) {
                                    $hasAlertRole = auth()
                                        ->user()
                                        ->hasAnyRole(['Super Admin', 'Admin IT', 'Marketing Insight', 'Direksi']);

                                    if ($hasAlertRole) {
                                        $coverageNotificationPayload = $coverageAlertService->pendingAlertPayload();
                                        $coverageAlertSignature = $coverageAlertService->alertSignature();
                                        $shouldShowCoverageAlert =
                                            $coverageNotificationPayload->isNotEmpty() &&
                                            session('coverage_alert_signature') !== $coverageAlertSignature;
                                    }
                                }
                            @endphp

                            @yield('content')
                        </div>
                        <!--end::Container-->
                    </div>
                    <!--end::Entry-->
                </div>
                <!--end::Content-->
                <!--begin::Footer-->
                @include('layouts.partial.footer')
                <!--end::Footer-->
            </div>
            <!--end::Wrapper-->
        </div>
        <!--end::Page-->
    </div>
    <!--end::Main-->
    <!-- begin::User Panel-->
    @include('layouts.partial.userpanel')
    <!-- end::User Panel-->
    <!--begin::Scrolltop-->
    @include('layouts.partial.scroll')
    <!--end::Scrolltop-->
    <script>
        var HOST_URL = "https://keenthemes.com/metronic/tools/preview";
    </script>
    <!--begin::Global Config(global config for global JS scripts)-->
    <script>
        var KTAppSettings = {
            "breakpoints": {
                "sm": 576,
                "md": 768,
                "lg": 992,
                "xl": 1200,
                "xxl": 1200
            },
            "colors": {
                "theme": {
                    "base": {
                        "white": "#ffffff",
                        "primary": "#3699FF",
                        "secondary": "#E5EAEE",
                        "success": "#1BC5BD",
                        "info": "#8950FC",
                        "warning": "#FFA800",
                        "danger": "#F64E60",
                        "light": "#F3F6F9",
                        "dark": "#212121"
                    },
                    "light": {
                        "white": "#ffffff",
                        "primary": "#E1F0FF",
                        "secondary": "#ECF0F3",
                        "success": "#C9F7F5",
                        "info": "#EEE5FF",
                        "warning": "#FFF4DE",
                        "danger": "#FFE2E5",
                        "light": "#F3F6F9",
                        "dark": "#D6D6E0"
                    },
                    "inverse": {
                        "white": "#ffffff",
                        "primary": "#ffffff",
                        "secondary": "#212121",
                        "success": "#ffffff",
                        "info": "#ffffff",
                        "warning": "#ffffff",
                        "danger": "#ffffff",
                        "light": "#464E5F",
                        "dark": "#ffffff"
                    }
                },
                "gray": {
                    "gray-100": "#F3F6F9",
                    "gray-200": "#ECF0F3",
                    "gray-300": "#E5EAEE",
                    "gray-400": "#D6D6E0",
                    "gray-500": "#B5B5C3",
                    "gray-600": "#80808F",
                    "gray-700": "#464E5F",
                    "gray-800": "#1B283F",
                    "gray-900": "#212121"
                }
            },
            "font-family": "Poppins"
        };
    </script>
    <!--end::Global Config-->
    <!--begin::Global Theme Bundle(used by all pages)-->
    <script src="{{ asset('plugins/plugins.bundle.js') }}"></script>
    <script src="{{ asset('js/scripts.bundle.js') }}"></script>
    <script src="{{ asset('js/global-loading.js') }}?v={{ filemtime(public_path('js/global-loading.js')) }}"></script>
    <script src="{{ asset('js/datatables.bundle.js') }}"></script>
    <!--end::Global Theme Bundle-->
    <script>
        (function($) {
            if (!$.fn || !$.fn.dataTable) {
                return;
            }

            $.extend(true, $.fn.dataTable.defaults, {
                autoWidth: false,
                dom: "<'row align-items-center mb-3'<'col-sm-12 col-md-6'l><'col-sm-12 col-md-6 text-md-right'f>>" +
                    "rt" +
                    "<'row align-items-center mt-3'<'col-sm-12 col-md-5'i><'col-sm-12 col-md-7'p>>",
                // language: {
                //     search: '',
                //     searchPlaceholder: 'Cari...',
                //     lengthMenu: '_MENU_',
                //     info: 'Menampilkan _START_ - _END_ dari _TOTAL_ data',
                //     infoEmpty: 'Menampilkan 0 - 0 dari 0 data',
                //     infoFiltered: '(disaring dari _MAX_ data)',
                //     zeroRecords: 'Tidak ada data yang cocok',
                //     paginate: {
                //         previous: 'Sebelumnya',
                //         next: 'Berikutnya',
                //     },
                // }
            });

            $.fn.dataTable.ext.errMode = 'none';

        })(jQuery);
    </script>
    <script>
        var indexRoute = "{{ route('mapping.index') }}";
    </script>
    <script>
        (function() {
            const coverageNotifications = @json($coverageNotificationPayload ?? []);
            const shouldShowCoverageAlert = {{ $shouldShowCoverageAlert ? 'true' : 'false' }};

            // Pastikan variabel ini ada atau beri default null agar tidak error JS
            const coverageAlertSignature = @json($coverageAlertSignature ?? null);

            if (!shouldShowCoverageAlert || !coverageNotifications.length) {
                return;
            }

            const itemsHtml = coverageNotifications.map(function(item) {
                return `<li class="mb-2"><strong>${item.id_coverage || '-'}</strong> - ${item.cov_desc || '-'}<br><small>${item.message || ''}</small></li>`;
            }).join('');

            Swal.fire({
                title: `Ada ${coverageNotifications.length} coverage butuh pengganti`,
                html: `
                <div class="text-left">
                    <p class="mb-3">Coverage berikut sudah nonaktif atau punya <code>valid_to</code>. Silakan siapkan coverage pengganti untuk outlet dan product terkait.</p>
                    <ul class="pl-4 mb-0">${itemsHtml}</ul>
                </div>
            `,
                icon: 'warning',
                showCancelButton: true,
                confirmButtonText: 'Ganti Coverage',
                cancelButtonText: 'Batal',
                reverseButtons: true,
                customClass: {
                    popup: 'text-left',
                },
            }).then(function(result) {
                if (result.value) {
                    window.location.href = indexRoute;
                }
            });
        })();
    </script>
    @stack('scripts')
    <!--end::Page Scripts-->
</body>
<!--end::Body-->

</html>
