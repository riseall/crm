<?php

return [
    /*
    |--------------------------------------------------------------------------
    | CRM Standard Roles
    |--------------------------------------------------------------------------
    | Daftar seluruh role resmi CRM.
    */
    'roles' => [
        'Super Admin',
        'Admin IT',
        'Marketing Insight',
        'General Manager',
        'Regional Manager',
        'Product Manager',
        'Demand Planner',
        'Senior Area Manager',
        'Area Manager',
        'Medical Representative',
        'Sales Representative',
        'Direksi',
    ],

    /*
    |--------------------------------------------------------------------------
    | CRM Standard Permissions
    |--------------------------------------------------------------------------
    | Daftar seluruh permission fitur sesuai User Access Matriks.
    */
    'permissions' => [
        'view-performance-overview' => 'Performance Overview',
        'view-selling-in'           => 'Performance Selling In',
        'view-selling-out'          => 'Performance Selling Out',
        'view-outlet-transaksi'     => 'Monitoring Outlet Transaksi',
        'view-kunjungan-realisasi'  => 'Monitoring Kunjungan Vs Realisasi Selling Out',
        'view-detail-kunjungan'     => 'Monitoring Detail Kunjungan',
        'view-stock'                => 'Monitoring Stock GPJ dan Cabang',
        'view-data-master'          => 'Data Master',
        'manage-data-master'        => 'Input Data / Maintenance Data Master',
    ],

    /*
    |--------------------------------------------------------------------------
    | Initial Role-Permissions Matrix
    |--------------------------------------------------------------------------
    | Pemetaan hak akses role ke permission sesuai User Access Matriks.
    */
    'matrix' => [
        'Super Admin' => [
            'view-performance-overview',
            'view-selling-in',
            'view-selling-out',
            'view-outlet-transaksi',
            'view-kunjungan-realisasi',
            'view-detail-kunjungan',
            'view-stock',
            'view-data-master',
            'manage-data-master',
        ],
        'Admin IT' => [
            'view-performance-overview',
            'view-selling-in',
            'view-selling-out',
            'view-outlet-transaksi',
            'view-kunjungan-realisasi',
            'view-detail-kunjungan',
            'view-stock',
            'view-data-master',
            'manage-data-master',
        ],
        'Marketing Insight' => [
            'view-performance-overview',
            'view-selling-in',
            'view-selling-out',
            'view-outlet-transaksi',
            'view-kunjungan-realisasi',
            'view-detail-kunjungan',
            'view-stock',
            'view-data-master',
            'manage-data-master',
        ],
        'Direksi' => [
            'view-performance-overview',
            'view-selling-in',
            'view-selling-out',
            'view-outlet-transaksi',
            'view-kunjungan-realisasi',
            'view-detail-kunjungan',
            'view-stock',
        ],
        'General Manager' => [
            'view-performance-overview',
            'view-selling-in',
            'view-selling-out',
            'view-outlet-transaksi',
            'view-kunjungan-realisasi',
            'view-detail-kunjungan',
            'view-stock',
        ],
        'Regional Manager' => [
            'view-performance-overview',
            'view-selling-in',
            'view-selling-out',
            'view-outlet-transaksi',
            'view-kunjungan-realisasi',
            'view-detail-kunjungan',
            'view-stock',
        ],
        'Product Manager' => [
            'view-performance-overview',
            'view-selling-in',
            'view-selling-out',
            'view-outlet-transaksi',
            'view-kunjungan-realisasi',
            'view-detail-kunjungan',
            'view-stock',
        ],
        'Demand Planner' => [
            'view-performance-overview',
            'view-selling-in',
            'view-selling-out',
            'view-outlet-transaksi',
            'view-kunjungan-realisasi',
            'view-detail-kunjungan',
            'view-stock',
        ],
        'Senior Area Manager' => [
            'view-selling-out',
            'view-outlet-transaksi',
            'view-kunjungan-realisasi',
            'view-detail-kunjungan',
            'view-stock',
        ],
        'Area Manager' => [
            'view-selling-out',
            'view-outlet-transaksi',
            'view-kunjungan-realisasi',
            'view-detail-kunjungan',
            'view-stock',
        ],
        'Medical Representative' => [
            'view-selling-out',
            'view-outlet-transaksi',
            'view-kunjungan-realisasi',
            'view-detail-kunjungan',
            'view-stock',
        ],
        'Sales Representative' => [
            'view-selling-out',
            'view-outlet-transaksi',
            'view-kunjungan-realisasi',
            'view-detail-kunjungan',
            'view-stock',
        ],
    ],
];
