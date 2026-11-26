@extends('layouts.app')
@section('header', 'Input Jadwal Ruangan')
@section('description', 'Masukkan jadwal penggunaan ruangan yang sudah disetujui secara langsung (misal: jadwal perkuliahan atau rapat rutin).')

@section('content')
<div class="max-w-2xl mx-auto">
    <x-card>
        <form action="{{ route('admin.jadwal.store') }}" method="POST" class="space-y-6">
            @csrf
            
            <div class="grid grid-cols-1 md:grid-cols-2 gap-6">
                <!-- Fasilitas (Hanya Ruangan) -->
                <div>
                    <label for="fasilitas_id" class="block text-sm font-medium text-gray-700 mb-1">Ruangan</label>
                    <div class="relative">
                        <select name="fasilitas_id" id="fasilitas_id" required class="w-full rounded-lg border-gray-300 focus:border-marun-500 focus:ring-marun-500 pl-10">
                            <option value="">Pilih Ruangan</option>
                            @foreach($fasilitas as $f)
                                <option value="{{ $f->id }}" {{ old('fasilitas_id') == $f->id ? 'selected' : '' }}>
                                    {{ $f->nama_fasilitas }} ({{ $f->kategori->nama_kategori }})
                                </option>
                            @endforeach
                        </select>
                        <i data-lucide="building-2" class="w-5 h-5 text-gray-400 absolute left-3 top-1/2 -translate-y-1/2"></i>
                    </div>
                    @error('fasilitas_id')
                        <p class="text-red-500 text-xs mt-1">{{ $message }}</p>
                    @enderror
                </div>

                <!-- Pengguna (Searchable Autocomplete) -->
                @php
                    $penggunaOptions = $pengguna->map(fn($p) => [
                        'id' => $p->id,
                        'nama' => $p->nama_lengkap,
                        'nomor_identitas' => $p->nomor_identitas ?? '-',
                        'jenis' => ucfirst($p->jenis_pengguna ?: 'Mahasiswa'),
                        'label' => $p->nama_lengkap . ' (' . ($p->nomor_identitas ?? '-') . ')',
                        'keyword' => strtolower($p->nama_lengkap . ' ' . ($p->nomor_identitas ?? '')),
                    ])->values();
                    $oldPenggunaId = old('pengguna_id', '');
                    $initialUser = $penggunaOptions->firstWhere('id', $oldPenggunaId);
                @endphp
                <div x-data="{
                        users: {{ \Illuminate\Support\Js::from($penggunaOptions) }},
                        search: {{ \Illuminate\Support\Js::from($initialUser ? $initialUser['label'] : '') }},
                        selectedId: {{ \Illuminate\Support\Js::from((string) $oldPenggunaId) }},
                        open: false,
                        get filtered() {
                            const kw = this.search.trim().toLowerCase();
                            if (!kw) return this.users.slice(0, 15);
                            const exact = this.users.find(u => u.label.toLowerCase() === kw && String(u.id) === String(this.selectedId));
                            if (exact) return this.users.slice(0, 15);
                            return this.users.filter(u => u.keyword.includes(kw)).slice(0, 15);
                        },
                        selectUser(u) {
                            this.selectedId = String(u.id);
                            this.search = u.label;
                            this.open = false;
                        },
                        clearUser() {
                            this.selectedId = '';
                            this.search = '';
                            this.open = true;
                        }
                    }"
                    @click.away="open = false">
                    <label for="pengguna_search" class="block text-sm font-medium text-gray-700 mb-1">Pengguna / Dosen Pengajar</label>
                    <input type="hidden" name="pengguna_id" :value="selectedId" required>
                    <div class="relative">
                        <i data-lucide="user" class="w-5 h-5 text-gray-400 absolute left-3 top-1/2 -translate-y-1/2 pointer-events-none"></i>
                        <input type="text"
                               id="pengguna_search"
                               x-model="search"
                               @focus="open = true"
                               @input="open = true; selectedId = ''"
                               placeholder="Cari nama atau NIM / NIP..."
                               autocomplete="off"
                               class="w-full rounded-lg border-gray-300 focus:border-marun-500 focus:ring-marun-500 pl-10 pr-9 text-sm">
                        <button type="button"
                                x-show="search !== ''"
                                @click="clearUser()"
                                class="absolute right-2.5 top-1/2 -translate-y-1/2 text-gray-400 hover:text-red-500 p-0.5"
                                title="Hapus pilihan">
                            <i data-lucide="x" class="w-4 h-4"></i>
                        </button>

                        <!-- Dropdown Hasil Pencarian -->
                        <div x-show="open"
                             x-transition
                             x-cloak
                             class="absolute z-30 mt-1 w-full bg-white border border-gray-200 rounded-lg shadow-lg max-h-60 overflow-y-auto">
                            <template x-if="filtered.length > 0">
                                <div>
                                    <template x-for="u in filtered" :key="u.id">
                                        <button type="button"
                                                @click="selectUser(u)"
                                                class="w-full text-left px-3.5 py-2.5 text-sm hover:bg-marun-50 hover:text-marun-900 border-b border-gray-100 last:border-0 flex items-center justify-between gap-2 transition-colors">
                                            <div class="min-w-0">
                                                <p class="font-semibold text-gray-900 truncate" x-text="u.nama"></p>
                                                <p class="text-xs text-gray-500 font-mono" x-text="u.nomor_identitas"></p>
                                            </div>
                                            <span class="text-[11px] font-semibold px-2 py-0.5 rounded-full shrink-0"
                                                  :class="u.jenis.toLowerCase() === 'dosen' ? 'bg-blue-100 text-blue-800' : 'bg-emerald-100 text-emerald-800'"
                                                  x-text="u.jenis"></span>
                                        </button>
                                    </template>
                                </div>
                            </template>
                            <template x-if="filtered.length === 0">
                                <div class="px-3.5 py-3 text-xs text-gray-500 text-center">
                                    Pengguna dengan nama atau NIM/NIP tersebut tidak ditemukan.
                                </div>
                            </template>
                        </div>
                    </div>
                    @error('pengguna_id')
                        <p class="text-red-500 text-xs mt-1">{{ $message }}</p>
                    @enderror
                </div>
            </div>

            <!-- Waktu Mulai & Selesai -->
            <div class="grid grid-cols-1 md:grid-cols-2 gap-6">
                <div>
                    <label for="tanggal_mulai" class="block text-sm font-medium text-gray-700 mb-1">Waktu Mulai</label>
                    <div class="relative">
                        <input type="datetime-local" name="tanggal_mulai" id="tanggal_mulai" required value="{{ old('tanggal_mulai') }}"
                            class="w-full rounded-lg border-gray-300 focus:border-marun-500 focus:ring-marun-500 pl-10">
                        <i data-lucide="calendar-clock" class="w-5 h-5 text-gray-400 absolute left-3 top-1/2 -translate-y-1/2"></i>
                    </div>
                    @error('tanggal_mulai')
                        <p class="text-red-500 text-xs mt-1">{{ $message }}</p>
                    @enderror
                </div>

                <div>
                    <label for="tanggal_selesai" class="block text-sm font-medium text-gray-700 mb-1">Waktu Selesai</label>
                    <div class="relative">
                        <input type="datetime-local" name="tanggal_selesai" id="tanggal_selesai" required value="{{ old('tanggal_selesai') }}"
                            class="w-full rounded-lg border-gray-300 focus:border-marun-500 focus:ring-marun-500 pl-10">
                        <i data-lucide="calendar-clock" class="w-5 h-5 text-gray-400 absolute left-3 top-1/2 -translate-y-1/2"></i>
                    </div>
                    @error('tanggal_selesai')
                        <p class="text-red-500 text-xs mt-1">{{ $message }}</p>
                    @enderror
                </div>
            </div>

            <!-- Tujuan Penggunaan -->
            <div>
                <label for="tujuan_peminjaman" class="block text-sm font-medium text-gray-700 mb-1">Mata Kuliah / Tujuan Penggunaan</label>
                <div class="relative">
                    <textarea name="tujuan_peminjaman" id="tujuan_peminjaman" rows="3" required
                        class="w-full rounded-lg border-gray-300 focus:border-marun-500 focus:ring-marun-500 pl-10 pt-2.5">{{ old('tujuan_peminjaman') }}</textarea>
                    <i data-lucide="file-text" class="w-5 h-5 text-gray-400 absolute left-3 top-3"></i>
                </div>
                @error('tujuan_peminjaman')
                    <p class="text-red-500 text-xs mt-1">{{ $message }}</p>
                @enderror
            </div>

            <div class="pt-4 flex justify-end gap-3 border-t border-gray-100">
                <a href="{{ route('admin.verifikasi.index') }}" class="px-4 py-2 border border-gray-300 text-gray-700 rounded-lg text-sm font-medium hover:bg-gray-50 transition-colors">
                    Batal
                </a>
                <button type="submit" class="px-5 py-2 bg-marun-800 text-white rounded-lg text-sm font-medium hover:bg-marun-900 transition-colors flex items-center gap-2">
                    <i data-lucide="save" class="w-4 h-4"></i>
                    Simpan Jadwal
                </button>
            </div>
        </form>
    </x-card>
</div>
@endsection
