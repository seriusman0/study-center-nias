<?php

namespace App\Http\Controllers\Web\Admin;

use App\Http\Controllers\Controller;
use App\Models\Cabang;
use App\Models\MentorPresensi;
use App\Models\Role;
use App\Models\User;
use App\Support\JurnalWeek;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class MentorPresensiAdminController extends Controller
{
    public function index(Request $request)
    {
        $user = $request->user();
        [$from, $to] = $this->resolvePeriod($request);

        $q = MentorPresensi::with(['mentor:id,name,username', 'cabang:id,nama', 'kelas:id,nama'])
            ->whereBetween('tanggal', [$from->toDateString(), $to->toDateString()]);

        if (! $user->isAdmin()) {
            if ($user->cabang_id) {
                $q->where('cabang_id', $user->cabang_id);
            } else {
                $q->whereRaw('1 = 0');
            }
        }
        if ($request->filled('cabang_id')) $q->where('cabang_id', $request->cabang_id);
        if ($request->filled('mentor_id')) $q->where('mentor_id', $request->mentor_id);

        $records = $q->latest('tanggal')->latest('jam_datang')->paginate(20)->withQueryString();

        $cabangs = $user->isAdmin() ? Cabang::orderBy('nama')->get() : collect();
        $mentors = $this->mentorList($user);

        return view('admin.mentor-presensi.index', compact('records', 'cabangs', 'mentors', 'from', 'to'));
    }

    public function reports(Request $request)
    {
        $user = $request->user();
        [$from, $to] = $this->resolvePeriod($request);

        $data = $this->buildReportData($request, $from, $to);

        $cabangs = $user->isAdmin() ? Cabang::orderBy('nama')->get() : collect();

        return view('admin.mentor-presensi.reports', array_merge($data, [
            'cabangs'   => $cabangs,
            'from'      => $from,
            'to'        => $to,
            'cabangId'  => $request->cabang_id,
        ]));
    }

    public function exportExcel(Request $request)
    {
        [$from, $to] = $this->resolvePeriod($request);
        $data = $this->buildReportData($request, $from, $to);

        $filename = sprintf('presensi-mentor-%s-%s.csv', $from->toDateString(), $to->toDateString());

        return response()->streamDownload(function () use ($data, $from, $to) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");

            fputcsv($out, ['Laporan Presensi Mentor']);
            fputcsv($out, ['Periode', $from->toDateString() . ' s/d ' . $to->toDateString()]);
            fputcsv($out, []);

            fputcsv($out, ['Ringkasan Total']);
            fputcsv($out, ['Total Sesi', $data['totals']['sesi']]);
            fputcsv($out, ['Total Jam', $data['totals']['jam']]);
            fputcsv($out, ['Total Murid (sum)', $data['totals']['murid']]);
            fputcsv($out, ['Mentor Aktif', $data['totals']['mentor_aktif']]);
            fputcsv($out, []);

            fputcsv($out, ['Per Mentor']);
            fputcsv($out, ['Mentor', 'Sesi', 'Total Jam', 'Total Murid', 'Rata-rata Murid/Sesi']);
            foreach ($data['perMentor'] as $r) {
                fputcsv($out, [
                    $r->mentor?->name ?? '—',
                    $r->sesi,
                    round($r->menit_total / 60, 2),
                    $r->murid_total,
                    round((float) $r->murid_avg, 1),
                ]);
            }
            fputcsv($out, []);

            fputcsv($out, ['Per Cabang']);
            fputcsv($out, ['Cabang', 'Sesi', 'Total Murid']);
            foreach ($data['perCabang'] as $r) {
                fputcsv($out, [$r->cabang?->nama ?? '—', $r->sesi, $r->murid_total]);
            }
            fputcsv($out, []);

            fputcsv($out, ['Detail']);
            fputcsv($out, ['Tanggal', 'Mentor', 'Cabang', 'Kelas', 'Jam Datang', 'Jam Pulang', 'Durasi (jam)', 'Jumlah Murid']);
            foreach ($data['detail'] as $r) {
                fputcsv($out, [
                    $r->tanggal->toDateString(),
                    $r->mentor?->name ?? '—',
                    $r->cabang?->nama ?? '—',
                    $r->kelas?->nama ?? '—',
                    substr((string) $r->jam_datang, 0, 5),
                    substr((string) $r->jam_pulang, 0, 5),
                    round($r->durasi_menit / 60, 2),
                    $r->jumlah_murid,
                ]);
            }

            fclose($out);
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    public function exportPdf(Request $request)
    {
        [$from, $to] = $this->resolvePeriod($request);
        $data = $this->buildReportData($request, $from, $to);

        $cabangNama = null;
        if ($request->filled('cabang_id')) {
            $cabangNama = Cabang::where('id', $request->cabang_id)->value('nama');
        }

        $pdf = Pdf::loadView('admin.mentor-presensi.export-pdf', array_merge($data, [
            'from'        => $from,
            'to'          => $to,
            'cabangNama'  => $cabangNama,
            'generatedAt' => now(),
        ]))->setPaper('a4', 'landscape');

        return $pdf->download(sprintf('presensi-mentor-%s-%s.pdf', $from->toDateString(), $to->toDateString()));
    }

    private function buildReportData(Request $request, Carbon $from, Carbon $to): array
    {
        $user = $request->user();
        $base = MentorPresensi::query()
            ->whereBetween('tanggal', [$from->toDateString(), $to->toDateString()]);

        if (! $user->isAdmin()) {
            if ($user->cabang_id) {
                $base->where('cabang_id', $user->cabang_id);
            } else {
                $base->whereRaw('1 = 0');
            }
        } elseif ($request->filled('cabang_id')) {
            $base->where('cabang_id', $request->cabang_id);
        }

        if ($request->filled('mentor_id')) {
            $base->where('mentor_id', $request->mentor_id);
        }

        $perMentor = (clone $base)
            ->selectRaw('mentor_id,
                COUNT(*) as sesi,
                SUM(TIMESTAMPDIFF(MINUTE, jam_datang, jam_pulang)) as menit_total,
                SUM(jumlah_murid) as murid_total,
                AVG(jumlah_murid) as murid_avg')
            ->groupBy('mentor_id')
            ->with('mentor:id,name,username')
            ->get();

        $perCabang = (clone $base)
            ->selectRaw('cabang_id, SUM(jumlah_murid) as murid_total, COUNT(*) as sesi')
            ->groupBy('cabang_id')
            ->with('cabang:id,nama')
            ->get();

        $trend = (clone $base)
            ->selectRaw('tanggal, COUNT(*) as sesi, SUM(jumlah_murid) as murid, SUM(TIMESTAMPDIFF(MINUTE, jam_datang, jam_pulang)) as menit')
            ->groupBy('tanggal')
            ->orderBy('tanggal')
            ->get();

        $detail = (clone $base)
            ->with(['mentor:id,name', 'cabang:id,nama', 'kelas:id,nama'])
            ->orderBy('tanggal')
            ->orderBy('jam_datang')
            ->get();

        $totalSesi  = $detail->count();
        $totalMenit = $detail->sum(fn($r) => $r->durasi_menit);
        
        // Get unique students from presensi table
        $presensiQuery = \Illuminate\Support\Facades\DB::table('presensi')
            ->whereBetween('tanggal', [$from->toDateString(), $to->toDateString()]);
            
        if (! $user->isAdmin()) {
            if ($user->cabang_id) {
                $presensiQuery->where('cabang_id', $user->cabang_id);
            } else {
                $presensiQuery->whereRaw('1 = 0');
            }
        } elseif ($request->filled('cabang_id')) {
            $presensiQuery->where('cabang_id', $request->cabang_id);
        }
        
        if ($request->filled('mentor_id')) {
            $presensiQuery->where('mentor_id', $request->mentor_id);
        }
        
        $presensiIds = $presensiQuery->pluck('id');
        
        $totalMurid = \Illuminate\Support\Facades\DB::table('presensi_students')
            ->whereIn('presensi_id', $presensiIds)
            ->where('status', 'hadir')
            ->distinct()
            ->count('user_id');
            
        // Overwrite perMentor murid_total
        $mentorUniqueStudents = \Illuminate\Support\Facades\DB::table('presensi_students as ps')
            ->join('presensi as p', 'p.id', '=', 'ps.presensi_id')
            ->whereIn('p.id', $presensiIds)
            ->where('ps.status', 'hadir')
            ->select('p.mentor_id', \Illuminate\Support\Facades\DB::raw('COUNT(DISTINCT ps.user_id) as unique_students'))
            ->groupBy('p.mentor_id')
            ->pluck('unique_students', 'p.mentor_id');
            
        foreach ($perMentor as $r) {
            $r->murid_total = $mentorUniqueStudents->get($r->mentor_id, 0);
        }

        // Overwrite perCabang murid_total
        $cabangUniqueStudents = \Illuminate\Support\Facades\DB::table('presensi_students as ps')
            ->join('presensi as p', 'p.id', '=', 'ps.presensi_id')
            ->whereIn('p.id', $presensiIds)
            ->where('ps.status', 'hadir')
            ->select('p.cabang_id', \Illuminate\Support\Facades\DB::raw('COUNT(DISTINCT ps.user_id) as unique_students'))
            ->groupBy('p.cabang_id')
            ->pluck('unique_students', 'p.cabang_id');
            
        foreach ($perCabang as $r) {
            $r->murid_total = $cabangUniqueStudents->get($r->cabang_id, 0);
        }
        
        $mentorAktif = $detail->pluck('mentor_id')->unique()->count();

        return [
            'perMentor' => $perMentor,
            'perCabang' => $perCabang,
            'trend'     => $trend,
            'detail'    => $detail,
            'totals'    => [
                'sesi'         => $totalSesi,
                'jam'          => round($totalMenit / 60, 2),
                'murid'        => $totalMurid,
                'mentor_aktif' => $mentorAktif,
            ],
        ];
    }

    private function resolvePeriod(Request $request): array
    {
        $today = JurnalWeek::today();
        $from = $request->filled('from')
            ? Carbon::parse($request->from, JurnalWeek::TZ)->startOfDay()
            : $today->copy()->subDays(29);
        $to = $request->filled('to')
            ? Carbon::parse($request->to, JurnalWeek::TZ)->startOfDay()
            : $today->copy();
        if ($to->gt($today)) $to = $today->copy();
        if ($from->gt($to)) $from = $to->copy();

        return [$from, $to];
    }

    private function mentorList($user)
    {
        $mentorRoleId = Role::where('name', 'mentor')->value('id');
        if (! $mentorRoleId) return collect();
        $q = User::where('is_active', true)
            ->whereHas('roles', fn($r) => $r->where('roles.id', $mentorRoleId))
            ->orderBy('name');
        if (! $user->isAdmin() && $user->cabang_id) {
            $q->where('cabang_id', $user->cabang_id);
        }
        return $q->get(['id', 'name', 'username', 'cabang_id']);
    }
}
