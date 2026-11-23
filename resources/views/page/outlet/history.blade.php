@extends('layouts.app', ['title' => 'Monitoring Outlet Transaksi'])

@section('content')
    {{-- Filter Bar Component --}}
    <x-filter-bar title="Monitoring Outlet Transaksi"
        subtitle="<span class='text-danger font-weight-bolder'>*Data yang ditampilkan merupakan data YTD</span>"
        icon="fa-store" :show-pilar="false" :show-distributor="true" :distributors="$filterOptions['distributors']" :show-divisi="true" :divisis="$filterOptions['divisis']"
        :show-segment="true" :segments="$filterOptions['segments']" :show-region="true" :regions="$filterOptions['regions']" :show-kota="true" :kotas="$filterOptions['kotas']"
        :show-product="true" :products="$filterOptions['products']" :show-reset="true" id-distributor="filter_distributor" id-divisi="filter_divisi"
        id-segment="filter_segment" id-region="filter_region" id-kota="filter_kota" id-product="filter_product"
        id-apply="btnApplyMonitoringFilter" id-reset="btnResetMonitoringFilter" />

    {{-- 2 KPI Cards using <x-stat-card> native theme --}}
    <div class="row mb-3 mb-md-4">
        <div class="col-12 col-md-6 mb-3 mb-md-0">
            <x-stat-card title="OUTLET TRANSAKSI YTD 2026" value="-" value-id="kpiOtrVal" subtitle="-"
                subtitle-id="kpiOtrGrowth" icon="fas fa-store" color="primary" />
        </div>
        <div class="col-12 col-md-6 mb-0">
            <x-stat-card title="REALISASI YTD 2026" value="-" value-id="kpiRealVal" subtitle="-"
                subtitle-id="kpiRealGrowth" icon="fas fa-coins" color="success" />
        </div>
    </div>

    {{-- Line Chart Time Series (Bulanan) --}}
    <div class="card card-custom mb-3 mb-md-4">
        <div class="card-header border-0 pt-4 pb-0">
            <div class="card-title">
                <h3 class="card-label font-weight-bolder text-dark font-size-h5">Outlet Transaksi</h3>
            </div>
        </div>
        <div class="card-body pt-2 pb-4">
            <div id="chartOutletTransaksi" style="min-height: 280px;"></div>
        </div>
    </div>

    {{-- 2 Breakdown Charts Side-by-Side --}}
    <div class="row mb-3 mb-md-4">
        <div class="col-12 col-lg-6 mb-3 mb-lg-0">
            <div class="card card-custom gutter-b h-100 mb-0">
                <div class="card-header border-0 pt-4 pb-0">
                    <div class="card-title">
                        <h3 class="card-label font-weight-bolder text-dark font-size-h6">by Distributor</h3>
                    </div>
                </div>
                <div class="card-body pt-2 pb-4 d-flex justify-content-center align-items-center">
                    <div id="chartByDistributor" style="width: 100%; min-height: 280px;"></div>
                </div>
            </div>
        </div>
        <div class="col-12 col-lg-6 mb-0">
            <div class="card card-custom gutter-b h-100 mb-0">
                <div class="card-header border-0 pt-4 pb-0">
                    <div class="card-title">
                        <h3 class="card-label font-weight-bolder text-dark font-size-h6">by Segment</h3>
                    </div>
                </div>
                <div class="card-body pt-2 pb-4">
                    <div id="chartBySegment" style="min-height: 280px;"></div>
                </div>
            </div>
        </div>
    </div>

    {{-- 2 Tables Side-by-Side via <x-datatable-card> --}}
    <div class="row mb-3 mb-md-4">
        {{-- Tabel Class Outlet --}}
        <div class="col-12 col-xl-4 mb-3 mb-xl-0">
            <x-datatable-card class="h-100 mb-0" title="Class Outlet" subtitle="Klasifikasi Outlet (Existing, NO, LO)"
                table-id="tblClassOutlet" table-class="table table-separate table-head-custom table-checkable table-sm"
                :load-assets="false">
                <x-slot name="toolbar">
                    <div class="class-outlet-switcher" role="group" aria-label="Class Filter">
                        <button type="button" class="class-tab-btn active" data-class="Existing">Existing</button>
                        <button type="button" class="class-tab-btn" data-class="NO">NO</button>
                        <button type="button" class="class-tab-btn" data-class="LO">LO</button>
                    </div>
                </x-slot>
                <th>Outlet</th>
                {{-- <th class="text-center">Class Outlet</th> --}}
            </x-datatable-card>
        </div>

        {{-- Tabel OTR by Segment --}}
        <div class="col-12 col-xl-8 mb-0">
            <x-datatable-card class="h-100 mb-0" title="Tabel OTR" subtitle="Ringkasan OTR & Realisasi per Segment"
                table-id="tblOtrSegment"
                table-class="table table-separate table-head-custom table-checkable table-sm text-nowrap"
                :load-assets="false">
                <th>Segment</th>
                <th class="text-center">OTR 2025</th>
                <th class="text-center">OTR 2026</th>
                <th class="text-center">Growth OTR</th>
                <th class="text-right">Real 2025</th>
                <th class="text-right">Real 2026</th>
                <th class="text-center">Growth Real</th>
                <x-slot name="footer">
                    <tr id="tfootOtrSegment" class="font-weight-bolder bg-light"></tr>
                </x-slot>
            </x-datatable-card>
        </div>
    </div>
@endsection

@push('styles')
    <style>
        /* Modern Segmented Pill Control for Class Filter */
        .class-outlet-switcher {
            display: inline-flex;
            align-items: center;
            background: #F3F6F9;
            padding: 3px;
            border-radius: 6px;
            border: 1px solid #E4E6EF;
        }

        .class-outlet-switcher .class-tab-btn {
            border: none;
            background: transparent;
            color: #7E8299;
            font-size: 0.78rem;
            font-weight: 700;
            padding: 4px 14px;
            border-radius: 4px;
            transition: all 0.2s ease;
            cursor: pointer;
            line-height: 1.4;
            outline: none !important;
        }

        .class-outlet-switcher .class-tab-btn:hover:not(.active) {
            color: #3699FF;
            background: rgba(54, 153, 255, 0.08);
        }

        .class-outlet-switcher .class-tab-btn.active {
            background-color: #3699FF;
            color: #ffffff;
            box-shadow: 0 2px 6px rgba(54, 153, 255, 0.35);
        }

        /* Tidy layout for Class Outlet & OTR Segment Table */
        #tblClassOutlet_wrapper .dataTables_filter {
            margin-bottom: 0.6rem;
        }

        #tblClassOutlet_wrapper .dataTables_filter input {
            height: 32px !important;
            font-size: 0.8rem !important;
            border-radius: 5px !important;
            border: 1px solid #E4E6EF !important;
            padding: 3px 12px !important;
            width: 190px !important;
            box-shadow: none !important;
            background-color: #FDFDFD !important;
            transition: border-color 0.15s ease-in-out;
        }

        #tblClassOutlet_wrapper .dataTables_filter input:focus {
            border-color: #3699FF !important;
            background-color: #FFFFFF !important;
            outline: none;
        }

        #tblClassOutlet_wrapper .dataTables_info {
            font-size: 0.75rem !important;
            color: #7E8299 !important;
            padding-top: 0 !important;
            line-height: 1.5 !important;
        }

        #tblClassOutlet_wrapper .dataTables_paginate {
            margin: 0 !important;
        }

        #tblClassOutlet_wrapper .dataTables_paginate .pagination {
            margin: 0 !important;
            gap: 2px !important;
        }

        #tblClassOutlet_wrapper .dataTables_paginate .page-link {
            font-size: 0.72rem !important;
            min-width: 24px !important;
            height: 24px !important;
            padding: 2px 6px !important;
            line-height: 18px !important;
            border-radius: 3px !important;
        }

        #tblClassOutlet td,
        #tblClassOutlet th {
            padding: 6px 10px !important;
            vertical-align: middle !important;
        }

        #tblOtrSegment td,
        #tblOtrSegment th {
            padding: 6px 8px !important;
            vertical-align: middle !important;
            font-size: 0.8rem !important;
        }
    </style>
@endpush

@push('scripts')
    <script>
        window.MonitoringOutletConfig = {
            routes: {
                summary: "{{ route('outlet.history.summary') }}",
                classData: "{{ route('outlet.history.class_data') }}",
            }
        };
    </script>
    <script src="{{ asset('js/outlet/history.js') }}?v={{ filemtime(public_path('js/outlet/history.js')) }}"></script>
@endpush
