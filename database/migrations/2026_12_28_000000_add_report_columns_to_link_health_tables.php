<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Records what the Link Health report filters and pages by (UAMS-Web/uams-statamic#174).
 *
 * The report reads one page at a time from the database, so everything it filters by has to be a
 * column. An occurrence's key holds its place too, but a term's id contains the key's separator, so
 * the key cannot be split back into its parts.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('link_health_runs', function (Blueprint $table): void {
            // True for a run that recorded external links without requesting them
            $table->boolean('skipped_external')->default(false)->after('scope_entry');

            // Set last, so a run that was cut short is never read as a finished one
            $table->timestamp('completed_at')->nullable()->after('started_at');
        });

        Schema::table('link_health_occurrences', function (Blueprint $table): void {
            // Where the link is; null on rows written before these columns existed
            $table->string('item_type', 16)->nullable()->after('occurrence_key');
            $table->string('container')->nullable()->after('item_type');
            $table->string('item_id')->nullable()->after('container');
            $table->string('site')->nullable()->after('item_id');
            $table->string('location', 512)->nullable()->after('site');

            // What sort of link it is, from `App\Services\LinkHealth\LinkKind`
            $table->string('kind', 32)->nullable()->after('location');

            // Whether it broke since the run before, as that run was compared
            $table->boolean('newly_broken')->default(false);

            // The dismissal covering it when it was scanned, and whether that hid it. No foreign
            // key: a dismissal is never deleted, and a run is pruned on its own
            $table->unsignedBigInteger('dismissal_id')->nullable();
            $table->boolean('dismissed')->default(false);

            $table->index(['run_id', 'dismissed', 'outcome']);
            $table->index(['run_id', 'site', 'container']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('link_health_occurrences', function (Blueprint $table): void {
            $table->dropIndex(['run_id', 'dismissed', 'outcome']);
            $table->dropIndex(['run_id', 'site', 'container']);
            $table->dropColumn([
                'item_type', 'container', 'item_id', 'site', 'location', 'kind',
                'newly_broken', 'dismissal_id', 'dismissed',
            ]);
        });

        Schema::table('link_health_runs', function (Blueprint $table): void {
            $table->dropColumn(['skipped_external', 'completed_at']);
        });
    }
};
