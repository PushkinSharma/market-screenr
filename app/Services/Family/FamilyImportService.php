<?php

namespace App\Services\Family;

use App\Models\Company;
use App\Models\Family\AlphaExperiment;
use App\Models\Family\FamilyHolding;
use App\Models\Family\FamilyMember;
use App\Models\Family\FamilyMutualFund;
use App\Models\Family\FamilyRealizedGain;
use App\Models\Family\FamilyRotationTranche;
use App\Models\Family\FamilyRule;
use App\Models\Family\FamilyTaxLot;
use Carbon\Carbon;
use Illuminate\Support\Facades\File;

class FamilyImportService
{
    public function __construct(
        private FamilyDatabaseManager $db,
    ) {}

    /**
     * Import holdings & rules JSON into the isolated private SQLite DB.
     * Copies private inputs into gitignored storage/app/private/family/ if imported from outside.
     *
     * @return array{members: int, holdings: int, mutual_funds: int, rules: int, tranches: int, companies_ensured: int, is_demo: bool}
     */
    public function import(string $holdingsPath, ?string $rulesPath = null, bool $copyToPrivate = true, bool $seedAlphaCohort = false): array
    {
        $this->db->ensureReady();

        if (! File::exists($holdingsPath)) {
            throw new \RuntimeException("Holdings file not found: {$holdingsPath}");
        }

        $raw = json_decode((string) File::get($holdingsPath), true, 512, JSON_THROW_ON_ERROR);
        $isDemo = (bool) ($raw['is_demo'] ?? false);
        $asOf = isset($raw['as_of']) ? Carbon::parse((string) $raw['as_of']) : today();

        if (! $isDemo && $copyToPrivate) {
            $privateDir = $this->db->privateDirectory();
            File::ensureDirectoryExists($privateDir);
            if (realpath($holdingsPath) !== realpath($this->db->privateHoldingsPath())) {
                File::copy($holdingsPath, $this->db->privateHoldingsPath());
            }
        }

        $stats = [
            'members' => 0,
            'holdings' => 0,
            'mutual_funds' => 0,
            'rules' => 0,
            'tranches' => 0,
            'companies_ensured' => 0,
            'is_demo' => $isDemo,
        ];

        // Clear stale demo rows when importing real private data (or vice versa)
        FamilyMember::query()->where('is_demo', ! $isDemo)->delete();

        $portfolios = $raw['portfolios'] ?? [];

        foreach ($portfolios as $slug => $data) {
            $member = FamilyMember::query()->updateOrCreate(
                ['slug' => (string) $slug],
                [
                    'name' => (string) ($data['owner'] ?? ucfirst((string) $slug)),
                    'mandate' => $data['mandate'] ?? null,
                    'deployable_cash_inr' => (float) ($data['deployable_cash_inr'] ?? 0),
                    'us_equity_inr' => (float) ($data['us_equity_vested_inr'] ?? 0),
                    'fresh_capital_plan' => $data['fy27_28_fresh_capital_plan_inr'] ?? null,
                    'tax_profile' => $data['tax_fy26_27'] ?? null,
                    'watchlist' => $data['watchlist'] ?? null,
                    'next_buys' => $data['next_buys'] ?? null,
                    'is_demo' => $isDemo,
                ],
            );
            $stats['members']++;

            // Direct holdings
            $activeSymbols = [];
            foreach ($data['direct_holdings'] ?? [] as $row) {
                $symbol = strtoupper(trim((string) ($row['symbol'] ?? '')));
                if ($symbol === '') {
                    continue;
                }
                $activeSymbols[] = $symbol;

                $qty = isset($row['qty']) ? (float) $row['qty'] : null;
                $ltQty = isset($row['lt_qty']) ? (float) $row['lt_qty'] : null;
                $avgPrice = isset($row['avg_price']) ? (float) $row['avg_price'] : null;
                $estValue = isset($row['est_value_inr']) ? (float) $row['est_value_inr'] : null;

                $valuationMode = match (true) {
                    $qty !== null && $avgPrice !== null => 'exact',
                    $qty !== null => 'qty_only',
                    default => 'estimated_corpus',
                };

                $sector = $row['sector'] ?? null;
                $normalizedSector = $this->normalizeSector($sector);
                $corporateGroup = $this->resolveCorporateGroup($symbol);
                $yahooTicker = $row['yahoo_ticker'] ?? null;

                $holding = FamilyHolding::query()->updateOrCreate(
                    ['family_member_id' => $member->id, 'symbol' => $symbol],
                    [
                        'yahoo_ticker' => $yahooTicker,
                        'sector' => $sector,
                        'normalized_sector' => $normalizedSector,
                        'corporate_group' => $corporateGroup,
                        'qty' => $qty,
                        'lt_qty' => $ltQty,
                        'avg_price' => $avgPrice,
                        'est_value_inr' => $estValue,
                        'valuation_mode' => $valuationMode,
                        'status' => (string) ($row['status'] ?? 'core'),
                        'notes' => $row['notes'] ?? null,
                    ],
                );
                $stats['holdings']++;

                if ($this->ensureCompanyExists($symbol, $yahooTicker, $normalizedSector)) {
                    $stats['companies_ensured']++;
                }

                $this->bootstrapTaxLots($holding, $asOf);
                $stats['tranches'] += $this->bootstrapHoldingTranches($member, $holding);

                if ($seedAlphaCohort) {
                    $this->maybeSeedAlphaExperiment($member, $holding, $asOf);
                }
            }

            // Remove holdings deleted from JSON snapshot
            if (! empty($activeSymbols)) {
                FamilyHolding::query()
                    ->where('family_member_id', $member->id)
                    ->whereNotIn('symbol', $activeSymbols)
                    ->delete();
            }

            // Mutual funds (replace cleanly for this member so re-imports are idempotent)
            FamilyMutualFund::query()->where('family_member_id', $member->id)->delete();
            foreach ($data['mutual_funds'] ?? [] as $mf) {
                $name = (string) ($mf['name'] ?? 'Unnamed Fund');
                $fund = FamilyMutualFund::query()->create([
                    'family_member_id' => $member->id,
                    'name' => $name,
                    'amc' => $mf['amc'] ?? $this->inferAmc($name),
                    'fund_manager' => $mf['fund_manager'] ?? $this->inferFundManager($name),
                    'category' => $mf['category'] ?? $this->inferCategory($name),
                    'plan' => strtolower((string) ($mf['plan'] ?? 'direct')),
                    'value_inr' => (float) ($mf['value_inr'] ?? 0),
                    'gain_inr' => (float) ($mf['gain_inr'] ?? 0),
                    'sip_inr' => (float) ($mf['sip_inr'] ?? 0),
                    'action' => $mf['action'] ?? null,
                    'notes' => $mf['notes'] ?? null,
                ]);
                $stats['mutual_funds']++;
                $stats['tranches'] += $this->bootstrapMfTranches($member, $fund);
            }

            // Bootstrap FY26-27 realized gains & tax lock rule if provided
            $this->bootstrapTaxProfile($member, $data['tax_fy26_27'] ?? null, $asOf);
        }

        // Import rules JSON if given, otherwise load matching private/demo rules + auto-derive probation rules
        $effectiveRulesPath = $rulesPath;
        if (! $effectiveRulesPath) {
            if (! $isDemo && File::exists($this->db->privateRulesPath())) {
                $effectiveRulesPath = $this->db->privateRulesPath();
            } elseif ($isDemo && File::exists($this->db->demoRulesPath())) {
                $effectiveRulesPath = $this->db->demoRulesPath();
            }
        }

        if ($effectiveRulesPath && File::exists($effectiveRulesPath)) {
            $stats['rules'] += $this->importRulesFile($effectiveRulesPath, ! $isDemo && $copyToPrivate);
        } else {
            $stats['rules'] += $this->importDefaultThresholdsAndDerivedRules();
        }

        return $stats;
    }

    public function ensureDemoSeededIfEmpty(): bool
    {
        $this->db->ensureReady();

        if (FamilyMember::query()->exists()) {
            return false;
        }

        if ($this->db->hasPrivateHoldingsFile() && ! config('market_screenr.family.demo_mode')) {
            $this->import($this->db->privateHoldingsPath(), null, copyToPrivate: false);

            return true;
        }

        $this->import($this->db->demoHoldingsPath(), $this->db->demoRulesPath(), copyToPrivate: false);

        return true;
    }

    /**
     * Export the current private DB state back to storage/app/private/family/family_holdings.json.
     */
    public function exportHoldings(?string $destinationPath = null): string
    {
        $this->db->ensureReady();
        $path = $destinationPath ?: $this->db->privateHoldingsPath();
        File::ensureDirectoryExists(dirname($path));

        $members = FamilyMember::query()->with(['holdings', 'mutualFunds'])->orderBy('id')->get();
        $portfolios = [];

        foreach ($members as $member) {
            $portfolios[$member->slug] = array_filter([
                'owner' => $member->name,
                'mandate' => $member->mandate,
                'deployable_cash_inr' => $member->deployable_cash_inr,
                'us_equity_vested_inr' => $member->us_equity_inr,
                'fy27_28_fresh_capital_plan_inr' => $member->fresh_capital_plan,
                'tax_fy26_27' => $member->tax_profile,
                'direct_holdings' => $member->holdings->map(fn (FamilyHolding $h) => array_filter([
                    'symbol' => $h->symbol,
                    'yahoo_ticker' => $h->yahoo_ticker,
                    'qty' => $h->qty,
                    'lt_qty' => $h->lt_qty,
                    'avg_price' => $h->avg_price,
                    'est_value_inr' => $h->est_value_inr,
                    'sector' => $h->sector,
                    'status' => $h->status,
                    'notes' => $h->notes,
                ], fn ($v) => $v !== null))->values()->all(),
                'mutual_funds' => $member->mutualFunds->map(fn (FamilyMutualFund $mf) => array_filter([
                    'name' => $mf->name,
                    'amc' => $mf->amc,
                    'fund_manager' => $mf->fund_manager,
                    'plan' => $mf->plan,
                    'value_inr' => $mf->value_inr,
                    'gain_inr' => $mf->gain_inr,
                    'sip_inr' => $mf->sip_inr,
                    'action' => $mf->action,
                ], fn ($v) => $v !== null))->values()->all(),
                'watchlist' => $member->watchlist,
                'next_buys' => $member->next_buys,
            ], fn ($v) => $v !== null);
        }

        $payload = [
            'as_of' => today()->toDateString(),
            'currency' => 'INR',
            'is_demo' => $this->db->isUsingDemoData(),
            'portfolios' => $portfolios,
        ];

        File::put($path, json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n");

        return $path;
    }

    public function normalizeSector(?string $sector): string
    {
        if (! $sector) {
            return 'Other';
        }

        $map = config('market_screenr.family.sector_normalization', []);
        $key = strtolower(trim($sector));

        return $map[$key] ?? $sector;
    }

    public function resolveCorporateGroup(string $symbol): ?string
    {
        $map = config('market_screenr.family.corporate_groups', []);

        return $map[strtoupper($symbol)] ?? null;
    }

    private function ensureCompanyExists(string $symbol, ?string $yahooTicker, ?string $sector): bool
    {
        $existing = Company::query()
            ->where('symbol', $symbol)
            ->where('market', 'IN')
            ->first();

        if ($existing) {
            $updates = [];
            if ($yahooTicker && $existing->yahoo_symbol !== $yahooTicker) {
                $updates['yahoo_symbol'] = $yahooTicker;
            }
            if (! $existing->sector && $sector) {
                $updates['sector'] = $sector;
            }
            if ($updates !== []) {
                $existing->update($updates);
            }

            return false;
        }

        Company::query()->create([
            'symbol' => $symbol,
            'exchange' => str_ends_with((string) $yahooTicker, '.BO') ? 'BSE' : 'NSE',
            'market' => 'IN',
            'name' => $symbol,
            'sector' => $sector,
            'yahoo_symbol' => $yahooTicker ?: "{$symbol}.NS",
            'is_active' => true,
        ]);

        return true;
    }

    private function bootstrapTaxLots(FamilyHolding $holding, Carbon $asOf): void
    {
        if ($holding->taxLots()->exists() || $holding->qty === null || $holding->qty <= 0) {
            return;
        }

        $ltQty = min((float) ($holding->lt_qty ?? 0), (float) $holding->qty);
        $stQty = max(0.0, (float) $holding->qty - $ltQty);
        $buyPrice = (float) ($holding->avg_price ?? ($holding->est_value_inr && $holding->qty > 0
            ? $holding->est_value_inr / $holding->qty
            : 0));

        if ($ltQty > 0) {
            $ltBuyDate = $asOf->copy()->subDays(400);
            FamilyTaxLot::query()->create([
                'family_holding_id' => $holding->id,
                'buy_date' => $ltBuyDate->toDateString(),
                'qty' => $ltQty,
                'buy_price' => $buyPrice,
                'vests_lt_on' => $ltBuyDate->copy()->addDays(365)->toDateString(),
                'is_estimated' => true,
                'notes' => 'Auto-bootstrapped LT balance from holdings import',
            ]);
        }

        if ($stQty > 0) {
            $isDecNew = str_contains($holding->status, 'dec26')
                || str_contains($holding->status, 'dec21')
                || str_contains($holding->status, 'dec23');

            $stBuyDate = $isDecNew ? $asOf->copy()->subDays(4) : $asOf->copy()->subDays(180);
            FamilyTaxLot::query()->create([
                'family_holding_id' => $holding->id,
                'buy_date' => $stBuyDate->toDateString(),
                'qty' => $stQty,
                'buy_price' => $buyPrice,
                'vests_lt_on' => $stBuyDate->copy()->addDays(365)->toDateString(),
                'is_estimated' => true,
                'notes' => $isDecNew
                    ? 'Recent Dec purchase (vests LT in 365d)'
                    : 'Auto-bootstrapped ST balance — refine exact buy date if known',
            ]);
        }
    }

    private function bootstrapHoldingTranches(FamilyMember $member, FamilyHolding $holding): int
    {
        $status = strtolower($holding->status);
        $isTrim = str_contains($status, 'trim_') || str_contains($status, 'exit_');
        if (! $isTrim) {
            return 0;
        }

        $exists = FamilyRotationTranche::query()
            ->where('family_member_id', $member->id)
            ->where('source_name', $holding->symbol)
            ->exists();

        if ($exists) {
            return 0;
        }

        $isExit = str_contains($status, 'exit_');
        $fraction = $isExit ? 1.0 : (str_contains($status, '30_40') ? 0.35 : 0.30);
        $estValue = (float) ($holding->est_value_inr ?? (($holding->qty ?? 0) * ($holding->avg_price ?? 0)));
        $plannedQty = $holding->qty !== null ? round($holding->qty * $fraction, 2) : null;
        $plannedAmount = $estValue > 0 ? round($estValue * $fraction, 2) : null;

        FamilyRotationTranche::query()->create([
            'family_member_id' => $member->id,
            'financial_year' => 'FY27-28',
            'planned_date' => '2027-04-01',
            'action_type' => $isExit ? 'exit_equity' : 'trim_equity',
            'source_name' => $holding->symbol,
            'target_name' => 'Core Compounders / Direct MFs',
            'planned_qty' => $plannedQty,
            'planned_amount_inr' => $plannedAmount,
            'trigger_price' => null,
            'estimated_gain_inr' => 0,
            'tax_bucket' => 'sec_112a_equity',
            'broker_slab_pct' => 0.10,
            'status' => 'planned',
            'notes' => "Auto-derived from holding status: {$holding->status}",
        ]);

        return 1;
    }

    private function bootstrapMfTranches(FamilyMember $member, FamilyMutualFund $fund): int
    {
        $action = strtolower((string) $fund->action);
        if (! str_contains($action, 'switch_direct') && ! str_contains($action, 'redirect_sip')) {
            return 0;
        }

        $exists = FamilyRotationTranche::query()
            ->where('family_member_id', $member->id)
            ->where('source_name', $fund->name)
            ->exists();

        if ($exists) {
            return 0;
        }

        $isRedirect = str_contains($action, 'redirect_sip');

        FamilyRotationTranche::query()->create([
            'family_member_id' => $member->id,
            'financial_year' => 'FY27-28',
            'planned_date' => $isRedirect ? today()->toDateString() : '2027-04-01',
            'action_type' => $isRedirect ? 'redirect_sip' : 'switch_mf_regular_to_direct',
            'source_name' => $fund->name,
            'target_name' => $isRedirect ? 'Diversified Direct Growth SIP' : 'Direct Plan — Growth (MFCentral)',
            'planned_amount_inr' => $isRedirect ? $fund->sip_inr : $fund->value_inr,
            'estimated_gain_inr' => $isRedirect ? 0 : max(0, $fund->gain_inr),
            'tax_bucket' => $isRedirect ? 'exempt_sip' : 'sec_112a_equity',
            'broker_slab_pct' => 0.0,
            'status' => $isRedirect ? 'ready' : 'planned',
            'notes' => "Auto-derived from MF action: {$fund->action}",
        ]);

        return 1;
    }

    /**
     * @param  array<string, mixed>|null  $taxProfile
     */
    private function bootstrapTaxProfile(FamilyMember $member, ?array $taxProfile, Carbon $asOf): void
    {
        if (empty($taxProfile)) {
            return;
        }

        $hasGains = FamilyRealizedGain::query()
            ->where('family_member_id', $member->id)
            ->where('financial_year', 'FY26-27')
            ->exists();

        if (! $hasGains) {
            if (isset($taxProfile['sec_112_etf_ltcg_inr']) && (float) $taxProfile['sec_112_etf_ltcg_inr'] != 0.0) {
                FamilyRealizedGain::query()->create([
                    'family_member_id' => $member->id,
                    'financial_year' => 'FY26-27',
                    'asset_class' => 'sec_112_non_equity',
                    'symbol_or_fund' => 'Non-Equity ETFs (Sec 112 LTCG)',
                    'realized_gain_inr' => (float) $taxProfile['sec_112_etf_ltcg_inr'],
                    'trade_date' => $asOf->toDateString(),
                    'notes' => 'Taxed at 13% from Rs 1 (no Rs 1.25L exemption; offsettable by Sec 112A LTCL)',
                ]);
            }

            if (isset($taxProfile['sec_112a_equity_ltcl_est_inr']) && (float) $taxProfile['sec_112a_equity_ltcl_est_inr'] != 0.0) {
                FamilyRealizedGain::query()->create([
                    'family_member_id' => $member->id,
                    'financial_year' => 'FY26-27',
                    'asset_class' => 'sec_112a_equity',
                    'symbol_or_fund' => 'Realized Indian Equity LTCL',
                    'realized_gain_inr' => (float) $taxProfile['sec_112a_equity_ltcl_est_inr'],
                    'trade_date' => $asOf->toDateString(),
                    'notes' => 'Offsets taxable Sec 112 ETF gains in FY26-27',
                ]);
            }
        }

        if (! empty($taxProfile['rule'])) {
            FamilyRule::query()->updateOrCreate(
                [
                    'scope' => 'member',
                    'target' => $member->slug,
                    'rule_type' => 'tax_lock',
                ],
                [
                    'title' => "FY26-27 Tax Lock ({$member->name})",
                    'config' => [
                        'financial_year' => 'FY26-27',
                        'lock_until' => '2027-03-31',
                        'max_equity_ltcg_inr' => 0,
                        'reason' => (string) $taxProfile['rule'],
                    ],
                    'is_active' => true,
                ],
            );
        }
    }

    private function maybeSeedAlphaExperiment(FamilyMember $member, FamilyHolding $holding, Carbon $asOf): void
    {
        $status = strtolower($holding->status);
        $isAlphaPick = str_contains($status, 'garp_new')
            || str_contains($status, 'satellite_new')
            || str_contains($status, 'satellite_star');

        if (! $isAlphaPick || ! $holding->qty || ! $holding->avg_price) {
            return;
        }

        AlphaExperiment::query()->firstOrCreate(
            [
                'family_member_id' => $member->id,
                'symbol' => $holding->symbol,
                'status' => 'open',
            ],
            [
                'sleeve' => str_contains($status, 'garp') ? 'garp_catalyst' : 'stage2_momentum',
                'entry_date' => $asOf->copy()->subDays(7)->toDateString(),
                'entry_price' => $holding->avg_price,
                'qty' => $holding->qty,
                'capital_deployed_inr' => round($holding->qty * $holding->avg_price, 2),
                'broker' => 'zerodha',
                'benchmark_symbol' => config('market_screenr.benchmark.symbol', '^CRSLDX'),
                'thesis' => "Seeded from {$holding->status} holding ({$holding->sector})",
                'trailing_stop_mode' => 'dma_50',
                'stop_loss_price' => round($holding->avg_price * 0.88, 2),
            ],
        );
    }

    private function importRulesFile(string $rulesPath, bool $copyToPrivate): int
    {
        if ($copyToPrivate && realpath($rulesPath) !== realpath($this->db->privateRulesPath())) {
            File::ensureDirectoryExists($this->db->privateDirectory());
            File::copy($rulesPath, $this->db->privateRulesPath());
        }

        $rules = json_decode((string) File::get($rulesPath), true, 512, JSON_THROW_ON_ERROR);
        $count = 0;

        if (! empty($rules['concentration'])) {
            FamilyRule::query()->updateOrCreate(
                ['scope' => 'global', 'target' => '*', 'rule_type' => 'concentration'],
                ['title' => 'Concentration Guardrails', 'config' => $rules['concentration'], 'is_active' => true],
            );
            $count++;
        }

        if (! empty($rules['technicals'])) {
            FamilyRule::query()->updateOrCreate(
                ['scope' => 'global', 'target' => '*', 'rule_type' => 'technicals'],
                ['title' => 'Technical Alert Thresholds', 'config' => $rules['technicals'], 'is_active' => true],
            );
            $count++;
        }

        if (! empty($rules['alpha_goal'])) {
            FamilyRule::query()->updateOrCreate(
                ['scope' => 'global', 'target' => '*', 'rule_type' => 'alpha_goal'],
                ['title' => '2027 Alpha Lab Goal', 'config' => $rules['alpha_goal'], 'is_active' => true],
            );
            $count++;
        }

        foreach ($rules['probation_triggers'] ?? [] as $trigger) {
            $symbol = strtoupper((string) ($trigger['symbol'] ?? ''));
            if ($symbol === '') {
                continue;
            }
            FamilyRule::query()->updateOrCreate(
                ['scope' => 'symbol', 'target' => $symbol, 'rule_type' => 'probation'],
                [
                    'title' => (string) ($trigger['title'] ?? "{$symbol} Kill-Switch Probation"),
                    'config' => $trigger,
                    'is_active' => true,
                ],
            );
            $count++;
        }

        foreach ($rules['price_triggers'] ?? [] as $idx => $trigger) {
            $symbol = strtoupper((string) ($trigger['symbol'] ?? ''));
            if ($symbol === '') {
                continue;
            }
            FamilyRule::query()->updateOrCreate(
                ['scope' => 'symbol', 'target' => $symbol, 'rule_type' => 'price_trigger', 'title' => (string) ($trigger['action'] ?? "Price trigger #{$idx}")],
                ['config' => $trigger, 'is_active' => true],
            );
            $count++;
        }

        foreach ($rules['tax_locks'] ?? [] as $lock) {
            $memberSlug = (string) ($lock['member_slug'] ?? '');
            if ($memberSlug === '') {
                continue;
            }
            FamilyRule::query()->updateOrCreate(
                ['scope' => 'member', 'target' => $memberSlug, 'rule_type' => 'tax_lock'],
                [
                    'title' => "Tax Lock ({$memberSlug} · ".($lock['financial_year'] ?? 'FY26-27').')',
                    'config' => $lock,
                    'is_active' => true,
                ],
            );
            $count++;
        }

        return $count;
    }

    private function importDefaultThresholdsAndDerivedRules(): int
    {
        $count = 0;

        FamilyRule::query()->firstOrCreate(
            ['scope' => 'global', 'target' => '*', 'rule_type' => 'concentration'],
            [
                'title' => 'Concentration Guardrails',
                'config' => [
                    'single_stock_family_warn_pct' => 12.0,
                    'single_stock_family_critical_pct' => 20.0,
                    'single_stock_member_critical_pct' => 25.0,
                    'sector_family_warn_pct' => 25.0,
                    'group_family_warn_pct' => 20.0,
                    'amc_single_manager_warn_pct' => 40.0,
                ],
                'is_active' => true,
            ],
        );
        $count++;

        FamilyRule::query()->firstOrCreate(
            ['scope' => 'global', 'target' => '*', 'rule_type' => 'technicals'],
            [
                'title' => 'Technical Alert Thresholds',
                'config' => [
                    'rsi_overbought' => 70.0,
                    'rsi_oversold' => 32.0,
                    'dma50_watch_pct' => 2.0,
                    'vol_dryup_max' => 0.72,
                ],
                'is_active' => true,
            ],
        );
        $count++;

        FamilyRule::query()->firstOrCreate(
            ['scope' => 'global', 'target' => '*', 'rule_type' => 'alpha_goal'],
            [
                'title' => '2027 Alpha Lab Goal',
                'config' => [
                    'year' => 2027,
                    'target_min_inr' => 300000,
                    'target_stretch_inr' => 500000,
                    'benchmark_symbol' => '^CRSLDX',
                ],
                'is_active' => true,
            ],
        );
        $count++;

        // Derive probation & freeze rules directly from imported holdings statuses (zero hardcoded personal names in git!)
        $probationHoldings = FamilyHolding::query()
            ->where(function ($q) {
                $q->where('status', 'like', '%probation%')
                    ->orWhere('status', 'like', '%frozen%');
            })
            ->get();

        foreach ($probationHoldings as $holding) {
            $isProbation = str_contains(strtolower($holding->status), 'probation');
            FamilyRule::query()->firstOrCreate(
                [
                    'scope' => 'symbol',
                    'target' => $holding->symbol,
                    'rule_type' => $isProbation ? 'probation' : 'freeze',
                ],
                [
                    'title' => $isProbation
                        ? "{$holding->symbol} Probation Kill-Switch ({$holding->status})"
                        : "{$holding->symbol} Frozen — Zero Averaging Down",
                    'config' => [
                        'symbol' => $holding->symbol,
                        'status' => $holding->status,
                        'zero_averaging_down' => true,
                        'min_opm_pct' => 8.0,
                        'min_cfo_to_ebitda_pct' => 60.0,
                        'qualitative_checks' => [
                            'Verify latest quarterly OPM & PAT margin stability',
                            'Check CFO/EBITDA cash-flow conversion and working capital discipline',
                        ],
                    ],
                    'is_active' => true,
                ],
            );
            $count++;
        }

        return $count;
    }

    private function inferAmc(string $fundName): string
    {
        $lower = strtolower($fundName);

        return match (true) {
            str_contains($lower, 'absl') || str_contains($lower, 'aditya birla') => 'ABSL',
            str_contains($lower, 'motilal') => 'Motilal Oswal',
            str_contains($lower, 'nippon') => 'Nippon India',
            str_contains($lower, 'mirae') => 'Mirae Asset',
            str_contains($lower, 'invesco') => 'Invesco',
            str_contains($lower, 'bandhan') => 'Bandhan',
            str_contains($lower, 'parag parikh') || str_contains($lower, 'ppfas') => 'PPFAS',
            str_contains($lower, 'hdfc') => 'HDFC',
            default => 'Other AMC',
        };
    }

    private function inferFundManager(string $fundName): ?string
    {
        $lower = strtolower($fundName);

        return match (true) {
            str_contains($lower, 'absl') => 'ABSL Equity Desk (Single-Manager Risk)',
            str_contains($lower, 'invesco') => 'Invesco Mid/Small Team',
            str_contains($lower, 'bandhan') => 'Manish Gunwani',
            str_contains($lower, 'parag parikh') => 'Rajeev Thakkar',
            default => null,
        };
    }

    private function inferCategory(string $fundName): string
    {
        $lower = strtolower($fundName);

        return match (true) {
            str_contains($lower, 'small') => 'Small Cap',
            str_contains($lower, 'mid') => 'Mid Cap',
            str_contains($lower, 'flexi') => 'Flexi Cap',
            str_contains($lower, 'large') || str_contains($lower, 'nifty') => 'Large Cap / Index',
            str_contains($lower, 'japan') || str_contains($lower, 'taiwan') => 'International',
            default => 'Diversified Equity',
        };
    }
}
