<?php

namespace App\Services\AI\Daily;

use App\Services\AI\WorkReportEvidenceException;
use App\Services\AI\WorkReportWorkTotals;
use RuntimeException;

/** Resolve typed references locally; the model never writes the authoritative quote. */
final class DailyEvidence
{
    public static function bind(array $output, array $source): array
    {
        $keys = ['work_groups', 'observations', 'comments', 'recommendations'];
        if (array_diff(array_keys($output), $keys) || array_diff($keys, array_keys($output))) {
            throw new RuntimeException('AI_INVALID_SCHEMA');
        }
        foreach ($keys as $key) {
            if (! is_array($output[$key]) || ! array_is_list($output[$key])) {
                throw new RuntimeException('AI_INVALID_SCHEMA');
            }
        }
        $items = array_column($source['items'], null, 'item_id');
        $resolve = static function (mixed $ref, array $expected, string $location, bool $metric = false) use ($source, $items): array {
            if (! is_array($ref) || count($ref) !== count($expected) || array_diff(array_keys($ref), $expected)) {
                throw new WorkReportEvidenceException('daily_reference_shape', $location);
            }
            if (! is_int($ref['item_id'] ?? null) || ! isset($items[$ref['item_id']])) {
                throw new WorkReportEvidenceException('daily_item_reference', $location.'.item_id');
            }
            if (in_array('report_id', $expected, true) && ($ref['report_id'] ?? null) !== $source['report_id']) {
                throw new WorkReportEvidenceException('daily_report_reference', $location.'.report_id');
            }
            if (! in_array($ref['field'] ?? null, $metric ? ['content', 'result'] : ['content', 'result', 'note', 'issue'], true)) {
                throw new WorkReportEvidenceException('daily_source_field', $location.'.field');
            }
            $text = $items[$ref['item_id']][$ref['field']] ?? null;
            if (! is_string($text) || trim($text) === '') {
                throw new WorkReportEvidenceException('daily_source_field_empty', $location.'.field');
            }
            unset($ref['field']);
            $ref['quote'] = $metric ? self::metricQuote($text, $ref, $source, $location) : mb_strcut(trim($text), 0, 1200, 'UTF-8');

            return $ref;
        };
        foreach ($output['work_groups'] as $groupIndex => &$group) {
            if (! is_array($group) || count($group) !== 3 || ! is_string($group['title'] ?? null) || trim($group['title']) === ''
                || ! is_string($group['text'] ?? null) || trim($group['text']) === ''
                || ! is_array($group['evidence'] ?? null) || ! array_is_list($group['evidence']) || $group['evidence'] === []) {
                throw new RuntimeException('AI_INVALID_SCHEMA');
            }
            $group['evidence'] = array_map(fn ($ref, $index) => $resolve($ref, ['report_id', 'item_id', 'field'], 'work_groups.'.$groupIndex.'.evidence.'.$index), $group['evidence'], array_keys($group['evidence']));
        }
        unset($group);
        $output['work_groups'] = self::mergeOverlappingGroups($output['work_groups']);
        foreach (['comments', 'recommendations'] as $key) {
            $output[$key] = array_map(fn ($ref, $index) => $resolve($ref, ['text', 'item_id', 'field'], $key.'.'.$index), $output[$key], array_keys($output[$key]));
        }
        $output['observations'] = array_map(fn ($ref, $index) => $resolve($ref,
            ['metric', 'unit', 'quantity', 'basis', 'report_id', 'item_id', 'field'], 'observations.'.$index, true), $output['observations'], array_keys($output['observations']));

        return $output;
    }

    private static function mergeOverlappingGroups(array $groups): array
    {
        $merged = [];
        foreach ($groups as $group) {
            $refs = [];
            foreach ($group['evidence'] as $ref) {
                // Each ref has already been bound to a real, nonempty source field.
                $refs[$ref['report_id'].':'.$ref['item_id']] ??= $ref;
            }
            $titles = [$group['title']];
            $texts = [$group['text']];
            // Existing groups are disjoint. A new group may bridge several of them.
            foreach ($merged as $index => $previous) {
                if (array_intersect_key($refs, $previous['refs']) === []) {
                    continue;
                }
                $refs = $previous['refs'] + $refs;
                $titles = [...$previous['titles'], ...$titles];
                $texts = [...$previous['texts'], ...$texts];
                unset($merged[$index]);
            }
            $merged[] = ['refs' => $refs, 'titles' => $titles, 'texts' => $texts];
        }

        return array_values(array_map(fn ($group) => [
            'title' => implode(' / ', array_unique($group['titles'])),
            'text' => implode("\n\n", array_unique($group['texts'])),
            'evidence' => array_values($group['refs']),
        ], $merged));
    }

    private static function metricQuote(string $text, array $entry, array $source, string $location): string
    {
        // Retain the existing quote-size ceiling. Overlap and whole-word edges prevent
        // a long field or a number at a window boundary from changing the quantity.
        $candidates = strlen($text) <= 1500 ? [$text] : [];
        if ($candidates === []) {
            for ($offset = 0; $offset < strlen($text); $offset += 600) {
                $quote = mb_strcut($text, $offset, 1200, 'UTF-8');
                if ($offset > 0) {
                    $quote = preg_replace('/^\S*\s/u', '', $quote) ?? '';
                }
                if ($offset + 1200 < strlen($text)) {
                    $quote = preg_replace('/\s+\S*$/u', '', $quote) ?? '';
                }
                $candidates[] = $quote;
            }
        }
        foreach ($candidates as $quote) {
            try {
                WorkReportWorkTotals::normalize([[...$entry, 'quote' => $quote]], [$source]);

                return $quote;
            } catch (RuntimeException) {
                // Try another exact source window, never rewrite or infer a number.
            }
        }
        throw new WorkReportEvidenceException('daily_metric_source_mismatch', $location.'.quantity');
    }
}
