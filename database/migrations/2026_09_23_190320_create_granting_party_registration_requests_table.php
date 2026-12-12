<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('granting_party_registration_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('campus_id')->constrained()->restrictOnDelete();
            $table->index('campus_id');
            $table->string('document_type')->nullable();
            $table->string('document_number')->nullable();
            $table->string('name')->nullable();
            $table->string('street')->nullable();
            $table->string('number')->nullable();
            $table->string('complement')->nullable();
            $table->string('neighborhood')->nullable();
            $table->foreignId('city_id')->nullable()->constrained('cities')->restrictOnDelete();
            $table->string('city')->nullable();
            $table->string('uf')->nullable();
            $table->string('zip_code')->nullable();
            $table->string('representative_name')->nullable();
            $table->string('representative_role')->nullable();
            $table->string('phone')->nullable();
            $table->string('email')->nullable();
            $table->string('field_of_activity')->nullable();
            $table->string('professional_council')->nullable();
            $table->string('council_registration_number')->nullable();
            $table->string('credentialing_process_number')->nullable();
            $table->string('status');
            $table->foreignId('granting_party_id')->nullable()->constrained('granting_parties')->restrictOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->text('decision_reason')->nullable();
            $table->timestamps();

            $table->index(['campus_id', 'status'], 'granting_party_reg_requests_campus_status_idx');
            $table->index('granting_party_id', 'granting_party_reg_requests_party_idx');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('granting_party_registration_requests');
    }
};
