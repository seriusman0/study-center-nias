<?php

namespace App\Http\Controllers\Web\Admin;

use App\Http\Controllers\Controller;
use App\Models\AdminProfile;
use App\Models\Blog;
use App\Models\Cabang;
use App\Models\Comment;
use App\Models\MentorProfile;
use App\Models\Permission;
use App\Models\Role;
use App\Models\StudentProfile;
use App\Models\User;
use App\Services\JurnalSetupService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Barryvdh\DomPDF\Facade\Pdf;

class AdminController extends Controller
{
    public function dashboard(Request $request)
    {
        $user = $request->user();

        if (! $user->isAdmin()) {
            return $this->mentorDashboard($user);
        }

        $stats = [
            'total_users'    => User::count(),
            'total_blogs'    => Blog::count(),
            'total_comments' => Comment::count(),
            'total_cabangs'  => Cabang::count(),
        ];

        $usersByRole = Role::withCount('users')->get();
        $blogsByCabang = Cabang::withCount('blogs')->get();

        return view('admin.dashboard', compact('stats', 'usersByRole', 'blogsByCabang'));
    }

    private function mentorDashboard(User $mentor)
    {
        $studentRoleId = Role::where('name', 'student')->value('id');

        $studentQuery = User::query()
            ->whereHas('roles', fn($q) => $q->where('roles.id', $studentRoleId))
            ->where('is_active', true);

        if ($mentor->cabang_id) {
            $studentQuery->where('cabang_id', $mentor->cabang_id);
        }

        $today = now()->toDateString();

        $stats = [
            'students_in_cabang' => (clone $studentQuery)->count(),
            'my_presensi'        => \App\Models\Presensi::where('mentor_id', $mentor->id)->count(),
            'presensi_today'     => \App\Models\Presensi::where('mentor_id', $mentor->id)
                ->whereDate('tanggal', $today)->count(),
            'cabang_name'        => $mentor->cabang?->nama,
        ];

        $latestPresensi = \App\Models\Presensi::with('cabang:id,nama')
            ->where('mentor_id', $mentor->id)
            ->withCount('students')
            ->latest('tanggal')
            ->take(5)
            ->get();

        return view('admin.dashboard_mentor', compact('mentor', 'stats', 'latestPresensi'));
    }

    public function users(Request $request)
    {
        $isAdmin = $request->user()->isAdmin();

        $query = User::with(['roles', 'cabang']);

        if (! $isAdmin) {
            $query->whereHas('roles', fn($q) => $q->where('name', 'student'));
            if ($request->user()->cabang_id) {
                $query->where('cabang_id', $request->user()->cabang_id);
            } else {
                $query->whereRaw('1 = 0'); // mentor without cabang sees nothing
            }
        } elseif ($request->filled('role')) {
            $query->whereHas('roles', fn($q) => $q->where('name', $request->role));
        }

        if ($request->filled('cabang') && $isAdmin) {
            $query->where('cabang_id', $request->cabang);
        }

        if ($request->filled('q')) {
            $term = '%' . $request->q . '%';
            $query->where(fn($w) => $w->where('name', 'like', $term)->orWhere('email', 'like', $term)->orWhere('username', 'like', $term));
        }

        $users   = $query->latest()->paginate(20)->withQueryString();
        $roles   = Role::orderBy('name')->get();
        $cabangs = Cabang::orderBy('nama')->get();
        return view('admin.users', compact('users', 'roles', 'cabangs'));
    }

    public function createUser()
    {
        $roles = Role::orderBy('name')->get();
        $cabangs = Cabang::orderBy('nama')->get();
        return view('admin.users_create', compact('roles', 'cabangs'));
    }

    public function storeUser(Request $request)
    {
        $data = $this->validateUser($request);
        $profileData = $this->validateProfileData($request, $data['role_names'] ?? []);

        DB::transaction(function () use ($data, $profileData, $request) {
            $userData = [
                'name'      => $data['name'],
                'username'  => $this->generateUsername($data['name']),
                'email'     => $data['email'] ?? null,
                'password'  => Hash::make($request->filled('password') ? $request->password : '12345'),
                'cabang_id' => $data['cabang_id'] ?? null,
                'is_active' => true,
            ];

            if ($request->hasFile('avatar')) {
                $userData['avatar'] = '/storage/' . $request->file('avatar')->store('avatars', 'public');
            }

            $user = User::create($userData);

            $roleNames = $data['role_names'] ?? ['student'];
            $roleIds = Role::whereIn('name', $roleNames)->pluck('id')->all();
            $user->roles()->sync($roleIds);

            $this->syncProfiles($user, $roleNames, $profileData);

            session()->flash('new_user_username', $user->username);
        });

        return redirect()->route('admin.users')
            ->with('success', 'Pengguna ditambahkan. Username: ' . session('new_user_username'));
    }

    public function editUser(User $user)
    {
        $user->load(['roles', 'studentProfile', 'mentorProfile', 'adminProfile']);
        $roles = Role::orderBy('name')->get();
        $cabangs = Cabang::orderBy('nama')->get();
        return view('admin.users_edit', compact('user', 'roles', 'cabangs'));
    }

    public function printQr(User $user)
    {
        $user->load('roles');
        return view('admin.users_qr_print', compact('user'));
    }

    public function printQrCabang(Request $request)
    {
        $request->validate([
            'cabang_id' => 'required|exists:cabangs,id'
        ]);

        $cabang = Cabang::findOrFail($request->cabang_id);
        
        // Get all users in this cabang, eager load roles
        $users = User::where('cabang_id', $cabang->id)
                    ->where('is_active', true)
                    ->with('roles')
                    ->orderBy('name')
                    ->get();
                    
        return view('admin.users_qr_print_cabang', compact('cabang', 'users'));
    }

    public function downloadAllQrPdf()
    {
        // Get all active users grouped by cabang
        // Using with('cabang') to get the branch name easily
        $usersByCabang = User::where('is_active', true)
            ->with(['roles', 'cabang'])
            ->orderBy('cabang_id')
            ->orderBy('name')
            ->get()
            ->groupBy(function($user) {
                return $user->cabang ? $user->cabang->nama : 'Tanpa Cabang';
            });

        // Set paper size, maybe A4, orientation could be portrait
        $pdf = Pdf::loadView('admin.users_qr_pdf', compact('usersByCabang'))
            ->setPaper('a4', 'portrait');

        return $pdf->download('Semua_QR_Cabang.pdf');
    }

    public function updateUser(Request $request, User $user)
    {
        $data = $this->validateUser($request, $user);
        $profileData = $this->validateProfileData($request, $data['role_names'] ?? []);

        DB::transaction(function () use ($data, $profileData, $request, $user) {
            $userData = [
                'name'      => $data['name'],
                'username'  => $data['username'] ?? $user->username,
                'email'     => $data['email'] ?? null,
                'cabang_id' => $data['cabang_id'] ?? null,
                'is_active' => $request->boolean('is_active'),
            ];

            if ($request->filled('password')) {
                $userData['password'] = Hash::make($request->password);
            }

            if ($request->hasFile('avatar')) {
                if ($user->avatar && str_starts_with($user->avatar, '/storage/')) {
                    Storage::disk('public')->delete(str_replace('/storage/', '', $user->avatar));
                }
                $userData['avatar'] = '/storage/' . $request->file('avatar')->store('avatars', 'public');
            }

            $user->update($userData);

            $roleNames = $data['role_names'] ?? [];
            $roleIds = Role::whereIn('name', $roleNames)->pluck('id')->all();
            $user->roles()->sync($roleIds);

            $this->syncProfiles($user, $roleNames, $profileData);
        });

        return redirect()->route('admin.users')->with('success', 'Pengguna diperbarui.');
    }

    public function updateRole(Request $request, User $user)
    {
        $request->validate([
            'roles'   => 'nullable|array',
            'roles.*' => 'exists:roles,name',
        ]);
        $names = $request->input('roles', []);
        $ids = Role::whereIn('name', $names)->pluck('id')->all();
        $user->roles()->sync($ids);

        // Auto-setup jurnal items jika role jurnal-aware
        $journalRoles = ['student', 'scholarship_teenager', 'college', 'prajurit'];
        $newJournalRole = collect($names)->first(fn($n) => in_array($n, $journalRoles));
        if ($newJournalRole) {
            app(JurnalSetupService::class)->setupForRole($user, $newJournalRole);
        }

        return back()->with('success', 'Role diperbarui.');
    }

    public function toggleActive(User $user)
    {
        $user->update(['is_active' => ! $user->is_active]);
        return back()->with('success', 'Status pengguna diperbarui.');
    }

    public function deleteUser(User $user)
    {
        if ($user->avatar && str_starts_with($user->avatar, '/storage/')) {
            Storage::disk('public')->delete(str_replace('/storage/', '', $user->avatar));
        }
        $user->delete();
        return back()->with('success', 'Pengguna dihapus.');
    }

    /**
     * Impersonate (masuk sebagai) pengguna lain — hanya untuk admin.
     * ID admin asli disimpan di session agar bisa kembali.
     */
    public function impersonateUser(User $user)
    {
        // Jangan impersonate diri sendiri
        if (auth()->id() === $user->id) {
            return back()->with('error', 'Tidak bisa masuk sebagai diri sendiri.');
        }

        // Simpan ID admin asli di session (hanya jika belum dalam mode impersonate)
        if (! session()->has('impersonator_id')) {
            session()->put('impersonator_id', auth()->id());
        }

        auth()->login($user);

        // Redirect langsung sesuai role user (hindari loop melalui HomeController)
        if ($user->isAdmin()) {
            return redirect()->route('admin.dashboard')
                ->with('info', 'Anda sedang masuk sebagai ' . $user->name . '.');
        }

        return redirect()->route('beranda')
            ->with('info', 'Anda sedang masuk sebagai ' . $user->name . '.');
    }

    /**
     * Hentikan impersonasi dan kembali ke akun admin asli.
     */
    public function stopImpersonating()
    {
        $adminId = session()->pull('impersonator_id');

        if (! $adminId) {
            return redirect('/');
        }

        $admin = User::findOrFail($adminId);
        auth()->login($admin);

        return redirect()->route('admin.users')->with('success', 'Anda telah kembali ke akun admin.');
    }


    private function validateUser(Request $request, ?User $user = null): array
    {
        $rules = [
            'name'      => 'required|string|max:255',
            'email'     => ['nullable', 'email', 'max:255', Rule::unique('users', 'email')->ignore($user?->id)],
            'password'  => 'nullable|string|min:5',
            'avatar'    => 'nullable|image|mimes:jpg,jpeg,png,webp|max:10240',
            'cabang_id' => 'nullable|exists:cabangs,id',
            'role_names'   => $user ? 'nullable|array' : 'required|array|min:1',
            'role_names.*' => 'exists:roles,name',
        ];
        if ($user) {
            $rules['username'] = ['required', 'string', 'max:50', 'regex:/^[a-z0-9\-]+$/', Rule::unique('users', 'username')->ignore($user->id)];
        }
        return $request->validate($rules, [
            'role_names.required' => 'Pilih minimal satu role untuk pengguna baru.',
            'role_names.min'      => 'Pilih minimal satu role untuk pengguna baru.',
        ]);
    }

    private function validateProfileData(Request $request, array $roleNames): array
    {
        $rules = [];
        if (in_array('student', $roleNames) || in_array('scholarship_teenager', $roleNames) || in_array('prajurit', $roleNames)) {
            $rules += [
                'student.student_number' => 'nullable|string|max:50',
                'student.birth_date'     => 'nullable|date',
                'student.birth_place'    => 'nullable|string|max:100',
                'student.gender'         => 'nullable|in:L,P,Lainnya',
                'student.address'        => 'nullable|string',
                'student.guardian_name'  => 'nullable|string|max:100',
                'student.guardian_phone' => 'nullable|string|max:50',
                'student.school_name'    => 'nullable|string|max:150',
                'student.grade_class'    => 'nullable|string|max:50',
                'student.entry_year'     => 'nullable|integer|min:2000|max:2100',
            ];
        }
        if (in_array('mentor', $roleNames)) {
            $rules += [
                'mentor.expertise'        => 'nullable|string|max:150',
                'mentor.bio'              => 'nullable|string',
                'mentor.education'        => 'nullable|string|max:150',
                'mentor.experience_years' => 'nullable|integer|min:0|max:80',
                'mentor.hourly_rate'      => 'nullable|numeric|min:0',
                'mentor.is_available'     => 'nullable|boolean',
            ];
        }
        if (in_array('admin', $roleNames)) {
            $rules += [
                'admin.employee_number' => 'nullable|string|max:50',
                'admin.department'      => 'nullable|string|max:100',
                'admin.position'        => 'nullable|string|max:100',
            ];
        }
        return $request->validate($rules);
    }

    private function syncProfiles(User $user, array $roleNames, array $data): void
    {
        $hasStudentProfile = in_array('student', $roleNames) || in_array('scholarship_teenager', $roleNames) || in_array('prajurit', $roleNames);
        if ($hasStudentProfile && isset($data['student'])) {
            StudentProfile::updateOrCreate(['user_id' => $user->id], $data['student']);
        } elseif (!$hasStudentProfile) {
            $user->studentProfile()?->delete();
        }

        if (in_array('mentor', $roleNames) && isset($data['mentor'])) {
            $payload = $data['mentor'];
            $payload['is_available'] = (bool) ($payload['is_available'] ?? true);
            MentorProfile::updateOrCreate(['user_id' => $user->id], $payload);
        } elseif (! in_array('mentor', $roleNames)) {
            $user->mentorProfile()?->delete();
        }

        if (in_array('admin', $roleNames) && isset($data['admin'])) {
            AdminProfile::updateOrCreate(['user_id' => $user->id], $data['admin']);
        } elseif (! in_array('admin', $roleNames)) {
            $user->adminProfile()?->delete();
        }
    }

    private function generateUsername(string $name): string
    {
        $base = preg_replace('/[^a-z0-9]/', '', strtolower($name));
        if ($base === '') {
            $base = 'user';
        }
        $username = $base;
        $i = 1;
        while (User::where('username', $username)->exists()) {
            $username = $base . $i++;
        }
        return $username;
    }

    public function cabangs()
    {
        $cabangs = Cabang::withCount('blogs')->get();
        $masterMapel = \App\Models\MataPelajaran::active()->get();
        $schedules = \App\Models\CollegeBibleSchedule::orderBy('id')->get(['id', 'name']);
        return view('admin.cabangs', compact('cabangs', 'masterMapel', 'schedules'));
    }

    public function storeCabang(Request $request)
    {
        $request->validate([
            'nama'               => 'required|string|max:255',
            'alamat'             => 'nullable|string',
            'kontak'             => 'nullable|string',
            'foto_wajib'         => 'nullable|boolean',
            'pendaftaran_buka'   => 'nullable|boolean',
            'whatsapp_link'      => 'nullable|url|max:500',
            'kelas_min'          => 'nullable|integer|min:1|max:12',
            'kelas_max'          => 'nullable|integer|min:1|max:12|gte:kelas_min',
            'mata_pelajaran'     => 'nullable|array',
            'mata_pelajaran.*'   => 'string|max:100',
            'bible_schedule_id'  => 'nullable|exists:college_bible_schedules,id',
        ]);

        Cabang::create([
            'nama'               => $request->nama,
            'slug'               => \Illuminate\Support\Str::slug($request->nama),
            'alamat'             => $request->alamat,
            'kontak'             => $request->kontak,
            'foto_wajib'         => $request->boolean('foto_wajib', true),
            'pendaftaran_buka'   => $request->boolean('pendaftaran_buka', true),
            'whatsapp_link'      => $request->input('whatsapp_link') ?: null,
            'kelas_min'          => $request->filled('kelas_min') ? (int) $request->kelas_min : null,
            'kelas_max'          => $request->filled('kelas_max') ? (int) $request->kelas_max : null,
            'mata_pelajaran'     => $request->input('mata_pelajaran') ?: [],
            'bible_schedule_id'  => $request->filled('bible_schedule_id') ? (int) $request->bible_schedule_id : null,
        ]);

        return back()->with('success', 'Cabang ditambahkan.');
    }

    public function updateCabang(Request $request, Cabang $cabang)
    {
        $request->validate([
            'nama'               => 'required|string|max:255',
            'alamat'             => 'nullable|string',
            'kontak'             => 'nullable|string',
            'foto_wajib'         => 'nullable|boolean',
            'pendaftaran_buka'   => 'nullable|boolean',
            'whatsapp_link'      => 'nullable|url|max:500',
            'kelas_min'          => 'nullable|integer|min:1|max:12',
            'kelas_max'          => 'nullable|integer|min:1|max:12|gte:kelas_min',
            'mata_pelajaran'     => 'nullable|array',
            'mata_pelajaran.*'   => 'string|max:100',
            'bible_schedule_id'  => 'nullable|exists:college_bible_schedules,id',
        ]);

        $cabang->update([
            'nama'               => $request->nama,
            'slug'               => \Illuminate\Support\Str::slug($request->nama),
            'alamat'             => $request->alamat,
            'kontak'             => $request->kontak,
            'foto_wajib'         => $request->boolean('foto_wajib', false),
            'pendaftaran_buka'   => $request->boolean('pendaftaran_buka', false),
            'whatsapp_link'      => $request->input('whatsapp_link') ?: null,
            'kelas_min'          => $request->filled('kelas_min') ? (int) $request->kelas_min : null,
            'kelas_max'          => $request->filled('kelas_max') ? (int) $request->kelas_max : null,
            'mata_pelajaran'     => $request->input('mata_pelajaran') ?: [],
            'bible_schedule_id'  => $request->filled('bible_schedule_id') ? (int) $request->bible_schedule_id : null,
        ]);

        return back()->with('success', 'Cabang diperbarui.');
    }

    public function deleteCabang(Cabang $cabang)
    {
        $cabang->delete();
        return back()->with('success', 'Cabang dihapus.');
    }

    public function blogs(Request $request)
    {
        $query = Blog::with(['user', 'cabang']);
        if ($request->filled('search')) {
            $query->where('title', 'like', '%' . $request->search . '%');
        }
        $blogs = $query->latest()->paginate(20)->withQueryString();
        return view('admin.blogs', compact('blogs'));
    }

    public function deleteBlog(Blog $blog)
    {
        $blog->delete();
        return back()->with('success', 'Blog dihapus.');
    }
}
