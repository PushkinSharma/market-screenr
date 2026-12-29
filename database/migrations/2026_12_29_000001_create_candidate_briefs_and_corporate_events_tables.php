<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('candidate_briefs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->string('symbol', 40)->unique();
            $table->string('verdict', 24)->default('watch'); // enter | buy_on_dip | watch | avoid
            $table->string('conviction', 16)->default('medium'); // high | medium | low
            $table->string('opinion_summary', 400);
            $table->text('business_summary');
            $table->text('why_now');
            $table->text('key_risk');
            $table->string('sector_story', 300)->nullable();
            $table->decimal('buy_zone_low', 12, 2)->nullable();
            $table->decimal('buy_zone_high', 12, 2)->nullable();
            $table->decimal('stop_loss', 12, 2)->nullable();
            $table->decimal('target_price', 12, 2)->nullable();
            $table->decimal('suggested_allocation_pct', 5, 2)->nullable();
            $table->decimal('suggested_amount_inr', 14, 2)->nullable();
            $table->string('horizon', 80)->nullable();
            $table->date('next_event_date')->nullable();
            $table->string('next_event_label', 160)->nullable();
            $table->string('authored_by', 80)->default('antigravity');
            $table->timestamp('reviewed_at')->nullable();
            $table->boolean('is_active')->default(true);
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->index(['is_active', 'verdict']);
        });

        Schema::create('corporate_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->nullable()->constrained('companies')->nullOnDelete();
            $table->string('symbol', 40)->index();
            $table->string('event_type', 32)->default('earnings'); // earnings | board_meeting | dividend | capex | review | custom
            $table->date('event_date')->index();
            $table->string('title', 255);
            $table->text('what_to_watch')->nullable();
            $table->string('source', 60)->default('nse');
            $table->string('url', 500)->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->unique(['symbol', 'event_type', 'event_date']);
        });

        Schema::create('alert_states', function (Blueprint $table) {
            $table->id();
            $table->string('alert_key', 191)->unique();
            $table->string('status', 24)->default('snoozed');
            $table->date('snoozed_until')->nullable()->index();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('alert_states');
        Schema::dropIfExists('corporate_events');
        Schema::dropIfExists('candidate_briefs');
    }
};
