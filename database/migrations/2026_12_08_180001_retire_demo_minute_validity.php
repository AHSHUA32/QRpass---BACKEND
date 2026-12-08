<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration {
    public function up(): void
    {
        // Retire demo-only minute validity. Existing permit expiration dates are untouched.
        DB::table('system_settings')->whereNotNull('qr_code_validity_minutes')->update(['qr_code_validity_minutes' => null]);
    }
    public function down(): void
    {
        // Previous demo settings are not restored.
    }
};
