<?php

namespace Tests\Unit;

use App\Support\StagingBootstrapPlan;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class StagingBootstrapPlanTest extends TestCase
{
    public function test_reviewed_manifest_contains_the_current_migrations_in_order(): void
    {
        $manifest = StagingBootstrapPlan::migrationManifest(dirname(__DIR__, 2).'/database/migrations');

        $this->assertCount(52, $manifest['ordered']);
        $this->assertSame('2026_12_18_000000_add_website_lead_workflow', $manifest['ordered'][51]);
        $this->assertSame('2026_12_15_000000_create_website_leads', $manifest['ordered'][50]);
        $this->assertSame('2026_12_04_010000_add_ai_wallet_transactions', $manifest['ordered'][49]);
        $this->assertSame('2026_12_04_000000_create_ai_cost_alerts', $manifest['ordered'][48]);
        $this->assertSame('2026_11_25_010000_create_report_holidays_tables', $manifest['ordered'][47]);
        $this->assertSame('2026_11_21_000000_create_daily_report_amendments', $manifest['ordered'][46]);
        $this->assertSame('2026_11_19_010000_create_facebook_post_tracking', $manifest['ordered'][45]);
        $this->assertSame('2026_11_18_000000_create_spa_bookings', $manifest['ordered'][43]);
        $this->assertSame('2026_11_19_000000_create_internal_crm', $manifest['ordered'][44]);
        $this->assertSame('2026_11_14_000000_create_spa_catalog_items', $manifest['ordered'][42]);
        $this->assertSame('2026_11_12_010000_add_daily_task_progress', $manifest['ordered'][38]);
        $this->assertSame('2026_11_12_000000_create_personal_report_mail_tables', $manifest['ordered'][37]);
        $this->assertSame('2026_11_10_020000_create_report_automation_tables', $manifest['ordered'][36]);
        $this->assertSame('2026_11_10_000000_create_facebook_review_plans', $manifest['ordered'][34]);
        $this->assertSame('2026_11_10_010000_create_facebook_monthly_reports', $manifest['ordered'][35]);
        $this->assertSame('2026_11_09_010000_create_facebook_age_milestones', $manifest['ordered'][33]);
        $this->assertSame('2026_11_09_000000_add_facebook_sampling_schedule', $manifest['ordered'][32]);
        $this->assertSame('2026_11_07_000000_create_facebook_analytics_tables', $manifest['ordered'][31]);
        $this->assertSame('2026_11_06_010000_create_mail_foundation_tables', $manifest['ordered'][30]);
        $this->assertSame('2026_11_06_000000_add_facebook_selections_to_report_items', $manifest['ordered'][29]);
        $this->assertSame('2026_11_05_000000_create_integration_entries_table', $manifest['ordered'][27]);
        $this->assertSame(StagingBootstrapPlan::EXPECTED_MIGRATIONS, $manifest['ordered']);
        $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $manifest['fingerprint']);
    }

    public function test_database_accounts_use_the_confirmed_starter_prefix(): void
    {
        $this->assertSame([
            'migration_operator' => 'StagePrefix123.kps_migrator',
            'runtime' => 'StagePrefix123.kps_runtime',
        ], StagingBootstrapPlan::databaseAccounts('StagePrefix123'));
    }

    public function test_plan_fingerprint_is_deterministic_and_binds_stable_inputs(): void
    {
        $arguments = [
            str_repeat('a', 64),
            'StagePrefix123',
            str_repeat('b', 64),
        ];

        $first = StagingBootstrapPlan::planFingerprint(...$arguments);
        $second = StagingBootstrapPlan::planFingerprint(...$arguments);

        $this->assertSame($first, $second);
        $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $first);
        $this->assertNotSame(
            $first,
            StagingBootstrapPlan::planFingerprint(
                $arguments[0],
                $arguments[1],
                str_repeat('c', 64),
            ),
        );
    }

    public function test_invalid_prefix_cannot_form_bootstrap_accounts(): void
    {
        $this->expectException(RuntimeException::class);

        StagingBootstrapPlan::databaseAccounts('invalid.prefix');
    }

    public function test_fixture_accounts_use_only_reserved_test_addresses(): void
    {
        foreach (StagingBootstrapPlan::TEST_ACCOUNTS as $account) {
            $this->assertStringEndsWith('.example.test', $account['email']);
            $this->assertStringContainsString('(Fake)', $account['name']);
        }
    }
}
