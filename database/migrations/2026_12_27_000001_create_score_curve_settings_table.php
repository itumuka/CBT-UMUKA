<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('score_curve_settings')) {
            Schema::create('score_curve_settings', function (Blueprint $table) {
                $table->id();
                $table->string('mode', 20)->nullable()->index(); // 'cbt' | 'tryout'
                $table->unsignedBigInteger('id_tes')->nullable()->index(); // optional per-test override
                $table->boolean('enabled')->default(false);
                $table->string('method', 20)->default('linear'); // 'linear' | 'additive' | 'floor'
                $table->decimal('target_min', 5, 2)->default(70.00);
                $table->decimal('target_max', 5, 2)->default(95.00);
                $table->decimal('bonus_poin', 5, 2)->default(0.00);
                $table->decimal('passing_grade', 5, 2)->default(70.00);
                $table->unsignedBigInteger('updated_by')->nullable();
                $table->timestamps();

                $table->unique(['mode', 'id_tes'], 'score_curve_mode_tes_unique');
            });
        }

        // Seed preset default CBT: langsung ON dengan Linear Scaling (70 - 95, passing grade 70)
        $existsCbt = DB::table('score_curve_settings')
            ->where('mode', 'cbt')
            ->whereNull('id_tes')
            ->exists();

        if (!$existsCbt) {
            DB::table('score_curve_settings')->insert([
                'mode' => 'cbt',
                'id_tes' => null,
                'enabled' => true,
                'method' => 'linear',
                'target_min' => 70.00,
                'target_max' => 95.00,
                'bonus_poin' => 0.00,
                'passing_grade' => 70.00,
                'updated_by' => null,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('score_curve_settings');
    }
};
