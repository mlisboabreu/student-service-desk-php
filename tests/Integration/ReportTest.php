<?php
declare(strict_types=1);

namespace Tests\Integration;

use PhpOffice\PhpSpreadsheet\IOFactory;

final class ReportTest extends ApiTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->addStudent();
        // Known data. Hours to resolve: grades 2.0 and 4.5 (average 3.25), financial open, access in progress.
        $this->insert('grades', 'resolved', '2026-01-10 08:00:00', '2026-01-10 10:00:00');
        $this->insert('grades', 'resolved', '2026-01-10 08:00:00', '2026-01-10 12:30:00');
        $this->insert('financial', 'open', '2026-01-15 09:00:00', null);
        $this->insert('access', 'in_progress', '2026-02-20 09:00:00', null);
    }

    private function insert(string $category, string $status, string $created, ?string $resolved): void
    {
        $this->db->prepare(
            "INSERT INTO tickets (student_id, category, subject, description, priority, status, created_at, resolved_at)
             VALUES ((SELECT id FROM students WHERE registration = '202300001'), ?, 'Subject', 'Description', 'medium', ?, ?, ?)"
        )->execute([$category, $status, $created, $resolved]);
    }

    public function testSummaryNumbersMatchTheKnownData(): void
    {
        $d = $this->call('GET', '/api/reports/tickets/summary')->decoded();
        $this->assertSame(['total' => 4, 'open' => 1, 'in_progress' => 1, 'resolved' => 2], $d['totals']);
        $byCat = array_column($d['by_category'], null, 'category');
        $this->assertSame(2, $byCat['grades']['total']);
        $this->assertSame(3.25, $byCat['grades']['avg_resolution_hours']);
        $this->assertNull($byCat['financial']['avg_resolution_hours']);
        $this->assertCount(4, $d['tickets']);
    }

    public function testDateRangeIsInclusiveOfTheLastDay(): void
    {
        $january = $this->call('GET', '/api/reports/tickets/summary', null, '', ['from' => '2026-01-01', 'to' => '2026-01-31'])->decoded();
        $this->assertSame(3, $january['totals']['total']);
        $oneDay = $this->call('GET', '/api/reports/tickets/summary', null, '', ['from' => '2026-01-10', 'to' => '2026-01-10'])->decoded();
        $this->assertSame(2, $oneDay['totals']['total']);
        $none = $this->call('GET', '/api/reports/tickets/summary', null, '', ['from' => '2027-01-01'])->decoded();
        $this->assertSame(0, $none['totals']['total']);
        $this->assertSame([], $none['by_category']);
    }

    public function testInvalidDatesAre422(): void
    {
        foreach ([['from' => '2026-02-30'], ['to' => 'yesterday'], ['from' => '2026-03-01', 'to' => '2026-02-01']] as $q) {
            $this->assertSame(422, $this->call('GET', '/api/reports/tickets/summary', null, '', $q)->status, json_encode($q));
        }
    }

    public function testHtmlReport(): void
    {
        $res = $this->call('GET', '/api/reports/tickets.html');
        $this->assertSame(200, $res->status);
        $this->assertStringContainsString('text/html', $res->headers['Content-Type']);
        $this->assertStringContainsString('<td>grades</td><td>2</td>', $res->body);
        $this->assertStringContainsString('3.25', $res->body);
    }

    public function testXlsxReportHasFormulasAndKeepsRegistrationAsText(): void
    {
        $res = $this->call('GET', '/api/reports/tickets.xlsx');
        $this->assertSame(200, $res->status);
        $this->assertStringContainsString('spreadsheetml', $res->headers['Content-Type']);
        $file = tempnam(sys_get_temp_dir(), 'rep') . '.xlsx';
        file_put_contents($file, $res->body);
        try {
            $book = IOFactory::load($file);
            $cat = $book->getSheetByName('By category');
            $this->assertSame('Category', $cat->getCell('A1')->getValue());
            $this->assertSame('Total', $cat->getCell('A5')->getValue()); // 3 categories in rows 2 to 4
            $this->assertSame('=SUM(B2:B4)', $cat->getCell('B5')->getValue());
            $this->assertSame(4, (int) $cat->getCell('B5')->getCalculatedValue());
            $list = $book->getSheetByName('Tickets');
            $this->assertSame('202300001', $list->getCell('B2')->getValue());
            $this->assertSame(5, $list->getHighestRow()); // header + 4 tickets
        } finally {
            unlink($file);
        }
    }

    public function testReportsNeedAToken(): void
    {
        foreach (['/api/reports/tickets/summary', '/api/reports/tickets.html', '/api/reports/tickets.xlsx'] as $p) {
            $this->assertSame(401, $this->call('GET', $p, null, null)->status, $p);
        }
    }
}
