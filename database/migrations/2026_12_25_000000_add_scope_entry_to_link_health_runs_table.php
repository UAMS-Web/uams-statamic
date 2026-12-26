<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Records the entry a one-entry link scan covered, so it is diffed only against that entry's runs
 * (UAMS-Web/uams-statamic#2368).
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('link_health_runs', function (Blueprint $table): void {
            // Null for a run that was not restricted to one entry.
            $table->string('scope_entry')->nullable()->after('scope_collection')->index();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('link_health_runs', function (Blueprint $table): void {
            $table->dropIndex(['scope_entry']);
            $table->dropColumn('scope_entry');
        });
    }
};
