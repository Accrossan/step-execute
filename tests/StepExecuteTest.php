<?php

namespace Tests;

use Accrossan\StepExecute\StepExecute;
use Exception;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class StepExecuteTest extends TestCase
{
    public function test_basic_step_execution()
    {
        $result = StepExecute::create()
            ->step('step1', fn() => 1)
            ->step('step2', fn($prev) => $prev + 1)
            ->execute();

        $this->assertEquals(2, $result);
    }

    public function test_step_execution_with_results_array()
    {
        $results = StepExecute::create()
            ->step('s1', fn() => 'A')
            ->step('s2', fn() => 'B')
            ->executeWithResults();

        $this->assertEquals(['s1' => 'A', 's2' => 'B'], $results);
    }

    public function test_transaction_rollback()
    {
        // We can't easily mock real DB transaction behavior with in-memory SQLite for rollback 
        // without actual DB operations. 
        // But we can verify that exception creates rollback logic flow.

        $rollbackCalled = false;

        try {
            StepExecute::createWithTransaction()
                ->step('ok', fn() => true)
                ->step('fail', fn() => throw new Exception('Fail'))
                ->onRollback(function () use (&$rollbackCalled) {
                    $rollbackCalled = true;
                })
                ->execute();
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('Fail', $e->getMessage());
        } catch (Exception $e) {
            $this->assertEquals('Fail', $e->getMessage());
        }

        $this->assertTrue($rollbackCalled, 'Rollback callback should have been called');
    }

    public function test_exception_handling()
    {
        $result = StepExecute::create()
            ->step(
                'fail_safe',
                fn() => throw new Exception('Ouch'),
                fn($e) => 'Recovered'
            )
            ->execute(false);

        $this->assertEquals('Recovered', $result);
    }

    public function test_before_and_after_callbacks()
    {
        $beforeCalled = false;
        $afterCalled = false;

        StepExecute::createWithTransaction()
            ->beforeTransaction(function () use (&$beforeCalled) {
                $beforeCalled = true;
            })
            ->afterTransaction(function ($res) use (&$afterCalled) {
                $afterCalled = true;
            })
            ->step('do_it', fn() => 'done')
            ->execute();

        $this->assertTrue($beforeCalled);
        $this->assertTrue($afterCalled);
    }

    public function test_log_output_mock()
    {
        Log::shouldReceive('info')->atLeast()->times(1);

        StepExecute::create()
            ->step('s1', fn() => 1)
            ->step('s2', fn() => 2)
            ->step('s3', fn() => 3) // > 2 steps triggers logging by default
            ->execute();
    }
}
