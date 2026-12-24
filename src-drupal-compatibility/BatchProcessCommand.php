<?php

declare(strict_types=1);

namespace Drupal\Core\Batch\Command;

use Drupal\Core\Batch\BatchSupervisor;
use Drupal\Core\Batch\BatchWorker;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Processes a stored batch on behalf of the batch supervisor.
 *
 * A copy of the class that core merge request 18334 adds.
 *
 * The supervisor reads the events that this command writes to its standard
 * output, one JSON document per line.
 *
 * @internal
 *
 * @see \Drupal\Core\Batch\BatchSupervisor
 */
#[AsCommand(
    name: 'batch:process',
    description: 'Processes a stored batch. Run by commands that start a batch, not by hand.',
    hidden: true,
)]
final class BatchProcessCommand
{
    public function __construct(
        private readonly BatchWorker $worker,
    ) {
    }

    /**
     * Processes a stored batch until it is finished or memory runs low.
     */
    public function __invoke(
        OutputInterface $output,
        #[Argument(description: 'The ID of the batch to process.')]
        int $id,
        #[Option(description: 'The memory usage in bytes at which to stop, so that a new process can continue.')]
        ?int $memoryThreshold = null,
        #[Option(description: 'End the batch without processing it any further.')]
        bool $abort = false,
    ): int {
        $report = static function (array $event) use ($output): void {
            $output->writeln(BatchSupervisor::EVENT_PREFIX . json_encode($event, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE), OutputInterface::OUTPUT_RAW);
        };
        $this->worker->process($id, $report, $memoryThreshold, $abort);
        return Command::SUCCESS;
    }
}
