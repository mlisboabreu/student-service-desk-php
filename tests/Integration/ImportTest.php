<?php
declare(strict_types=1);

namespace Tests\Integration;

final class ImportTest extends ApiTestCase
{
    private function student(string $reg, string $name = 'Student', string $course = 'Law'): array
    {
        return ['registration' => $reg, 'name' => $name, 'email' => "$reg@example.com", 'course' => $course];
    }

    public function testImportCreatesAndThenUpdatesByRegistration(): void
    {
        $first = $this->call('POST', '/api/integrations/students/import', ['students' => [$this->student('100001', 'Ana'), $this->student('100002', 'Bia')]]);
        $this->assertSame(['created' => 2, 'updated' => 0, 'rejected' => []], $first->decoded());

        $second = $this->call('POST', '/api/integrations/students/import', ['students' => [$this->student('100001', 'Ana Maria', 'Medicine'), $this->student('100003', 'Caio')]]);
        $this->assertSame(1, $second->decoded()['created']);
        $this->assertSame(1, $second->decoded()['updated']);
        $this->assertSame('Ana Maria', $this->call('GET', '/api/students/100001')->decoded()['name']);
        $this->assertSame(3, (int) $this->db->query('SELECT COUNT(*) FROM students')->fetchColumn());
    }

    public function testImportingTheSameFileTwiceChangesNothing(): void
    {
        $body = ['students' => [$this->student('100001'), $this->student('100002')]];
        $this->call('POST', '/api/integrations/students/import', $body);
        $again = $this->call('POST', '/api/integrations/students/import', $body)->decoded();
        $this->assertSame(0, $again['created']);
        $this->assertSame(2, $again['updated']);
        $this->assertSame(2, (int) $this->db->query('SELECT COUNT(*) FROM students')->fetchColumn());
    }

    public function testInvalidRowsAreReportedWithTheirPositionAndDoNotBlockValidRows(): void
    {
        $res = $this->call('POST', '/api/integrations/students/import', ['students' => [
            $this->student('100001'),
            ['registration' => '12', 'name' => 'X', 'email' => 'bad', 'course' => ''],
            $this->student('100002'),
            'not an object',
        ]])->decoded();
        $this->assertSame(2, $res['created']);
        $this->assertSame([1, 3], array_column($res['rejected'], 'index'));
        $fields = array_column($res['rejected'][0]['errors'], 'field');
        sort($fields);
        $this->assertSame(['course', 'email', 'name', 'registration'], $fields);
        $this->assertSame(2, (int) $this->db->query('SELECT COUNT(*) FROM students')->fetchColumn());
    }

    public function testRegistrationRepeatedInTheSameFileIsRejected(): void
    {
        $res = $this->call('POST', '/api/integrations/students/import', ['students' => [$this->student('100001', 'First'), $this->student('100001', 'Second')]])->decoded();
        $this->assertSame(1, $res['created']);
        $this->assertSame('repeated in this file', $res['rejected'][0]['errors'][0]['message']);
        $this->assertSame('First', $this->call('GET', '/api/students/100001')->decoded()['name']);
    }

    public function testBatchSizeLimits(): void
    {
        $this->assertSame(422, $this->call('POST', '/api/integrations/students/import', ['students' => []])->status);
        $this->assertSame(422, $this->call('POST', '/api/integrations/students/import', ['rows' => []])->status);
        $this->assertSame(422, $this->call('POST', '/api/integrations/students/import', '{bad')->status);
        $many = array_map(fn ($i) => $this->student(sprintf('%06d', 100000 + $i)), range(1, 501));
        $this->assertSame(422, $this->call('POST', '/api/integrations/students/import', ['students' => $many])->status);
        $ok = array_slice($many, 0, 500);
        $this->assertSame(500, $this->call('POST', '/api/integrations/students/import', ['students' => $ok])->decoded()['created']);
    }

    public function testGetStudent(): void
    {
        $this->assertSame(404, $this->call('GET', '/api/students/100001')->status);
        $this->addStudent('100001');
        $this->assertSame('Ana Souza', $this->call('GET', '/api/students/100001')->decoded()['name']);
    }
}
