<?php

declare(strict_types=1);

namespace Drush\Doctor\Commands\updatedb;

use Drupal\Core\Batch\BatchBuilder;
use Drupal\Core\DrupalKernelInterface;
use Drupal\Core\Extension\Requirement\RequirementSeverity;
use Drupal\Core\Update\DatabaseUpdate;
use Drupal\Core\Update\UpdateCacheBackendFactory;
use Drush\Doctor\Commands\BatchTrait;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Runs under dr only. Drush keeps its own updatedb.
 *
 * The updates run as a batch in worker processes, so memory that accumulates
 * during a long run is released, and a fatal error in an update does not end
 * this process, which has to restore maintenance mode.
 *
 * dr boots the standard kernel, so the workers switch to the container that
 * update.php runs with (UpdateServiceProvider: null caches, a compiler pass
 * that tolerates missing services). This process keeps the standard one.
 *
 * @todo Drop the DRUSH_UPDATE_CONTAINER variable, prepareWorker()'s rebuild and
 *   the invalidateContainer() call in afterOperation() once Drush requires
 *   Drupal 12.1, where dr can boot UpdateKernel through the kernel.class
 *   context value, and pass that to the workers instead. UpdateKernel never
 *   caches its container. See https://www.drupal.org/node/3638095
 *
 * @internal
 */
#[AsCommand(
    name: self::NAME,
    description: 'Apply pending database updates. Enables maintenance mode during the run.',
    aliases: ['updb'],
    usages: ['updatedb --no-interaction'],
)]
final class UpdatedbCommand
{
    use BatchTrait;
    use UpdatedbTrait;

    public const string NAME = 'updatedb';

    /**
     * Whether this worker process is set up to run updates.
     */
    private static bool $workerPrepared = false;

    public function __construct(
        #[Autowire(service: 'kernel')]
        protected DrupalKernelInterface $kernel,
    ) {
    }

    public function __invoke(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $container = $this->kernel->getContainer();
        $this->attachConsoleLogger($container, $output);
        $this->loadUpdateFiles();
        // Disables config overrides, as update.php does.
        if (!defined('MAINTENANCE_MODE')) {
            define('MAINTENANCE_MODE', 'update');
        }
        $logger = $this->updateLogger($container);

        if (!$this->checkRequirements($container, $logger)) {
            $io->error((string) $this->t('Requirements check reports errors. Resolve them and run updatedb again.'));
            return Command::FAILURE;
        }

        ['rows' => $rows, 'start' => $start] = $this->pendingUpdates($container, $logger);
        if (!$rows) {
            $io->success((string) $this->t('No database updates required.'));
            // Core flushes caches at the end of update.php even when nothing ran.
            drupal_flush_all_caches();
            return Command::SUCCESS;
        }
        $output->writeln($this->renderTable($rows), OutputInterface::OUTPUT_RAW);
        if (!$io->confirm((string) $this->t('Do you wish to run the specified pending updates?'))) {
            return Command::FAILURE;
        }

        $maintenanceMode = (bool) $container->get('state')->get('system.maintenance_mode');
        try {
            $container->get('state')->set('system.maintenance_mode', true);
            $aborted = $this->runUpdates($start, $output);
        } finally {
            if (!$maintenanceMode) {
                $container->get('state')->set('system.maintenance_mode', false);
            }
            // The updates ran in other processes and may have changed the
            // module list, so read it anew before invoking any hook.
            $this->kernel->rebuildContainer();
            drupal_flush_all_caches();
            $this->attachConsoleLogger($this->container(), $output);
        }

        if ($aborted === null) {
            $io->error((string) $this->t('The updates were not completed because a worker process failed.'));
            return Command::FAILURE;
        }
        if ($aborted) {
            $io->error((string) $this->t('Update aborted by: @functions', ['@functions' => implode(', ', $aborted)]));
            return Command::FAILURE;
        }
        $io->success((string) $this->t('Finished performing updates.'));
        return Command::SUCCESS;
    }

    /**
     * Logs requirement warnings and errors; returns FALSE when an error blocks
     * the update, as update.php does.
     */
    protected function checkRequirements(ContainerInterface $container, LoggerInterface $logger): bool
    {
        $ok = true;
        foreach ($container->get(DatabaseUpdate::class)->getRequirements() as $requirement) {
            $severity = $requirement['severity'] ?? RequirementSeverity::OK;
            if (is_int($severity)) {
                $severity = RequirementSeverity::from($severity);
            }
            if ($severity->value < RequirementSeverity::Warning->value) {
                continue;
            }
            $parts = array_filter([
                $this->plainText($requirement['value'] ?? '', $container),
                $this->plainText($requirement['description'] ?? '', $container),
            ]);
            $context = [
                '@title' => $this->plainText($requirement['title'] ?? '', $container),
                '@message' => implode(' ', $parts),
            ];
            if ($severity === RequirementSeverity::Error) {
                $ok = false;
                $logger->error('@title: @message', $context);
            } else {
                $logger->warning('@title: @message', $context);
            }
        }
        return $ok;
    }

    /**
     * Builds and runs the batch, as DbUpdateController::triggerBatch() does.
     *
     * @param array<string, int> $start
     *   The first hook_update_N to run, keyed by module.
     *
     * @return string[]|null
     *   See runBatch().
     */
    protected function runUpdates(array $start, OutputInterface $output): ?array
    {
        $updates = update_resolve_dependencies($start);
        $dependencyMap = [];
        foreach ($updates as $function => $update) {
            $dependencyMap[$function] = empty($update['reverse_paths']) ? [] : array_keys($update['reverse_paths']);
        }

        $builder = (new BatchBuilder())->setTitle((string) $this->t('Updating'));
        $operations = 0;
        foreach ($updates as $function => $update) {
            if (!$update['allowed']) {
                continue;
            }
            // Set the installed version of each module so updates start at
            // the right place. The updates are sorted, so the first one seen
            // per module is its start.
            if (isset($start[$update['module']])) {
                $this->container()->get('update.update_hook_registry')->setInstalledVersion($update['module'], $update['number'] - 1);
                unset($start[$update['module']]);
            }
            $builder->addOperation(self::class . ':updateOperation', [$update['module'], $update['number'], $dependencyMap[$function]]);
            $operations++;
        }

        $postUpdates = $this->container()->get('update.post_update_registry')->getPendingUpdateFunctions();
        if ($postUpdates && $operations) {
            // Post updates see the code and services as left by the updates.
            $builder->addOperation(self::class . ':flushOperation');
        }
        foreach ($postUpdates as $function) {
            $builder->addOperation(self::class . ':postUpdateOperation', [$function]);
        }

        // Workers must not boot from a container that was compiled before the
        // code was updated.
        $this->kernel->invalidateContainer();
        // Read by src/Doctor/autoload_file.php in the workers, which inherit it.
        $_ENV['DRUSH_UPDATE_CONTAINER'] = '1';
        try {
            return $this->runBatch($builder, $output);
        } finally {
            unset($_ENV['DRUSH_UPDATE_CONTAINER']);
        }
    }

    /**
     * Batch operation: runs one hook_update_N through core's DatabaseUpdate.
     */
    public function updateOperation(string $module, int $number, array $dependencyMap, array &$context): void
    {
        $function = $module . '_update_' . $number;
        // The pass that aborted asked for another one.
        if (in_array($function, $context['results']['#abort'] ?? [], true)) {
            return;
        }
        $this->prepareWorker();
        // doOne() returns early for an update that depends on an aborted one.
        if (!array_intersect($context['results']['#abort'] ?? [], $dependencyMap)) {
            $this->logStart($function, $context);
        }
        $container = $this->container();
        try {
            $container->get(DatabaseUpdate::class)->doOne($module, $number, $dependencyMap, $context);
        } catch (\Throwable $throwable) {
            // doOne() catches and logs exceptions; errors reach here.
            $this->recordError($function, $throwable, $context);
        }
        $this->afterOperation($container);
        $this->logResult($function, $context, $context['results'][$module][$number] ?? null);
    }

    /**
     * Batch operation: runs one hook_post_update_NAME().
     */
    public function postUpdateOperation(string $function, array &$context): void
    {
        if (in_array($function, $context['results']['#abort'] ?? [], true)) {
            return;
        }
        $this->prepareWorker();
        [$extension, $name] = explode('_post_update_', $function, 2);
        if (empty($context['results']['#abort'])) {
            $this->logStart($function, $context);
        }
        $container = $this->container();
        try {
            update_invoke_post_update($function, $context);
        } catch (\Throwable $throwable) {
            $this->recordError($function, $throwable, $context);
        }
        $this->afterOperation($container);
        $this->logResult($function, $context, $context['results'][$extension][$name] ?? null);
    }

    /**
     * Batch operation: flushes caches between hook_update_N and post updates.
     */
    public function flushOperation(): void
    {
        $this->prepareWorker();
        $container = $this->container();
        drupal_flush_all_caches();
        $this->afterOperation($container);
    }

    /**
     * Sets a worker process up like update.php, before its first operation.
     */
    protected function prepareWorker(): void
    {
        if (self::$workerPrepared) {
            return;
        }
        self::$workerPrepared = true;
        // Disables config overrides, as update.php does.
        if (!defined('MAINTENANCE_MODE')) {
            define('MAINTENANCE_MODE', 'update');
        }
        // The provider is registered, but a request to the site may have cached
        // a standard container, which this process then booted from.
        if (!$this->container()->get('cache_factory') instanceof UpdateCacheBackendFactory) {
            $this->kernel->rebuildContainer();
        }
        $this->kernel->invalidateContainer();
        $this->attachConsoleLogger($this->container(), $this->workerOutput());
        $this->loadUpdateFiles();
    }

    /**
     * Keeps a rebuilt update container out of the site's container cache.
     *
     * The kernel caches every container it compiles. While the update provider
     * is registered that container must not be served to web requests, so the
     * cache entry is deleted whenever the container instance changed, which
     * also happens when an update installs a module. Console logging is
     * re-attached for the same reason.
     */
    protected function afterOperation(ContainerInterface $before): void
    {
        $container = $this->container();
        if ($container !== $before) {
            $this->kernel->invalidateContainer();
            $this->attachConsoleLogger($container, $this->workerOutput());
        }
    }

    /**
     * @param array<string, mixed> $context
     */
    protected function logStart(string $function, array $context): void
    {
        if (empty($context['sandbox'])) {
            $this->updateLogger($this->container())->notice('Update started: @function', ['@function' => $function]);
        }
    }

    /**
     * @param array<string, mixed> $context
     */
    protected function recordError(string $function, \Throwable $e, array &$context): void
    {
        $this->updateLogger($this->container())->error('@message', ['@message' => $e->getMessage()]);
        $context['results']['#abort'][] = $function;
        $context['finished'] = 1;
    }

    /**
     * Logs the outcome of one pass of an operation.
     *
     * @param array|null $result
     *   The operation's entry in the batch results, or NULL when the worker
     *   returned early because an earlier update aborted.
     * @param array<string, mixed> $context
     */
    protected function logResult(string $function, array $context, ?array $result): void
    {
        $logger = $this->updateLogger($this->container());
        $args = ['@function' => $function];
        // Checked before the result, which is also absent when the first pass
        // threw an error.
        if (in_array($function, $context['results']['#abort'] ?? [], true)) {
            // A failed pass returns no message; any stored one is left over
            // from an earlier pass and was already logged.
            $logger->error('Update failed: @function', $args);
            return;
        }
        if ($result === null) {
            $logger->warning('Skipped @function: depends on an aborted update', $args);
            return;
        }
        if (!empty($result['results']['query'])) {
            $logger->notice('@message', ['@message' => $this->plainText($result['results']['query'])]);
        }
        if ($context['finished'] >= 1) {
            $logger->notice('Update completed: @function', $args);
        }
    }
}
