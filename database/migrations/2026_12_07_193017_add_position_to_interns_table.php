<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The intern's position (e.g. "IT Support"), printed on the internship certificate. The division
     * cannot stand in for it: a division can be a place, such as "HO Cirebon".
     */
    public function up(): void
    {
        Schema::table('interns', function (Blueprint $table) {
            $table->string('position')->nullable()->after('institution');
        });
    }

    public function down(): void
    {
        Schema::table('interns', function (Blueprint $table) {
            $table->dropColumn('position');
        });
    }
};
