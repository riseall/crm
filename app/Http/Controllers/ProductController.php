<?php

namespace App\Http\Controllers;

use App\Models\Mapping;
use App\Models\MPart;
use App\Models\Product;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Yajra\DataTables\Facades\DataTables;

class ProductController extends Controller
{
    // public function __construct()
    // {
    //     $this->middleware('permission:pm-list|pm-create|pm-edit|pm-delete');
    // }

    private function dwhTable(string $table): string
    {
        return DB::connection('db_dwh')->getDatabaseName() . '.' . $table;
    }

    private function authTable(string $table): string
    {
        return DB::connection('mysql')->getDatabaseName() . '.' . $table;
    }

    public function index()
    {
        $stats = Product::query()
            ->selectRaw(
                'COUNT(*) as total_data,
                 SUM(CASE WHEN created_at >= ? THEN 1 ELSE 0 END) as new_data,
                 SUM(CASE WHEN updated_at >= ? AND updated_at < ? THEN 1 ELSE 0 END) as updated_today',
                [now()->subDays(7), today(), today()->addDay()]
            )
            ->first();

        $totalData = (int) ($stats ? $stats->total_data : 0);
        $newData = (int) ($stats ? $stats->new_data : 0);
        $updatedToday = (int) ($stats ? $stats->updated_today : 0);
        $totalProdDist = DB::connection('db_dwh')
            ->table('ph_pt_mstr_dist')
            ->where('dist', '!=', 'Nusindo')
            ->count();

        $coverage = Mapping::active()->where('cov_level_desc', 'PM')->with('user')->get();

        return view('page.product.index', compact('totalData', 'newData', 'totalProdDist', 'updatedToday', 'coverage'));
    }

    public function data()
    {
        $isMysql = DB::connection('db_dwh')->getDriverName() !== 'sqlite';

        $query = Product::query()
            ->leftJoin('ph_pt_mstr as parts', function ($join) use ($isMysql) {
                if ($isMysql) {
                    // Samakan charset utf8mb4 -> latin1 agar join pakai PRIMARY KEY ph_pt_mstr
                    $join->whereRaw('CONVERT(crm_mst_products.pt_ph USING latin1) = parts.pt_part');
                } else {
                    $join->on('crm_mst_products.pt_ph', '=', 'parts.pt_part');
                }
            })
            ->select([
                'crm_mst_products.id',
                'crm_mst_products.pt_ph as c_ph',
                'crm_mst_products.id_coverage',
                DB::raw("COALESCE(parts.pt_desc, '-') as p_desc"),
            ]);

        return DataTables::of($query)
            ->addIndexColumn()
            ->addColumn('action', function ($row) {
                $edit = '<button class="btn btn-sm btn-outline-warning btn-icon mr-2 btn-edit" data-id="' . $row->id . '">
                            <i class="fas fa-edit"></i>
                         </button>';
                $delete = '<button class="btn btn-sm btn-outline-danger btn-icon btn-delete" data-id="' . $row->id . '" data-url="' . route('product.destroy', $row->id) . '">
                               <i class="fas fa-trash"></i>
                           </button>';

                return '<div class="d-flex flex-nowrap justify-content-center align-items-center action-buttons">'
                    . $edit . $delete .
                    '</div>';
            })
            ->rawColumns(['action'])
            ->make(true);
    }

    public function dataDistPM()
    {
        $query = MPart::where('dist', '!=', 'Nusindo')
            ->leftJoin(DB::raw($this->dwhTable('crm_mst_products') . ' as crm_mst_products'), function ($join) {
                $join->on('v_pt_mstr_dist.pt_ph', '=', 'crm_mst_products.pt_ph')
                    ->whereNull('crm_mst_products.deleted_at');
            })
            ->leftJoin(DB::raw($this->dwhTable('crm_mst_mappings') . ' as crm_mst_mappings'), function ($join) {
                $join->on('crm_mst_products.id_coverage', '=', 'crm_mst_mappings.id_coverage')
                    ->whereNull('crm_mst_mappings.deleted_at')
                    ->where('crm_mst_mappings.is_active', true);
            })
            ->leftJoin(DB::raw($this->authTable('users') . ' as users'), 'crm_mst_mappings.cov_nik', '=', 'users.nik')
            ->select([
                'v_pt_mstr_dist.pt_dist as c_dist',
                'v_pt_mstr_dist.pt_ph as c_ph',
                'v_pt_mstr_dist.pt_desc as p_desc',
                'v_pt_mstr_dist.dist',
                'v_pt_mstr_dist.pilar_sub as pilar',
                'crm_mst_mappings.id_coverage as cov',
                DB::raw("COALESCE(crm_mst_mappings.cov_nik, '-') as cov_pm"),
                DB::raw("COALESCE(users.name, '-') as nama_pm"),
            ]);

        return DataTables::of($query)
            ->addIndexColumn()
            ->make(true);
    }

    // Ambil produk dari ph_pt_mstr (HRMS) untuk dropdown
    public function getProduk(Request $request)
    {
        $search = $request->get('q', '');
        $produk = DB::connection('db_dwh')
            ->table('ph_pt_mstr')
            ->where(function ($q) use ($search) {
                $q->where('pt_part', 'like', "%$search%")
                    ->orWhere('pt_desc', 'like', "%$search%");
            })
            ->select('pt_part as id', DB::raw("CONCAT(pt_part, ' - ', COALESCE(pt_desc, '')) as text"))
            ->limit(30)
            ->get();

        return response()->json(['results' => $produk]);
    }

    public function store(Request $request)
    {
        $request->validate([
            'pt_ph'       => 'required|string',
            'id_coverage' => 'required|string|exists:db_dwh.crm_mst_mappings,id_coverage',
        ]);

        $product = Product::withTrashed()
            ->where('pt_ph', $request->pt_ph)
            ->where('id_coverage', $request->id_coverage)
            ->first();

        if ($product && ! $product->trashed()) {
            return response()->json(['success' => false, 'message' => 'Produk ini sudah di-assign ke coverage tersebut.'], 422);
        }

        if ($product && $product->trashed()) {
            $product->restore();
            $product->update([
                'needs_replacement' => false,
            ]);

            return response()->json(['success' => true, 'message' => 'PM berhasil ditambahkan kembali.']);
        }

        Product::create([
            'pt_ph'       => $request->pt_ph,
            'id_coverage' => $request->id_coverage,
            'needs_replacement' => false,
        ]);

        return response()->json(['success' => true, 'message' => 'PM berhasil ditambahkan.']);
    }

    public function show($id)
    {
        $product = Product::findOrFail($id);
        $part = DB::connection('db_dwh')
            ->table('ph_pt_mstr')
            ->select('pt_part as pt_ph', 'pt_desc')
            ->where('pt_part', $product->pt_ph)
            ->first();

        $payload = $product->toArray();
        $payload['mpart'] = $part;

        return response()->json($payload);
    }

    public function update(Request $request, $id)
    {
        $request->validate([
            'pt_ph'       => 'required|string',
            'id_coverage' => 'required|string|exists:db_dwh.crm_mst_mappings,id_coverage',
        ]);

        Product::findOrFail($id)->update([
            'pt_ph'       => $request->pt_ph,
            'id_coverage' => $request->id_coverage,
            'needs_replacement' => false,
        ]);

        return response()->json(['success' => true, 'message' => 'PM berhasil diupdate.']);
    }

    public function destroy($id)
    {
        $product = Product::withTrashed()->findOrFail($id);

        if ($product->trashed()) {
            throw ValidationException::withMessages([
                'id' => 'PM ini sudah dihapus.',
            ]);
        }

        $product->delete();

        return response()->json(['success' => true, 'message' => 'PM berhasil dihapus.']);
    }
}
