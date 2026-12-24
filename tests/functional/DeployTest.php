<?php

declare(strict_types=1);

namespace Unish\Functional;

use Drupal\Core\Config\ConfigImporterFactory;
use Drush\Doctor\Commands\config\ConfigImportCommand;
use Drush\Doctor\Commands\deploy\DeployCommand;
use Drush\Doctor\Commands\deploy\DeployHookCommand;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Tests deploy commands that invoke hooks, which happens in batch workers.
 *
 * See \Unish\DeployTest for the deploy hooks that woot ships.
 */
#[Group('commands')]
#[RunTestsInSeparateProcesses]
#[CoversClass(ConfigImportCommand::class)]
#[CoversClass(DeployCommand::class)]
#[CoversClass(DeployHookCommand::class)]
class DeployTest extends FunctionalTestBase
{
    protected static $modules = ['woot'];

    public function testHook(): void
    {
        $this->container->get('state')->set('woot_deploy_pass', true);

        $display = $this->runCommand(new DeployHookCommand($this->kernel))->getDisplay();
        $needles = [
            'Deploy hook started: woot_deploy_a',
            'This is the update message from woot_deploy_a',
            'Deploy hook completed: woot_deploy_a',
            'Iteration 2.',
            'Finished at 3.',
            'Deploy hook completed: woot_deploy_batch',
            'Now woot_deploy_failing is passing',
            'Finished performing deploy hooks.',
        ];
        foreach ($needles as $needle) {
            $this->assertStringContainsString($needle, $display);
        }
        $this->assertSame(1, substr_count($display, 'Deploy hook started: woot_deploy_batch'), $display);
        $this->assertSame([], $this->pending());
    }

    public function testFailingHook(): void
    {
        $tester = $this->runCommand(new DeployHookCommand($this->kernel), expected: Command::FAILURE);
        $display = $tester->getDisplay();
        $this->assertStringContainsString('Deploy hook completed: woot_deploy_batch', $display);
        $this->assertStringContainsString('This is the exception message thrown in woot_deploy_failing', $display);
        $this->assertStringContainsString('Deploy hook failed: woot_deploy_failing', $display);
        $this->assertStringContainsString('Deploy hooks aborted by: woot_deploy_failing', $display);
        $this->assertSame(['woot_deploy_failing'], array_values($this->pending()));
    }

    /**
     * updatedb and cache:warm are stand-ins that record their call;
     * config:import is Drush's copy of core's command.
     */
    public function testDeploy(): void
    {
        $this->container->get('state')->set('woot_deploy_pass', true);
        $this->exportConfig();
        $this->container->get('config.storage.sync')->write('system.site', ['slogan' => 'Imported'] + $this->config('system.site')->getRawData());
        $calls = [];
        $application = $this->application($calls);

        $tester = $this->runCommand($application->find(DeployCommand::NAME));
        $display = $tester->getDisplay();
        $this->assertSame(['updatedb', 'cache:warm'], $calls);
        $this->assertMatchesRegularExpression('/system\.site\s+Update/', $display);
        $this->assertSame('Imported', $this->config('system.site')->get('slogan'));
        $this->assertSame([], $this->pending());
        // Deploy hooks run after the config import and the cache rebuild.
        $this->assertLessThan(strpos($display, 'Deploy hook started: woot_deploy_a'), strpos($display, 'cache rebuild'));
        $this->assertStringContainsString('Deployment complete.', $display);
    }

    public function testDeployStopsOnFailure(): void
    {
        $this->exportConfig();
        $calls = [];
        $application = $this->application($calls);

        // woot_deploy_failing() throws, so deploy:hook fails.
        $tester = $this->runCommand($application->find(DeployCommand::NAME), expected: Command::FAILURE);
        $this->assertSame(['updatedb'], $calls);
        $this->assertStringContainsString('There are no changes to import.', $tester->getDisplay());
        $this->assertStringContainsString('deploy:hook failed. Deployment stopped.', $tester->getDisplay());

        $calls = [];
        $application = $this->application($calls, ['updatedb' => 3]);
        $this->runCommand($application->find(DeployCommand::NAME), expected: 3);
        $this->assertSame(['updatedb'], $calls);
        $this->assertCount(1, $this->pending());
    }

    /**
     * An application holding deploy, deploy:hook, config:import and stand-ins
     * for the rest.
     *
     * @param string[] $calls
     *   Receives the names of the stand-ins as they run.
     * @param array<string, int> $exitCodes
     *   Exit codes of stand-ins that should fail, keyed by command name.
     */
    protected function application(array &$calls, array $exitCodes = []): Application
    {
        $application = new Application();
        $application->addCommand(new DeployCommand($this->kernel));
        $application->addCommand(new DeployHookCommand($this->kernel));
        $application->addCommand(new ConfigImportCommand(
            $this->container->get('config.storage'),
            $this->container->get('config.storage.sync'),
            $this->container->get('config.import_transformer'),
            $this->container->get(ConfigImporterFactory::class),
        ));
        foreach (['updatedb', 'cache:warm'] as $name) {
            $application->addCommand((new Command($name))->setCode(function () use (&$calls, $name, $exitCodes): int {
                $calls[] = $name;
                return $exitCodes[$name] ?? Command::SUCCESS;
            }));
        }
        return $application;
    }

    /**
     * Runs a command non-interactively and refreshes the container, which
     * deploy rebuilds.
     */
    protected function runCommand(callable|Command $command, array $input = [], int $expected = Command::SUCCESS): CommandTester
    {
        $tester = new CommandTester($command);
        $this->assertSame($expected, $tester->execute($input, ['interactive' => false]), $tester->getDisplay());
        $this->refreshContainer();
        return $tester;
    }

    /**
     * Makes the sync directory match the active configuration.
     */
    protected function exportConfig(): void
    {
        $this->copyConfig($this->container->get('config.storage'), $this->container->get('config.storage.sync'));
    }

    /**
     * @return string[]
     */
    protected function pending(): array
    {
        $executed = $this->container->get('keyvalue')->get('deploy_hook')->get('existing_updates', []);
        return array_diff(['woot_deploy_a', 'woot_deploy_batch', 'woot_deploy_failing'], $executed);
    }
}
