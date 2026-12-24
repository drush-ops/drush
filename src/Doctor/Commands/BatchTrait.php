<?php

declare(strict_types=1);

namespace Drush\Doctor\Commands;

use Drupal\Core\Batch\BatchBuilder;
use Drupal\Core\Batch\BatchSupervisor;
use Drupal\Core\KeyValueStore\KeyValueStoreInterface;
use Symfony\Component\Console\Output\ConsoleOutput;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Runs update functions as a batch, in worker processes.
 *
 * For commands that have their kernel in $this->kernel and are registered as a
 * service. The operations are methods of the command, in service:method
 * notation, so a worker calls them on its own instance: nothing but the batch
 * context is shared with the process that started the batch, or between the
 * passes of an operation. Operations list the functions that aborted in
 * $context['results']['#abort'], as core's update functions do.
 */
trait BatchTrait
{
    use ConsoleTrait;

    /**
     * Runs a batch and waits for it to end.
     *
     * @return string[]|null
     *   The functions that aborted, in order, or NULL when a worker process
     *   failed and left the batch unfinished.
     */
    protected function runBatch(BatchBuilder $builder, OutputInterface $output): ?array
    {
        $store = $this->abortedStore();
        $store->delete(self::NAME);
        $builder->setFinishCallback(self::class . ':finishBatch');
        batch_set($builder->toArray());
        $success = $this->container()->get(BatchSupervisor::class)->run($output);
        $aborted = $store->get(self::NAME, []);
        $store->delete(self::NAME);
        return $success ? $aborted : null;
    }

    /**
     * Batch finished callback: hands the aborted functions to runBatch().
     *
     * @param array<string, mixed> $results
     */
    public function finishBatch(bool $success, array $results): void
    {
        $this->abortedStore()->set(self::NAME, $results['#abort'] ?? []);
    }

    private function abortedStore(): KeyValueStoreInterface
    {
        return $this->container()->get('keyvalue')->get('drush.batch.aborted');
    }

    /**
     * The output of a worker process, for messages logged by an operation.
     *
     * The verbosity is the one that the Symfony application exported.
     */
    protected function workerOutput(): OutputInterface
    {
        return new ConsoleOutput(match ((int) getenv('SHELL_VERBOSITY')) {
            -2, -1 => OutputInterface::VERBOSITY_QUIET,
            1 => OutputInterface::VERBOSITY_VERBOSE,
            2 => OutputInterface::VERBOSITY_VERY_VERBOSE,
            3 => OutputInterface::VERBOSITY_DEBUG,
            default => OutputInterface::VERBOSITY_NORMAL,
        });
    }

    /**
     * The current container, which changes when a run rebuilds it.
     */
    protected function container(): ContainerInterface
    {
        return $this->kernel->getContainer();
    }
}
