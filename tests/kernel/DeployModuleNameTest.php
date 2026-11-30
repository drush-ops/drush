<?php

declare(strict_types=1);

namespace Unish;

use Drupal\KernelTests\KernelTestBase;
use Drupal\TestTools\Attribute\ShareEnvironment;
use Drush\Doctor\Commands\deploy\DeployHookCommand;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Tests deploy:hook with a module whose name contains _deploy.
 *
 * A class of its own, because woot_deploy replaces the woot module that
 * DeployTest runs with.
 */
#[Group('commands')]
#[RunTestsInSeparateProcesses]
#[ShareEnvironment]
#[CoversClass(DeployHookCommand::class)]
class DeployModuleNameTest extends KernelTestBase
{
    protected static $modules = ['system', 'user', 'woot_deploy'];

    protected function resetEnvironment(): void
    {
        parent::resetEnvironment();
        $this->container->get('keyvalue')->get('deploy_hook')->deleteAll();
    }

    public function testModuleNameContainingDeploy(): void
    {
        $display = $this->deployHook();
        $this->assertStringContainsString('This is the update message from woot_deploy_deploy_function', $display);
        $this->assertStringContainsString('Deploy hook completed: woot_deploy_deploy_function', $display);
        $this->assertStringContainsString('No pending deploy hooks.', $this->deployHook());
    }

    protected function deployHook(): string
    {
        $tester = new CommandTester(new DeployHookCommand($this->container->get('kernel')));
        $this->assertSame(Command::SUCCESS, $tester->execute([], ['interactive' => false]), $tester->getDisplay());
        return $tester->getDisplay();
    }
}
