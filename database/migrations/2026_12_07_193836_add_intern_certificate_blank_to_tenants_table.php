<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Each Klien sets up its own internship certificate: the path of its master blank (frame and logo) on
     * the default disk, and the name printed after "at" when that is not the Klien's own name (a company
     * that issues certificates under its group's name). Without a blank, no certificate is made.
     */
    public function up(): void
    {
        Schema::table('tenants', function (Blueprint $table) {
            $table->string('intern_certificate_blank')->nullable()->after('contact_phone');
            $table->string('intern_certificate_name')->nullable()->after('intern_certificate_blank');
        });
    }

    public function down(): void
    {
        Schema::table('tenants', function (Blueprint $table) {
            $table->dropColumn(['intern_certificate_blank', 'intern_certificate_name']);
        });
    }
};
