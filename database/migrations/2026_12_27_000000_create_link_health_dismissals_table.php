<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Creates the record of link-health findings an editor has accepted (#173).
 *
 * A row is one acceptance: who made it, when, why, and the state of the link they accepted. It is
 * ended rather than deleted, so the table stays the record of who accepted what. It has no foreign
 * key to a run, because runs are pruned and an acceptance outlives the run it was made from.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('link_health_dismissals', function (Blueprint $table): void {
            $table->id();

            // `occurrence` for one link in one place, `url` for the same target everywhere
            $table->string('scope', 16);
            $table->string('occurrence_key', 512)->nullable();
            $table->text('value');

            // The state that was accepted: a finding in any other state is reported again
            $table->string('outcome', 32);
            $table->unsignedSmallInteger('status')->nullable();
            $table->text('final_url')->nullable();

            // The name is kept beside the id, so the record still reads after the account is gone
            $table->string('dismissed_by');
            $table->string('dismissed_by_name');
            $table->timestamp('dismissed_at')->index();
            $table->text('reason')->nullable();

            // How and by whom the acceptance was ended, null while it stands
            $table->string('ended_as', 16)->nullable();
            $table->string('ended_by')->nullable();
            $table->string('ended_by_name')->nullable();
            $table->timestamp('ended_at')->nullable();

            // A hash of what is dismissed while the row stands, null once it has ended. Unique, so
            // two people dismissing the same finding at once cannot leave two standing rows
            $table->char('active_key', 64)->nullable()->unique();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('link_health_dismissals');
    }
};
