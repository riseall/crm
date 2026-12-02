@extends('layouts.app', ['title' => 'Kunjungan VS Realisasi'])

@push('styles')
    <link href="{{ asset('css/datatables.bundle.css') }}" rel="stylesheet" />
    <link rel="stylesheet" href="{{ asset('css/leaflet.css') }}" />
    <link rel="stylesheet" href="{{ asset('css/visit/index.css') }}?v={{ filemtime(public_path('css/visit/index.css')) }}" />
    <style>
        .table-child-row-wrapper {
            background-color: #f8f9fa;
            border-radius: 8px;
            padding: 12px;
            border: 1px solid #e9ecef;
            box-shadow: inset 0 1px 3px rgba(0, 0, 0, 0.03);
        }

        .btn-expand-row {
            width: 28px;
            height: 28px;
            border-radius: 6px;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            padding: 0;
            transition: all 0.2s;
        }

        .btn-expand-row.expanded {
            background-color: #f64e60 !important;
            color: #ffffff !important;
            transform: rotate(45deg);
        }
    </style>
@endpush

@section('content')
    @if (isset($anggota))
        <div class="d-flex justify-content-between align-items-center mb-3">
            <span class="badge badge-light-primary px-3 py-2 font-weight-bolder">
                <i class="fas fa-user mr-1"></i> Sales: {{ $anggota->name }} ({{ $anggota->nik }})
            </span>
            <a href="{{ route('visits.index') }}" class="btn btn-sm btn-light-primary font-weight-bolder">
                <i class="fas fa-globe-asia mr-1"></i> Lihat Data Nasional
            </a>
        </div>
    @endif

    {{-- Filter Bar Component (Menggunakan Filter Bawaan Komponen) --}}
    <x-filter-bar title="Kunjungan VS Realisasi"
        subtitle="Monitoring sebaran kunjungan lapangan SFA dan realisasi selling out" icon="fa-hospital-user"
        :show-pilar="false" :show-period="true" id-start-date="filter_start_date" id-end-date="filter_end_date"
        :selected-start-date="$defaultStartDate" :selected-end-date="$defaultEndDate" :show-divisi="true" :divisis="$divisis" :show-level="true" :levels="$levels"
        :show-employee="true" :employees="$employees" :selected-employee="$initialNik ?? null" :show-outlet="true" :outlets="$outlets"
        id-outlet="filter_outlet" :show-reset="true" id-apply="btnFilterVisit" id-reset="btnResetVisit" />

    {{-- Summary KPI Cards via <x-stat-card> Component --}}
    <div class="row mb-3 mb-md-4">
        <div class="col-lg-4 col-md-6 mb-3 mb-lg-0">
            <x-stat-card title="Jumlah User yang Ter-kunjungi" value="0" value-id="card_user_terkunjungi"
                subtitle="Dokter & Spesialis terdata di SFA" icon="fas fa-user-md" color="primary" />
        </div>

        <div class="col-lg-4 col-md-6 mb-3 mb-lg-0">
            <x-stat-card title="Total Realisasi" value="Rp 0" value-id="card_total_realisasi" value-color="success"
                subtitle="Akumulasi Selling Out MTD / Periode" icon="fas fa-coins" color="success" />
        </div>

        <div class="col-lg-4 col-md-12 mb-0">
            <x-stat-card title="Produktivitas per Level" value="Rp 0" value-id="card_produktivitas_level"
                value-color="warning"
                subtitle="Total per FF: <span id='card_produktivitas_ff' class='font-weight-bolder text-dark'>Rp 0</span>"
                subtitle-id="card_produktivitas_ff_container" icon="fas fa-chart-line" color="warning" />
        </div>
    </div>

    {{-- Map Section --}}
    <div class="row mb-3 mb-md-4">
        <div class="col-12">
            <div class="card card-custom" id="cardVisitMap">
                <div class="card-header border-0 pt-4 pb-3">
                    <h3 class="card-title align-items-start flex-column mb-0">
                        <span class="card-label font-weight-bolder text-dark font-size-h5">
                            Peta Sebaran Kunjungan vs Realisasi Selling Out
                        </span>
                        <span class="text-muted mt-1 font-weight-bold font-size-xs">
                            Visualisasi Sebaran Koordinat Outlet, Intensitas Kunjungan & Realisasi Selling Out
                        </span>
                    </h3>
                    <div class="card-toolbar">
                        <button id="btnToggleHeatmap" class="btn btn-sm btn-outline-primary mr-2 active">
                            <i class="fas fa-fire"></i> Heatmap
                        </button>
                        <button id="btnToggleMarkers" class="btn btn-sm btn-outline-info active">
                            <i class="fas fa-map-marker-alt"></i> Markers
                        </button>
                    </div>
                </div>
                <div class="card-body p-3 p-xl-4 position-relative">
                    <div id="visitMap"></div>

                    {{-- Floating Inverted Indicator Card --}}
                    <div class="gmaps-aqi-card">
                        <div class="d-flex justify-content-between align-items-center mb-1">
                            <span class="aqi-card-title">Intensitas Kunjungan Area</span>
                            <label class="aqi-toggle-switch mb-0" title="Aktif/Nonaktifkan Heatmap">
                                <input type="checkbox" id="chkAqiHeatmapToggle" checked>
                                <span class="aqi-slider"></span>
                            </label>
                        </div>
                        <div class="aqi-card-subtitle mb-1">Hijau: kunjungan tinggi | Merah: rendah</div>
                        <div class="aqi-color-bar mb-1"></div>
                        <div class="aqi-scale-labels d-flex justify-content-between">
                            <span>0</span>
                            <span>3</span>
                            <span>7</span>
                            <span>12</span>
                            <span>15+</span>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    {{-- Table Section (Gambar 2: Detail Kunjungan Vs Realisasi Selling Out) --}}
    <div class="row">
        <div class="col-12">
            <div class="card card-custom">
                <div class="card-header border-0 pt-4 pb-3">
                    <h3 class="card-title align-items-start flex-column mb-0">
                        <span class="card-label font-weight-bolder text-dark font-size-h5">
                            Detail Kunjungan Vs Realisasi Selling Out
                        </span>
                        <span class="text-muted mt-1 font-weight-bold font-size-xs">
                            Klik tombol (+) pada baris untuk mem-breakdown nama dokter / user yang dikunjungi
                        </span>
                    </h3>
                </div>
                <div class="card-body pt-0">
                    <div class="table-responsive">
                        <table class="table table-head-custom table-vertical-center table-hover text-nowrap" id="tblVisit">
                            <thead>
                                <tr>
                                    <th style="width: 40px;" class="text-center">No</th>
                                    <th>Employee</th>
                                    <th>Outlet</th>
                                    <th class="text-center">Total Kunjungan</th>
                                    <th class="text-right">Realisasi SellingOut</th>
                                    <th style="width: 50px;" class="text-center">Aksi</th>
                                </tr>
                            </thead>
                            <tbody>
                                {{-- Populated via AJAX --}}
                            </tbody>
                            <tfoot>
                                <tr class="font-weight-bolder text-dark bg-light border-top">
                                    <th class="text-left font-weight-bolder pl-4" colspan="3">Total</th>
                                    <th class="text-center font-weight-bolder" id="foot_total_kunjungan">0</th>
                                    <th class="text-right font-weight-bolder text-success" id="foot_total_selling_out">Rp
                                        0</th>
                                    <th></th>
                                </tr>
                            </tfoot>
                        </table>
                    </div>
                </div>
            </div>
        </div>
    </div>

@endsection

@push('scripts')
    <script src="{{ asset('js/datatables.bundle.js') }}"></script>
    <script src="{{ asset('js/leaflet.js') }}"></script>
    <script src="{{ asset('js/leaflet-heat.js') }}?v={{ filemtime(public_path('js/leaflet-heat.js')) }}"></script>
    <script
        src="{{ asset('js/dashboard/date-range-filter.js') }}?v={{ filemtime(public_path('js/dashboard/date-range-filter.js')) }}">
    </script>
    <script>
        window.VisitPageConfig = {
            initialNik: @json($initialNik ?? ''),
            initialName: @json($anggota->name ?? ''),
            today: @json(date('Y-m-d')),
            routes: {
                data: "{{ route('visits.data') }}",
                table: "{{ route('visits.table') }}",
                detailDoctors: "{{ route('visits.detail-doctors') }}",
                outletLookup: "{{ route('visits.outlet-lookup') }}"
            }
        };
    </script>
    <script src="{{ asset('js/visit/map-shared.js') }}?v={{ filemtime(public_path('js/visit/map-shared.js')) }}"></script>
    <script src="{{ asset('js/visit/index.js') }}?v={{ filemtime(public_path('js/visit/index.js')) }}"></script>
@endpush
