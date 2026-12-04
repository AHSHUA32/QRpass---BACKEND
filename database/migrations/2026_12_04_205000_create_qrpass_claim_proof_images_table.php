<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up(): void {
        Schema::create('qrpass_claim_proof_images', function (Blueprint $table) {
            $table->id();
            $table->foreignId('lost_found_item_id')->constrained('lost_found_items')->cascadeOnDelete();
            $table->unsignedBigInteger('claimant_id');
            $table->unsignedTinyInteger('position');
            $table->string('mime_type', 32);
            $table->longText('image_data');
            $table->unique(['lost_found_item_id', 'position']);
        });
    }
    public function down(): void { Schema::dropIfExists('qrpass_claim_proof_images'); }
};
