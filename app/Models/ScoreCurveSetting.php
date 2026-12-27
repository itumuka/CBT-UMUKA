<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Schema;

class ScoreCurveSetting extends Model
{
    protected $table = 'score_curve_settings';

    protected $fillable = [
        'mode',
        'id_tes',
        'enabled',
        'method',
        'target_min',
        'target_max',
        'bonus_poin',
        'passing_grade',
        'updated_by',
    ];

    protected $casts = [
        'enabled' => 'boolean',
        'target_min' => 'float',
        'target_max' => 'float',
        'bonus_poin' => 'float',
        'passing_grade' => 'float',
    ];

    /**
     * Resolve active curve setting for a given mode & optional tesId.
     * Priority: per-test setting > per-mode default setting.
     */
    public static function resolveFor(?string $mode, ?int $tesId = null): ?self
    {
        try {
            if (!Schema::hasTable('score_curve_settings')) {
                return null;
            }

            if ($tesId) {
                $perTes = self::where('id_tes', $tesId)->first();
                if ($perTes) {
                    return $perTes;
                }
            }

            if ($mode) {
                return self::where('mode', $mode)->whereNull('id_tes')->first();
            }

            return null;
        } catch (\Throwable $e) {
            return null;
        }
    }
}
