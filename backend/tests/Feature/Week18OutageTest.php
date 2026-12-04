<?php

namespace Tests\Feature;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Route;
use PDOException;
use Tests\TestCase;

/**
 * Week 18 (controlled failure TC18-30): while MySQL was stopped, a capture was answered 500 INTERNAL
 * ("unexpected server error"), although nothing was wrong with the program: the database was simply not there.
 * Written and run before the change; it failed then (500). The routes below exist only in this test and
 * throw the same exception the real outage produced, so the test does not need to stop MySQL.
 */
class Week18OutageTest extends TestCase
{
    private const REFUSED = 'SQLSTATE[HY000] [2002] No connection could be made because the target machine actively refused it';

    protected function setUp(): void
    {
        parent::setUp();
        Route::middleware('api')->post('/api/_ut18/database-down', function () {
            throw new QueryException('mysql', 'insert into `transactions` values (?)', ['UT18'], new PDOException(self::REFUSED));
        });
        Route::middleware('api')->post('/api/_ut18/bad-query', function () {
            throw new QueryException('mysql', 'select * from `no_such_table`', [],
                new PDOException("SQLSTATE[42S02]: Base table or view not found: 1146 Table 'x.no_such_table' doesn't exist"));
        });
    }

    private function postTo(string $path)
    {
        return $this->call('POST', $path, [], [], [], ['CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json', 'HTTPS' => 'on'], '{}');
    }

    public function test_ut18_01_database_unreachable_is_a_temporary_503_with_advice_and_no_detail(): void
    {
        $r = $this->postTo('/api/_ut18/database-down');

        $r->assertStatus(503);
        $r->assertJsonPath('error.code', 'DATABASE_UNAVAILABLE');
        $this->assertStringContainsString('Nothing was saved', $r->json('error.message'));
        $this->assertNotEmpty($r->headers->get('Retry-After'));
        foreach (['SQLSTATE', 'insert into', 'transactions', '2002', 'refused'] as $leak) {
            $this->assertStringNotContainsStringIgnoringCase($leak, $r->getContent());
        }
    }

    public function test_ut18_02_other_database_errors_stay_500_internal(): void
    {
        $r = $this->postTo('/api/_ut18/bad-query');

        $r->assertStatus(500);
        $r->assertJsonPath('error.code', 'INTERNAL');
        $this->assertStringNotContainsString('no_such_table', $r->getContent());
    }
}
