<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('fetch_requests', function (Blueprint $table): void {
            $table->foreignId('claimed_by_id')
                ->nullable()
                ->after('user_id')
                ->constrained('users')
                ->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('fetch_requests', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('claimed_by_id');
        });
    }
};
