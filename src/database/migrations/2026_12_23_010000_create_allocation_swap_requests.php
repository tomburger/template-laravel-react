<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('allocation_swap_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('season_id')->constrained()->restrictOnDelete();
            $table->foreignId('proposer_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('recipient_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('proposer_allocation_id')->nullable()->constrained('allocations')->nullOnDelete();
            $table->foreignId('recipient_allocation_id')->nullable()->constrained('allocations')->nullOnDelete();
            $table->json('proposer_snapshot');
            $table->json('recipient_snapshot');
            $table->string('status')->default('pending');
            $table->timestamps();

            $table->index(['season_id', 'status', 'created_at']);
            $table->index(['proposer_id', 'status']);
            $table->index(['recipient_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('allocation_swap_requests');
    }
};
