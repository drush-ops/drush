<?php

declare(strict_types=1);

namespace Unish\Functional;

use Drupal\woot\BatchSupervisorTestCallbacks;
use Drupal\Core\Batch\BatchBuilder;
use Drupal\Core\Batch\BatchSupervisor;
use Drupal\Core\Batch\BatchWorker;
use Drupal\Core\Batch\Command\BatchProcessCommand;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Tests running a batch on the command line, in worker processes.
 *
 * Based on core's test in merge request 18334.
 *
 * This is a functional test because the worker processes have to boot the
 * site under test.
 */
#[Group('commands')]
#[RunTestsInSeparateProcesses]
#[CoversClass(BatchSupervisor::class)]
#[CoversClass(BatchWorker::class)]
#[CoversClass(BatchProcessCommand::class)]
class BatchSupervisorTest extends FunctionalTestBase
{
    /**
     * {@inheritdoc}
     */
    protected static $modules = ['woot'];

    /**
     * Tests that nothing happens when no batch is defined.
     */
    public function testNoBatch(): void
    {
        $output = new BufferedOutput();
        $this->assertTrue($this->container->get(BatchSupervisor::class)->run($output));
        $this->assertSame('', $output->fetch());
    }

    /**
     * Tests a batch that is handed over from one worker process to the next.
     */
    public function testHandover(): void
    {
        // A worker stops after a second when it is over its memory threshold, so
        // these four steps take at least two workers.
        batch_set((new BatchBuilder())
            ->addOperation([BatchSupervisorTestCallbacks::class, 'multistep'], [4, 600000])
            ->addOperation([BatchSupervisorTestCallbacks::class, 'talk'])
            ->setFinishCallback([BatchSupervisorTestCallbacks::class, 'finished'])
            ->toArray());

        $output = new BufferedOutput();
        $this->assertTrue($this->container->get(BatchSupervisor::class)->run($output, 1));

        $result = $this->container->get('state')->get(BatchSupervisorTestCallbacks::STATE_KEY);
        $this->assertTrue($result['success']);
        $this->assertSame(0, $result['operations']);
        // The sandbox and the results survive the handover.
        $this->assertSame([1, 2, 3, 4], $result['results']['steps']);
        $processes = array_unique($result['results']['processes']);
        $this->assertGreaterThan(1, count($processes));
        $this->assertNotContains(getmypid(), $processes);

        $display = $output->fetch();
        // Everything is on a line of its own.
        $lines = explode("\n", $display);
        $this->assertContains('[notice] 50% Step 4', $lines);
        $this->assertContains('[notice] 100% Completed 2 of 2.', $lines);
        $this->assertContains('Printed by an operation', $lines);
        $this->assertContains('Warning from an operation', $lines);
        $this->assertContains('Batch finished', $lines);
        $this->assertStringEndsWith("\n", $display);
        $this->assertStringNotContainsString(BatchSupervisor::EVENT_PREFIX, $display);

        $this->assertBatchRemoved();
        // The batch is not left behind for a later batch_process() call.
        $this->assertEmpty(batch_get());
    }

    /**
     * Tests a batch with an operation that makes the worker process fail.
     */
    public function testFailure(): void
    {
        batch_set((new BatchBuilder())
            ->addOperation([BatchSupervisorTestCallbacks::class, 'fail'])
            ->addOperation([BatchSupervisorTestCallbacks::class, 'talk'])
            ->setFinishCallback([BatchSupervisorTestCallbacks::class, 'finished'])
            ->toArray());

        $output = new BufferedOutput();
        $this->assertFalse($this->container->get(BatchSupervisor::class)->run($output));

        // The 'finished' callback is told that the set failed.
        $result = $this->container->get('state')->get(BatchSupervisorTestCallbacks::STATE_KEY);
        $this->assertFalse($result['success']);
        $this->assertSame([], $result['results']);
        $this->assertSame(2, $result['operations']);

        $display = $output->fetch();
        $this->assertStringContainsString('Operation failure', $display);
        $this->assertStringContainsString('Batch failed', $display);
        $this->assertStringContainsString('The batch process failed with exit code 1.', $display);

        $this->assertBatchRemoved();
    }

    /**
     * Tests a batch of a command that runs with --quiet or --silent.
     */
    #[TestWith([-1, OutputInterface::VERBOSITY_QUIET])]
    #[TestWith([-2, OutputInterface::VERBOSITY_SILENT])]
    public function testQuiet(int $shell_verbosity, int $verbosity): void
    {
        batch_set((new BatchBuilder())
            ->addOperation([BatchSupervisorTestCallbacks::class, 'talk'])
            ->toArray());

        // Symfony's Application exports the verbosity of the running command, and
        // the worker process inherits it.
        $_ENV['SHELL_VERBOSITY'] = $shell_verbosity;
        $output = new BufferedOutput($verbosity);
        $this->assertTrue($this->container->get(BatchSupervisor::class)->run($output));
        $this->assertSame('', $output->fetch());
        $this->assertBatchRemoved();
    }
}
