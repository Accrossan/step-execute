<?php

namespace Accrossan\StepExecute;

use Closure;
use Illuminate\Support\Facades\DB;

class StepExecute
{
    public const USE_DB_TRANSACTION = false;

    private array $steps = [];

    private array $results = [];

    private ?string $currentStep = null;

    private bool $stopOnFailure = true;

    private ?Closure $finallyCallback = null;

    private array $executionResults = [];

    private bool $useTransaction = self::USE_DB_TRANSACTION;

    private int $transactionRetries = 3;

    private array $callbacks = [
        'beforeTransaction' => null,
        'afterTransaction' => null,
        'onRollback' => null,
    ];

    /**
     * Add a step to execute
     */
    public function step(string $name, callable $callback, ?callable $exceptionHandler = null): self
    {
        $this->steps[] = [
            'name' => $name,
            'callback' => $callback,
            'exceptionHandler' => $exceptionHandler,
        ];

        return $this;
    }

    /**
     * Enable database transaction for all steps
     * Overrides the default USE_DB_TRANSACTION constant
     */
    public function withTransaction(int $retries = 3): self
    {
        $this->useTransaction = true;
        $this->transactionRetries = $retries;

        return $this;
    }

    /**
     * Disable database transaction for all steps
     * Forces execution without transaction even if USE_DB_TRANSACTION is true
     */
    public function withoutTransaction(): self
    {
        $this->useTransaction = false;

        return $this;
    }

    /**
     * Execute all steps
     */
    public function execute(bool $stopOnFailure = true, bool $returnAllResults = false)
    {
        $this->stopOnFailure = $stopOnFailure;
        $this->results = [];
        $this->executionResults = [];
        $previousResult = null;

        // Define the execution logic
        $executeSteps = function () use ($returnAllResults, &$previousResult) {
            foreach ($this->steps as $index => $step) {
                $this->currentStep = $step['name'];

                try {
                    // Execute step
                    if ($index === 0) {
                        $result = call_user_func($step['callback']);
                    } else {
                        $result = call_user_func($step['callback'], $previousResult);
                    }

                    // Store results
                    $this->results[$step['name']] = $result;
                    $this->executionResults[] = [
                        'step' => $step['name'],
                        'success' => true,
                        'result' => $result,
                        'timestamp' => microtime(true),
                    ];

                    $previousResult = $result;

                } catch (\Exception $e) {
                    // Handle failure
                    $this->executionResults[] = [
                        'step' => $step['name'],
                        'success' => false,
                        'error' => $e->getMessage(),
                        'exception' => $e,
                        'timestamp' => microtime(true),
                    ];

                    if ($step['exceptionHandler']) {
                        $handledResult = call_user_func($step['exceptionHandler'], $e, $step['name'], $previousResult);
                        $this->results[$step['name']] = $handledResult;
                        $previousResult = $handledResult;

                        if ($this->stopOnFailure) {
                            throw $e;
                        }
                    } else {
                        throw new \RuntimeException(
                            "Step '{$step['name']}' failed: ".$e->getMessage(),
                            $e->getCode(),
                            $e
                        );
                    }
                }
            }

            return $returnAllResults ? $this->results : $previousResult;
        };

        try {
            $startTime = microtime(true);

            // Execute with or without transaction
            if ($this->useTransaction && class_exists('DB')) {
                // Execute within database transaction
                $attempt = 0;
                while ($attempt < $this->transactionRetries) {
                    try {
                        // Before transaction callback
                        if ($this->callbacks['beforeTransaction']) {
                            call_user_func($this->callbacks['beforeTransaction']);
                        }

                        $result = DB::transaction(function () use ($executeSteps) {
                            return $executeSteps();
                        }, $this->transactionRetries);

                        // After transaction callback
                        if ($this->callbacks['afterTransaction']) {
                            call_user_func($this->callbacks['afterTransaction'], $result);
                        }

                        // Log successful transaction execution
                        $this->logTransactionResult(true, $startTime, $attempt + 1);
                        break; // Success, exit retry loop

                    } catch (\Exception $e) {
                        $attempt++;

                        // Check if we should retry (e.g., deadlock)
                        if (
                            $attempt >= $this->transactionRetries ||
                            ! $this->isRetryableError($e)
                        ) {

                            // On rollback callback
                            if ($this->callbacks['onRollback']) {
                                call_user_func($this->callbacks['onRollback'], $e, $attempt);
                            }

                            // Log failed transaction
                            $this->logTransactionResult(false, $startTime, $attempt, $e);
                            throw $e;
                        }

                        // Wait before retry with exponential backoff
                        $waitTime = 100000 * pow(2, $attempt - 1); // 100ms, 200ms, 400ms...
                        usleep($waitTime);
                    }
                }
            } else {
                // Execute without transaction
                $result = $executeSteps();

                // Log non-transaction execution
                if ($this->shouldLogExecution()) {
                    $this->logExecutionResult(true, $startTime);
                }
            }

            return $result;

        } finally {
            // Execute finally callback if set
            if ($this->finallyCallback) {
                call_user_func($this->finallyCallback, $this->results, $this->currentStep);
            }

            $this->currentStep = null;
        }
    }

    /**
     * Check if an error is retryable (e.g., deadlock)
     */
    private function isRetryableError(\Exception $e): bool
    {
        $message = $e->getMessage();

        // Check for common retryable errors
        $retryableErrors = [
            'deadlock',
            'lock wait timeout',
            'try restarting transaction',
            'serialization failure',
            'database is locked',
            'too many connections',
        ];

        foreach ($retryableErrors as $error) {
            if (stripos($message, $error) !== false) {
                return true;
            }
        }

        return false;
    }

    /**
     * Log transaction execution result
     */
    private function logTransactionResult(bool $success, float $startTime, int $attempts, ?\Exception $e = null): void
    {
        if ($this->shouldLogExecution()) {
            $duration = microtime(true) - $startTime;

            if ($success) {
                \Log::info('StepExecute transaction completed successfully', [
                    'duration' => round($duration, 3).'s',
                    'attempts' => $attempts,
                    'steps_count' => count($this->steps),
                    'steps_executed' => array_column($this->executionResults, 'step'),
                ]);
            } else {
                \Log::error('StepExecute transaction failed', [
                    'duration' => round($duration, 3).'s',
                    'attempts' => $attempts,
                    'error' => $e ? $e->getMessage() : 'Unknown error',
                    'last_step' => $this->currentStep,
                    'steps_executed' => array_column(
                        array_filter($this->executionResults, fn ($r) => $r['success']),
                        'step'
                    ),
                ]);
            }
        }
    }

    /**
     * Log non-transaction execution result
     */
    private function logExecutionResult(bool $success, float $startTime): void
    {
        $duration = microtime(true) - $startTime;

        \Log::info('StepExecute completed without transaction', [
            'duration' => round($duration, 3).'s',
            'success' => $success,
            'steps_count' => count($this->steps),
            'last_step' => $this->currentStep,
        ]);
    }

    /**
     * Check if we should log execution details
     */
    private function shouldLogExecution(): bool
    {
        return class_exists('Log') &&
            (count($this->steps) > 2 || $this->useTransaction);
    }

    /**
     * Set callback before transaction starts
     */
    public function beforeTransaction(callable $callback): self
    {
        $this->callbacks['beforeTransaction'] = $callback;

        return $this;
    }

    /**
     * Set callback after successful transaction
     */
    public function afterTransaction(callable $callback): self
    {
        $this->callbacks['afterTransaction'] = $callback;

        return $this;
    }

    /**
     * Set callback on transaction rollback
     */
    public function onRollback(callable $callback): self
    {
        $this->callbacks['onRollback'] = $callback;

        return $this;
    }

    /**
     * Helper method to execute and return boolean result
     */
    public function executeWithBoolean(): bool
    {
        $result = $this->execute();

        return $result === true;
    }

    /**
     * Execute and return all step results
     */
    public function executeWithResults(): array
    {
        return $this->execute(true, true);
    }

    /**
     * Finally callback
     */
    public function finally(Closure $callback): self
    {
        $this->finallyCallback = $callback;

        return $this;
    }

    /**
     * Get results from last execution
     */
    public function getResults(): array
    {
        return $this->results;
    }

    /**
     * Get detailed execution results
     */
    public function getExecutionResults(): array
    {
        return $this->executionResults;
    }

    /**
     * Get current/last executed step
     */
    public function getCurrentStep(): ?string
    {
        return $this->currentStep;
    }

    /**
     * Get transaction usage status
     */
    public function isUsingTransaction(): bool
    {
        return $this->useTransaction;
    }

    /**
     * Check if transaction is available
     */
    public function isTransactionAvailable(): bool
    {
        return class_exists('DB') && method_exists('DB', 'transaction');
    }

    /**
     * Clear all steps and results
     */
    public function clear(): self
    {
        $this->steps = [];
        $this->results = [];
        $this->currentStep = null;
        $this->finallyCallback = null;
        $this->executionResults = [];
        $this->useTransaction = self::USE_DB_TRANSACTION;
        $this->transactionRetries = 3;
        $this->callbacks = [
            'beforeTransaction' => null,
            'afterTransaction' => null,
            'onRollback' => null,
        ];

        return $this;
    }

    /**
     * Factory method - creates instance with default transaction setting
     */
    public static function create(): self
    {
        return new self;
    }

    /**
     * Factory method - creates instance with transaction enabled
     */
    public static function createWithTransaction(int $retries = 3): self
    {
        return (new self)->withTransaction($retries);
    }

    /**
     * Factory method - creates instance without transaction
     */
    public static function createWithoutTransaction(): self
    {
        return (new self)->withoutTransaction();
    }

    /**
     * Bulk add steps from array
     */
    public function addSteps(array $steps): self
    {
        foreach ($steps as $name => $callback) {
            $this->step($name, $callback);
        }

        return $this;
    }
}
