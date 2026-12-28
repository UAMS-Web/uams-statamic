<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Marks the runs that looked for the sections links name, so each is diffed only against its own
 * kind (UAMS-Web/uams-statamic#176).
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('link_health_runs', function (Blueprint $table): void {
            $table->boolean('scope_anchors')->default(false)->after('scope_entry');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('link_health_runs', function (Blueprint $table): void {
            $table->dropColumn('scope_anchors');
        });
    }
};
