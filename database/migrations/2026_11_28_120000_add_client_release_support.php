<?php

use App\Services\Inmopro\ClientInteractionBackfill;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('clients', function (Blueprint $table): void {
            $table->timestamp('last_interaction_at')->nullable()->after('registered_by_datero_id');
            $table->index(['advisor_id', 'last_interaction_at'], 'clients_advisor_last_interaction_idx');
        });

        Schema::create('client_advisor_assignments', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('client_id')->constrained('clients')->cascadeOnDelete();
            $table->foreignId('from_advisor_id')->nullable()->constrained('advisors')->nullOnDelete();
            $table->foreignId('to_advisor_id')->nullable()->constrained('advisors')->nullOnDelete();
            $table->string('action', 32);
            $table->foreignId('actor_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('actor_advisor_id')->nullable()->constrained('advisors')->nullOnDelete();
            $table->string('source', 32);
            $table->timestamp('last_interaction_at')->nullable();
            $table->unsignedInteger('inactive_days')->nullable();
            $table->timestamps();

            $table->index(['client_id', 'created_at']);
        });

        ClientInteractionBackfill::run();
    }

    public function down(): void
    {
        Schema::dropIfExists('client_advisor_assignments');

        Schema::table('clients', function (Blueprint $table): void {
            $table->dropIndex('clients_advisor_last_interaction_idx');
            $table->dropColumn('last_interaction_at');
        });
    }
};
