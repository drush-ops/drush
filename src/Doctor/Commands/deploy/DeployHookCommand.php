<?php

declare(strict_types=1);

namespace Drush\Doctor\Commands\deploy;

use Drupal\Core\Batch\BatchBuilder;
use Drupal\Core\DrupalKernelInterface;
use Drush\Doctor\Commands\BatchTrait;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Runs under dr only. Drush keeps its own deploy:hook.
 *
 * Hooks run as a batch in worker processes, as in UpdatedbCommand.
 *
 * @internal
 */
#[AsCommand(
    name: self::NAME,
    description: 'Run pending deploy hooks.',
    usages: ['deploy:hook --no-interaction'],
)]
final class DeployHookCommand
{
    use BatchTrait;
    use DeployTrait;

    public const string NAME = 'deploy:hook';

    public function __construct(
        #[Autowire(service: 'kernel')]
        protected DrupalKernelInterface $kernel,
    ) {
    }

    public function __invoke(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $registry = $this->registry($this->kernel->getContainer());
        $rows = $this->pendingHooks($registry);
        if (!$rows) {
            $io->success((string) $this->t('No pending deploy hooks.'));
            return Command::SUCCESS;
        }
        $output->writeln($this->renderTable($rows), OutputInterface::OUTPUT_RAW);
        if (!$io->confirm((string) $this->t('Do you wish to run the specified pending deploy hooks?'))) {
            return Command::FAILURE;
        }

        $builder = (new BatchBuilder())->setTitle((string) $this->t('Deploying'));
        foreach ($registry->getPendingUpdateFunctions() as $function) {
            $builder->addOperation(self::class . ':hookOperation', [$function]);
        }
        $aborted = $this->runBatch($builder, $output);
        // The hooks ran in other processes and may have changed the module
        // list. The commands that deploy runs next need to know.
        $this->kernel->rebuildContainer();
        $this->attachConsoleLogger($this->container(), $output);

        if ($aborted === null) {
            $io->error((string) $this->t('The deploy hooks were not completed because a worker process failed.'));
            return Command::FAILURE;
        }
        if ($aborted) {
            $io->error((string) $this->t('Deploy hooks aborted by: @function', ['@function' => implode(', ', $aborted)]));
            return Command::FAILURE;
        }
        $io->success((string) $this->t('Finished performing deploy hooks.'));
        return Command::SUCCESS;
    }

    /**
     * Batch operation: runs one pass of one deploy hook.
     *
     * @param array<string, mixed> $context
     */
    public function hookOperation(string $function, array &$context): void
    {
        // Hooks after a failed one do not run.
        if (!empty($context['results']['#abort'])) {
            return;
        }
        if (!function_exists($function)) {
            // Loads the deploy files.
            $this->registry($this->container())->getPendingUpdateFunctions();
        }
        $args = ['@function' => $function];
        if (empty($context['sandbox'])) {
            $this->logger()->notice('Deploy hook started: @function', $args);
        }
        try {
            $message = $function($context['sandbox']);
        } catch (\Throwable $throwable) {
            $context['results']['#abort'][] = $function;
            $logger = $this->logger();
            $logger->error('@message', ['@message' => $throwable->getMessage()]);
            $logger->error('Deploy hook failed: @function', $args);
            return;
        }
        // A hook may have rebuilt the container, so services are fetched anew.
        $logger = $this->logger();
        if ($message) {
            $logger->notice('@message', ['@message' => $this->plainText($message)]);
        }
        $context['finished'] = (float) ($context['sandbox']['#finished'] ?? 1);
        unset($context['sandbox']['#finished']);
        if ($context['finished'] >= 1) {
            $this->registry($this->container())->registerInvokedUpdates([$function]);
            $logger->notice('Deploy hook completed: @function', $args);
        }
    }

    /**
     * The deploy logger channel of the current container, sent to the console.
     */
    protected function logger(): LoggerInterface
    {
        $container = $this->container();
        $this->attachConsoleLogger($container, $this->workerOutput());
        return $container->get('logger.factory')->get('deploy');
    }
}
