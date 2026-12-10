<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('listings', function (Blueprint $table): void {
            $table->timestamp('price_locked_until')->nullable()->index();
        });

        DB::table('listings')
            ->select(['id', 'created_at'])
            ->whereNotNull('created_at')
            ->orderBy('id')
            ->chunkById(500, function ($listings): void {
                foreach ($listings as $listing) {
                    DB::table('listings')
                        ->where('id', $listing->id)
                        ->update([
                            'price_locked_until' => Carbon::parse($listing->created_at)->addDay(),
                        ]);
                }
            });
    }

    public function down(): void
    {
        Schema::table('listings', function (Blueprint $table): void {
            $table->dropIndex(['price_locked_until']);
            $table->dropColumn('price_locked_until');
        });
    }
};
