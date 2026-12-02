@extends('layouts.app', ['title' => 'Monitoring Detail Kunjungan'])

@push('styles')
    <link href="{{ asset('css/datatables.bundle.css') }}" rel="stylesheet" />
    <link rel="stylesheet" href="{{ asset('css/leaflet.css') }}" />
    <link rel="stylesheet" href="{{ asset('css/visit/index.css') }}?v={{ filemtime(public_path('css/visit/index.css')) }}" />
@endpush

@section('content')
    @if (isset($anggota))
        <div class="d-flex justify-content-between align-items-center mb-3">
            <span class="badge badge-light-primary px-3 py-2 font-weight-bolder">
                <i class="fas fa-user mr-1"></i> Sales: {{ $anggota->name }} ({{ $anggota->nik }})
            </span>
            <a href="{{ route('visit-details.index') }}" class="btn btn-sm btn-light-primary font-weight-bolder">
                <i class="fas fa-globe-asia mr-1"></i> Lihat Data Nasional
            </a>
        </div>
    @endif

    {{-- Filter Bar Component --}}
    <x-filter-bar title="Monitoring Detail Kunjungan"
        subtitle="Monitoring sebaran kunjungan lapangan SFA dan rincian aktivitas user/dokter" icon="fa-hospital-user"
        :show-pilar="false" :show-period="true" id-start-date="filter_start_date" id-end-date="filter_end_date"
        :selected-start-date="$defaultStartDate" :selected-end-date="$defaultEndDate" :show-divisi="true" :divisis="$divisis" :show-level="true" :levels="$levels"
        :show-employee="true" :employees="$employees" :selected-employee="$initialNik ?? null" :show-outlet="true" :outlets="$outlets"
        id-outlet="filter_outlet" :show-reset="true" id-apply="btnFilterVisit" id-reset="btnResetVisit">

        {{-- Slot Spesialist Filter (Dokter & Segment Outlet) --}}
        <div class="filter-tile">
            <span class="filter-tile-label">Spesialist</span>
            <select id="filter_spesialist" class="form-control selectpicker" data-width="100%" data-live-search="true"
                data-display="static" multiple data-actions-box="true" data-selected-text-format="count > 1"
                data-none-selected-text="All" data-select-all-text="Semua" data-deselect-all-text="Reset"
                data-count-selected-text="{0} terpilih" data-size="8">
                @foreach ($spesialists as $sp)
                    <option value="{{ $sp }}">{{ $sp }}</option>
                @endforeach
            </select>
        </div>
    </x-filter-bar>

    {{-- Row 1: Roster Sales Force Cards via <x-stat-card> Component --}}
    <div class="row mb-3 mb-md-4">
        <div class="col-md-4 mb-3 mb-md-0">
            <x-stat-card title="Total SAM" value="0" value-id="card_total_sam" icon="fas fa-user-tie" color="primary"
                class="border border-primary" />
        </div>
        <div class="col-md-4 mb-3 mb-md-0">
            <x-stat-card title="Total AM" value="0" value-id="card_total_am" icon="fas fa-user-tie" color="primary"
                class="border border-primary" />
        </div>
        <div class="col-md-4 mb-0">
            <x-stat-card title="Total MR-SR" value="0" value-id="card_total_mr_sr" icon="fas fa-users" color="primary"
                class="border border-primary" />
        </div>
    </div>

    {{-- Row 2: Operational KPI Cards via <x-stat-card> Component --}}
    <div class="row mb-3 mb-md-4">
        <div class="col-6 col-md-3 col-xl mb-3 mb-xl-0">
            <x-stat-card title="Target" value="0" value-id="card_target_kunjungan" icon="fas fa-bullseye"
                color="primary" subtitle="Sum of Target" />
        </div>
        <div class="col-6 col-md-3 col-xl mb-3 mb-xl-0">
            <x-stat-card title="Leave Conversion" value="0" value-id="card_leave_conversion"
                icon="fas fa-calendar-minus" color="danger" subtitle="Sum of Konversi Leave" />
        </div>
        <div class="col-6 col-md-3 col-xl mb-3 mb-xl-0">
            <x-stat-card title="Total Kunjungan" value="0" value-id="card_total_kunjungan" icon="fas fa-walking"
                color="primary" subtitle="Sum of Total Kunjungan" />
        </div>
        <div class="col-6 col-md-3 col-xl mb-3 mb-xl-0">
            <x-stat-card title="Kunjungan User" value="0" value-id="card_kunjungan_user" icon="fas fa-user-md"
                color="success" subtitle="Sum of User Visit" />
        </div>
        <div class="col-6 col-md-4 col-xl mb-3 mb-xl-0">
            <x-stat-card title="Kunjungan Outlet" value="0" value-id="card_kunjungan_outlet" icon="fas fa-hospital-alt"
                color="info" subtitle="Sum of Outlet Visit" />
        </div>
        <div class="col-6 col-md-4 col-xl mb-3 mb-xl-0">
            <x-stat-card title="Call Rate" value="0.0 Kunjungan/hari" value-id="card_call_rate" icon="fas fa-chart-line"
                color="warning" subtitle="<span id='card_call_rate_diff' class='font-weight-bolder ml-1'>-</span>"
                class="border border-warning" />
        </div>
        <div class="col-12 col-md-4 col-xl mb-0">
            <x-stat-card title="Achivement" value="0.00%" value-id="card_achievement" icon="fas fa-trophy"
                color="warning" subtitle="Sum of Achivement" class="border border-warning" />
        </div>
    </div>

    {{-- Map Section (Peta Sebaran Kunjungan vs Realisasi Selling Out & Heatmap) --}}
    <div class="row mb-3 mb-md-4">
        <div class="col-12">
            <div class="card card-custom" id="cardVisitMap">
                <div class="card-header border-0 pt-4 pb-3">
                    <h3 class="card-title align-items-start flex-column mb-0">
                        <span class="card-label font-weight-bolder text-dark font-size-h5">
                            Peta Sebaran Kunjungan vs Realisasi Selling Out
                        </span>
                        <span class="text-muted mt-1 font-weight-bold font-size-xs">
                            Visualisasi Sebaran Titik Kunjungan, Intensitas Heatmap &amp; Rincian Dokter Terkunjungi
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

                    {{-- Floating Inverted Intensity Indicator Card --}}
                    <div class="gmaps-aqi-card">
                        <div class="d-flex justify-content-between align-items-center mb-1">
                            <span class="aqi-card-title">Intensitas Kunjungan (Inverted)</span>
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

    {{-- Table Section (Detail Kunjungan) --}}
    <div class="row">
        <div class="col-12">
            <div class="card card-custom">
                <div class="card-header border-0 pt-4 pb-3">
                    <h3 class="card-title align-items-start flex-column mb-0">
                        <span class="card-label font-weight-bolder text-dark font-size-h5">
                            Detail Kunjungan
                        </span>
                        <span class="text-muted mt-1 font-weight-bold font-size-xs">
                            Per user terdapat tombol (+) untuk membreakdown detail informasi kunjungan
                        </span>
                    </h3>
                </div>
                <div class="card-body pt-0">
                    <div class="table-responsive">
                        <table class="table table-head-custom table-vertical-center table-hover text-nowrap"
                            id="tblVisit">
                            <thead>
                                <tr>
                                    <th style="width: 40px;" class="text-center font-weight-bolder">No</th>
                                    <th class="font-weight-bolder">Periode</th>
                                    <th class="font-weight-bolder">Employee</th>
                                    <th class="font-weight-bolder">Outlet</th>
                                    <th class="font-weight-bolder">User</th>
                                    <th style="width: 50px;" class="text-center font-weight-bolder">Aksi</th>
                                </tr>
                            </thead>
                            <tbody>
                                {{-- Populated via AJAX --}}
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>
    </div>

    {{-- Modal Detail Informasi Kunjungan --}}
    @include('page.visit.modal')
@endsection

@push('scripts')
    <script src="{{ asset('js/datatables.bundle.js') }}"></script>
    <script src="{{ asset('js/leaflet.js') }}"></script>
    <script src="{{ asset('js/leaflet-heat.js') }}?v={{ filemtime(public_path('js/leaflet-heat.js')) }}"></script>
    <script
        src="{{ asset('js/dashboard/date-range-filter.js') }}?v={{ filemtime(public_path('js/dashboard/date-range-filter.js')) }}">
    </script>
    <script>
        window.VisitDetailConfig = {
            initialNik: @json($initialNik ?? ''),
            initialName: @json($anggota->name ?? ''),
            today: @json(date('Y-m-d')),
            routes: {
                data: "{{ route('visit-details.data') }}",
                table: "{{ route('visit-details.table') }}",
                outletLookup: "{{ route('visits.outlet-lookup') }}"
            }
        };
    </script>
    <script src="{{ asset('js/visit/map-shared.js') }}?v={{ filemtime(public_path('js/visit/map-shared.js')) }}"></script>
    <script src="{{ asset('js/visit-detail/index.js') }}?v={{ filemtime(public_path('js/visit-detail/index.js')) }}">
    </script>
@endpush
