<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        $cols = array_column(DB::select("SHOW COLUMNS FROM `surat`"), 'Field');

        if (!in_array('kategori_surat_masuk', $cols)) {
            DB::statement("ALTER TABLE `surat` ADD `kategori_surat_masuk` VARCHAR(100) NULL AFTER `jenis_surat`");
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        $cols = array_column(DB::select("SHOW COLUMNS FROM `surat`"), 'Field');

        if (in_array('kategori_surat_masuk', $cols)) {
            DB::statement("ALTER TABLE `surat` DROP COLUMN `kategori_surat_masuk`");
        }
    }
};
