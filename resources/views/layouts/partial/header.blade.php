<div id="kt_header" class="header header-fixed">
    <!--begin::Container-->
    <div class="container-fluid d-flex align-items-stretch justify-content-between">
        <!--begin::Header Menu Wrapper-->
        <div class="header-menu-wrapper header-menu-wrapper-left" id="kt_header_menu_wrapper">
        </div>
        <!--end::Header Menu Wrapper-->
        <!--begin::Topbar-->
        <div class="topbar">
            <!--begin::Role Simulation Switcher-->
            @php
                $isSimulating = auth()->check() && auth()->user()->isSimulatingRole();
                $activeRole = auth()->check() ? auth()->user()->getActiveRoleName() : null;
                $activeCov =
                    auth()->check() && auth()->user()->coverages->first() ? auth()->user()->coverages->first() : null;
                $covInfo = $activeCov
                    ? ($activeCov->cov_ket_cbg
                        ? $activeCov->cov_ket_cbg
                        : ($activeCov->cov_desc
                            ? $activeCov->cov_desc
                            : $activeCov->id_coverage))
                    : ($isSimulating
                        ? 'Nasional'
                        : null);
                $allRoles = \Spatie\Permission\Models\Role::orderBy('name')->pluck('name');

                // Available coverages for current simulated role (RM, SAM, AM, MR/SR)
                $covCriteriaMap = [
                    'Regional Manager'       => ['cov_level' => 2, 'cov_level_desc' => 'RM'],
                    'Senior Area Manager'    => ['cov_level' => 3],
                    'Area Manager'           => ['cov_level' => 4],
                    'Medical Representative' => ['cov_level' => 5],
                    'Sales Representative'   => ['cov_level' => 5],
                ];

                $availableCoverages = collect();
                if ($isSimulating && isset($covCriteriaMap[$activeRole])) {
                    $crit = $covCriteriaMap[$activeRole];
                    $covQ = \App\Models\Mapping::query();
                    if (isset($crit['cov_level'])) {
                        $covQ->where('cov_level', $crit['cov_level']);
                    }
                    if (isset($crit['cov_level_desc'])) {
                        $covQ->where('cov_level_desc', $crit['cov_level_desc']);
                    }
                    $availableCoverages = $covQ->where('is_active', true)->orderBy('id_coverage')->get();
                }
            @endphp
            <div class="topbar-item mr-3">
                <div class="dropdown">
                    <button
                        class="btn btn-sm {{ $isSimulating ? 'btn-light-warning border-warning' : 'btn-light-primary' }} font-weight-bolder dropdown-toggle d-flex align-items-center px-3"
                        type="button" id="roleSimDropdown" data-toggle="dropdown" aria-haspopup="true"
                        aria-expanded="false">
                        <i class="far fa-user-circle mr-1"></i>
                        <span class="d-none d-md-inline mr-1">Role:</span>
                        <span class="font-weight-boldest">{{ $activeRole ?? 'Pilih Role' }}</span>
                        @if ($isSimulating && !$availableCoverages->count() && $covInfo)
                            <span class="d-none d-lg-inline text-dark font-size-xs ml-1">({{ $covInfo }})</span>
                        @endif
                        @if ($isSimulating)
                            <span class="badge badge-secondary ml-2 font-weight-bold">Simulasi</span>
                        @endif
                    </button>
                    <div class="dropdown-menu dropdown-menu-right dropdown-menu-anim-up dropdown-menu-sm p-0"
                        aria-labelledby="roleSimDropdown" style="min-width: 280px;">
                        <div class="d-flex flex-column p-4 bg-light rounded-top border-bottom">
                            <span class="font-weight-bolder font-size-sm text-dark">Simulasi Tampilan Role</span>
                            <span class="text-muted font-size-xs">Data & level dashboard otomatis menyesuaikan role yang
                                dipilih</span>
                        </div>
                        <div class="py-2" style="max-height: 320px; overflow-y: auto;">
                            @foreach ($allRoles as $roleOption)
                                <form action="{{ route('simulation.switch') }}" method="POST" class="m-0">
                                    @csrf
                                    <input type="hidden" name="role" value="{{ $roleOption }}">
                                    <button type="submit"
                                        class="dropdown-item d-flex align-items-center justify-content-between py-2 {{ $activeRole === $roleOption ? 'active bg-light-primary text-primary font-weight-bold' : '' }}">
                                        <span>{{ $roleOption }}</span>
                                        @if ($activeRole === $roleOption)
                                            <i class="ki ki-check text-primary icon-sm"></i>
                                        @endif
                                    </button>
                                </form>
                            @endforeach
                        </div>
                        @if ($isSimulating)
                            <div class="p-3 border-top bg-light-danger rounded-bottom text-center">
                                <form action="{{ route('simulation.reset') }}" method="POST" class="m-0">
                                    @csrf
                                    <button type="submit" class="btn btn-xs btn-danger font-weight-bold w-100">
                                        <i class="ki ki-reload icon-xs mr-1"></i> Reset ke Role Asli
                                    </button>
                                </form>
                            </div>
                        @endif
                    </div>
                </div>
            </div>
            <!--end::Role Simulation Switcher-->

            <!--begin::Coverage Simulation Switcher (RM, SAM, AM, MR/SR)-->
            @if ($isSimulating && $availableCoverages->count() > 0)
                <div class="topbar-item mr-3">
                    <div class="dropdown">
                        <button
                            class="btn btn-sm btn-light-warning border-warning font-weight-bolder dropdown-toggle d-flex align-items-center px-3"
                            type="button" id="covSimDropdown" data-toggle="dropdown" aria-haspopup="true"
                            aria-expanded="false" title="Ganti Wilayah / Coverage Simulasi">
                            <i class="fas fa-map-marker-alt text-warning mr-1"></i>
                            <span class="d-none d-md-inline mr-1">Wilayah:</span>
                            <span class="font-weight-boldest text-truncate" style="max-width: 170px;">
                                {{ $activeCov ? ($activeCov->cov_ket_cbg ? $activeCov->cov_ket_cbg . ' (' . ($activeCov->cov_desc ?: $activeCov->id_coverage) . ')' : ($activeCov->cov_desc ?: $activeCov->id_coverage)) : 'Pilih Wilayah' }}
                            </span>
                        </button>
                        <div class="dropdown-menu dropdown-menu-right dropdown-menu-anim-up dropdown-menu-sm p-0"
                            aria-labelledby="covSimDropdown" style="min-width: 320px;">
                            <div class="d-flex flex-column p-4 bg-light rounded-top border-bottom">
                                <span class="font-weight-bolder font-size-sm text-dark">Pilih Wilayah / Coverage</span>
                                <span class="text-muted font-size-xs">Simulasi data untuk coverage role {{ $activeRole }}</span>
                            </div>
                            <div class="py-2" style="max-height: 320px; overflow-y: auto;">
                                @foreach ($availableCoverages as $covOption)
                                    @php
                                        $isSelectedCov = $activeCov && $activeCov->id_coverage == $covOption->id_coverage;
                                        $cLabel = $covOption->cov_desc ?: $covOption->id_coverage;
                                        $cBranch = $covOption->cov_ket_cbg;
                                    @endphp
                                    <form action="{{ route('simulation.switch_coverage') }}" method="POST" class="m-0">
                                        @csrf
                                        <input type="hidden" name="coverage_id" value="{{ $covOption->id_coverage }}">
                                        <button type="submit"
                                            class="dropdown-item d-flex align-items-center justify-content-between py-2 {{ $isSelectedCov ? 'active bg-light-warning text-dark font-weight-bold' : '' }}">
                                            <div class="text-truncate mr-2">
                                                <div class="font-weight-bold font-size-sm text-truncate">{{ $cLabel }}</div>
                                                <div class="text-muted font-size-xs text-truncate">
                                                    @if($cBranch)
                                                        <span class="font-weight-bold text-dark-50">{{ $cBranch }}</span> &bull; 
                                                    @endif
                                                    <code>{{ $covOption->id_coverage }}</code>
                                                </div>
                                            </div>
                                            @if ($isSelectedCov)
                                                <i class="ki ki-check text-warning icon-sm"></i>
                                            @endif
                                        </button>
                                    </form>
                                @endforeach
                            </div>
                        </div>
                    </div>
                </div>
            @endif
            <!--end::Coverage Simulation Switcher-->

            <!--begin::User-->
            <div class="topbar-item">
                <div class="btn btn-icon w-auto btn-clean d-flex align-items-center btn-lg px-2"
                    id="kt_quick_user_toggle">
                    <span class="text-muted font-weight-bold font-size-base d-none d-md-inline mr-1">Hi,</span>
                    @php
                        $spkName = trim((string) session('spk_name', 'User')) ?: 'User';
                        $spkInitials =
                            collect(preg_split('/\s+/', $spkName, -1, PREG_SPLIT_NO_EMPTY))
                                ->take(2)
                                ->map(fn($word) => strtoupper(substr($word, 0, 1)))
                                ->implode('') ?:
                            'U';
                    @endphp
                    <span
                        class="text-dark-50 font-weight-bolder font-size-base d-none d-md-inline mr-3">{{ $spkName }}!</span>
                    <span class="symbol symbol-35 symbol-info">
                        <span class="symbol-label font-size-h5 font-weight-bold">{{ $spkInitials }}</span>
                    </span>
                </div>
            </div>
            <!--end::User-->
        </div>
        <!--end::Topbar-->
    </div>
    <!--end::Container-->
</div>
