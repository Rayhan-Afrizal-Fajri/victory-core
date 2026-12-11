<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Baris dengan company_profile_id NULL adalah pengaturan global (maksimal satu,
     * dijaga di kode). Baris per company profile hanya menimpa field yang berbeda.
     */
    public function up(): void
    {
        if (Schema::hasTable('company_document_settings')) {
            return;
        }

        Schema::create('company_document_settings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_profile_id')
                ->nullable()
                ->unique()
                ->constrained('company_profiles')
                ->cascadeOnDelete();
            $table->string('signer_name')->nullable();
            $table->string('signer_title')->nullable();
            $table->string('signature_path')->nullable();
            $table->string('stamp_path')->nullable();
            $table->boolean('hide_stamp')->default(false);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('company_document_settings');
    }
};
