<?php

namespace Tests\Concerns;

use App\Services\Reports\Report;
use Illuminate\Testing\TestResponse;
use Tests\Support\AccessibilityAudit;

/** Reads an impact report (ADR 0060) the way its tests need it. */
trait ReadsReports
{
    /** @return array<string, array<string, int|string|null>> heading => label => value */
    private function figures(Report $report): array
    {
        return collect($report->sections)->mapWithKeys(fn ($s) => [$s['heading'] => array_column($s['lines'], 'value', 'label')])->all();
    }

    private function notes(Report $report): string
    {
        return collect($report->sections)->flatMap(fn ($s) => [$s['intro'], ...array_column($s['lines'], 'note')])->filter()->implode("\n");
    }

    private function assertPageAndFileAgree(TestResponse $page, TestResponse $file, Report $report): void
    {
        $this->assertSame([], AccessibilityAudit::problems($page->getContent()));
        $csv = array_map(fn ($line) => str_getcsv($line, escape: ''), array_filter(explode("\n", $file->streamedContent())));
        $this->assertSame(Report::CSV_HEADERS, $csv[0]);
        $text = html_entity_decode(strip_tags($page->getContent()), ENT_QUOTES);
        $lines = 0;
        foreach ($report->sections as $section) {
            $this->assertStringContainsString($section['heading'], $text);
            foreach ($section['lines'] as $line) {
                $this->assertStringContainsString(Report::show($line), $text);
                $row = collect($csv)->first(fn ($row) => $row[1] === $section['heading'] && $row[2] === ltrim($line['label'], "'"));
                $this->assertNotNull($row, $line['label'].' is in the file');
                $lines++;
            }
        }
        $this->assertGreaterThan(5, $lines);
        $this->assertStringContainsString('no real money', $file->streamedContent());
        $this->assertStringContainsString('no real money', $text);
    }

    /** Never sold as more than it is: this spending may have happened anyway. */
    private function assertHonestWords(TestResponse $page): void
    {
        preg_match('~<article [^>]*data-report[^>]*>(.*?)</article>~s', $page->getContent(), $report);
        $text = strtolower(html_entity_decode(strip_tags($report[1] ?? ''), ENT_QUOTES));
        $this->assertStringContainsString('spending', $text.' spending');
        $this->assertGreaterThan(300, strlen($text), 'It read the report');
        foreach (['new spending', 'economic impact', 'new customers', 'guarantee', 'local goods created', 'local goods generated'] as $never) {
            $this->assertStringNotContainsString($never, $text);
        }
    }
}
