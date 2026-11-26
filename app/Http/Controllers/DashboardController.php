<?php

namespace App\Http\Controllers;

use App\Models\Fasilitas;
use App\Models\LogAktivitas;
use App\Models\Peminjaman;
use App\Models\Pengembalian;
use App\Models\Pengguna;
use App\Models\UlasanLayanan;
use Illuminate\Support\Facades\DB;

class DashboardController extends Controller
{
    public function index()
    {
        $user = auth()->user();

        return match ($user->peran) {
            'super_admin' => $this->dashboardSuperAdmin(),
            'admin' => $this->dashboardAdmin(),
            default => $this->dashboardPengguna(),
        };
    }

    private function dashboardPengguna()
    {
        $user = auth()->user();

        // Eager-load kategori supaya badge "Belum Dikembalikan" tidak N+1
        $peminjamanAktif = Peminjaman::where('pengguna_id', $user->id)
            ->whereIn('status_pengajuan', ['menunggu', 'disetujui'])
            ->with(['fasilitas.kategori'])
            ->latest()
            ->get();

        // Satu query GROUP BY untuk semua statistik sekaligus
        $statusCounts = Peminjaman::where('pengguna_id', $user->id)
            ->selectRaw('status_pengajuan, COUNT(*) as total')
            ->groupBy('status_pengajuan')
            ->pluck('total', 'status_pengajuan');

        $statistik = [
            'total'     => $statusCounts->sum(),
            'menunggu'  => $statusCounts->get('menunggu', 0),
            'disetujui' => $statusCounts->get('disetujui', 0),
            'selesai'   => $statusCounts->get('selesai', 0),
        ];

        return view('pengguna.dashboard', compact('peminjamanAktif', 'statistik'));
    }

    private function dashboardAdmin()
    {
        $menungguVerifikasi = Peminjaman::where('status_pengajuan', 'menunggu')
            ->with(['pengguna', 'fasilitas.kategori'])
            ->latest()
            ->get();

        $pengajuanTerbaru = Peminjaman::with(['pengguna', 'fasilitas.kategori'])
            ->latest()
            ->limit(10)
            ->get();

        // Satu query untuk semua statistik status
        $statusCounts = Peminjaman::selectRaw('status_pengajuan, COUNT(*) as total')
            ->groupBy('status_pengajuan')
            ->pluck('total', 'status_pengajuan');

        $peminjamanBulanIni = Peminjaman::whereMonth('created_at', now()->month)
            ->whereYear('created_at', now()->year)
            ->count();

        // Grafik 6 bulan: satu query saja
        $grafikRaw = Peminjaman::selectRaw('YEAR(tanggal_mulai) as tahun, MONTH(tanggal_mulai) as bulan, COUNT(*) as total')
            ->where('tanggal_mulai', '>=', now()->subMonths(5)->startOfMonth())
            ->groupByRaw('YEAR(tanggal_mulai), MONTH(tanggal_mulai)')
            ->orderByRaw('tahun ASC, bulan ASC')
            ->get()
            ->keyBy(fn($r) => $r->tahun . '-' . $r->bulan);

        $grafikBulanan = [];
        for ($i = 5; $i >= 0; $i--) {
            $dt  = now()->subMonths($i);
            $key = $dt->year . '-' . (int) $dt->month;
            $grafikBulanan[] = [
                'bulan' => (int) $dt->month,
                'tahun' => (int) $dt->year,
                'total' => $grafikRaw->get($key)->total ?? 0,
            ];
        }

        $statistik = [
            'total_fasilitas'      => Fasilitas::count(),
            'fasilitas_tersedia'   => Fasilitas::where('status', 'tersedia')->count(),
            'peminjaman_bulan_ini' => $peminjamanBulanIni,
            'menunggu_verifikasi'  => $statusCounts->get('menunggu', 0),
            'disetujui'            => $statusCounts->get('disetujui', 0),
            'ditolak'              => $statusCounts->get('ditolak', 0),
            'total_peminjaman'     => $statusCounts->sum(),
            'pengembalian_pending' => Peminjaman::where('status_pengajuan', 'disetujui')
                ->whereDoesntHave('pengembalian')
                ->count(),
        ];

        return view('admin.dashboard', compact('menungguVerifikasi', 'pengajuanTerbaru', 'statistik', 'grafikBulanan'));
    }

    private function dashboardSuperAdmin()
    {
        // ── Statistik Utama (Real DB) ──────────────────────────────────────
        $statistik = [
            'total_admin'      => Pengguna::where('peran', 'admin')->count(),
            'total_peminjaman' => Peminjaman::count(),
            'total_ruangan'    => Fasilitas::whereHas('kategori', fn($q) => $q->where('jenis', 'ruangan'))->count(),
            'total_peralatan'  => Fasilitas::whereHas('kategori', fn($q) => $q->where('jenis', 'peralatan'))->count(),
            'total_pengguna'   => Pengguna::count(),
        ];

        // ── Status Peminjaman (Real DB) ────────────────────────────────────
        $statusCounts = [
            'pending'   => Peminjaman::where('status_pengajuan', 'menunggu')->count(),
            'disetujui' => Peminjaman::where('status_pengajuan', 'disetujui')->count(),
            'ditolak'   => Peminjaman::where('status_pengajuan', 'ditolak')->count(),
            'selesai'   => Peminjaman::where('status_pengajuan', 'selesai')->count(),
        ];

        // ── Aktivitas Terbaru dari LogAktivitas (Real DB) ──────────────────
        $ikonMap = [
            'setujui'    => ['icon' => 'check',      'bg' => 'bg-[#DCFCE7]', 'color' => 'text-[#16A34A]'],
            'tolak'      => ['icon' => 'x-circle',   'bg' => 'bg-[#FEE2E2]', 'color' => 'text-[#E11D48]'],
            'tambah'     => ['icon' => 'plus-circle', 'bg' => 'bg-[#DBEAFE]', 'color' => 'text-[#2563EB]'],
            'edit'       => ['icon' => 'edit-3',      'bg' => 'bg-[#FEF3C7]', 'color' => 'text-[#D97706]'],
            'hapus'      => ['icon' => 'trash-2',     'bg' => 'bg-[#FEE2E2]', 'color' => 'text-[#E11D48]'],
            'login'      => ['icon' => 'log-in',      'bg' => 'bg-[#F3E8FF]', 'color' => 'text-[#9333EA]'],
            'daftar'     => ['icon' => 'user-plus',   'bg' => 'bg-[#DCFCE7]', 'color' => 'text-[#16A34A]'],
            'default'    => ['icon' => 'activity',    'bg' => 'bg-[#F1F5F9]', 'color' => 'text-[#64748B]'],
        ];

        $logsRaw = LogAktivitas::with('pengguna')
            ->latest()
            ->limit(5)
            ->get();

        $aktivitasTerbaru = $logsRaw->map(function ($log) use ($ikonMap) {
            $aksi = strtolower($log->aksi ?? '');
            $key = 'default';
            foreach (array_keys($ikonMap) as $k) {
                if ($k !== 'default' && str_contains($aksi, $k)) {
                    $key = $k;
                    break;
                }
            }
            $ikon = $ikonMap[$key];
            $nama = $log->pengguna?->nama_lengkap ?? 'Sistem';
            return [
                'tipe'       => $key,
                'judul'      => $nama . ' — ' . ($log->deskripsi ?? $log->aksi),
                'waktu'      => $log->created_at->translatedFormat('d M Y, H:i'),
                'icon'       => $ikon['icon'],
                'bg_color'   => $ikon['bg'],
                'icon_color' => $ikon['color'],
            ];
        })->toArray();

        // ── Audit Log Terbaru ──────────────────────────────────────────────
        $latestLog = LogAktivitas::latest()->first();
        $auditLogTerbaru = $latestLog
            ? $latestLog->created_at->translatedFormat('d M Y, H:i')
            : 'Belum ada aktivitas';

        // ── Ringkasan Sistem (Real DB) ─────────────────────────────────────
        $ringkasanSistem = [
            'admin_aktif'        => Pengguna::where('peran', 'admin')->count(),
            'total_feedback'     => UlasanLayanan::count(),
            'audit_log_terbaru'  => $auditLogTerbaru,
        ];

        return view('super_admin.dashboard', compact('statistik', 'statusCounts', 'aktivitasTerbaru', 'ringkasanSistem'));
    }
}
