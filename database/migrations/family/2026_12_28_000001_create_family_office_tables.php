<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    protected $connection = 'family';

    public function up(): void
    {
        $schema = Schema::connection('family');

        if (! $schema->hasTable('family_members')) {
            $schema->create('family_members', function (Blueprint $table) {
                $table->id();
                $table->string('slug', 40)->unique();
                $table->string('name', 120);
                $table->text('mandate')->nullable();
                $table->decimal('deployable_cash_inr', 18, 2)->default(0);
                $table->decimal('us_equity_inr', 18, 2)->default(0);
                $table->json('fresh_capital_plan')->nullable();
                $table->json('tax_profile')->nullable();
                $table->json('watchlist')->nullable();
                $table->json('next_buys')->nullable();
                $table->boolean('is_demo')->default(false);
                $table->timestamps();
            });
        }

        if (! $schema->hasTable('family_holdings')) {
            $schema->create('family_holdings', function (Blueprint $table) {
                $table->id();
                $table->foreignId('family_member_id')->constrained('family_members')->cascadeOnDelete();
                $table->string('symbol', 30);
                $table->string('yahoo_ticker', 40)->nullable();
                $table->string('sector', 80)->nullable();
                $table->string('normalized_sector', 80)->nullable();
                $table->string('corporate_group', 80)->nullable();
                $table->decimal('qty', 16, 4)->nullable();
                $table->decimal('lt_qty', 16, 4)->nullable();
                $table->decimal('avg_price', 16, 4)->nullable();
                $table->decimal('est_value_inr', 18, 2)->nullable();
                $table->string('valuation_mode', 24)->default('exact'); // exact, qty_only, estimated_corpus
                $table->string('status', 60)->default('core');
                $table->text('notes')->nullable();
                $table->timestamps();

                $table->unique(['family_member_id', 'symbol']);
                $table->index('symbol');
            });
        }

        if (! $schema->hasTable('family_mutual_funds')) {
            $schema->create('family_mutual_funds', function (Blueprint $table) {
                $table->id();
                $table->foreignId('family_member_id')->constrained('family_members')->cascadeOnDelete();
                $table->string('name', 200);
                $table->string('amc', 80)->nullable();
                $table->string('fund_manager', 80)->nullable();
                $table->string('category', 60)->nullable();
                $table->string('plan', 20)->default('direct'); // regular, direct
                $table->decimal('value_inr', 18, 2)->default(0);
                $table->decimal('gain_inr', 18, 2)->default(0);
                $table->decimal('sip_inr', 14, 2)->default(0);
                $table->string('action', 120)->nullable();
                $table->text('notes')->nullable();
                $table->timestamps();

                $table->index(['family_member_id', 'plan']);
            });
        }

        if (! $schema->hasTable('family_rules')) {
            $schema->create('family_rules', function (Blueprint $table) {
                $table->id();
                $table->string('scope', 20); // global, member, symbol
                $table->string('target', 60)->default('*');
                $table->string('rule_type', 40); // concentration, technicals, probation, freeze, price_trigger, tax_lock, brokerage
                $table->string('title', 160);
                $table->json('config')->nullable();
                $table->boolean('is_active')->default(true);
                $table->timestamps();

                $table->index(['scope', 'target', 'rule_type']);
            });
        }

        if (! $schema->hasTable('family_tax_lots')) {
            $schema->create('family_tax_lots', function (Blueprint $table) {
                $table->id();
                $table->foreignId('family_holding_id')->constrained('family_holdings')->cascadeOnDelete();
                $table->date('buy_date');
                $table->decimal('qty', 16, 4);
                $table->decimal('buy_price', 16, 4);
                $table->date('vests_lt_on');
                $table->string('source_broker', 40)->nullable();
                $table->boolean('is_estimated')->default(false);
                $table->text('notes')->nullable();
                $table->timestamps();

                $table->index('vests_lt_on');
            });
        }

        if (! $schema->hasTable('family_realized_gains')) {
            $schema->create('family_realized_gains', function (Blueprint $table) {
                $table->id();
                $table->foreignId('family_member_id')->constrained('family_members')->cascadeOnDelete();
                $table->string('financial_year', 12); // e.g., FY26-27
                $table->string('asset_class', 30); // sec_112a_equity, sec_112_non_equity, stcg_equity
                $table->string('symbol_or_fund', 120);
                $table->decimal('realized_gain_inr', 18, 2);
                $table->date('trade_date')->nullable();
                $table->text('notes')->nullable();
                $table->timestamps();

                $table->index(['family_member_id', 'financial_year']);
            });
        }

        if (! $schema->hasTable('family_rotation_tranches')) {
            $schema->create('family_rotation_tranches', function (Blueprint $table) {
                $table->id();
                $table->foreignId('family_member_id')->constrained('family_members')->cascadeOnDelete();
                $table->string('financial_year', 12); // FY26-27, FY27-28, FY28-29
                $table->date('planned_date')->nullable();
                $table->string('action_type', 40); // trim_equity, exit_equity, switch_mf_regular_to_direct, redirect_sip
                $table->string('source_name', 160);
                $table->string('target_name', 160)->nullable();
                $table->decimal('planned_qty', 16, 4)->nullable();
                $table->decimal('planned_amount_inr', 18, 2)->nullable();
                $table->decimal('trigger_price', 16, 4)->nullable();
                $table->decimal('estimated_gain_inr', 18, 2)->default(0);
                $table->string('tax_bucket', 30)->default('sec_112a_equity'); // sec_112a_equity, stcg_equity, exempt_sip
                $table->decimal('broker_slab_pct', 5, 3)->default(0);
                $table->string('status', 24)->default('planned'); // planned, ready, executed, deferred
                $table->timestamp('executed_at')->nullable();
                $table->decimal('actual_gain_inr', 18, 2)->nullable();
                $table->text('notes')->nullable();
                $table->timestamps();

                $table->index(['family_member_id', 'financial_year', 'status'], 'family_tranches_idx');
            });
        }

        if (! $schema->hasTable('alpha_experiments')) {
            $schema->create('alpha_experiments', function (Blueprint $table) {
                $table->id();
                $table->foreignId('family_member_id')->constrained('family_members')->cascadeOnDelete();
                $table->string('symbol', 30);
                $table->string('sleeve', 40)->default('garp_catalyst'); // garp_catalyst, stage2_momentum, pullback_support, special_situation
                $table->string('status', 24)->default('open'); // watchlist, open, partial_exit, closed, stopped_out
                $table->date('entry_date');
                $table->decimal('entry_price', 16, 4);
                $table->decimal('qty', 16, 4);
                $table->decimal('capital_deployed_inr', 18, 2);
                $table->string('broker', 40)->default('zerodha');
                $table->string('benchmark_symbol', 30)->default('^CRSLDX');
                $table->decimal('benchmark_entry_price', 16, 4)->nullable();
                $table->text('thesis')->nullable();
                $table->string('catalyst', 255)->nullable();
                $table->decimal('stop_loss_price', 16, 4)->nullable();
                $table->string('trailing_stop_mode', 20)->default('dma_50'); // fixed, dma_50, dma_20
                $table->decimal('target_price', 16, 4)->nullable();
                $table->date('exit_date')->nullable();
                $table->decimal('exit_price', 16, 4)->nullable();
                $table->string('exit_reason', 120)->nullable();
                $table->decimal('brokerage_and_taxes_inr', 14, 2)->default(0);
                $table->text('post_mortem_notes')->nullable();
                $table->timestamps();

                $table->index(['status', 'sleeve']);
                $table->index('symbol');
            });
        }
    }

    public function down(): void
    {
        $schema = Schema::connection('family');

        $schema->dropIfExists('alpha_experiments');
        $schema->dropIfExists('family_rotation_tranches');
        $schema->dropIfExists('family_realized_gains');
        $schema->dropIfExists('family_tax_lots');
        $schema->dropIfExists('family_rules');
        $schema->dropIfExists('family_mutual_funds');
        $schema->dropIfExists('family_holdings');
        $schema->dropIfExists('family_members');
    }
};
