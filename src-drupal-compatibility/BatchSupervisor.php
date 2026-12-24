<?php

declare(strict_types=1);

namespace Drupal\Core\Batch;

use Drupal\Component\Utility\Html;
use Drupal\Core\Command\DrupalConsoleLogger;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Messenger\MessengerInterface;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Logger\ConsoleLogger;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Process\PhpExecutableFinder;
use Symfony\Component\Process\PhpSubprocess;
use Symfony\Component\Process\Process;

/**
 * Runs the pending batch on the command line, in worker processes.
 *
 * A copy of the class that core merge request 18334 adds, as of its commit
 * 28eb16f2. Loaded by the fallback autoloader in src/Doctor/autoload_file.php
 * and registered by DoctorServiceProvider, both only when core does not provide
 * it. Remove it, and the other batch classes in this directory, once all
 * supported core versions do. See https://www.drupal.org/node/3644273
 *
 * Code that runs on the command line can define batches with batch_set(), or
 * call APIs that do. This class is the command line counterpart of
 * batch_process(): it stores the pending batch and has it processed by
 * 'batch:process' subprocesses, while logging the progress. A worker that
 * reaches its memory threshold saves the batch and exits, and the supervisor
 * starts a new one. A long batch can therefore not run out of memory because
 * of memory that accumulates between operations.
 *
 * @code
 * batch_set($batch_builder->toArray());
 * $success = \Drupal::service(BatchSupervisor::class)->run($output);
 * @endcode
 *
 * @see \Drupal\Core\Batch\BatchWorker
 * @see \Drupal\Core\Batch\Command\BatchProcessCommand
 */
class BatchSupervisor
{
    /**
     * The prefix of the lines that a worker writes to report an event.
     *
     * @internal
     */
    public const string EVENT_PREFIX = 'drupal-batch-event:';

    public function __construct(
        protected readonly BatchStorageInterface $storage,
        protected readonly ModuleHandlerInterface $moduleHandler,
        protected readonly RequestStack $requestStack,
        #[Autowire(param: 'app.root')]
        protected readonly string $root,
    ) {
    }

    /**
     * Processes the batch that was defined with batch_set(), if any.
     *
     * @param \Symfony\Component\Console\Output\OutputInterface $output
     *   The output of the running command. Progress is written to its error
     *   output as notices, and the messages that batch callbacks set to the
     *   output itself.
     * @param int|null $memoryThreshold
     *   (optional) The memory usage in bytes at which a worker process hands
     *   over to a new one. Defaults to half of the PHP memory limit, or 256 MB if
     *   there is no limit.
     *
     * @return bool
     *   TRUE if there was no batch or all of its sets were processed, FALSE if
     *   a set was not completed or a worker process failed.
     */
    public function run(OutputInterface $output, ?int $memoryThreshold = null): bool
    {
        $batch = &batch_get();
        if (empty($batch['sets'])) {
            return true;
        }

        $batch += ['current_set' => 0];
        // Allow modules to change the batch, like batch_process() does.
        $this->moduleHandler->alter('batch', $batch);
        // Only a stored batch can be passed on to another process.
        $batch['progressive'] = true;
        $id = $batch['id'] = $this->storage->getId();
        foreach (array_keys($batch['sets']) as $key) {
            _batch_populate_queue($batch, $key);
        }
        $this->storage->create($batch);
        // The workers own the batch from here on.
        $batch = null;

        $error_output = $output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output;
        // Progress is only of interest to who runs the command, so it does not go
        // to a logger channel, which would also store it in the site's log.
        $logger = new ConsoleLogger($error_output, DrupalConsoleLogger::verbosityLevelMap());

        $success = null;
        $last_progress = null;
        $handler = function (array $event) use ($output, $logger, &$success, &$last_progress): void {
            switch ($event['type'] ?? null) {
                case 'progress':
                    $progress = rtrim(sprintf('%d%% %s', floor($event['percentage']), $this->toPlainText($event['label'] ?: $event['message'])));
                    // A slow operation can report the same progress many times.
                    if ($progress !== $last_progress) {
                        $logger->notice(OutputFormatter::escape($progress));
                        $last_progress = $progress;
                    }
                    break;

                case 'message':
                    $tag = match ($event['level']) {
                        MessengerInterface::TYPE_ERROR => 'error',
                        MessengerInterface::TYPE_WARNING => 'comment',
                        default => 'info',
                    };
                    $output->writeln(sprintf('<%s>%s</>', $tag, OutputFormatter::escape($this->toPlainText($event['text']))));
                    break;

                case 'finished':
                    $success = (bool) $event['success'];
                    break;
            }
        };

        // Each worker continues where the previous one stopped, until one of them
        // reports that the batch has ended.
        while ($success === null) {
            $events = 0;
            $process = $this->runWorker($id, $error_output, function (array $event) use ($handler, &$events): void {
                $events++;
                $handler($event);
            }, $memoryThreshold);

            // A worker that exits without having reported anything did not get to
            // the batch, and neither would the next one.
            if (!$process->isSuccessful() || $events === 0) {
                // Give the 'finished' callbacks the chance to report and clean up, and
                // remove the batch.
                $this->runWorker($id, $error_output, $handler, $memoryThreshold, true);
                $error_output->writeln(sprintf('<error>The batch process failed with exit code %d.</error>', $process->getExitCode()));
                return false;
            }
        }

        return $success;
    }

    /**
     * Runs a worker process and waits for it to end.
     *
     * @param int $id
     *   The batch ID.
     * @param \Symfony\Component\Console\Output\OutputInterface $error_output
     *   Receives what the worker writes, other than events.
     * @param callable(array<string, mixed>): void $handler
     *   Receives the events that the worker reports.
     * @param int|null $memoryThreshold
     *   The memory usage in bytes at which the worker stops, or null for the
     *   default.
     * @param bool $abort
     *   (optional) TRUE to end the batch without processing it any further.
     *   Defaults to FALSE.
     *
     * @return \Symfony\Component\Process\Process
     *   The ended process.
     */
    protected function runWorker(int $id, OutputInterface $error_output, callable $handler, ?int $memoryThreshold, bool $abort = false): Process
    {
        $command = [$this->root . '/core/scripts/dr', 'batch:process', (string) $id, '--no-interaction'];
        // The worker has to boot the same site, with the same base URL.
        if ($request = $this->requestStack->getMainRequest()) {
            $command[] = '--url=' . $request->getSchemeAndHttpHost() . $request->getBaseUrl() . $request->getPathInfo();
        }
        if ($memoryThreshold !== null) {
            $command[] = '--memory-threshold=' . $memoryThreshold;
        }
        if ($abort) {
            $command[] = '--abort';
        }

        $env = [];
        // In a test, send the worker to the test site.
        if ($test_prefix = drupal_valid_test_ua()) {
            $env['HTTP_USER_AGENT'] = drupal_generate_test_ua($test_prefix);
        }
        // Symfony's Application exports the verbosity of the running command. A
        // worker that inherits --quiet or --silent would not write its events, so
        // give it the normal verbosity. $error_output still silences what else the
        // worker writes.
        if ($error_output->getVerbosity() <= OutputInterface::VERBOSITY_QUIET) {
            $env['SHELL_VERBOSITY'] = '0';
        }

        // PhpSubprocess passes on the current PHP settings, including the ones
        // changed at runtime. Storing the batch starts the session, which replaces
        // the save handler with one that PHP cannot start with, so restore the
        // configured handler.
        $finder = new PhpExecutableFinder();
        $php = [
            $finder->find(false) ?: PHP_BINARY,
            ...$finder->findArguments(),
            '-d',
            'session.save_handler=' . ini_get_all('session', true)['session.save_handler']['global_value'],
        ];
        $process = new PhpSubprocess($command, $this->root, $env, php: $php);
        $process->setTimeout(null);

        // Output arrives in chunks, which can end in the middle of a line.
        $buffer = '';
        $passthrough = static function (string $text) use ($error_output): void {
            $error_output->write($text, false, OutputInterface::OUTPUT_RAW);
        };
        $read = function (string $data, bool $flush = false) use (&$buffer, $handler, $passthrough): void {
            $buffer .= $data;
            $lines = explode("\n", $buffer);
            $buffer = $flush ? '' : array_pop($lines);
            foreach ($lines as $line) {
                if (str_starts_with($line, static::EVENT_PREFIX) && is_array($event = json_decode(substr($line, strlen(static::EVENT_PREFIX)), true))) {
                    $handler($event);
                } elseif ($line !== '' || !$flush) {
                    // Anything else is output of a batch callback.
                    $passthrough($line . "\n");
                }
            }
        };
        $process->run(static function (string $type, string $data) use ($read, $passthrough): void {
            $type === Process::OUT ? $read($data) : $passthrough($data);
        });
        $read('', true);
        return $process;
    }

    /**
     * Converts the markup of a batch message to text for the console.
     */
    protected function toPlainText(string $markup): string
    {
        return trim(Html::decodeEntities(strip_tags($markup)));
    }
}
