<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->timestamp('qrpass_permanently_revoked_at')->nullable();
        });
    }

    public function down(): void
    {
        // Deliberately refuse destructive rollback of the permanent account state.
        throw new \RuntimeException('Do not roll back permanent revocation data. Use a reviewed forward migration.');
    }
};
