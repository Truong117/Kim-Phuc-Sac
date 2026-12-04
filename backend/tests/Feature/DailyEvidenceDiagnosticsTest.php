<?php

namespace Tests\Feature;

use App\Services\AI\Daily\DailyEvidence;
use App\Services\AI\WorkReportEvidenceException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class DailyEvidenceDiagnosticsTest extends TestCase
{
    public static function invalidReferences(): array
    {
        return [
            [['report_id' => 10, 'item_id' => 20, 'field' => 'content', 'quote' => 'private'], 'daily_reference_shape', 'work_groups.0.evidence.0'],
            [['report_id' => 10, 'item_id' => 21, 'field' => 'content'], 'daily_item_reference', 'work_groups.0.evidence.0.item_id'],
            [['report_id' => 11, 'item_id' => 20, 'field' => 'content'], 'daily_report_reference', 'work_groups.0.evidence.0.report_id'],
            [['report_id' => 10, 'item_id' => 20, 'field' => 'unknown'], 'daily_source_field', 'work_groups.0.evidence.0.field'],
            [['report_id' => 10, 'item_id' => 20, 'field' => 'result'], 'daily_source_field_empty', 'work_groups.0.evidence.0.field'],
        ];
    }

    #[DataProvider('invalidReferences')]
    public function test_invalid_evidence_stays_rejected_with_fixed_private_diagnostics(array $ref, string $reason, string $location): void
    {
        $source = ['report_id' => 10, 'items' => [['item_id' => 20, 'content' => 'Private source content', 'result' => '']]];
        $output = ['work_groups' => [['title' => 'Work', 'text' => 'Detail', 'evidence' => [$ref]]], 'observations' => [], 'comments' => [], 'recommendations' => []];
        try {
            DailyEvidence::bind($output, $source);
            $this->fail('Expected evidence rejection');
        } catch (WorkReportEvidenceException $e) {
            $this->assertSame('AI_INVALID_EVIDENCE', $e->getMessage());
            $this->assertSame($reason, $e->reason);
            $this->assertSame($location, $e->location);
            $this->assertStringNotContainsString('Private', $e->getMessage().$e->reason.$e->location);
        }
    }

    public function test_valid_reference_still_binds_the_exact_source_without_model_quotes(): void
    {
        $source = ['report_id' => 10, 'items' => [['item_id' => 20, 'content' => 'Exact source content', 'result' => '']]];
        $output = ['work_groups' => [['title' => 'Work', 'text' => 'Detail', 'evidence' => [['report_id' => 10, 'item_id' => 20, 'field' => 'content']]]], 'observations' => [], 'comments' => [], 'recommendations' => []];
        $bound = DailyEvidence::bind($output, $source);
        $this->assertSame('Exact source content', $bound['work_groups'][0]['evidence'][0]['quote']);
    }
}
