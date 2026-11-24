<?php

namespace App\Providers;

use App\Actions\Fortify\CreateNewUser;
use App\Actions\Fortify\ResetUserPassword;
use App\Actions\Fortify\UpdateUserPassword;
use App\Actions\Fortify\UpdateUserProfileInformation;
use App\Models\LoginLog;
use App\Models\User;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Laravel\Fortify\Fortify;
use Illuminate\Validation\ValidationException;

class FortifyServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(\Laravel\Fortify\Contracts\LoginResponse::class, function () {
            return new class implements \Laravel\Fortify\Contracts\LoginResponse {
                public function toResponse($request)
                {
                    $user = $request->user();
                    $fallback = ($user && $user->hasAnyRole(\App\Services\CoverageAccessService::MANAGEMENT_KP_ROLE_NAMES))
                        ? route('performance-overview.index')
                        : \App\Providers\RouteServiceProvider::HOME;

                    $redirect = redirect()->intended($fallback);

                    return $request->wantsJson()
                        ? response()->json([
                            'two_factor' => false,
                            'redirect' => $redirect->getTargetUrl(),
                        ])
                        : $redirect;
                }
            };
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Fortify::createUsersUsing(CreateNewUser::class);
        Fortify::updateUserProfileInformationUsing(UpdateUserProfileInformation::class);
        Fortify::updateUserPasswordsUsing(UpdateUserPassword::class);
        Fortify::resetUserPasswordsUsing(ResetUserPassword::class);

        RateLimiter::for('login', function (Request $request) {
            $throttleKey = Str::transliterate(Str::lower($request->input(Fortify::username())) . '|' . $request->ip());

            return Limit::perMinute(5)->by($throttleKey);
        });

        RateLimiter::for('two-factor', function (Request $request) {
            return Limit::perMinute(5)->by($request->session()->get('login.id'));
        });

        //login
        Fortify::loginView(function () {
            return view('auth.login');
        });

        Fortify::authenticateUsing(function (Request $request) {
            $secretKey = config('services.turnstile.secret') ?: env('TURNSTILE_SECRET_KEY');

            try {
                $turnstileResponse = Http::asForm()
                    ->when(app()->environment('local'), fn($h) => $h->withoutVerifying())
                    ->post('https://challenges.cloudflare.com/turnstile/v0/siteverify', [
                        'secret'   => $secretKey,
                        'response' => $request->input('cf-turnstile-response'),
                        'remoteip' => $request->ip(),
                    ]);

                $result = $turnstileResponse->json();

                if (empty($result['success'])) {
                    \Illuminate\Support\Facades\Log::warning('Turnstile verification failed:', [
                        'secret_key_present' => !empty($secretKey),
                        'cloudflare_response' => $result,
                        'http_status' => $turnstileResponse->status(),
                    ]);

                    throw ValidationException::withMessages([
                        'cf-turnstile-response' => ['Validasi keamanan gagal. Silakan centang kotak verifikasi.'],
                    ]);
                }
            } catch (\Exception $e) {
                if ($e instanceof ValidationException) {
                    throw $e;
                }

                \Illuminate\Support\Facades\Log::error('Turnstile exception: ' . $e->getMessage());

                throw ValidationException::withMessages([
                    'cf-turnstile-response' => ['Validasi keamanan gagal. Silakan centang kotak verifikasi.'],
                ]);
            }

            $spkUser = DB::connection('db_master')
                ->table('mst_anggota')
                ->where('nik', $request->input('nik'))
                ->first();

            if ($spkUser && Hash::check($request->input('password'), $spkUser->password_hash)) {

                $targetRoleName = $this->resolveRoleFromHrms($spkUser);

                // Jika tidak ada role yang cocok, JANGAN simpan ke database
                if (is_null($targetRoleName)) {
                    throw ValidationException::withMessages([
                        'nik' => [__('auth.no_role_access')],
                    ]);
                }

                // Jika lolos (punya role), baru simpan/update user
                $localUser = User::updateOrCreate(
                    ['nik' => $spkUser->nik],
                    [
                        'name' => $spkUser->nama,
                        'email' => $spkUser->email,
                        'jabatan' => $spkUser->ref_nama_jabatan,
                        'is_active' => $this->hrmsIsActive((array) $spkUser),
                        'tanggal_masuk' => $this->hrmsDate((array) $spkUser, ['tanggal_masuk', 'tgl_masuk', 'date_in', 'join_date']),
                        'tanggal_keluar' => $this->hrmsDate((array) $spkUser, ['tanggal_keluar', 'tgl_keluar', 'date_out', 'resign_date']),
                    ]
                );

                // Sinkronisasi Role (Hanya update jika bukan Super Admin manual)
                $isSuperAdmin = $localUser->hasRole('Super Admin');
                if (! $isSuperAdmin) {
                    if (! $localUser->hasRole($targetRoleName)) {
                        $localUser->syncRoles([$targetRoleName]);
                    }
                }

                session([
                    'spk_name' => $spkUser->nama,
                    'spk_jabatan' => $spkUser->ref_nama_jabatan,
                    'spk_email' => $spkUser->email,
                ]);

                try {
                    LoginLog::create([
                        'nip'        => !empty($spkUser->nip) ? $spkUser->nip : $spkUser->nik,
                        'nama'       => $spkUser->nama,
                        'email'      => $spkUser->email,
                        'jabatan'    => $spkUser->ref_nama_jabatan,
                        'departemen' => $spkUser->ref_nama_departemen,
                        'divisi'     => $spkUser->ref_nama_divisi,
                        'ip_address' => $request->ip(),
                        'user_agent' => $request->userAgent(),
                    ]);
                } catch (\Exception $e) {
                    Log::warning('Failed to record login log: ' . $e->getMessage());
                }

                return $localUser;
            }

            return null;
        });
    }

    protected function hrmsIsActive(array $anggota): int
    {
        if (array_key_exists('is_active', $anggota)) {
            return (int) $anggota['is_active'] === 1 ? 1 : 0;
        }

        if (array_key_exists('status_hapus', $anggota)) {
            return (int) $anggota['status_hapus'] === 1 ? 1 : 0;
        }

        return 1;
    }

    protected function hrmsDate(array $anggota, array $keys): ?string
    {
        foreach ($keys as $key) {
            if (!empty($anggota[$key])) {
                return date('Y-m-d', strtotime($anggota[$key]));
            }
        }

        return null;
    }

    /**
     * Resolusi nama role CRM berdasarkan data HRMS SPK (Kompatibel PHP 7.4)
     *
     * @param object $spkUser
     * @return string|null
     */
    protected function resolveRoleFromHrms($spkUser): ?string
    {
        $kode_direktorat = $spkUser->kode_direktorat ?? '';
        $kode_kelompok_jabatan = $spkUser->kode_kelompok_jabatan ?? '';
        $kode_divisi = $spkUser->kode_divisi ?? '';
        $kode_departemen = $spkUser->kode_departemen ?? '';
        $nama_jabatan = strtoupper($spkUser->ref_nama_jabatan ?? '');

        // 1. Cek jika Direksi
        if (strpos($nama_jabatan, 'DIREKTUR') !== false || strpos($nama_jabatan, 'DIREKSI') !== false) {
            return 'Direksi';
        }

        // 2. Cek jika Demand Planner (Divisi Marketing DV00021 & Departemen DP00060 atau nama jabatan DEMAND PLANNER)
        if (strpos($nama_jabatan, 'DEMAND PLANNER') !== false || ($kode_divisi === 'DV00021' && $kode_departemen === 'DP00060')) {
            return 'Demand Planner';
        }

        // 3. TI / IT
        if ($kode_divisi === 'DV00004') {
            return 'Admin IT';
        }

        // 4. Direktorat Pemasaran
        if ($kode_direktorat === 'DR00003') {
            if ($kode_divisi === 'DV00022') {
                return 'Marketing Insight';
            }

            if ($kode_divisi === 'DV00021') {
                if ($kode_kelompok_jabatan === 'KJ00007') {
                    return 'General Manager';
                }
                if ($kode_kelompok_jabatan === 'KJ00004') {
                    return 'Product Manager';
                }
            } else {
                if ($kode_kelompok_jabatan === 'KJ00007') {
                    return 'General Manager';
                }
                if ($kode_kelompok_jabatan === 'KJ00006') {
                    return 'Regional Manager';
                }
                if ($kode_kelompok_jabatan === 'KJ00005') {
                    return 'Senior Area Manager';
                }
                if ($kode_kelompok_jabatan === 'KJ00003') {
                    return 'Area Manager';
                }
                if ($kode_kelompok_jabatan === 'KJ00002') {
                    return ($kode_departemen === 'DP00059') ? 'Sales Representative' : 'Medical Representative';
                }
            }
        }

        return null;
    }
}
