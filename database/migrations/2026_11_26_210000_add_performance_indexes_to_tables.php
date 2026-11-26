<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('peminjaman', function (Blueprint $table) {
            $table->index('status_pengajuan', 'idx_peminjaman_status');
            $table->index('tanggal_mulai', 'idx_peminjaman_tgl_mulai');
            $table->index('tanggal_selesai', 'idx_peminjaman_tgl_selesai');
            $table->index(['status_pengajuan', 'tanggal_mulai', 'tanggal_selesai'], 'idx_peminjaman_status_rentang');
            $table->index(['fasilitas_id', 'status_pengajuan'], 'idx_peminjaman_fasilitas_status');
            $table->index(['pengguna_id', 'status_pengajuan'], 'idx_peminjaman_pengguna_status');
        });

        Schema::table('fasilitas', function (Blueprint $table) {
            $table->index('status', 'idx_fasilitas_status');
            $table->index('kondisi_awal', 'idx_fasilitas_kondisi');
        });

        Schema::table('pengguna', function (Blueprint $table) {
            $table->index('peran', 'idx_pengguna_peran');
            $table->index('status_akun', 'idx_pengguna_status_akun');
        });
    }

    public function down(): void
    {
        Schema::table('peminjaman', function (Blueprint $table) {
            $table->dropIndex('idx_peminjaman_status');
            $table->dropIndex('idx_peminjaman_tgl_mulai');
            $table->dropIndex('idx_peminjaman_tgl_selesai');
            $table->dropIndex('idx_peminjaman_status_rentang');
            $table->dropIndex('idx_peminjaman_fasilitas_status');
            $table->dropIndex('idx_peminjaman_pengguna_status');
        });

        Schema::table('fasilitas', function (Blueprint $table) {
            $table->dropIndex('idx_fasilitas_status');
            $table->dropIndex('idx_fasilitas_kondisi');
        });

        Schema::table('pengguna', function (Blueprint $table) {
            $table->dropIndex('idx_pengguna_peran');
            $table->dropIndex('idx_pengguna_status_akun');
        });
    }
};
