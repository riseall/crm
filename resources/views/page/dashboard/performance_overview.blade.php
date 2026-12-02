@extends('layouts.app', ['title' => 'Performance Overview'])

@section('content')
    {{-- ================= SECTION 1 & 2: SELLING OUT & SELLING IN ================= --}}
    @php
        $salesSections = [['key' => 'so', 'title' => 'Selling Out'], ['key' => 'si', 'title' => 'Selling In']];
    @endphp

    @foreach ($salesSections as $sec)
        @php $key = $sec['key']; @endphp

        <div class="section-divider {{ $loop->first ? 'mt-0' : 'mt-4 mt-lg-5' }} mb-3">
            <span class="section-divider-title">{{ $sec['title'] }}</span>
            <span id="{{ $key }}SectionStatus" class="text-muted font-size-sm text-nowrap">
                <span class="spinner-border spinner-border-sm text-primary mr-1" role="status" aria-hidden="true"></span>Memuat...
            </span>
            <div class="section-divider-bar"></div>
        </div>
        <div id="{{ $key }}ErrorAlert" class="alert alert-light-danger text-danger d-none mb-3 py-2 px-3 font-size-sm" role="alert"></div>

        {{-- 4 KPI Cards via <x-stat-card> native theme --}}
        <div class="row mb-3 mb-md-4">
            <div class="col-12 col-sm-6 col-xl-3 mb-3 mb-xl-0">
                <x-stat-card title="NETTO YTD" value="-" value-id="{{ $key }}_netto_ytd" subtitle="Realisasi YTD"
                    icon="fas fa-coins" color="primary" />
            </div>
            <div class="col-12 col-sm-6 col-xl-3 mb-3 mb-xl-0">
                <x-stat-card title="ACH YTD" value="-" value-id="{{ $key }}_ach_ytd"
                    subtitle="Pencapaian vs TOP YTD" icon="fas fa-bullseye" color="info" />
            </div>
            <div class="col-12 col-sm-6 col-xl-3 mb-3 mb-sm-0">
                <x-stat-card title="NETTO MTD" value="-" value-id="{{ $key }}_netto_mtd"
                    subtitle="Realisasi MTD" icon="fas fa-calendar-check" color="success" />
            </div>
            <div class="col-12 col-sm-6 col-xl-3 mb-0">
                <x-stat-card title="ACH MTD" value="-" value-id="{{ $key }}_ach_mtd"
                    subtitle="Pencapaian vs TOP MTD" icon="fas fa-chart-line" color="warning" />
            </div>
        </div>

        {{-- 2 Line Charts Side-by-Side (YTD vs MTD) --}}
        <div class="row mb-3 mb-md-4">
            <div class="col-12 col-lg-6 mb-3 mb-lg-0">
                <div class="card card-custom h-100">
                    <div class="card-header">
                        <div class="card-title">
                            <h3 class="card-label font-size-h5">Tren YTD (Bulanan)</h3>
                        </div>
                    </div>
                    <div class="card-body pt-2 pb-2 px-4">
                        <div id="{{ $key }}ChartYtd" style="min-height: 250px;"></div>
                    </div>
                </div>
            </div>
            <div class="col-12 col-lg-6">
                <div class="card card-custom h-100">
                    <div class="card-header">
                        <div class="card-title">
                            <h3 class="card-label font-size-h5">{{ $key === 'so' ? 'Tren MTD (Harian Kumulatif)' : 'Tren MTD (Harian)' }}</h3>
                        </div>
                    </div>
                    <div class="card-body pt-2 pb-2 px-4">
                        <div id="{{ $key }}ChartMtd" style="min-height: 250px;"></div>
                    </div>
                </div>
            </div>
        </div>

        {{-- 2 Tables Side-by-Side via <x-datatable-card> (YTD vs MTD) --}}
        <div class="row mb-4 mb-lg-5">
            <div class="col-12 col-lg-6 mb-3 mb-lg-0">
                <x-datatable-card class="h-100 mb-0" title="Ringkasan YTD" table-id="{{ $key }}TableYtd"
                    table-class="table-separate table-head-custom table-checkable" :load-assets="false">
                    <th class="text-left">PILAR</th>
                    <th class="text-right">REALISASI</th>
                    <th class="text-right">TOP</th>
                    <th class="text-right">ACH</th>
                    <x-slot name="footer">
                        <tr id="{{ $key }}TableYtdFoot"></tr>
                    </x-slot>
                </x-datatable-card>
            </div>

            <div class="col-12 col-lg-6">
                <x-datatable-card class="h-100 mb-0" title="Ringkasan MTD" table-id="{{ $key }}TableMtd"
                    table-class="table-separate table-head-custom table-checkable" :load-assets="false">
                    <th class="text-left">PILAR</th>
                    <th class="text-right">REALISASI</th>
                    <th class="text-right">TOP</th>
                    <th class="text-right">ACH</th>
                    <x-slot name="footer">
                        <tr id="{{ $key }}TableMtdFoot"></tr>
                    </x-slot>
                </x-datatable-card>
            </div>
        </div>
    @endforeach

    {{-- ================= SECTION 3: STOCK GPJ-CABANG ================= --}}
    <div class="section-divider mt-4 mt-lg-5 mb-3">
        <span class="section-divider-title">Stock GPJ-Cabang</span>
        <span id="stockSectionStatus" class="text-muted font-size-sm text-nowrap">
            <span class="spinner-border spinner-border-sm text-primary mr-1" role="status" aria-hidden="true"></span>Memuat...
        </span>
        <div class="section-divider-bar"></div>
    </div>
    <div id="stockErrorAlert" class="alert alert-light-danger text-danger d-none mb-3 py-2 px-3 font-size-sm" role="alert"></div>

    {{-- Top Full-Width Line Chart: STOCK GPJ vs STOCK CABANG --}}
    <div class="card card-custom mb-3 mb-md-4">
        <div class="card-header">
            <div class="card-title">
                <h3 class="card-label font-size-h5">Tren Stock GPJ vs Stock Cabang (Bulanan)</h3>
            </div>
        </div>
        <div class="card-body pt-2 pb-2 px-4">
            <div id="stockChartMonthly" style="min-height: 250px;"></div>
        </div>
    </div>

    <p class="font-size-sm text-danger font-weight-bold mb-3">
        Noted: Stock yang ditampilkan pada tabel adalah stock terakhir
        <span id="stockLastUpdatedNote" class="text-muted font-weight-normal ml-1"></span>
    </p>

    {{-- Bottom Split: Distributor MTD Table (Left) + Warning ED Berjalan (Right) --}}
    <div class="row align-items-stretch mb-5">
        <div class="col-12 col-lg-6 mb-3 mb-lg-0">
            <x-datatable-card class="h-100 mb-0" title="Stock MTD per Distributor" table-id="stockTableMtd"
                table-class="table-separate table-head-custom table-checkable" :load-assets="false">
                <th class="text-left">DISTRIBUTOR</th>
                <th class="text-right">UNIT</th>
                <th class="text-right">VALUE HJP</th>
                <th class="text-right" title="Indeks Stock = Average Penjualan SO 3 Bulan (Netto) / Stock Terakhir (HJP)">
                    IDX</th>
                <x-slot name="footer">
                    <tr id="stockTableMtdFoot"></tr>
                </x-slot>
            </x-datatable-card>
        </div>

        <div class="col-12 col-lg-6">
            <div class="card card-custom h-100 mb-0">
                <div class="card-header">
                    <div class="card-title">
                        <h3 class="card-label font-size-h5">
                            <i class="fas fa-exclamation-triangle text-warning mr-2"></i>Warning ED
                        </h3>
                    </div>
                </div>
                <div class="card-body d-flex flex-column justify-content-center">
                    <div class="sk-warning-bar" role="status" aria-live="polite">
                        <div class="sk-warning-label">
                            <i class="fas fa-exclamation-triangle mr-2 text-white"></i>Stok ED
                        </div>
                        <div class="sk-warning-viewport">
                            <div class="sk-warning-track" id="stockWarningTrack">
                                <div class="sk-warning-group px-3">
                                    <span class="font-size-sm text-muted">Memuat peringatan stok&hellip;</span>
                                </div>
                            </div>
                        </div>
                    </div>

                    <div id="poWarningBadges" class="d-flex flex-wrap align-items-center justify-content-center mt-4">
                    </div>
                </div>
            </div>
        </div>
    </div>
@endsection

@push('styles')
    <link rel="stylesheet"
        href="{{ asset('css/dashboard/stock.css') }}?v={{ filemtime(public_path('css/dashboard/stock.css')) }}" />
@endpush

@push('scripts')
    <script>
        window.PerformanceOverviewConfig = {
            routes: {
                data: "{{ route('performance-overview.data') }}",
            },
            defaultYear: {{ (int) ($selectedYear ?? now()->year) }},
            defaultMonth: {{ (int) ($selectedMonth ?? now()->month) }},
        };
    </script>
    <script
        src="{{ asset('js/dashboard/1_helper_rupiah.js') }}?v={{ filemtime(public_path('js/dashboard/1_helper_rupiah.js')) }}">
    </script>
    <script
        src="{{ asset('js/dashboard/performance-overview.js') }}?v={{ filemtime(public_path('js/dashboard/performance-overview.js')) }}">
    </script>
@endpush
