<?php
declare(strict_types=1);

namespace App;

use PDO;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/** Ticket report: numbers come from SQL, then are rendered as JSON, HTML or an Excel file. */
final class Reports
{
    public function __construct(private PDO $db)
    {
    }

    /** @return array<string,mixed> */
    public function build(?string $from, ?string $to): array
    {
        $where = ' WHERE 1 = 1';
        $params = [];
        if ($from !== null) {
            $where .= ' AND t.created_at >= CAST(? AS DATETIME2)';
            $params[] = $from;
        }
        if ($to !== null) {
            $where .= ' AND t.created_at < DATEADD(DAY, 1, CAST(? AS DATETIME2))';
            $params[] = $to;
        }

        $st = $this->db->prepare(
            "SELECT t.category,
                    COUNT(*) AS total,
                    SUM(CASE WHEN t.status = 'open' THEN 1 ELSE 0 END) AS open_count,
                    SUM(CASE WHEN t.status = 'in_progress' THEN 1 ELSE 0 END) AS in_progress_count,
                    SUM(CASE WHEN t.status = 'resolved' THEN 1 ELSE 0 END) AS resolved_count,
                    AVG(CASE WHEN t.resolved_at IS NOT NULL THEN DATEDIFF(MINUTE, t.created_at, t.resolved_at) / 60.0 END) AS avg_resolution_hours
             FROM tickets t $where GROUP BY t.category ORDER BY t.category"
        );
        $st->execute($params);
        $byCategory = array_map(fn ($r) => [
            'category' => $r['category'],
            'total' => (int) $r['total'],
            'open' => (int) $r['open_count'],
            'in_progress' => (int) $r['in_progress_count'],
            'resolved' => (int) $r['resolved_count'],
            'avg_resolution_hours' => $r['avg_resolution_hours'] === null ? null : round((float) $r['avg_resolution_hours'], 2),
        ], $st->fetchAll());

        $list = $this->db->prepare(
            "SELECT t.id, s.registration, s.name AS student, t.category, t.priority, t.status, t.subject,
                    CONVERT(varchar(19), t.created_at, 126) AS created_at
             FROM tickets t JOIN students s ON s.id = t.student_id $where ORDER BY t.id"
        );
        $list->execute($params);
        $tickets = array_map(fn ($r) => ['id' => (int) $r['id']] + $r, $list->fetchAll());

        $totals = ['total' => 0, 'open' => 0, 'in_progress' => 0, 'resolved' => 0];
        foreach ($byCategory as $c) {
            foreach ($totals as $k => $_) {
                $totals[$k] += $c[$k];
            }
        }
        return ['from' => $from, 'to' => $to, 'totals' => $totals, 'by_category' => $byCategory, 'tickets' => $tickets];
    }

    /** @param array<string,mixed> $d */
    public function html(array $d): string
    {
        $e = fn ($v) => htmlspecialchars((string) ($v ?? '-'), ENT_QUOTES, 'UTF-8');
        $rows = '';
        foreach ($d['by_category'] as $c) {
            $rows .= '<tr><td>' . $e($c['category']) . '</td><td>' . $c['total'] . '</td><td>' . $c['open'] . '</td><td>'
                . $c['in_progress'] . '</td><td>' . $c['resolved'] . '</td><td>' . $e($c['avg_resolution_hours']) . '</td></tr>';
        }
        $t = $d['totals'];
        $period = ($d['from'] ?? 'start') . ' to ' . ($d['to'] ?? 'today');
        return '<!doctype html><html lang="en"><head><meta charset="utf-8"><title>Tickets report</title>'
            . '<style>body{font-family:sans-serif;margin:2rem}table{border-collapse:collapse}td,th{border:1px solid #ccc;padding:.4rem .8rem;text-align:left}tfoot td{font-weight:bold}</style></head><body>'
            . '<h1>Tickets report</h1><p>Period: ' . $e($period) . '</p>'
            . '<table><thead><tr><th>Category</th><th>Total</th><th>Open</th><th>In progress</th><th>Resolved</th><th>Avg. resolution (h)</th></tr></thead><tbody>'
            . $rows . '</tbody><tfoot><tr><td>Total</td><td>' . $t['total'] . '</td><td>' . $t['open'] . '</td><td>' . $t['in_progress']
            . '</td><td>' . $t['resolved'] . '</td><td></td></tr></tfoot></table></body></html>';
    }

    /** @param array<string,mixed> $d */
    public function xlsx(array $d): string
    {
        $book = new Spreadsheet();
        $sheet = $book->getActiveSheet()->setTitle('By category');
        $sheet->fromArray(['Category', 'Total', 'Open', 'In progress', 'Resolved', 'Avg. resolution (h)'], null, 'A1');
        $row = 2;
        foreach ($d['by_category'] as $c) {
            $sheet->fromArray([$c['category'], $c['total'], $c['open'], $c['in_progress'], $c['resolved'], $c['avg_resolution_hours']], null, "A$row");
            $row++;
        }
        $last = max($row - 1, 2);
        $sheet->setCellValue("A$row", 'Total');
        foreach (['B', 'C', 'D', 'E'] as $col) {
            $sheet->setCellValue("$col$row", "=SUM({$col}2:{$col}$last)"); // formula, not a typed number
        }
        $sheet->getStyle('A1:F1')->getFont()->setBold(true);
        $sheet->getStyle("A$row:F$row")->getFont()->setBold(true);
        foreach (range('A', 'F') as $col) {
            $sheet->getColumnDimension($col)->setAutoSize(true);
        }

        $list = $book->createSheet()->setTitle('Tickets');
        $list->fromArray(['ID', 'Registration', 'Student', 'Category', 'Priority', 'Status', 'Subject', 'Created (UTC)'], null, 'A1');
        $r = 2;
        foreach ($d['tickets'] as $t) {
            $list->fromArray([$t['id'], null, $t['student'], $t['category'], $t['priority'], $t['status'], $t['subject'], $t['created_at']], null, "A$r");
            // Registration numbers are text: keep leading zeros instead of letting Excel turn them into numbers.
            $list->setCellValueExplicit("B$r", $t['registration'], \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
            $r++;
        }
        $list->getStyle('A1:H1')->getFont()->setBold(true);

        $stream = fopen('php://memory', 'w+');
        (new Xlsx($book))->save($stream);
        rewind($stream);
        return (string) stream_get_contents($stream);
    }
}
