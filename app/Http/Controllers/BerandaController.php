<?php

namespace App\Http\Controllers;

use App\Models\Fasilitas;
use App\Models\KategoriFasilitas;
use App\Models\Peminjaman;
use Illuminate\Http\Request;
use Carbon\Carbon;

class BerandaController extends Controller
{
    public function index()
    {
        $kategoriList = KategoriFasilitas::withCount('fasilitas')->get();
        $totalRuangan = Fasilitas::whereHas('kategori', fn($q) => $q->where('jenis', 'ruangan'))->count();
        $totalAlat = Fasilitas::whereHas('kategori', fn($q) => $q->where('jenis', 'peralatan'))->count();
        $fasilitasTersedia = Fasilitas::where('status', 'tersedia')->count();
        $totalFasilitas = Fasilitas::count();
        $semuaFasilitas = Fasilitas::with('kategori')->orderBy('nama_fasilitas')->get();
        
        $fasilitasRuangan = $semuaFasilitas->where('kategori.jenis', 'ruangan')->groupBy('kategori.nama_kategori');
        $fasilitasAlat = $semuaFasilitas->where('kategori.jenis', 'peralatan')->groupBy('kategori.nama_kategori');

        // Data awal matriks langsung dirender server-side agar saat di-inspect di browser tidak muncul API call (instant & anti-scrape)
        $initialMatriks = $this->getMatriksData(now()->toDateString(), 'semua', 'ruangan');

        return view('beranda', compact('kategoriList', 'fasilitasTersedia', 'totalFasilitas', 'totalRuangan', 'totalAlat', 'fasilitasRuangan', 'fasilitasAlat', 'initialMatriks'));
    }

    public function katalogRuang(Request $request)
    {
        $cari = $request->input('cari');
        $kategoriAktif = $request->input('kategori');
        $tanggal = $request->input('tanggal');
        $urutkan = $request->input('urutkan', 'terbaru');

        $query = Fasilitas::with('kategori')
            ->whereHas('kategori', fn($q) => $q->where('jenis', 'ruangan'));
            
        if ($cari) {
            $query->where(function($q) use ($cari) {
                $q->where('nama_fasilitas', 'like', "%{$cari}%")
                  ->orWhere('deskripsi', 'like', "%{$cari}%")
                  ->orWhereHas('kategori', function($qk) use ($cari) {
                      $qk->where('nama_kategori', 'like', "%{$cari}%");
                  });
            });
        }

        if (!empty($kategoriAktif) && strtolower($kategoriAktif) !== 'semua') {
            $query->whereHas('kategori', function($q) use ($kategoriAktif) {
                $q->where('nama_kategori', $kategoriAktif)
                  ->orWhere('nama_kategori', 'like', "%{$kategoriAktif}%");
            });
        }

        // Sorting
        match ($urutkan) {
            'terlama' => $query->oldest(),
            'nama_asc' => $query->orderBy('nama_fasilitas', 'asc'),
            'nama_desc' => $query->orderBy('nama_fasilitas', 'desc'),
            default => $query->latest(),
        };

        $fasilitas = $query->get();

        $kategoriList = \App\Models\KategoriFasilitas::where('jenis', 'ruangan')
            ->whereHas('fasilitas')
            ->distinct()
            ->orderBy('nama_kategori')
            ->pluck('nama_kategori');
        
        // Peminjaman yang sedang berlangsung saat ini (realtime jam sekarang)
        $sedangDipakaiSekarangIds = Peminjaman::where('status_pengajuan', 'disetujui')
            ->where('tanggal_mulai', '<=', now())
            ->where('tanggal_selesai', '>=', now())
            ->pluck('fasilitas_id')
            ->toArray();

        // Peminjaman terjadwal pada tanggal yang dipilih (jika ada) atau hari ini
        $cekTanggal = $tanggal ? Carbon::parse($tanggal) : now();
        $adaJadwalTanggalIds = Peminjaman::whereIn('status_pengajuan', ['disetujui'])
            ->whereDate('tanggal_mulai', '<=', $cekTanggal)
            ->whereDate('tanggal_selesai', '>=', $cekTanggal)
            ->pluck('fasilitas_id')
            ->toArray();

        $dipinjamIds = $adaJadwalTanggalIds;

        return view('pengguna.katalog.ruang', compact(
            'fasilitas', 
            'dipinjamIds', 
            'sedangDipakaiSekarangIds',
            'adaJadwalTanggalIds',
            'kategoriList', 
            'kategoriAktif',
            'cari',
            'tanggal',
            'urutkan'
        ));
    }

    public function detailRuang(Request $request, Fasilitas $fasilitas)
    {
        $fasilitas->load('kategori');

        // Tanggal jadwal yang dipilih (default hari ini / realtime)
        $tanggalInput = $request->input('tanggal');
        $selectedDate = $tanggalInput ? Carbon::parse($tanggalInput) : Carbon::today();
        $tanggalFormatted = $selectedDate->translatedFormat('d F Y');

        // Peminjaman real dari database pada tanggal tersebut
        $peminjamanHariIni = Peminjaman::where('fasilitas_id', $fasilitas->id)
            ->whereIn('status_pengajuan', ['disetujui', 'selesai'])
            ->whereDate('tanggal_mulai', '<=', $selectedDate)
            ->whereDate('tanggal_selesai', '>=', $selectedDate)
            ->orderBy('tanggal_mulai', 'asc')
            ->get();

        $jadwalSlots = [];

        if ($peminjamanHariIni->isNotEmpty()) {
            foreach ($peminjamanHariIni as $p) {
                $jadwalSlots[] = [
                    'tanggal' => $tanggalFormatted,
                    'waktu' => $p->tanggal_mulai->format('H.i') . ' - ' . $p->tanggal_selesai->format('H.i'),
                    'keperluan' => $p->tujuan_peminjaman ?: '-',
                    'status' => 'Terpakai',
                ];
            }
        } else {
            // Jika belum ada peminjaman sama sekali di tanggal ini
            $jadwalSlots[] = [
                'tanggal' => $tanggalFormatted,
                'waktu' => '07.00 - 21.00',
                'keperluan' => 'Belum ada peminjaman (Tersedia)',
                'status' => 'Tersedia',
            ];
        }

        // Foto & Gallery Thumbnails (Mendukung hingga 3 foto: jika hanya 1 maka tampilkan foto yang sama)
        $namaLower = strtolower($fasilitas->nama_fasilitas);
        $fotoUtama = null;
        if ($fasilitas->gambar && file_exists(public_path($fasilitas->gambar))) {
            $fotoUtama = asset($fasilitas->gambar);
        } elseif ($fasilitas->gambar && file_exists(public_path('storage/' . $fasilitas->gambar))) {
            $fotoUtama = asset('storage/' . $fasilitas->gambar);
        }

        $resolveImg = function($path) {
            if (!$path) return null;
            if (file_exists(public_path($path))) return asset($path);
            if (file_exists(public_path('storage/' . $path))) return asset('storage/' . $path);
            return null;
        };

        if ($fotoUtama) {
            $rawGaleri = is_array($fasilitas->galeri) ? $fasilitas->galeri : [];
            $foto2 = isset($rawGaleri[1]) ? $resolveImg($rawGaleri[1]) : null;
            $foto3 = isset($rawGaleri[2]) ? $resolveImg($rawGaleri[2]) : null;

            // Jika hanya 1 foto dimasukkan admin, tampilkan foto yang sama untuk ketiga thumbnail
            $gallery = [
                $fotoUtama,
                $foto2 ?: $fotoUtama,
                $foto3 ?: ($foto2 ?: $fotoUtama),
            ];
        } elseif (str_contains($namaLower, 'aula')) {
            $gallery = [
                asset('images/aula-fst.jpg'),
                asset('images/aula-fst-2.jpg'),
                asset('images/aula-fst-3.jpg'),
            ];
        } elseif (str_contains($namaLower, 'lab') || str_contains($namaLower, 'komputer')) {
            $gallery = [
                asset('images/lab-komputer.jpg'),
                asset('images/lab-komputer.jpg'),
                asset('images/lab-komputer.jpg'),
            ];
        } else {
            $gallery = [
                asset('images/ruang-kelas.jpg'),
                asset('images/ruang-kelas.jpg'),
                asset('images/ruang-kelas.jpg'),
            ];
        }

        $semuaRuangan = Fasilitas::with('kategori')
            ->whereHas('kategori', fn($q) => $q->where('jenis', 'ruangan'))
            ->where('status', 'tersedia')
            ->get()
            ->map(function($r) {
                $img = null;
                if ($r->gambar && file_exists(public_path($r->gambar))) {
                    $img = asset($r->gambar);
                } elseif ($r->gambar && file_exists(public_path('storage/' . $r->gambar))) {
                    $img = asset('storage/' . $r->gambar);
                } else {
                    $namaLower = strtolower($r->nama_fasilitas);
                    if (str_contains($namaLower, 'aula')) {
                        $img = asset('images/aula-fst.jpg');
                    } elseif (str_contains($namaLower, 'lab') || str_contains($namaLower, 'komputer')) {
                        $img = asset('images/lab-komputer.jpg');
                    } else {
                        $img = asset('images/ruang-kelas.jpg');
                    }
                }
                return [
                    'id' => $r->id,
                    'nama' => $r->nama_fasilitas,
                    'kapasitas' => $r->kapasitas_formatted,
                    'kategori' => $r->kategori ? $r->kategori->nama_kategori : 'Ruang',
                    'fasilitas' => $r->deskripsi ?: 'Infocus, AC',
                    'lokasi' => $r->lokasi,
                    'gambar' => $img,
                ];
            });

        return view('pengguna.katalog.detail_ruang', compact(
            'fasilitas',
            'gallery',
            'jadwalSlots',
            'selectedDate',
            'tanggalFormatted',
            'semuaRuangan'
        ));
    }

    public function katalogAlat(Request $request)
    {
        $cari = $request->input('cari');
        $kategoriAktif = $request->input('kategori');
        $tanggal = $request->input('tanggal');
        $urutkan = $request->input('urutkan', 'terbaru');

        $query = Fasilitas::with('kategori')
            ->whereHas('kategori', fn($q) => $q->where('jenis', 'peralatan'));

        if ($cari) {
            $query->where(function($q) use ($cari) {
                $q->where('nama_fasilitas', 'like', "%{$cari}%")
                  ->orWhere('deskripsi', 'like', "%{$cari}%")
                  ->orWhereHas('kategori', function($qk) use ($cari) {
                      $qk->where('nama_kategori', 'like', "%{$cari}%");
                  });
            });
        }

        if (!empty($kategoriAktif) && strtolower($kategoriAktif) !== 'semua') {
            $query->whereHas('kategori', function($q) use ($kategoriAktif) {
                $q->where('nama_kategori', $kategoriAktif)
                  ->orWhere('nama_kategori', 'like', "%{$kategoriAktif}%");
            });
        }

        // Sorting
        match ($urutkan) {
            'terlama' => $query->oldest(),
            'nama_asc' => $query->orderBy('nama_fasilitas', 'asc'),
            'nama_desc' => $query->orderBy('nama_fasilitas', 'desc'),
            default => $query->orderByRaw("CASE 
                WHEN id = 17 THEN 1 
                WHEN id = 18 THEN 2
                WHEN id = 20 THEN 3 
                WHEN id = 19 THEN 4 
                WHEN id = 7 THEN 5
                WHEN id = 23 THEN 6
                WHEN id = 22 THEN 7
                WHEN id = 8 THEN 8
                WHEN id = 9 THEN 9
                ELSE 10 END")
                ->orderBy('id', 'asc'),
        };

        $fasilitas = $query->get();

        $kategoriList = \App\Models\KategoriFasilitas::where('jenis', 'peralatan')
            ->whereHas('fasilitas')
            ->distinct()
            ->orderBy('nama_kategori')
            ->pluck('nama_kategori');

        // Peminjaman aktif pada tanggal yang dipilih (jika ada) atau hari ini
        $cekTanggal = $tanggal ? Carbon::parse($tanggal) : now();
        $dipinjamCounts = Peminjaman::where('status_pengajuan', 'disetujui')
            ->whereDate('tanggal_mulai', '<=', $cekTanggal)
            ->whereDate('tanggal_selesai', '>=', $cekTanggal)
            ->selectRaw('fasilitas_id, COUNT(*) as total')
            ->groupBy('fasilitas_id')
            ->pluck('total', 'fasilitas_id')
            ->toArray();

        $dipinjamIds = $fasilitas->filter(function ($item) use ($dipinjamCounts) {
            return ($dipinjamCounts[$item->id] ?? 0) >= $item->total_unit;
        })->pluck('id')->toArray();

        return view('pengguna.katalog.alat', compact(
            'fasilitas', 
            'dipinjamIds',
            'dipinjamCounts',
            'kategoriList', 
            'kategoriAktif',
            'cari',
            'tanggal',
            'urutkan'
        ));
    }

    /**
     * API: Data ketersediaan fasilitas untuk kalender interaktif.
     */
    public function ketersediaan(Request $request)
    {
        $peminjaman = Peminjaman::with(['fasilitas.kategori', 'pengguna'])
            ->where('status_pengajuan', 'disetujui')
            ->when($request->start, fn($q) => $q->where('tanggal_selesai', '>=', $request->start))
            ->when($request->end, fn($q) => $q->where('tanggal_mulai', '<=', $request->end))
            ->when($request->fasilitas_id, fn($q) => $q->where('fasilitas_id', $request->fasilitas_id))
            ->when($request->kategori, function($q) use ($request) {
                $q->whereHas('fasilitas.kategori', function($q2) use ($request) {
                    $q2->where('nama_kategori', $request->kategori);
                });
            })
            ->get();

        $events = $peminjaman->map(function ($p) {
            $warna = match ($p->status_pengajuan) {
                'disetujui' => '#dc2626',
                'menunggu' => '#f59e0b',
                default => '#6b7280',
            };

            return [
                'id' => $p->id,
                'resourceId' => $p->fasilitas_id,
                'title' => $p->fasilitas->nama_fasilitas . ' - ' . $p->pengguna->nama_lengkap,
                'start' => $p->tanggal_mulai->toIso8601String(),
                'end' => $p->tanggal_selesai->toIso8601String(),
                'color' => $warna,
                'extendedProps' => [
                    'status' => $p->status_pengajuan,
                    'peminjam' => $p->pengguna->nama_lengkap,
                    'jenis_pengguna' => $p->pengguna ? ucfirst($p->pengguna->jenis_pengguna ?? ($p->pengguna->peran === 'pengguna' ? 'Mahasiswa' : $p->pengguna->peran)) : 'Mahasiswa',
                    'tujuan' => $p->tujuan_peminjaman,
                    'fasilitas' => $p->fasilitas->nama_fasilitas,
                ],
            ];
        });

        return response()->json($events);
    }

    /**
     * Endpoint internal: Matriks timeline jadwal ruangan untuk tanggal tertentu.
     */
    public function matriksJadwal(Request $request)
    {
        $tanggal = $request->input('tanggal', now()->toDateString());
        $kategori = $request->input('kategori');
        $jenis = $request->input('jenis', 'ruangan');

        return response()->json($this->getMatriksData($tanggal, $kategori, $jenis));
    }

    /**
     * Helper penghasil data matriks jadwal (digunakan server-side render & AJAX live update).
     */
    public function getMatriksData(string $tanggal, ?string $kategori = 'semua', ?string $jenis = 'ruangan'): array
    {
        // Ambil fasilitas
        $queryFasilitas = Fasilitas::with('kategori:id,nama_kategori,jenis')
            ->whereHas('kategori', function($q) use ($jenis, $kategori) {
                if ($jenis && $jenis !== 'semua') {
                    $q->where('jenis', $jenis);
                }
                if ($kategori && $kategori !== 'semua') {
                    $q->where('nama_kategori', $kategori);
                }
            })
            ->orderBy('nama_fasilitas');

        $fasilitas = $queryFasilitas->get();

        // Timeline 14 jam operasional: 07:00 hingga 21:00 (total 840 menit)
        $startHour = 7;
        $endHour = 21;
        $totalMinutes = ($endHour - $startHour) * 60; // 840 min

        $timelineStart = Carbon::parse($tanggal . ' 07:00:00');
        $timelineEnd = Carbon::parse($tanggal . ' 21:00:00');

        $slotJam = [
            ['mulai' => '07:00', 'selesai' => '08:00', 'label' => '07:00'],
            ['mulai' => '08:00', 'selesai' => '09:00', 'label' => '08:00'],
            ['mulai' => '09:00', 'selesai' => '10:00', 'label' => '09:00'],
            ['mulai' => '10:00', 'selesai' => '11:00', 'label' => '10:00'],
            ['mulai' => '11:00', 'selesai' => '12:00', 'label' => '11:00'],
            ['mulai' => '12:00', 'selesai' => '13:00', 'label' => '12:00'],
            ['mulai' => '13:00', 'selesai' => '14:00', 'label' => '13:00'],
            ['mulai' => '14:00', 'selesai' => '15:00', 'label' => '14:00'],
            ['mulai' => '15:00', 'selesai' => '16:00', 'label' => '15:00'],
            ['mulai' => '16:00', 'selesai' => '17:00', 'label' => '16:00'],
            ['mulai' => '17:00', 'selesai' => '18:00', 'label' => '17:00'],
            ['mulai' => '18:00', 'selesai' => '19:00', 'label' => '18:00'],
            ['mulai' => '19:00', 'selesai' => '20:00', 'label' => '19:00'],
            ['mulai' => '20:00', 'selesai' => '21:00', 'label' => '20:00'],
        ];

        $awalHari = $tanggal . ' 00:00:00';
        $akhirHari = $tanggal . ' 23:59:59';

        $semuaPeminjaman = Peminjaman::with(['pengguna:id,nama_lengkap,jenis_pengguna,peran', 'fasilitas:id,nama_fasilitas'])
            ->where('status_pengajuan', 'disetujui')
            ->where('tanggal_mulai', '<=', $akhirHari)
            ->where('tanggal_selesai', '>=', $awalHari)
            ->get();

        $ruanganTerpakaiCount = 0;
        $isUserAuth = auth()->check();

        $matriks = $fasilitas->map(function ($f) use ($semuaPeminjaman, $timelineStart, $timelineEnd, $totalMinutes, &$ruanganTerpakaiCount, $isUserAuth) {
            $peminjamanFasilitas = $semuaPeminjaman->where('fasilitas_id', $f->id)->sortBy('tanggal_mulai');

            if ($peminjamanFasilitas->isNotEmpty()) {
                $ruanganTerpakaiCount++;
            }

            $layers = [];
            $peminjamanList = [];

            foreach ($peminjamanFasilitas as $p) {
                $tStart = $p->tanggal_mulai;
                $tEnd = $p->tanggal_selesai;

                $effStart = $tStart->copy();
                if ($effStart < $timelineStart) {
                    $effStart = $timelineStart->copy();
                }
                $effEnd = $tEnd->copy();
                if ($effEnd > $timelineEnd) {
                    $effEnd = $timelineEnd->copy();
                }

                // Jika di luar jam operasional
                if ($effStart >= $timelineEnd || $effEnd <= $timelineStart) {
                    continue;
                }

                $startMin = $timelineStart->diffInMinutes($effStart);
                $durationMin = $effStart->diffInMinutes($effEnd);

                $leftPercent = round(($startMin / $totalMinutes) * 100, 2);
                $widthPercent = round(($durationMin / $totalMinutes) * 100, 2);

                if ($widthPercent < 5.0) {
                    $widthPercent = 5.0;
                }
                if ($leftPercent + $widthPercent > 100) {
                    $widthPercent = 100 - $leftPercent;
                }

                // Alokasikan layer/baris agar peminjaman yang tumpang tindih tidak saling menutupi
                $assignedLayer = null;
                foreach ($layers as $idx => $endMinLimit) {
                    if ($startMin >= $endMinLimit) {
                        $assignedLayer = $idx;
                        $layers[$idx] = $startMin + $durationMin;
                        break;
                    }
                }
                if ($assignedLayer === null) {
                    $assignedLayer = count($layers);
                    $layers[] = $startMin + $durationMin;
                }

                $labelWaktu = $tStart->format('H:i') . ' - ' . $tEnd->format('H:i');
                if ($tStart < $timelineStart) {
                    $labelWaktu = 'Lanjutan s/d ' . $tEnd->format('H:i');
                }
                if ($tEnd > $timelineEnd) {
                    $labelWaktu = $tStart->format('H:i') . ' s/d Selesai Hari Ini';
                }

                // Privasi & Keamanan: Jangan pernah kirim nomor_identitas ke publik/inspek
                $rawPeminjam = $p->pengguna->nama_lengkap ?? 'Pengguna FST';
                if (!$isUserAuth) {
                    $words = explode(' ', trim($rawPeminjam));
                    $maskedWords = array_map(function($w) {
                        return mb_strlen($w) > 2 ? mb_substr($w, 0, 1) . '***' : $w;
                    }, $words);
                    $displayPeminjam = implode(' ', $maskedWords);
                } else {
                    $displayPeminjam = $rawPeminjam;
                }

                $peminjamanList[] = [
                    'id' => $p->id,
                    'peminjam' => $displayPeminjam,
                    'jenis_pengguna' => $p->pengguna ? ucfirst($p->pengguna->jenis_pengguna ?? ($p->pengguna->peran === 'pengguna' ? 'Mahasiswa' : $p->pengguna->peran)) : 'Mahasiswa',
                    'tujuan' => $p->tujuan_peminjaman,
                    'status' => $p->status_pengajuan,
                    'jam_mulai' => $tStart->format('H:i'),
                    'jam_selesai' => $tEnd->format('H:i'),
                    'label_waktu' => $labelWaktu,
                    'left_percent' => $leftPercent,
                    'width_percent' => $widthPercent,
                    'layer' => $assignedLayer,
                    'ruangan' => $f->nama_fasilitas,
                    'start_str' => $tStart->toIso8601String(),
                    'end_str' => $tEnd->toIso8601String(),
                ];
            }

            $layerCount = max(1, count($layers));
            $barHeight = $layerCount > 1 ? 34 : 40;
            $rowHeight = $layerCount > 1 ? ($layerCount * 42 + 14) : 60;

            foreach ($peminjamanList as &$item) {
                $item['top_px'] = 10 + ($item['layer'] * ($barHeight + 6));
                $item['height_px'] = $barHeight;
            }

            return [
                'id' => $f->id,
                'nama_fasilitas' => $f->nama_fasilitas,
                'kode_fasilitas' => $f->kode_fasilitas,
                'kategori' => $f->kategori->nama_kategori ?? '-',
                'jenis' => $f->kategori->jenis ?? 'ruangan',
                'status_fisik' => $f->status,
                'kondisi' => $f->kondisi_awal ?? 'baik',
                'deskripsi' => $f->deskripsi,
                'gambar' => $f->gambar ? \Illuminate\Support\Facades\Storage::url($f->gambar) : null,
                'peminjaman_list' => $peminjamanList,
                'has_booking' => count($peminjamanList) > 0,
                'tersedia_hari_ini' => count($peminjamanList) === 0 && $f->status !== 'perbaikan',
                'row_height_px' => $rowHeight,
            ];
        });

        // Hitung fasilitas dengan kondisi bermasalah (rusak ringan / perbaikan)
        $rusakCount = $fasilitas->filter(function($f) {
            return $f->status === 'perbaikan' || $f->kondisi_awal === 'rusak_ringan' || $f->kondisi_awal === 'rusak_berat';
        })->count();

        // Ambil kategori dinamis sesuai jenis fasilitas terpilih
        $kategoriList = KategoriFasilitas::where(function($q) use ($jenis) {
            if ($jenis && $jenis !== 'semua') {
                $q->where('jenis', $jenis);
            }
        })->pluck('nama_kategori')->toArray();

        Carbon::setLocale('id');
        $cDate = Carbon::parse($tanggal);

        return [
            'tanggal' => $tanggal,
            'tanggal_formatted' => $cDate->translatedFormat('l, d F Y'),
            'jenis' => $jenis,
            'kategori_aktif' => $kategori ?? 'semua',
            'kategori_list' => $kategoriList,
            'slot_jam' => $slotJam,
            'total_fasilitas' => $fasilitas->count(),
            'terpakai_hari_ini' => $ruanganTerpakaiCount,
            'kosong_hari_ini' => max(0, $fasilitas->count() - $ruanganTerpakaiCount),
            'rusak_hari_ini' => $rusakCount,
            'matriks' => $matriks,
        ];
    }

    /**
     * Endpoint internal: Pencarian fasilitas (live search aman & hemat payload).
     */
    public function cariFasilitas(Request $request)
    {
        $q = trim((string) $request->input('q'));
        if (mb_strlen($q) < 2) {
            return response()->json([]);
        }

        $fasilitas = Fasilitas::with('kategori:id,nama_kategori,jenis')
            ->select('id', 'kategori_id', 'nama_fasilitas', 'kode_fasilitas', 'status')
            ->where(function ($query) use ($q) {
                $query->where('nama_fasilitas', 'like', "%{$q}%")
                    ->orWhere('kode_fasilitas', 'like', "%{$q}%");
            })
            ->when($request->jenis, function ($query) use ($request) {
                $query->whereHas('kategori', fn($q) => $q->where('jenis', $request->jenis));
            })
            ->when($request->status, fn($q) => $q->where('status', $request->status))
            ->limit(10)
            ->get();

        return response()->json($fasilitas);
    }
}
