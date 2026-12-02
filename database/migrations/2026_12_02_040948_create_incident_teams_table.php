<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('incident_teams', function (Blueprint $table) {
            $table->id();
            $table->foreignId('incident_id')->constrained()->cascadeOnDelete();
            $table->foreignId('agency_id')->constrained();
            $table->foreignId('leader_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('label', 60);
            $table->timestamp('departed_at');
            $table->string('departed_source', 20);
            $table->string('departed_note', 120)->nullable();
            $table->foreignId('departed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('arrived_at')->nullable();
            $table->string('arrived_source', 20)->nullable();
            $table->string('arrived_note', 120)->nullable();
            $table->foreignId('arrived_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('stopped_at')->nullable();
            $table->string('stopped_reason', 120)->nullable();
            $table->timestamps();

            $table->index('incident_id');
            $table->index(['leader_user_id', 'arrived_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('incident_teams');
    }
};
