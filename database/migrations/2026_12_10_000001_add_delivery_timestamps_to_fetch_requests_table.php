<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('fetch_requests', function (Blueprint $table): void {
            $table->timestamp('delivered_at')->nullable();
            $table->timestamp('received_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('fetch_requests', function (Blueprint $table): void {
            $table->dropColumn(['delivered_at', 'received_at']);
        });
    }
};
