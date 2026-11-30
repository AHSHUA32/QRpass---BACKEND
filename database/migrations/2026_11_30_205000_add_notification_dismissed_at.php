<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up(): void {
        Schema::table('notifications', function (Blueprint $table) {
            $table->timestamp('dismissed_at')->nullable();
            $table->index(['user_id', 'dismissed_at', 'is_read'], 'qp_notifications_lifecycle_idx');
        });
    }
    public function down(): void {
        Schema::table('notifications', function (Blueprint $table) {
            $table->dropIndex('qp_notifications_lifecycle_idx');
            $table->dropColumn('dismissed_at');
        });
    }
};
