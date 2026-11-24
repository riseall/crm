@extends('layouts.app', ['title' => 'Manajemen Role & Permission'])

@section('content')
    <style>
        .role-nav-item {
            border: 1px solid #ebedf3;
            background-color: #f8fafc;
            transition: all 0.2s ease-in-out;
            cursor: pointer;
        }

        .role-nav-item:hover {
            background-color: #f1f5f9;
            border-color: #cbd5e1;
        }

        .role-nav-item.active {
            background-color: #e8f4ff !important;
            border-color: #3699ff !important;
            box-shadow: 0 4px 12px rgba(54, 153, 255, 0.12);
        }

        .perm-card {
            border: 1px solid #ebedf3;
            border-radius: 8px;
            transition: all 0.2s ease-in-out;
        }

        .perm-card:hover {
            border-color: #b5b5c3;
            box-shadow: 0 4px 12px rgba(0, 0, 0, 0.04);
        }

        .role-list-scroll {
            max-height: calc(100vh - 260px);
            min-height: 520px;
            overflow-y: auto;
            padding-right: 4px;
        }
    </style>

    <div class="d-flex flex-column-fluid">
        <div class="container-fluid">
            <!-- Subheader / Title bar -->
            <div class="d-flex align-items-center justify-content-between mb-6">
                <div>
                    <h2 class="text-dark font-weight-bolder mb-1">Manajemen Hak Akses (Role & Permission)</h2>
                    <div class="text-muted font-size-sm">
                        Pilih role di sebelah kiri, lalu tentukan hak akses fitur dan dashboard pada panel di sebelah kanan.
                    </div>
                </div>
                <div>
                    <button type="button" class="btn btn-success font-weight-bolder px-4 py-2" data-toggle="modal"
                        data-target="#modalAddRole">
                        <i class="ki ki-plus icon-sm"></i> Tambah Role Baru
                    </button>
                </div>
            </div>

            <div class="row">
                <!-- Left Column: Daftar Role (Master) -->
                <div class="col-xl-4 col-lg-5 mb-5">
                    <div class="card card-custom">
                        <div class="card-header border-0 pt-5 pb-3 px-6">
                            <div class="card-title m-0">
                                <h3 class="card-label font-weight-bolder text-dark m-0">
                                    Daftar Role
                                    <span class="badge badge-light-primary font-weight-bold ml-2">{{ count($roles) }}</span>
                                </h3>
                            </div>
                        </div>
                        <div class="card-body pt-0 px-6 pb-6">
                            <!-- Search filter role -->
                            <div class="input-icon mb-4">
                                <input type="text" id="roleSearchInput" class="form-control form-control-solid"
                                    placeholder="Cari nama role...">
                                <span><i class="fa fa-search text-muted"></i></span>
                            </div>

                            <!-- Role List Container -->
                            <div class="role-list-scroll" id="roleNavList">
                                @php
                                    $activeRoleId = request('active_role_id', optional($roles->first())->id);
                                @endphp
                                @foreach ($roles as $role)
                                    @php
                                        $isSelected = (int) $role->id === (int) $activeRoleId;
                                        $isDefault = in_array($role->name, $defaultRoleNames, true);
                                        $permCount = $role->permissions->count();
                                    @endphp
                                    <div class="role-nav-item py-3 px-4 rounded mb-2 d-flex align-items-center justify-content-between {{ $isSelected ? 'active' : '' }}"
                                        id="tab-role-{{ $role->id }}" data-target-pane="#pane-role-{{ $role->id }}"
                                        data-role-id="{{ $role->id }}" data-role-name="{{ strtolower($role->name) }}">
                                        <div class="d-flex align-items-center mr-2">
                                            <div class="symbol symbol-35 symbol-light-primary mr-3 flex-shrink-0">
                                                <span class="symbol-label font-size-h6 font-weight-boldest text-primary">
                                                    {{ strtoupper(substr($role->name, 0, 1)) }}
                                                </span>
                                            </div>
                                            <div class="text-truncate" style="max-width: 170px;">
                                                <div class="text-dark font-weight-bolder font-size-base text-truncate">
                                                    {{ $role->name }}</div>
                                                <span class="text-muted font-size-xs"
                                                    id="badge-perm-count-{{ $role->id }}">
                                                    {{ $permCount }} / {{ count($allPermissionKeys) }} Fitur Aktif
                                                </span>
                                            </div>
                                        </div>
                                        <div class="d-flex align-items-center">
                                            @if (!$isDefault)
                                                <button type="button"
                                                    class="btn btn-xs btn-icon btn-clean btn-hover-danger delete-role-btn mr-1"
                                                    data-role-id="{{ $role->id }}"
                                                    data-role-name="{{ $role->name }}"
                                                    title="Hapus Role {{ $role->name }}">
                                                    <i class="ki ki-close icon-xs"></i>
                                                </button>
                                            @endif
                                            <i class="ki ki-bold-arrow-next icon-xs text-muted"></i>
                                        </div>
                                    </div>
                                @endforeach
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Right Column: Panel Hak Akses Role (Detail) -->
                <div class="col-xl-8 col-lg-7">
                    <div id="roleTabContent">
                        @foreach ($roles as $role)
                            @php
                                $isSelected = (int) $role->id === (int) $activeRoleId;
                                $isDefault = in_array($role->name, $defaultRoleNames, true);
                            @endphp
                            <div class="tab-pane-custom {{ $isSelected ? '' : 'd-none' }}"
                                id="pane-role-{{ $role->id }}">

                                <form action="{{ route('roles-permissions.update-role', $role->id) }}" method="POST"
                                    class="role-permission-form" data-role-id="{{ $role->id }}"
                                    data-role-name="{{ $role->name }}">
                                    @csrf
                                    <div class="card card-custom">
                                        <div class="card-header border-0 pt-6 pb-4 px-6">
                                            <div class="card-title m-0">
                                                <div>
                                                    <div class="d-flex align-items-center mb-1">
                                                        <h3 class="card-label font-weight-bolder text-dark mb-0 mr-3">
                                                            {{ $role->name }}
                                                        </h3>
                                                        @if (in_array($role->name, ['Super Admin', 'Admin IT', 'Marketing Insight'], true))
                                                            <span class="badge badge-light-danger font-weight-bold">Admin
                                                                CRM</span>
                                                        @elseif(in_array(
                                                                $role->name,
                                                                ['Direksi', 'General Manager', 'Regional Manager', 'Product Manager', 'Demand Planner'],
                                                                true))
                                                            <span
                                                                class="badge badge-light-warning font-weight-bold">Management
                                                                KP</span>
                                                        @elseif(!$isDefault)
                                                            <span class="badge badge-light-success font-weight-bold">Role
                                                                Kustom</span>
                                                        @else
                                                            <span class="badge badge-light-info font-weight-bold">Field /
                                                                Area</span>
                                                        @endif
                                                    </div>
                                                    <span class="text-muted font-size-sm">
                                                        Atur izin akses fitur &amp; dashboard untuk pengguna dengan role
                                                        <strong>{{ $role->name }}</strong>.
                                                    </span>
                                                </div>
                                            </div>
                                            <div class="card-toolbar m-0">
                                                <button type="button"
                                                    class="btn btn-sm btn-outline-primary font-weight-bold mr-2 toggle-all-btn"
                                                    data-role-id="{{ $role->id }}">
                                                    Pilih Semua
                                                </button>
                                            </div>
                                        </div>

                                        <div class="card-body pt-2 pb-6 px-6">
                                            <!-- Grouped Permissions -->
                                            @foreach ($permissionGroups as $category => $items)
                                                <div class="mb-6">
                                                    <div
                                                        class="text-dark-50 font-weight-bolder font-size-sm text-uppercase letter-spacing-1 mb-3 pb-1 border-bottom">
                                                        {{ $category }}
                                                    </div>
                                                    <div class="row">
                                                        @foreach ($items as $perm)
                                                            @php
                                                                $isChecked = $role->hasPermissionTo($perm['key']);
                                                            @endphp
                                                            <div class="col-md-6 mb-3">
                                                                <div class="perm-card h-100 p-4 bg-white">
                                                                    <div
                                                                        class="d-flex align-items-center justify-content-between">
                                                                        <div class="d-flex align-items-center mr-3">
                                                                            <div
                                                                                class="symbol symbol-40 {{ $perm['bg'] ?? 'symbol-light-primary' }} mr-3 flex-shrink-0">
                                                                                <span class="symbol-label">
                                                                                    <i class="{{ $perm['icon'] }}"></i>
                                                                                </span>
                                                                            </div>
                                                                            <div>
                                                                                <div
                                                                                    class="font-weight-bold text-dark font-size-base">
                                                                                    {{ $perm['title'] }}
                                                                                </div>
                                                                                <span
                                                                                    class="text-muted font-size-xs d-block">
                                                                                    {{ $perm['desc'] }}
                                                                                </span>
                                                                                <code
                                                                                    class="font-size-xs text-muted">{{ $perm['key'] }}</code>
                                                                            </div>
                                                                        </div>
                                                                        <div class="flex-shrink-0">
                                                                            <span
                                                                                class="switch switch-outline switch-icon switch-success switch-sm">
                                                                                <label>
                                                                                    <input type="checkbox"
                                                                                        name="permissions[]"
                                                                                        value="{{ $perm['key'] }}"
                                                                                        class="perm-switch-{{ $role->id }}"
                                                                                        {{ $isChecked ? 'checked' : '' }}>
                                                                                    <span></span>
                                                                                </label>
                                                                            </span>
                                                                        </div>
                                                                    </div>
                                                                </div>
                                                            </div>
                                                        @endforeach
                                                    </div>
                                                </div>
                                            @endforeach
                                        </div>

                                        <div
                                            class="card-footer d-flex justify-content-between align-items-center py-4 px-6 bg-light-o-50">
                                            <span class="text-muted font-size-sm">Perubahan permission langsung berefek
                                                secara real-time.</span>
                                            <button type="submit" class="btn btn-primary font-weight-bolder px-5 save-btn">
                                                <i class="ki ki-check icon-sm"></i> Simpan Hak Akses {{ $role->name }}
                                            </button>
                                        </div>
                                    </div>
                                </form>
                            </div>
                        @endforeach
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- Modal Tambah Role Baru -->
    <div class="modal fade" id="modalAddRole" tabindex="-1" role="dialog" aria-labelledby="modalAddRoleLabel"
        aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered" role="document">
            <div class="modal-content">
                <form id="formAddRole" action="{{ route('roles-permissions.role.store') }}" method="POST">
                    @csrf
                    <div class="modal-header">
                        <h5 class="modal-title font-weight-bold" id="modalAddRoleLabel">Tambah Role Baru</h5>
                        <button type="button" class="close" data-dismiss="modal" aria-label="Close">
                            <i aria-hidden="true" class="ki ki-close"></i>
                        </button>
                    </div>
                    <div class="modal-body">
                        <div class="form-group mb-2">
                            <label class="font-weight-bold">Nama Role <span class="text-danger">*</span></label>
                            <input type="text" name="name" id="newRoleNameInput" class="form-control"
                                placeholder="Contoh: Auditor, Trade Marketing, dll" required autocomplete="off"
                                maxlength="100">
                            <span class="form-text text-muted mt-2">
                                Role baru otomatis muncul pada daftar role dan dapat langsung di-assign ke user di menu
                                <strong>Data Master &gt; Users</strong>.
                            </span>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary font-weight-bold"
                            data-dismiss="modal">Batal</button>
                        <button type="submit" class="btn btn-success font-weight-bold" id="btnSubmitAddRole">
                            <i class="ki ki-plus icon-sm"></i> Tambahkan Role
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>
@endsection

@push('scripts')
    <script>
        $(document).ready(function() {
            // Konfigurasi Toastr global
            toastr.options = {
                "closeButton": true,
                "debug": false,
                "newestOnTop": true,
                "progressBar": true,
                "positionClass": "toast-top-right",
                "preventDuplicates": false,
                "showDuration": "300",
                "hideDuration": "1000",
                "timeOut": "4000",
                "extendedTimeOut": "1000",
                "showEasing": "swing",
                "hideEasing": "linear",
                "showMethod": "fadeIn",
                "hideMethod": "fadeOut"
            };

            // Flash message dari session
            @if (session('success'))
                toastr.success(@json(session('success')));
            @endif

            @if (isset($errors) && $errors->any())
                toastr.error(@json($errors->first()));
            @endif

            // Search Filter Role di panel kiri
            $('#roleSearchInput').on('keyup input', function() {
                var val = $(this).val().toLowerCase().trim();
                $('.role-nav-item').each(function() {
                    var roleName = $(this).data('role-name') || '';
                    if (roleName.indexOf(val) !== -1) {
                        $(this).removeClass('d-none');
                    } else {
                        $(this).addClass('d-none');
                    }
                });
            });

            // Tab switching role: langsung, instan, dan 100% konsisten
            $(document).on('click', '.role-nav-item', function(e) {
                e.preventDefault();
                var $this = $(this);
                var targetId = $this.attr('data-target-pane');

                // 1. Update status active pada link di panel kiri
                $('.role-nav-item').removeClass('active');
                $this.addClass('active');

                // 2. Tampilkan panel detail di panel kanan
                $('.tab-pane-custom').addClass('d-none');
                $(targetId).removeClass('d-none');
            });

            // Toggle All switch per role
            $('.toggle-all-btn').on('click', function() {
                var roleId = $(this).data('role-id');
                var $switches = $('.perm-switch-' + roleId);
                var allChecked = $switches.length > 0 && $switches.filter(':checked').length === $switches
                    .length;
                $switches.prop('checked', !allChecked);
                $(this).text(allChecked ? 'Pilih Semua' : 'Batal Pilih Semua');
            });

            // Submit form permission via AJAX
            $('.role-permission-form').on('submit', function(e) {
                e.preventDefault();
                var $form = $(this);
                var roleId = $form.data('role-id');
                var roleName = $form.data('role-name');
                var $btn = $form.find('.save-btn');

                $btn.attr('disabled', true).addClass('spinner spinner-white spinner-right');

                $.ajax({
                    url: $form.attr('action'),
                    method: 'POST',
                    data: $form.serialize(),
                    headers: {
                        'X-CSRF-TOKEN': $('meta[name="csrf-token"]').attr('content')
                    },
                    success: function(res) {
                        toastr.success(res.message || ('Hak akses role ' + roleName +
                            ' berhasil disimpan.'));
                        if (typeof res.count !== 'undefined') {
                            $('#badge-perm-count-' + roleId).text(res.count +
                                ' / {{ count($allPermissionKeys) }} Fitur Aktif');
                        }
                    },
                    error: function(xhr) {
                        var msg = 'Gagal menyimpan hak akses.';
                        if (xhr.responseJSON && xhr.responseJSON.message) {
                            msg = xhr.responseJSON.message;
                        }
                        toastr.error(msg);
                    },
                    complete: function() {
                        $btn.attr('disabled', false).removeClass(
                            'spinner spinner-white spinner-right');
                    }
                });
            });

            // Hapus Role Kustom via AJAX & SweetAlert2
            $(document).on('click', '.delete-role-btn', function(e) {
                e.preventDefault();
                e.stopPropagation();

                var roleId = $(this).data('role-id');
                var roleName = $(this).data('role-name');
                var deleteUrl = "{{ url('roles-permissions/role') }}/" + roleId;

                Swal.fire({
                    title: 'Hapus Role ' + roleName + '?',
                    text: 'Role ini akan dihapus dari sistem. Pastikan tidak ada pengguna yang sedang menggunakan role ini.',
                    icon: 'warning',
                    showCancelButton: true,
                    confirmButtonText: 'Ya, Hapus Role',
                    cancelButtonText: 'Batal',
                    reverseButtons: true,
                    customClass: {
                        confirmButton: 'btn btn-danger font-weight-bold',
                        cancelButton: 'btn btn-light-secondary font-weight-bold'
                    }
                }).then(function(result) {
                    if (result.value) {
                        $.ajax({
                            url: deleteUrl,
                            method: 'POST',
                            data: {
                                _method: 'DELETE',
                                _token: $('meta[name="csrf-token"]').attr('content')
                            },
                            success: function(res) {
                                toastr.success(res.message || 'Role berhasil dihapus.');
                                var wasActive = $('#tab-role-' + roleId).hasClass(
                                    'active');
                                $('#tab-role-' + roleId).remove();
                                $('#pane-role-' + roleId).remove();
                                if (wasActive) {
                                    var $firstTab = $('.role-nav-item').first();
                                    if ($firstTab.length) {
                                        $firstTab.trigger('click');
                                    }
                                }
                            },
                            error: function(xhr) {
                                var msg = 'Gagal menghapus role.';
                                if (xhr.responseJSON && xhr.responseJSON.message) {
                                    msg = xhr.responseJSON.message;
                                }
                                toastr.error(msg);
                            }
                        });
                    }
                });
            });
        });
    </script>
@endpush
