<?php

use App\Http\Controllers\DashboardController;
use App\Http\Controllers\MappingController;
use App\Http\Controllers\OutletController;
use App\Http\Controllers\OutletExportController;
use App\Http\Controllers\OutletPerformanceController;
use App\Http\Controllers\PerformanceOverviewController;
use App\Http\Controllers\ProductController;
use App\Http\Controllers\SelloutAdjustmentController;
use App\Http\Controllers\SellingInController;
use App\Http\Controllers\SimulationController;
use App\Http\Controllers\StockController;
use App\Http\Controllers\TopMarketingController;
use App\Http\Controllers\UserController;
use App\Http\Controllers\VisitController;
use App\Http\Controllers\VisitDetailController;
use App\Notifications\CoverageNeedsReplacementNotification;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Web Routes
|--------------------------------------------------------------------------
|
| Here is where you can register web routes for your application. These
| routes are loaded by the RouteServiceProvider within a group which
| contains the "web" middleware group. Now create something great!
|
*/

// Route::get('/', function () {
//     return redirect()->route('login');
// });

Route::redirect('/', 'login');

Route::middleware('auth')->group(function () {
    Route::middleware(['permission:view-performance-overview'])
        ->prefix('performance-overview')
        ->name('performance-overview.')
        ->group(function () {
            Route::get('/',     [PerformanceOverviewController::class, 'index'])->name('index');
            Route::get('/data', [PerformanceOverviewController::class, 'data'])->name('data');
        });
    // Dashboard
    // Route::get('/dashboard', function () {
    //     return view('dashboard');
    // })->name('dashboard');

    Route::middleware(['permission:view-selling-out'])->prefix('dashboard')->name('dashboard.')->group(function () {
        Route::get('/',                  [DashboardController::class, 'index'])->name('index');
        Route::get('/consolidated-data', [DashboardController::class, 'getConsolidatedData'])->name('consolidated');
        Route::get('/chart/bulan',       [DashboardController::class, 'getChartPerBulan'])->name('chart.bulan');
        Route::get('/drilldown',         [DashboardController::class, 'getDrillDown'])->name('drilldown');
        Route::get('/chart/race',        [DashboardController::class, 'getChartRace'])->name('chart.race');
        Route::get('/table/anggota',     [DashboardController::class, 'getTableAnggota'])->name('table.anggota');
        Route::get('/table/achievement', [DashboardController::class, 'getTableAchievement'])->name('table.achievement');
        Route::get('/table/outlet',      [DashboardController::class, 'getTableOutlet'])->name('table.outlet');
        Route::get('/anggota/{nik}',     [DashboardController::class, 'detailAnggota'])
            ->name('anggota.detail');
    });

    // Performance Outlet (Not part of Data Master, accessible by Direksi)
    Route::middleware(['permission:view-outlet-transaksi'])->prefix('outlet')->name('outlet.')->group(function () {
        Route::get('/history', [OutletPerformanceController::class, 'index'])->name('history');
        Route::get('/history/summary', [OutletPerformanceController::class, 'summary'])->name('history.summary');
        Route::get('/history/class-data', [OutletPerformanceController::class, 'classData'])->name('history.class_data');
        Route::get('/history/data', [OutletPerformanceController::class, 'data'])->name('history.data');
    });

    // Simulation Role Switcher
    Route::prefix('simulation')->name('simulation.')->group(function () {
        Route::post('/role', [SimulationController::class, 'switchRole'])->name('switch');
        Route::post('/coverage', [SimulationController::class, 'switchCoverage'])->name('switch_coverage');
        Route::post('/reset', [SimulationController::class, 'resetRole'])->name('reset');
    });

    // Data Master (Restricted to specific permissions)
    Route::middleware(['permission:view-data-master'])->group(function () {
        // Roles & Permissions Management UI (Restricted to manage-data-master)
        Route::middleware(['permission:manage-data-master'])->prefix('roles-permissions')->name('roles-permissions.')->group(function () {
            Route::get('/', [\App\Http\Controllers\RolePermissionController::class, 'index'])->name('index');
            Route::post('/', [\App\Http\Controllers\RolePermissionController::class, 'update'])->name('update');
            Route::post('/role/{role}', [\App\Http\Controllers\RolePermissionController::class, 'updateRole'])->name('update-role');
            Route::post('/role', [\App\Http\Controllers\RolePermissionController::class, 'storeRole'])->name('role.store');
            Route::delete('/role/{role}', [\App\Http\Controllers\RolePermissionController::class, 'destroyRole'])->name('role.destroy');
        });

        // Users
        Route::prefix('users')->name('users.')->group(function () {
            Route::get('/', [UserController::class, 'index'])->name('index');
            Route::post('/', [UserController::class, 'store'])->name('store');
            Route::put('/{user}', [UserController::class, 'update'])->name('update');
            Route::delete('/{user}', [UserController::class, 'destroy'])->name('destroy');
            Route::get('/data', [UserController::class, 'getData'])->name('data');
        });

        // Mapping Coverage
        Route::prefix('mapping')->name('mapping.')->group(function () {
            Route::get('/', [MappingController::class, 'index'])->name('index');
            Route::get('/data', [MappingController::class, 'getData'])->name('data');
            Route::get('/anggota', [MappingController::class, 'getAnggota'])->name('anggota');
            Route::get('/lookup-coverage', [MappingController::class, 'lookupByCoverage'])->name('lookup.coverage');
            Route::post('/', [MappingController::class, 'store'])->name('store');
            Route::get('/{id}', [MappingController::class, 'show'])->name('show');
            Route::put('/{id}', [MappingController::class, 'update'])->name('update');
            Route::patch('/{id}/toggle', [MappingController::class, 'toggleActive'])->name('toggle');
            Route::delete('/{id}', [MappingController::class, 'destroy'])->name('destroy');
        });

        // Product
        Route::prefix('product')->name('product.')->group(function () {
            Route::get('/', [ProductController::class, 'index'])->name('index');
            Route::get('/data', [ProductController::class, 'data'])->name('data');
            Route::get('/data/dist', [ProductController::class, 'dataDistPM'])->name('dataDist');
            Route::get('/produk', [ProductController::class, 'getProduk'])->name('produk');
            Route::post('/', [ProductController::class, 'store'])->name('store');
            Route::get('/{id}', [ProductController::class, 'show'])->name('show');
            Route::put('/{id}', [ProductController::class, 'update'])->name('update');
            Route::delete('/{id}', [ProductController::class, 'destroy'])->name('destroy');
        });

        // Top Marketing
        Route::prefix('top-marketing')->name('top-marketing.')->group(function () {
            Route::get('/', [TopMarketingController::class, 'index'])->name('index');
            Route::get('/data', [TopMarketingController::class, 'data'])->name('data');
            Route::post('/upload', [TopMarketingController::class, 'upload'])->name('upload');
        });

        // Outlet (Data Master)
        Route::prefix('outlet')->name('outlet.')->group(function () {
            Route::get('/', [OutletController::class, 'index'])->name('index');
            Route::get('/data', [OutletController::class, 'data'])->name('data');
            Route::get('/outlet', [OutletController::class, 'getOutlet'])->name('outlet');
            Route::get('/coverage', [OutletController::class, 'getCoverage'])->name('coverage');
            Route::get('/outlet-by-coverage/{coverageId}', [OutletController::class, 'getOutletByCoverage'])->name('outlet.by.coverage');
            Route::get('/unmapped-sellout/data', [OutletController::class, 'unmappedSelloutData'])->name('unmapped.data');
            Route::post('/unmapped-sellout/map', [OutletController::class, 'mapUnmappedSellout'])->name('unmapped.map');
            Route::get('/unmapped-sellout/stats', [OutletController::class, 'unmappedSelloutStats'])->name('unmapped.stats');
            Route::get('/unmapped-sellout/export', [OutletExportController::class, 'exportUnmappedMaster'])->name('unmapped.export');
            Route::get('/uncovered-pilar/data', [OutletController::class, 'uncoveredPilarData'])->name('uncovered.data');
            Route::post('/uncovered-pilar/assign', [OutletController::class, 'assignPilarCoverage'])->name('uncovered.assign');
            Route::post('/', [OutletController::class, 'store'])->name('store');
            Route::get('/{id}', [OutletController::class, 'show'])->name('show');
            Route::put('/{id}', [OutletController::class, 'update'])->name('update');
            Route::post('/bulk-update', [OutletController::class, 'bulkUpdateCoverage'])->name('bulk.update');
            Route::delete('/{id}', [OutletController::class, 'destroy'])->name('destroy');
        });

        // Sellout Adjustment
        Route::prefix('sellout-adjustment')->name('sellout-adjustment.')->group(function () {
            Route::get('/', [SelloutAdjustmentController::class, 'index'])->name('index');
            Route::get('/data', [SelloutAdjustmentController::class, 'data'])->name('data');
            Route::get('/stats', [SelloutAdjustmentController::class, 'stats'])->name('stats');
            Route::get('/products', [SelloutAdjustmentController::class, 'getProductOptions'])->name('products');
            Route::put('/{id}', [SelloutAdjustmentController::class, 'updateSingle'])->name('update-single');
            Route::post('/bulk-update', [SelloutAdjustmentController::class, 'updateBulk'])->name('update-bulk');
        });
    });

    // Selling In
    Route::middleware(['permission:view-selling-in'])->prefix('selling-in')->name('selling-in.')->group(function () {
        Route::get('/', [SellingInController::class, 'index'])->name('index');
        Route::post('summary',      [SellingInController::class, 'getSummaryCards'])->name('summary');
        Route::post('chart/hari',   [SellingInController::class, 'getChartPerHari'])->name('chart.hari');
        Route::post('chart/bulan',  [SellingInController::class, 'getChartPerBulan'])->name('chart.bulan');
        Route::post('chart/pilar',  [SellingInController::class, 'getChartPerPilar'])->name('chart.pilar');
        Route::post('top-pm',       [SellingInController::class, 'getTopPm'])->name('top-pm');
        Route::post('top-produk',   [SellingInController::class, 'getTopProduk'])->name('top-produk');
        Route::post('table',        [SellingInController::class, 'getTableDetail'])->name('table');
        Route::get('pm-lookup',     [SellingInController::class, 'getPmLookup'])->name('pm-lookup');
    });

    //Stock
    Route::middleware(['permission:view-stock'])->prefix('stock')->name('stock.')->group(function () {
        Route::get('/',  [StockController::class, 'index'])->name('index');

        Route::prefix('api')->name('api.')->group(function () {
            Route::post('dashboard',         [StockController::class, 'getDashboard'])->name('dashboard');
            Route::post('table',              [StockController::class, 'getTableDetail'])->name('table');
            Route::get('filter-options',      [StockController::class, 'getFilterOptions'])->name('filter-options');
        });
    });

    // Visit & Heatmap
    Route::middleware(['permission:view-kunjungan-realisasi'])->prefix('visits')->name('visits.')->group(function () {
        Route::get('/', [VisitController::class, 'index'])->name('index');
        Route::get('/data', [VisitController::class, 'getVisitData'])->name('data');
        Route::get('/data-by-sales', [VisitController::class, 'getVisitDataBySales'])->name('data-by-sales');
        Route::get('/detail-doctors', [VisitController::class, 'getDoctorVisitDetails'])->name('detail-doctors');
        Route::get('/outlet-lookup', [VisitController::class, 'getOutletLookup'])->name('outlet-lookup');
    });

    // Monitoring Detail Kunjungan (Menu Baru)
    Route::middleware(['permission:view-detail-kunjungan'])->prefix('visit-details')->name('visit-details.')->group(function () {
        Route::get('/', [VisitDetailController::class, 'index'])->name('index');
        Route::get('/data', [VisitDetailController::class, 'getData'])->name('data');
    });

    Route::post('/notifications/coverage/read', function () {
        $user = request()->user();
        $alertSignature = request()->input('coverage_alert_signature');

        if ($user) {
            $user->notifications()
                ->where('type', CoverageNeedsReplacementNotification::class)
                ->whereNull('read_at')
                ->update(['read_at' => now()]);
        }

        if ($alertSignature) {
            session(['coverage_alert_signature' => $alertSignature]);
        }

        return back()->with('status', 'Notifikasi coverage sudah ditandai dibaca.');
    })->name('notifications.coverage.read');
});
