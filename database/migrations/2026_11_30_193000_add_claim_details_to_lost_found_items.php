<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up(): void { if (!Schema::hasColumn('lost_found_items','claim_details')) Schema::table('lost_found_items', function (Blueprint $table) { $table->json('claim_details')->nullable(); }); }
    public function down(): void { Schema::table('lost_found_items', function (Blueprint $table) { $table->dropColumn('claim_details'); }); }
};
