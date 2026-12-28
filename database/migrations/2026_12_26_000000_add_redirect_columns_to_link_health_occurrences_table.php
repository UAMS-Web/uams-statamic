<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Records where checking a link ended, so a link that works only through a redirect can be
 * repointed (UAMS-Web/uams-statamic#172).
 *
 * All four are nullable: a link that was never answered has no status, one that did not redirect
 * has no destination, and every row written before these columns existed has neither.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('link_health_occurrences', function (Blueprint $table): void {
            // The final answer's HTTP status; null for an internal target, which is looked up.
            $table->unsignedSmallInteger('status')->nullable()->after('reason');

            // Where the redirects ended, and how many there were.
            $table->text('final_url')->nullable()->after('status');
            $table->unsignedSmallInteger('redirect_hops')->nullable()->after('final_url');

            // `cosmetic` or `substantive`, from `App\Services\LinkHealth\RedirectChange`.
            $table->string('redirect_change', 16)->nullable()->after('redirect_hops');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('link_health_occurrences', function (Blueprint $table): void {
            $table->dropColumn(['status', 'final_url', 'redirect_hops', 'redirect_change']);
        });
    }
};
