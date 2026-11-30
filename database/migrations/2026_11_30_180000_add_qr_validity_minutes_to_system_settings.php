<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up(): void {
        Schema::table('system_settings', function (Blueprint $table) {
            $table->unsignedSmallInteger('qr_code_validity_minutes')->nullable();
        });
    }
    public function down(): void {
        Schema::table('system_settings', function (Blueprint $table) {
            $table->dropColumn('qr_code_validity_minutes');
        });
    }
};
