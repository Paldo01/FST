<?php

namespace App\Http\Controllers;

use App\Models\Fasilitas;
use App\Models\LogAktivitas;
use App\Models\Peminjaman;
use App\Models\Pengguna;
use App\Notifications\SystemNotification;
use Illuminate\Http\Request;

class PeminjamanController extends Controller
{
    public function index(Request $request)
    {
        return redirect()->route('peminjaman.status');
    }

    /**
     * Menampilkan status peminjaman yang sedang aktif / dalam proses.
     */
    public function status(Request $request)
    {
        $userId = auth()->id();

        // Ambil peminjaman aktif (menunggu persetujuan atau disetujui/sedang berjalan)
        $peminjamanAktif = Peminjaman::where('pengguna_id', $userId)
            ->with(['fasilitas.kategori', 'pengembalian'])
            ->whereIn('status_pengajuan', ['menunggu', 'disetujui'])
            ->latest('created_at')
            ->get();

        $countMenunggu = $peminjamanAktif->where('status_pengajuan', 'menunggu')->count();
        $countDisetujui = $peminjamanAktif->where('status_pengajuan', 'disetujui')->count();

        $countRiwayat = Peminjaman::where('pengguna_id', $userId)
            ->whereIn('status_pengajuan', ['selesai', 'ditolak', 'dibatalkan'])
            ->count();

        $reputasiAkun = auth()->user()->reputasi_prioritas;

        return view('pengguna.peminjaman.status', compact(
            'peminjamanAktif',
            'countMenunggu',
            'countDisetujui',
            'countRiwayat',
            'reputasiAkun'
        ));
    }

    /**
     * Menampilkan riwayat peminjaman yang sudah selesai atau ditolak.
     */
    public function riwayat(Request $request)
    {
        $userId = auth()->id();
        $cari = $request->input('cari');
        $status = $request->input('status');
        $bulan = $request->input('bulan');

        $query = Peminjaman::where('pengguna_id', $userId)
            ->with(['fasilitas.kategori', 'pengembalian', 'ulasan'])
            ->whereIn('status_pengajuan', ['selesai', 'ditolak', 'dibatalkan']);

        if ($cari) {
            $query->where(function($q) use ($cari) {
                $q->where('kode_peminjaman', 'like', "%{$cari}%")
                  ->orWhere('tujuan_peminjaman', 'like', "%{$cari}%")
                  ->orWhereHas('fasilitas', function($qf) use ($cari) {
                      $qf->where('nama_fasilitas', 'like', "%{$cari}%");
                  });
            });
        }

        if ($status && in_array($status, ['selesai', 'ditolak', 'dibatalkan'])) {
            $query->where('status_pengajuan', $status);
        }

        if ($bulan) {
            $carbonBulan = \Carbon\Carbon::parse($bulan);
            $query->whereYear('tanggal_mulai', $carbonBulan->year)
                  ->whereMonth('tanggal_mulai', $carbonBulan->month);
        }

        $riwayatList = $query->latest('tanggal_mulai')->paginate(10)->withQueryString();

        $countAktif = Peminjaman::where('pengguna_id', $userId)
            ->whereIn('status_pengajuan', ['menunggu', 'disetujui'])
            ->count();

        $countSelesai = Peminjaman::where('pengguna_id', $userId)->where('status_pengajuan', 'selesai')->count();
        $countDitolak = Peminjaman::where('pengguna_id', $userId)->whereIn('status_pengajuan', ['ditolak', 'dibatalkan'])->count();

        return view('pengguna.peminjaman.riwayat', compact(
            'riwayatList',
            'countAktif',
            'countSelesai',
            'countDitolak',
            'cari',
            'status',
            'bulan'
        ));
    }

    /**
     * Membatalkan pengajuan peminjaman oleh pengguna (jika masih berstatus menunggu).
     */
    public function batalkan(Peminjaman $peminjaman)
    {
        if ($peminjaman->pengguna_id !== auth()->id()) {
            abort(403);
        }

        if ($peminjaman->status_pengajuan !== 'menunggu') {
            return back()->withErrors(['pesan' => 'Hanya pengajuan dengan status menunggu yang dapat dibatalkan.']);
        }

        $peminjaman->status_pengajuan = 'dibatalkan';
        $peminjaman->alasan_penolakan = 'Dibatalkan oleh peminjam';
        $peminjaman->save();

        LogAktivitas::catat('batalkan_peminjaman', 'Membatalkan pengajuan peminjaman: ' . $peminjaman->kode_peminjaman);

        // Evaluasi reputasi pembatalan setelah pembatalan disimpan
        $jumlahBatal = auth()->user()->jumlah_pembatalan;
        $pesanSukses = 'Pengajuan peminjaman berhasil dibatalkan.';
        if ($jumlahBatal >= 4) {
            $pesanSukses .= ' Perhatian: Anda telah membatalkan ' . $jumlahBatal . ' peminjaman dalam 60 hari terakhir sehingga prioritas akun Anda berada pada tingkat terendah.';
        } elseif ($jumlahBatal === 3) {
            $pesanSukses .= ' Perhatian: Anda telah membatalkan 3 peminjaman dalam 60 hari terakhir sehingga prioritas akun Anda diturunkan.';
        }

        return redirect()->route('peminjaman.status')
            ->with('pesan_sukses', $pesanSukses);
    }

    public function create(Request $request)
    {
        $fasilitasId = $request->input('fasilitas', $request->input('fasilitas_id'));
        if ($fasilitasId) {
            return redirect()->route('katalog.ruang.detail', [
                'fasilitas' => $fasilitasId,
                'ajukan' => 1,
            ]);
        }

        return redirect()->route('katalog.ruang')
            ->with('info', 'Silakan pilih ruangan di Katalog Ruang untuk mengajukan peminjaman.');
    }

    public function store(Request $request)
    {
        // Jika form mengirim tanggal_peminjaman, jam_mulai, dan jam_selesai terpisah
        if ($request->filled('tanggal_peminjaman') && $request->filled('jam_mulai') && $request->filled('jam_selesai')) {
            $tgl = $request->input('tanggal_peminjaman');
            $request->merge([
                'tanggal_mulai' => $tgl . ' ' . $request->input('jam_mulai') . ':00',
                'tanggal_selesai' => $tgl . ' ' . $request->input('jam_selesai') . ':00',
            ]);
        }

        $validated = $request->validate([
            'fasilitas_id' => 'required|exists:fasilitas,id',
            'tanggal_mulai' => 'required|date|after_or_equal:today',
            'tanggal_selesai' => 'required|date|after:tanggal_mulai',
            'tujuan_peminjaman' => 'required|string|max:1000',
            'jumlah_peserta' => 'nullable|integer|min:1',
            'berkas_persyaratan' => 'required|file|mimes:pdf|max:5120',
        ], [
            'berkas_persyaratan.required' => 'Berkas persyaratan (surat peminjaman) wajib diunggah.',
            'berkas_persyaratan.file' => 'Berkas persyaratan harus berupa file.',
            'berkas_persyaratan.mimes' => 'Berkas persyaratan harus berformat PDF.',
            'berkas_persyaratan.max' => 'Ukuran berkas persyaratan maksimal 5MB.',
        ]);

        // Conflict checking: cek jadwal ganda
        $fasilitas = Fasilitas::with('kategori')->findOrFail($validated['fasilitas_id']);

        if ($fasilitas->kategori->jenis !== 'ruangan') {
            return back()->withErrors([
                'fasilitas_id' => 'Peminjaman peralatan/barang hanya dapat dilakukan langsung melalui Admin di loket.',
            ])->withInput();
        }

        if (!$fasilitas->tersediaPadaWaktu($validated['tanggal_mulai'], $validated['tanggal_selesai'])) {
            $konflik = Peminjaman::where('fasilitas_id', $fasilitas->id)
                ->whereIn('status_pengajuan', ['menunggu', 'disetujui'])
                ->where(function ($q) use ($validated) {
                    $q->where('tanggal_mulai', '<', $validated['tanggal_selesai'])
                      ->where('tanggal_selesai', '>', $validated['tanggal_mulai']);
                })
                ->first();

            $detailKonflik = $konflik 
                ? " (Sedang dipinjam pukul {$konflik->tanggal_mulai->format('H.i')} - {$konflik->tanggal_selesai->format('H.i')} WIB untuk '{$konflik->tujuan_peminjaman}')"
                : '';

            return back()->withErrors([
                'fasilitas_id' => 'Fasilitas ini sudah dipesan pada rentang waktu yang dipilih' . $detailKonflik . '. Silakan pilih waktu lain yang berbeda.',
            ])->withInput();
        }

        if ($request->hasFile('berkas_persyaratan')) {
            $validated['berkas_persyaratan'] = $request->file('berkas_persyaratan')
                ->store('berkas-peminjaman', 'public');
        }

        $validated['pengguna_id'] = auth()->id();
        $validated['status_pengajuan'] = 'menunggu';

        $peminjaman = Peminjaman::create($validated);

        $notifikasi = new SystemNotification(
            'Pengajuan peminjaman baru',
            auth()->user()->nama_lengkap . ' mengajukan peminjaman ' . $fasilitas->nama_fasilitas . '.',
            route('admin.verifikasi.index', absolute: false),
        );

        Pengguna::whereIn('peran', ['admin', 'super_admin'])->get()->each->notify($notifikasi);

        LogAktivitas::catat('ajukan_peminjaman', 'Mengajukan peminjaman fasilitas: ' . $fasilitas->nama_fasilitas);

        return redirect()->route('peminjaman.index')
            ->with('pesan_sukses', 'Pengajuan peminjaman berhasil dikirim! Menunggu persetujuan admin.');
    }

    public function show(Peminjaman $peminjaman)
    {
        // Pastikan hanya pemilik, admin, atau super_admin yang bisa melihat
        if (auth()->user()->isPengguna() && $peminjaman->pengguna_id !== auth()->id()) {
            abort(403);
        }

        $peminjaman->load(['fasilitas.kategori', 'pengguna', 'pengembalian.admin', 'ulasan']);

        return view('pengguna.peminjaman.detail', compact('peminjaman'));
    }

    /* ---- Admin: Verifikasi ---- */

    public function verifikasiIndex(Request $request)
    {
        $cutoff = now()->subDays(60)->toDateTimeString();

        $query = Peminjaman::with(['pengguna', 'fasilitas.kategori'])
            ->join('pengguna', 'peminjaman.pengguna_id', '=', 'pengguna.id')
            ->select('peminjaman.*')
            ->selectRaw("
                (SELECT COUNT(*) FROM peminjaman AS p_sub 
                 WHERE p_sub.pengguna_id = peminjaman.pengguna_id 
                   AND p_sub.status_pengajuan = 'dibatalkan' 
                   AND p_sub.updated_at >= '{$cutoff}') AS batal_count
            ")
            ->selectRaw("
                CASE 
                    WHEN (SELECT COUNT(*) FROM peminjaman AS p_sub WHERE p_sub.pengguna_id = peminjaman.pengguna_id AND p_sub.status_pengajuan = 'dibatalkan' AND p_sub.updated_at >= '{$cutoff}') >= 4 THEN 10
                    WHEN (SELECT COUNT(*) FROM peminjaman AS p_sub WHERE p_sub.pengguna_id = peminjaman.pengguna_id AND p_sub.status_pengajuan = 'dibatalkan' AND p_sub.updated_at >= '{$cutoff}') = 3 AND pengguna.jenis_pengguna = 'dosen' THEN 50
                    WHEN (SELECT COUNT(*) FROM peminjaman AS p_sub WHERE p_sub.pengguna_id = peminjaman.pengguna_id AND p_sub.status_pengajuan = 'dibatalkan' AND p_sub.updated_at >= '{$cutoff}') = 3 THEN 30
                    WHEN pengguna.jenis_pengguna = 'dosen' THEN 100
                    ELSE 80
                END AS skor_prioritas
            ");

        // Filter Pencarian (nama peminjam, nomor identitas, atau nama fasilitas)
        if ($request->filled('cari')) {
            $cari = $request->cari;
            $query->where(function ($q) use ($cari) {
                $q->whereHas('pengguna', function ($qu) use ($cari) {
                    $qu->where('nama_lengkap', 'like', "%{$cari}%")
                       ->orWhere('nomor_identitas', 'like', "%{$cari}%");
                })->orWhereHas('fasilitas', function ($qf) use ($cari) {
                    $qf->where('nama_fasilitas', 'like', "%{$cari}%");
                });
            });
        }

        // Filter Status Pengajuan
        if ($request->filled('status')) {
            $query->where('peminjaman.status_pengajuan', $request->status);
        }

        // Filter Prioritas
        if ($request->filled('prioritas')) {
            $prioritas = $request->prioritas;
            if ($prioritas === 'dosen') {
                $query->where('pengguna.jenis_pengguna', 'dosen')
                      ->whereRaw("(SELECT COUNT(*) FROM peminjaman AS p_sub WHERE p_sub.pengguna_id = peminjaman.pengguna_id AND p_sub.status_pengajuan = 'dibatalkan' AND p_sub.updated_at >= '{$cutoff}') < 3");
            } elseif ($prioritas === 'normal') {
                $query->where('pengguna.jenis_pengguna', '!=', 'dosen')
                      ->whereRaw("(SELECT COUNT(*) FROM peminjaman AS p_sub WHERE p_sub.pengguna_id = peminjaman.pengguna_id AND p_sub.status_pengajuan = 'dibatalkan' AND p_sub.updated_at >= '{$cutoff}') < 3");
            } elseif ($prioritas === 'perhatian') {
                $query->whereRaw("(SELECT COUNT(*) FROM peminjaman AS p_sub WHERE p_sub.pengguna_id = peminjaman.pengguna_id AND p_sub.status_pengajuan = 'dibatalkan' AND p_sub.updated_at >= '{$cutoff}') = 3");
            } elseif ($prioritas === 'rendah') {
                $query->whereRaw("(SELECT COUNT(*) FROM peminjaman AS p_sub WHERE p_sub.pengguna_id = peminjaman.pengguna_id AND p_sub.status_pengajuan = 'dibatalkan' AND p_sub.updated_at >= '{$cutoff}') >= 4");
            }
        }

        // Filter Tanggal
        if ($request->filled('tanggal')) {
            $query->whereDate('peminjaman.tanggal_mulai', $request->tanggal);
        }

        $pengajuan = $query->orderByRaw("CASE WHEN peminjaman.status_pengajuan = 'menunggu' THEN 0 ELSE 1 END")
            ->orderByDesc('skor_prioritas')
            ->latest('peminjaman.id')
            ->paginate(10)
            ->withQueryString();

        return view('admin.verifikasi.index', compact('pengajuan'));
    }

    public function setujui(Request $request, Peminjaman $peminjaman)
    {
        $request->validate([
            'catatan_persetujuan' => 'nullable|string|max:500',
        ]);

        $peminjaman->update([
            'status_pengajuan' => 'disetujui',
            'catatan_persetujuan' => $request->catatan_persetujuan,
        ]);

        $pesanNotif = 'Pengajuan peminjaman #' . $peminjaman->id . ' telah disetujui.';
        if ($request->filled('catatan_persetujuan')) {
            $pesanNotif .= ' Catatan: ' . $request->catatan_persetujuan;
        }

        $peminjaman->pengguna->notify(new SystemNotification(
            'Peminjaman disetujui',
            $pesanNotif,
            route('peminjaman.status', absolute: false),
        ));

        $logMsg = 'Menyetujui peminjaman #' . $peminjaman->id . ' oleh ' . $peminjaman->pengguna->nama_lengkap;
        if ($request->filled('catatan_persetujuan')) {
            $logMsg .= ' (Catatan: ' . $request->catatan_persetujuan . ')';
        }
        LogAktivitas::catat('setujui_peminjaman', $logMsg);

        return back()->with('pesan_sukses', 'Peminjaman berhasil disetujui!');
    }

    public function tolak(Request $request, Peminjaman $peminjaman)
    {
        $request->validate([
            'alasan_penolakan' => 'required|string|max:500',
        ], [
            'alasan_penolakan.required' => 'Alasan penolakan wajib diisi.',
            'alasan_penolakan.max' => 'Alasan penolakan maksimal 500 karakter.',
        ]);

        $peminjaman->update([
            'status_pengajuan' => 'ditolak',
            'alasan_penolakan' => $request->alasan_penolakan,
        ]);
        $peminjaman->pengguna->notify(new SystemNotification(
            'Peminjaman ditolak',
            'Pengajuan peminjaman #' . $peminjaman->id . ' ditolak. Alasan: ' . $request->alasan_penolakan,
            route('peminjaman.status', absolute: false),
        ));

        LogAktivitas::catat('tolak_peminjaman', 'Menolak peminjaman #' . $peminjaman->id . ': ' . $request->alasan_penolakan);

        return back()->with('pesan_sukses', 'Peminjaman telah ditolak.');
    }

    /* ---- Admin: Riwayat Semua Peminjaman ---- */

    public function adminRiwayat(Request $request)
    {
        $query = Peminjaman::with(['pengguna', 'fasilitas.kategori', 'pengembalian.admin']);

        // Filter pencarian nama peminjam / NIM / fasilitas / keperluan
        if ($request->filled('cari')) {
            $cari = trim($request->cari);
            $query->where(function ($q) use ($cari) {
                $q->whereHas('pengguna', function ($qu) use ($cari) {
                    $qu->where('nama_lengkap', 'like', "%{$cari}%")
                       ->orWhere('nomor_identitas', 'like', "%{$cari}%");
                })->orWhereHas('fasilitas', function ($qf) use ($cari) {
                    $qf->where('nama_fasilitas', 'like', "%{$cari}%");
                })->orWhere('tujuan_peminjaman', 'like', "%{$cari}%");
            });
        }

        // Filter status
        if ($request->filled('status')) {
            $query->where('status_pengajuan', $request->status);
        }

        // Filter tanggal
        if ($request->filled('tanggal')) {
            $query->whereDate('tanggal_mulai', $request->tanggal);
        }

        $riwayat = $query->orderByDesc('tanggal_mulai')
            ->orderByDesc('id')
            ->paginate(10)
            ->withQueryString();

        return view('admin.riwayat.index', compact('riwayat'));
    }

    /**
     * Serve berkas persyaratan PDF secara langsung via stream PHP
     * Bekerja tanpa membutuhkan storage:link (kompatibel penuh dengan shared hosting InfinityFree)
     */
    public function serveBerkas(string $path)
    {
        return $this->serveStorageFile($path);
    }

    /**
     * Serve semua file media publik (logo, foto fasilitas, pdf) langsung via PHP stream
     * Memastikan gambar & logo selalu tampil di InfinityFree meskipun tanpa symlink `storage`
     */
    public function serveStorageFile(string $path)
    {
        // Cegah directory traversal
        $cleanPath = ltrim(str_replace(['../', '..\\'], '', $path), '/\\');
        
        $mime = 'application/octet-stream';
        $ext = strtolower(pathinfo($cleanPath, PATHINFO_EXTENSION));
        $mimes = [
            'png'  => 'image/png',
            'jpg'  => 'image/jpeg',
            'jpeg' => 'image/jpeg',
            'gif'  => 'image/gif',
            'svg'  => 'image/svg+xml',
            'webp' => 'image/webp',
            'ico'  => 'image/x-icon',
            'pdf'  => 'application/pdf',
        ];
        if (isset($mimes[$ext])) {
            $mime = $mimes[$ext];
        }

        // 1. Cek disk public via Storage facade
        if (\Illuminate\Support\Facades\Storage::disk('public')->exists($cleanPath)) {
            return \Illuminate\Support\Facades\Storage::disk('public')->response($cleanPath, basename($cleanPath), [
                'Content-Type' => $mime,
                'Content-Disposition' => 'inline; filename="' . basename($cleanPath) . '"'
            ]);
        }

        // 2. Cek path fisik storage_path('app/public/...')
        $fullPath = storage_path('app/public/' . $cleanPath);
        if (file_exists($fullPath)) {
            return response()->file($fullPath, [
                'Content-Type' => $mime,
                'Content-Disposition' => 'inline; filename="' . basename($cleanPath) . '"'
            ]);
        }

        // 3. Fallback jika file ada di public/...
        $publicPath = public_path($cleanPath);
        if (file_exists($publicPath)) {
            return response()->file($publicPath, [
                'Content-Type' => $mime,
                'Content-Disposition' => 'inline; filename="' . basename($cleanPath) . '"'
            ]);
        }

        abort(404, 'File tidak ditemukan.');
    }

    /**
     * API: Cek ketersediaan fasilitas pada rentang waktu tertentu.
     */
    public function cekKetersediaan(Request $request)
    {
        if ($request->filled('tanggal_peminjaman') && $request->filled('jam_mulai') && $request->filled('jam_selesai')) {
            $tgl = $request->input('tanggal_peminjaman');
            $request->merge([
                'tanggal_mulai' => $tgl . ' ' . $request->input('jam_mulai') . ':00',
                'tanggal_selesai' => $tgl . ' ' . $request->input('jam_selesai') . ':00',
            ]);
        }

        $request->validate([
            'fasilitas_id' => 'required|exists:fasilitas,id',
            'tanggal_mulai' => 'required|date',
            'tanggal_selesai' => 'required|date|after:tanggal_mulai',
        ]);

        $fasilitas = Fasilitas::findOrFail($request->fasilitas_id);
        
        // Cari peminjaman yang bentrok secara spesifik
        $konflik = Peminjaman::where('fasilitas_id', $fasilitas->id)
            ->whereIn('status_pengajuan', ['menunggu', 'disetujui'])
            ->where(function ($q) use ($request) {
                $q->where('tanggal_mulai', '<', $request->tanggal_selesai)
                  ->where('tanggal_selesai', '>', $request->tanggal_mulai);
            })
            ->first();

        $tersedia = is_null($konflik);

        // Ambil semua jadwal peminjaman pada tanggal tersebut agar user tahu jam berapa saja yang sudah terisi
        $tglPilihan = $request->input('tanggal_peminjaman') ?? substr($request->tanggal_mulai, 0, 10);
        $jadwalHariIni = Peminjaman::where('fasilitas_id', $fasilitas->id)
            ->whereIn('status_pengajuan', ['menunggu', 'disetujui'])
            ->whereDate('tanggal_mulai', '<=', $tglPilihan)
            ->whereDate('tanggal_selesai', '>=', $tglPilihan)
            ->orderBy('tanggal_mulai', 'asc')
            ->get()
            ->map(function ($p) {
                return [
                    'jam' => $p->tanggal_mulai->format('H.i') . ' - ' . $p->tanggal_selesai->format('H.i'),
                    'keperluan' => $p->tujuan_peminjaman,
                    'status' => $p->status_pengajuan === 'disetujui' ? 'Disetujui' : 'Menunggu Konfirmasi',
                ];
            });

        if ($tersedia) {
            $pesan = 'Fasilitas masih tersedia pada tanggal dan jam yang Anda pilih.';
        } else {
            $pesan = 'Sesuaikan waktu peminjaman dengan pemakaian ruangan. Silakan cek daftar jadwal terpakai di bawah dan pilih jam yang lain.';
        }

        return response()->json([
            'tersedia' => $tersedia,
            'pesan' => $pesan,
            'konflik' => $konflik ? [
                'jam_mulai' => $konflik->tanggal_mulai->format('H.i'),
                'jam_selesai' => $konflik->tanggal_selesai->format('H.i'),
                'keperluan' => $konflik->tujuan_peminjaman,
            ] : null,
            'jadwal_hari_ini' => $jadwalHariIni,
        ]);
    }

    /* ---- Admin: Input Peminjaman Langsung ---- */

    public function adminCreate(Request $request)
    {
        // Hanya ambil fasilitas yang jenis kategorinya 'peralatan'
        $fasilitasQuery = Fasilitas::with('kategori')
            ->whereHas('kategori', function($q) {
                $q->where('jenis', 'peralatan');
            });

        $fasilitas = $fasilitasQuery->get();

        // Peminjaman peralatan yang sedang berjalan (status disetujui & belum dikembalikan)
        $sedangDipinjamCounts = Peminjaman::whereIn('status_pengajuan', ['disetujui'])
            ->whereDate('tanggal_mulai', '<=', now())
            ->whereDate('tanggal_selesai', '>=', now())
            ->selectRaw('fasilitas_id, COUNT(*) as total')
            ->groupBy('fasilitas_id')
            ->pluck('total', 'fasilitas_id')
            ->toArray();

        $sedangDipinjamIds = $fasilitas->filter(function ($item) use ($sedangDipinjamCounts) {
            return ($sedangDipinjamCounts[$item->id] ?? 0) >= $item->total_unit;
        })->pluck('id')->toArray();
            
        $pengguna = \App\Models\Pengguna::whereNotNull('jenis_pengguna')
            ->where('status_akun', 'aktif')
            ->orderBy('nama_lengkap', 'asc')
            ->get();

        $selectedAlatId = $request->input('alat_id');

        return view('admin.peminjaman.buat', compact('fasilitas', 'pengguna', 'sedangDipinjamIds', 'sedangDipinjamCounts', 'selectedAlatId'));
    }

    public function adminStore(Request $request)
    {
        $validated = $request->validate([
            'pengguna_id' => 'required|exists:pengguna,id',
            'fasilitas_id' => 'required|exists:fasilitas,id',
            'tanggal_mulai' => 'required|date',
            'tujuan_peminjaman' => 'required|string|max:1000',
        ]);

        $fasilitas = Fasilitas::with('kategori')->findOrFail($validated['fasilitas_id']);

        // Cek apakah stok unit alat masih tersedia
        $sedangDipinjamCount = Peminjaman::where('fasilitas_id', $fasilitas->id)
            ->whereIn('status_pengajuan', ['disetujui'])
            ->count();

        if ($sedangDipinjamCount >= $fasilitas->total_unit) {
            return back()->withErrors([
                'fasilitas_id' => 'Semua unit alat ini (' . $fasilitas->jumlah_formatted . ') sedang dipinjam dan belum dikembalikan.',
            ])->withInput();
        }

        // Set tanggal selesai dummy agar database tidak error, 
        // durasi asli dihitung nanti saat alat dikembalikan
        $validated['tanggal_selesai'] = \Carbon\Carbon::parse($validated['tanggal_mulai'])->addYears(10);
        $validated['status_pengajuan'] = 'disetujui';
        
        $peminjaman = Peminjaman::create($validated);

        $peminjaman->load('pengguna');
        if ($peminjaman->pengguna) {
            $peminjaman->pengguna->notify(new SystemNotification(
                'Peminjaman alat tercatat',
                'Peminjaman ' . $fasilitas->nama_fasilitas . ' (#' . $peminjaman->id . ') telah dicatat oleh Admin dan sedang aktif berjalan.',
                route('peminjaman.status', absolute: false),
            ));
        }

        LogAktivitas::catat('ajukan_peminjaman', 'Admin menginput peminjaman untuk: ' . $fasilitas->nama_fasilitas);

        return redirect()->route('admin.pengembalian.index')
            ->with('pesan_sukses', 'Peminjaman berhasil diinput dan langsung disetujui (berjalan).');
    }

    /* ---- Admin: Input Jadwal Ruangan ---- */

    public function adminCreateRuangan()
    {
        // Hanya ambil fasilitas yang jenis kategorinya 'ruangan'
        $fasilitas = Fasilitas::with('kategori')
            ->where('status', 'tersedia')
            ->whereHas('kategori', function($q) {
                $q->where('jenis', 'ruangan');
            })
            ->get();
            
        $pengguna = \App\Models\Pengguna::whereNotNull('jenis_pengguna')->get();

        return view('admin.jadwal.buat', compact('fasilitas', 'pengguna'));
    }

    public function adminStoreRuangan(Request $request)
    {
        $validated = $request->validate([
            'pengguna_id' => 'required|exists:pengguna,id',
            'fasilitas_id' => 'required|exists:fasilitas,id',
            'tanggal_mulai' => 'required|date',
            'tanggal_selesai' => 'required|date|after:tanggal_mulai',
            'tujuan_peminjaman' => 'required|string|max:1000',
        ]);

        $fasilitas = Fasilitas::with('kategori')->findOrFail($validated['fasilitas_id']);

        // Cek konflik jadwal
        if (!$fasilitas->tersediaPadaWaktu($validated['tanggal_mulai'], $validated['tanggal_selesai'])) {
            return back()->withErrors([
                'tanggal_mulai' => 'Jadwal bentrok! Ruangan ini sudah dipesan/ada jadwal pada waktu tersebut.',
            ])->withInput();
        }

        $validated['status_pengajuan'] = 'disetujui';

        $peminjaman = Peminjaman::create($validated);
        
        LogAktivitas::catat('ajukan_peminjaman', 'Admin menginput jadwal ruangan untuk: ' . $fasilitas->nama_fasilitas);

        return redirect()->route('admin.verifikasi.index')
            ->with('pesan_sukses', 'Jadwal ruangan berhasil diinput dan masuk ke kalender.');
    }
}
