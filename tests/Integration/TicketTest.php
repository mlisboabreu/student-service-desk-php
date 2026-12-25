<?php
declare(strict_types=1);

namespace Tests\Integration;

final class TicketTest extends ApiTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->addStudent();
    }

    public function testCreateTicketReturns201WithOpenStatus(): void
    {
        $t = $this->createTicket();
        $this->assertSame('open', $t['status']);
        $this->assertSame('medium', $t['priority']);
        $this->assertSame('Ana Souza', $t['student_name']);
        $this->assertNull($t['resolved_at']);
        $this->assertIsInt($t['id']);
    }

    public function testValidationErrorsAreReportedTogether(): void
    {
        $res = $this->call('POST', '/api/tickets', ['student_registration' => 'abc', 'category' => 'cafeteria', 'subject' => 'ab', 'description' => '']);
        $this->assertSame(422, $res->status);
        $fields = array_column($res->decoded()['errors'], 'field');
        sort($fields);
        $this->assertSame(['category', 'description', 'student_registration', 'subject'], $fields);
    }

    public function testSubjectLengthBoundaries(): void
    {
        foreach ([[2, 422], [3, 201], [120, 201], [121, 422]] as [$len, $status]) {
            $res = $this->call('POST', '/api/tickets', [
                'student_registration' => '202300001', 'category' => 'grades', 'subject' => str_repeat('s', $len), 'description' => 'd',
            ]);
            $this->assertSame($status, $res->status, "subject length $len");
        }
    }

    public function testUnknownStudentIs404(): void
    {
        $res = $this->call('POST', '/api/tickets', ['student_registration' => '999999', 'category' => 'grades', 'subject' => 'Hello', 'description' => 'd']);
        $this->assertSame(404, $res->status);
    }

    public function testNonObjectBodyIs422(): void
    {
        $this->assertSame(422, $this->call('POST', '/api/tickets', '[1,2]')->status);
        $this->assertSame(422, $this->call('POST', '/api/tickets', '{oops')->status);
    }

    public function testAccentsSurviveTheRoundTrip(): void
    {
        $t = $this->createTicket('202300001', ['subject' => 'Matrícula não encontrada', 'description' => 'Preciso de ajuda com a inscrição.']);
        $this->assertSame('Matrícula não encontrada', $t['subject']);
        $this->assertSame('Preciso de ajuda com a inscrição.', $this->call('GET', '/api/tickets/' . $t['id'])->decoded()['description']);
    }

    public function testSqlInjectionTextIsStoredAsPlainText(): void
    {
        $evil = "x'); DROP TABLE tickets; --";
        $t = $this->createTicket('202300001', ['subject' => $evil]);
        $this->assertSame($evil, $t['subject']);
        $this->assertSame(1, (int) $this->db->query('SELECT COUNT(*) FROM tickets')->fetchColumn());
        // An injection attempt in a filter is rejected by validation, never executed.
        $this->assertSame(422, $this->call('GET', '/api/tickets', null, '', ['status' => "open' OR '1'='1"])->status);
        // A free-text filter goes through a bound parameter and matches nothing.
        $this->assertSame(0, $this->call('GET', '/api/tickets', null, '', ['student_registration' => "1' OR '1'='1"])->decoded()['total']);
    }

    public function testListIsPaginatedNewestFirst(): void
    {
        for ($i = 1; $i <= 5; $i++) {
            $this->createTicket('202300001', ['subject' => "Ticket $i"]);
        }
        $res = $this->call('GET', '/api/tickets', null, '', ['per_page' => '2', 'page' => '2'])->decoded();
        $this->assertSame(5, $res['total']);
        $this->assertSame(2, $res['page']);
        $this->assertSame(['Ticket 3', 'Ticket 2'], array_column($res['data'], 'subject'));
        $last = $this->call('GET', '/api/tickets', null, '', ['per_page' => '2', 'page' => '3'])->decoded();
        $this->assertCount(1, $last['data']);
    }

    public function testListFilters(): void
    {
        $this->createTicket('202300001', ['category' => 'grades']);
        $this->createTicket('202300001', ['category' => 'financial', 'priority' => 'high']);
        $this->assertSame(1, $this->call('GET', '/api/tickets', null, '', ['category' => 'financial'])->decoded()['total']);
        $this->assertSame(1, $this->call('GET', '/api/tickets', null, '', ['priority' => 'high'])->decoded()['total']);
        $this->assertSame(2, $this->call('GET', '/api/tickets', null, '', ['student_registration' => '202300001'])->decoded()['total']);
        $this->assertSame(0, $this->call('GET', '/api/tickets', null, '', ['student_registration' => '111111'])->decoded()['total']);
    }

    public function testInvalidListParametersAre422(): void
    {
        foreach ([['status' => 'done'], ['per_page' => '0'], ['per_page' => '101'], ['page' => '0']] as $q) {
            $this->assertSame(422, $this->call('GET', '/api/tickets', null, '', $q)->status, json_encode($q));
        }
    }

    public function testGetTicketIncludesComments(): void
    {
        $t = $this->createTicket();
        $this->assertSame(201, $this->call('POST', "/api/tickets/{$t['id']}/comments", ['body' => 'Looking into it.'])->status);
        $res = $this->call('GET', "/api/tickets/{$t['id']}")->decoded();
        $this->assertCount(1, $res['comments']);
        $this->assertSame('Test Staff', $res['comments'][0]['staff_name']);
    }

    public function testEmptyCommentIs422AndUnknownTicketIs404(): void
    {
        $t = $this->createTicket();
        $this->assertSame(422, $this->call('POST', "/api/tickets/{$t['id']}/comments", ['body' => '  '])->status);
        $this->assertSame(404, $this->call('POST', '/api/tickets/99999/comments', ['body' => 'hi'])->status);
        $this->assertSame(404, $this->call('GET', '/api/tickets/99999')->status);
    }

    public function testStatusFollowsTheAllowedFlowAndTracksResolvedAt(): void
    {
        $t = $this->createTicket();
        $id = $t['id'];
        $this->assertSame('in_progress', $this->call('PATCH', "/api/tickets/$id", ['status' => 'in_progress'])->decoded()['status']);
        $resolved = $this->call('PATCH', "/api/tickets/$id", ['status' => 'resolved'])->decoded();
        $this->assertSame('resolved', $resolved['status']);
        $this->assertNotNull($resolved['resolved_at']);
        $reopened = $this->call('PATCH', "/api/tickets/$id", ['status' => 'open'])->decoded();
        $this->assertSame('open', $reopened['status']);
        $this->assertNull($reopened['resolved_at']);
    }

    public function testForbiddenTransitionsAre409AndLeaveTheTicketUnchanged(): void
    {
        $t = $this->createTicket();
        $res = $this->call('PATCH', "/api/tickets/{$t['id']}", ['status' => 'resolved']);
        $this->assertSame(409, $res->status);
        $this->assertSame('open', $this->call('GET', "/api/tickets/{$t['id']}")->decoded()['status']);
    }

    public function testPatchValidation(): void
    {
        $t = $this->createTicket();
        $this->assertSame(422, $this->call('PATCH', "/api/tickets/{$t['id']}", ['status' => 'closed'])->status);
        $this->assertSame(422, $this->call('PATCH', "/api/tickets/{$t['id']}", [])->status);
        $this->assertSame(422, $this->call('PATCH', "/api/tickets/{$t['id']}", ['subject' => 'cannot edit'])->status);
        $this->assertSame(404, $this->call('PATCH', '/api/tickets/99999', ['priority' => 'low'])->status);
    }

    public function testAssignAndChangePriority(): void
    {
        $t = $this->createTicket();
        $res = $this->call('PATCH', "/api/tickets/{$t['id']}", ['assigned_to' => $this->staffId, 'priority' => 'high'])->decoded();
        $this->assertSame($this->staffId, $res['assigned_to']);
        $this->assertSame('high', $res['priority']);
        $this->assertSame(404, $this->call('PATCH', "/api/tickets/{$t['id']}", ['assigned_to' => 99999])->status);
        $this->assertNull($this->call('PATCH', "/api/tickets/{$t['id']}", ['assigned_to' => null])->decoded()['assigned_to']);
    }
}
