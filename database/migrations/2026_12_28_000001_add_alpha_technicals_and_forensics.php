<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('benchmark_prices', function (Blueprint $table) {
            $table->id();
            $table->string('symbol', 30);
            $table->date('trade_date');
            $table->decimal('open', 16, 4)->nullable();
            $table->decimal('high', 16, 4)->nullable();
            $table->decimal('low', 16, 4)->nullable();
            $table->decimal('close', 16, 4)->nullable();
            $table->unsignedBigInteger('volume')->nullable();
            $table->timestamps();

            $table->unique(['symbol', 'trade_date']);
            $table->index(['symbol', 'trade_date']);
        });

        Schema::table('company_metrics', function (Blueprint $table) {
            // Technical indicators & stop-loss tracking
            $table->decimal('dma_20', 16, 4)->nullable();
            $table->decimal('distance_from_dma_50_pct', 8, 2)->nullable();
            $table->decimal('dma_200_slope_20d', 8, 2)->nullable();
            $table->decimal('rsi_14', 6, 2)->nullable();
            $table->decimal('macd_line', 12, 4)->nullable();
            $table->decimal('macd_signal', 12, 4)->nullable();
            $table->decimal('macd_histogram', 12, 4)->nullable();
            $table->string('macd_curl', 20)->nullable(); // bullish_curl, bearish_curl, neutral
            $table->decimal('volume_dryup_ratio', 8, 2)->nullable(); // avg5 / avg20
            $table->unsignedSmallInteger('consecutive_closes_below_dma_50')->nullable();
            $table->string('trailing_stop_signal', 20)->nullable(); // safe, watch, breached

            // True Relative Strength vs Nifty 500 & Stage-2 Setup Detector
            $table->decimal('rs_nifty500_3m', 8, 2)->nullable();
            $table->decimal('rs_nifty500_6m', 8, 2)->nullable();
            $table->decimal('rs_nifty500_12m', 8, 2)->nullable();
            $table->decimal('rs_composite_score', 8, 2)->nullable();
            $table->decimal('rs_rating', 5, 2)->nullable(); // 1-99 cross-sectional RS rank
            $table->string('setup_stage', 30)->nullable(); // stage2_breakout, pullback_at_support, stage2_uptrend, base_building, downtrend
            $table->string('setup_notes', 255)->nullable();

            // Forensic cash-flow audit & Reverse-DCF
            $table->decimal('cfo_ttm', 20, 2)->nullable();
            $table->decimal('ebitda_ttm', 20, 2)->nullable();
            $table->decimal('cfo_to_ebitda_3y', 8, 2)->nullable();
            $table->decimal('cfo_to_pat_3y', 8, 2)->nullable();
            $table->decimal('net_debt', 20, 2)->nullable();
            $table->decimal('opm_latest_pct', 8, 2)->nullable();
            $table->decimal('opm_yoy_bps', 10, 2)->nullable();
            $table->decimal('debtor_days', 8, 2)->nullable();
            $table->decimal('working_capital_days', 8, 2)->nullable();
            $table->decimal('reverse_dcf_implied_cagr', 8, 2)->nullable();
            $table->string('reverse_dcf_model', 20)->nullable(); // fcf, justified_pb
            $table->decimal('forensic_score', 4, 1)->nullable(); // 0-10
            $table->json('forensic_flags')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('company_metrics', function (Blueprint $table) {
            $table->dropColumn([
                'dma_20',
                'distance_from_dma_50_pct',
                'dma_200_slope_20d',
                'rsi_14',
                'macd_line',
                'macd_signal',
                'macd_histogram',
                'macd_curl',
                'volume_dryup_ratio',
                'consecutive_closes_below_dma_50',
                'trailing_stop_signal',
                'rs_nifty500_3m',
                'rs_nifty500_6m',
                'rs_nifty500_12m',
                'rs_composite_score',
                'rs_rating',
                'setup_stage',
                'setup_notes',
                'cfo_ttm',
                'ebitda_ttm',
                'cfo_to_ebitda_3y',
                'cfo_to_pat_3y',
                'net_debt',
                'opm_latest_pct',
                'opm_yoy_bps',
                'debtor_days',
                'working_capital_days',
                'reverse_dcf_implied_cagr',
                'reverse_dcf_model',
                'forensic_score',
                'forensic_flags',
            ]);
        });

        Schema::dropIfExists('benchmark_prices');
    }
};
