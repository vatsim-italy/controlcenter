<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['visibility', 'followup'] as $column) {
            if (! Schema::hasColumn('feedback', $column)) {
                Schema::table('feedback', function (Blueprint $table) use ($column) {
                    $table->boolean($column)->default(false);
                });
            }
        }
    }

    public function down(): void
    {
        foreach (['visibility', 'followup'] as $column) {
            if (Schema::hasColumn('feedback', $column)) {
                Schema::table('feedback', function (Blueprint $table) use ($column) {
                    $table->dropColumn($column);
                });
            }
        }
    }
};
