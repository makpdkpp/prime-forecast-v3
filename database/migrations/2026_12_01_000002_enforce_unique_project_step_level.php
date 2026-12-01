<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $duplicates = DB::table('transactional_step')
            ->select('transac_id', 'level_id')
            ->groupBy('transac_id', 'level_id')
            ->havingRaw('COUNT(*) > 1')
            ->first();

        if ($duplicates) {
            throw new RuntimeException(
                "Duplicate project steps exist for project {$duplicates->transac_id} and level {$duplicates->level_id}. "
                . 'Review the original timeline before adding the unique index.'
            );
        }

        Schema::table('transactional_step', function (Blueprint $table) {
            $table->unique(['transac_id', 'level_id'], 'unique_project_step_level');
        });
    }

    public function down(): void
    {
        Schema::table('transactional_step', function (Blueprint $table) {
            $table->dropUnique('unique_project_step_level');
        });
    }
};
