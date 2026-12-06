<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('instansi', 100)->nullable()->change();

            if (!Schema::hasColumn('users', 'provinsi')) {
                $table->string('provinsi', 100)->nullable()->after('instansi');
            }
            if (!Schema::hasColumn('users', 'kabupaten_kota')) {
                $table->string('kabupaten_kota', 100)->nullable()->after('provinsi');
            }
            if (!Schema::hasColumn('users', 'kecamatan')) {
                $table->string('kecamatan', 100)->nullable()->after('kabupaten_kota');
            }
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $columnsToDrop = [];
            foreach (['provinsi', 'kabupaten_kota', 'kecamatan'] as $col) {
                if (Schema::hasColumn('users', $col)) {
                    $columnsToDrop[] = $col;
                }
            }
            if (!empty($columnsToDrop)) {
                $table->dropColumn($columnsToDrop);
            }

            $table->string('instansi', 50)->nullable()->change();
        });
    }
};
