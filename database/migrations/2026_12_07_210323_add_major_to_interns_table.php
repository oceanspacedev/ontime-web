<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The intern's field of study at their school or campus: RPL or Akuntansi at an SMK, IPA or IPS at
     * an SMA, Sistem Informasi at a university.
     */
    public function up(): void
    {
        Schema::table('interns', function (Blueprint $table) {
            $table->string('major')->nullable()->after('institution');
        });
    }

    public function down(): void
    {
        Schema::table('interns', function (Blueprint $table) {
            $table->dropColumn('major');
        });
    }
};
