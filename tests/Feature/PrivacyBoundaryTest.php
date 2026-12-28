<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\CompanyMetric;
use App\Models\ScreenerPreset;
use App\Services\Family\FamilyDatabaseManager;
use App\Services\Family\FamilyImportService;
use App\Services\ScreenerEngine;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Process;
use Tests\TestCase;

class PrivacyBoundaryTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        app(FamilyDatabaseManager::class)->migrate();
    }

    public function test_tracked_git_files_contain_no_private_family_vault_or_personal_paths(): void
    {
        $result = Process::path(base_path())->run(['git', 'ls-files']);
        $this->assertTrue($result->successful(), 'git ls-files failed');

        $files = array_filter(explode("\n", trim($result->output())));
        $this->assertNotEmpty($files);

        foreach ($files as $relative) {
            $this->assertFalse(
                str_starts_with($relative, 'storage/app/private/family/'),
                "Private family vault file must never be tracked in git: {$relative}",
            );
            $this->assertFalse(
                str_ends_with($relative, '.private.json'),
                "Private JSON file must never be tracked in git: {$relative}",
            );

            // Skip self-check on this test file
            if ($relative === 'tests/Feature/PrivacyBoundaryTest.php') {
                continue;
            }

            $fullPath = base_path($relative);
            if (! is_file($fullPath) || filesize($fullPath) > 512_000) {
                continue;
            }

            $content = (string) file_get_contents($fullPath);
            $this->assertStringNotContainsString('/.t3/scratch/', $content, "Tracked file references private scratch path: {$relative}");
            $this->assertStringNotContainsString('FAMILY_WEALTH_MASTER_CONTEXT', $content, "Tracked file references private master context: {$relative}");
        }
    }

    public function test_family_routes_return_404_when_disabled(): void
    {
        config()->set('market_screenr.family.enabled', false);

        $this->get('/family')->assertNotFound();
        $this->get('/family/tax-planner')->assertNotFound();
        $this->get('/family/alpha-lab')->assertNotFound();
    }

    public function test_family_routes_enforce_basic_auth_when_configured(): void
    {
        config()->set('market_screenr.family.enabled', true);
        config()->set('market_screenr.family.auth_user', 'office');
        config()->set('market_screenr.family.auth_pass', 'secret-pass');

        $this->get('/family')->assertUnauthorized();

        $this->withHeaders([
            'Authorization' => 'Basic '.base64_encode('office:wrong-pass'),
        ])->get('/family')->assertUnauthorized();

        $this->withHeaders([
            'Authorization' => 'Basic '.base64_encode('office:secret-pass'),
        ])->get('/family')->assertOk();
    }

    public function test_all_core_and_family_pages_render_cleanly_in_demo_mode(): void
    {
        config()->set('market_screenr.family.enabled', true);
        config()->set('market_screenr.family.demo_mode', true);
        config()->set('market_screenr.family.auth_user', null);
        config()->set('market_screenr.family.auth_pass', null);

        app(FamilyImportService::class)->ensureDemoSeededIfEmpty();
        ScreenerPreset::defaultPreset();

        $company = Company::query()->where('symbol', 'HDFCBANK')->firstOrFail();
        CompanyMetric::query()->create([
            'company_id' => $company->id,
            'as_of_date' => today(),
            'current_price' => 1680,
            'current_pe' => 18.2,
            'current_pb' => 2.4,
            'roe' => 16.5,
            'roce' => 7.5,
            'market_cap' => 1250000,
            'rs_composite_score' => 12.4,
            'setup_stage' => 'stage2_uptrend',
        ]);
        app(ScreenerEngine::class)->computeRanksAndScores();

        $this->get('/')->assertOk()->assertSee('RS vs N500');
        $this->get('/momentum')->assertOk()->assertSee('2027 Momentum');
        $this->get('/preset')->assertOk();
        $this->get(route('company', $company))->assertOk()->assertSee('Reverse-DCF Reality Check');
        $this->get('/family')->assertOk()->assertSee('DEMO FIXTURE')->assertSee('Risk Radar');
        $this->get('/family/tax-planner')->assertOk()->assertSee('3-PAN Tax');
        $this->get('/family/alpha-lab')->assertOk()->assertSee('2027 Alpha Lab');
    }
}
