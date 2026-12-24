<?php

declare(strict_types=1);

namespace Drupal\Core\Batch;

use Drupal\Component\Utility\Bytes;
use Drupal\Core\Datetime\DateFormatterInterface;
use Drupal\Core\Messenger\MessengerInterface;
use Drupal\Core\Utility\CallableResolver;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Processes a stored batch on the command line, in the current process.
 *
 * A copy of the class that core merge request 18334 adds.
 *
 * A worker handles as much of a batch as it can until its memory usage reaches
 * a threshold. It then saves the batch and returns, so that the supervisor can
 * continue the batch in a new process with a clean memory footprint.
 *
 * @internal
 *
 * @see \Drupal\Core\Batch\BatchSupervisor
 */
class BatchWorker
{
    /**
     * The memory threshold used when PHP has no memory limit.
     */
    protected const int DEFAULT_MEMORY_THRESHOLD = 268435456;

    public function __construct(
        protected readonly BatchStorageInterface $storage,
        protected readonly MessengerInterface $messenger,
        protected readonly CallableResolver $callableResolver,
        protected readonly DateFormatterInterface $dateFormatter,
        #[Autowire(param: 'app.root')]
        protected readonly string $root,
    ) {
    }

    /**
     * Processes a stored batch until it is finished or memory runs low.
     *
     * @param int $id
     *   The batch ID.
     * @param callable(array<string, mixed>): void $report
     *   Receives events as arrays with a 'type' key:
     *   - progress: has 'percentage', 'message' and 'label' keys.
     *   - message: a message set by a batch callback, with 'level' and 'text'
     *     keys.
     *   - finished: the batch has ended. The 'success' key is TRUE if all sets
     *     were processed.
     * @param int|null $memoryThreshold
     *   (optional) The memory usage in bytes at which the worker stops. Defaults
     *   to half of the PHP memory limit, or 256 MB if there is no limit.
     * @param bool $abort
     *   (optional) TRUE to end the batch without processing it any further. The
     *   'finished' callbacks of unprocessed sets are told that the set failed.
     *   Defaults to FALSE.
     *
     * @return bool
     *   TRUE if the batch has ended, FALSE if it has to be continued by another
     *   worker.
     *
     * @throws \InvalidArgumentException
     *   Thrown when the batch cannot be loaded.
     * @throws \LogicException
     *   Thrown when the batch storage cannot load a batch for another process.
     */
    public function process(int $id, callable $report, ?int $memoryThreshold = null, bool $abort = false): bool
    {
        require_once $this->root . '/core/includes/batch.inc';

        // The process that stored the batch does not share its session with this
        // one, so the token that guards a batch on the batch page cannot match.
        if (!$this->storage instanceof TokenlessBatchStorageInterface) {
            throw new \LogicException(sprintf('The batch storage has to implement %s to process a batch on the command line.', TokenlessBatchStorageInterface::class));
        }
        $batch = &batch_get();
        $batch = $this->storage->loadWithoutToken($id);
        if (!$batch) {
            $batch = null;
            throw new \InvalidArgumentException(sprintf('Batch %d could not be loaded.', $id));
        }

        if (!$abort) {
            $memoryThreshold ??= $this->getDefaultMemoryThreshold();
            $finished = false;
            do {
                [$percentage, $message, $label] = _batch_process();
                $report([
                    'type' => 'progress',
                    'percentage' => (float) $percentage,
                    'message' => (string) $message,
                    'label' => (string) $label,
                ]);
                $this->reportMessages($report);
                // As on the batch page, 100% means that all sets are processed.
                $finished = $percentage == 100;
            } while (!$finished && memory_get_usage() < $memoryThreshold);

            if (!$finished) {
                $this->storage->update($batch);
                return false;
            }
        }

        $success = $this->finish($batch);
        $this->reportMessages($report);
        $report(['type' => 'finished', 'success' => $success]);
        return true;
    }

    /**
     * Runs the 'finished' callbacks of a batch and removes the batch.
     *
     * This is the command line counterpart of _batch_finished(), which also
     * handles the session and redirects of the batch page.
     *
     * @param array|null $batch
     *   The batch, by reference. It is unset.
     *
     * @return bool
     *   TRUE if all sets were processed.
     */
    protected function finish(?array &$batch): bool
    {
        $success = true;
        foreach ($batch['sets'] as $batch_set) {
            $success = $success && $batch_set['success'];
            if (isset($batch_set['finished'])) {
                if (isset($batch_set['file']) && is_file($batch_set['file'])) {
                    include_once $this->root . '/' . $batch_set['file'];
                }
                // Batch queues list their remaining items, which is not part of the
                // queue interface.
                $queue = _batch_queue($batch_set);
                $callable = $this->callableResolver->getCallableFromDefinition($batch_set['finished']);
                $callable(
                    $batch_set['success'],
                    $batch_set['results'],
                    $queue && method_exists($queue, 'getAllItems') ? $queue->getAllItems() : [],
                    $this->dateFormatter->formatInterval((int) ($batch_set['elapsed'] / 1000)),
                );
            }
        }

        $this->storage->delete($batch['id']);
        foreach ($batch['sets'] as $batch_set) {
            _batch_queue($batch_set)?->deleteQueue();
        }
        $batch = null;
        return $success;
    }

    /**
     * Reports and removes the messages that batch callbacks have set.
     *
     * @param callable(array<string, mixed>): void $report
     *   The event callback.
     */
    protected function reportMessages(callable $report): void
    {
        foreach ($this->messenger->all() as $level => $messages) {
            foreach ($messages as $message) {
                $report(['type' => 'message', 'level' => $level, 'text' => (string) $message]);
            }
        }
        $this->messenger->deleteAll();
    }

    /**
     * Gets the memory usage at which a worker hands over to a new process.
     *
     * @return int
     *   The threshold, in bytes.
     */
    protected function getDefaultMemoryThreshold(): int
    {
        $limit = (int) Bytes::toNumber(ini_get('memory_limit') ?: '-1');
        return $limit > 0 ? intdiv($limit, 2) : static::DEFAULT_MEMORY_THRESHOLD;
    }
}
