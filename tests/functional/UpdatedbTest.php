<?php

declare(strict_types=1);

namespace Unish\Functional;

use Drupal\Core\Update\UpdateCacheBackendFactory;
use Drupal\Core\Update\UpdateHookRegistry;
use Drupal\Core\Update\UpdateRegistry;
use Drush\Doctor\Commands\updatedb\UpdatedbCommand;
use Drush\Doctor\Commands\updatedb\UpdatedbStatusCommand;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Tests updatedb runs that apply updates, which happens in batch workers.
 *
 * drush_empty_module ships drush_empty_module_update_8001(); its schema
 * version is set to 8000 so that update is pending. Other updates come from
 * fixture files, see loadFixtures().
 */
#[Group('commands')]
#[RunTestsInSeparateProcesses]
#[CoversClass(UpdatedbCommand::class)]
class UpdatedbTest extends FunctionalTestBase
{
    protected static $modules = ['drush_empty_module'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->hookRegistry()->setInstalledVersion('drush_empty_module', 8000);
    }

    public function testUpdatedb(): void
    {
        $this->loadFixtures('updatedb_post_update');

        $tester = $this->updatedb();
        $display = $tester->getDisplay();
        $this->assertSame(Command::SUCCESS, $tester->getStatusCode(), $display);
        $needles = [
            'Update started: drush_empty_module_update_8001',
            'The update ran',
            'Update completed: drush_empty_module_update_8001',
            'Update started: drush_empty_module_post_update_fixture',
            'The post update ran',
            'Update completed: drush_empty_module_post_update_fixture',
            'Finished performing updates.',
        ];
        foreach ($needles as $needle) {
            $this->assertStringContainsString($needle, $display);
        }
        $this->assertSame(8001, $this->hookRegistry()->getInstalledVersion('drush_empty_module'));
        $this->assertNotContains('drush_empty_module_post_update_fixture', $this->postUpdateRegistry()->getPendingUpdateFunctions());
        $this->assertFalse((bool) $this->container->get('state')->get('system.maintenance_mode'));

        // Flushing caches in maintenance mode adds the maintenance theme to the
        // theme handler of this process, and with it that theme's post updates.
        $this->kernel->rebuildContainer();
        $status = new CommandTester(new UpdatedbStatusCommand($this->kernel));
        $this->assertSame(Command::SUCCESS, $status->execute([]));
        $this->assertStringContainsString('No database updates required.', $status->getDisplay());
    }

    /**
     * A multi-pass update, then an update that installs a module. The post
     * update and the cleanup that follow run on the rebuilt container.
     */
    public function testMultiPassAndModuleInstall(): void
    {
        $this->loadFixtures('updatedb_post_update', 'updatedb_multipass');

        $tester = $this->updatedb();
        $display = $tester->getDisplay();
        $this->assertSame(Command::SUCCESS, $tester->getStatusCode(), $display);
        foreach (['Fixture pass 1 of 3', 'Fixture pass 2 of 3', 'Fixture pass 3 of 3', 'Update started: drush_empty_module_update_8002'] as $once) {
            $this->assertSame(1, substr_count($display, $once), $display);
        }
        $this->assertStringContainsString('Fixture installed help', $display);
        $this->assertStringContainsString('Update completed: drush_empty_module_post_update_fixture', $display);
        $this->assertSame(8003, $this->hookRegistry()->getInstalledVersion('drush_empty_module'));
        $this->assertTrue($this->container->get('module_handler')->moduleExists('help'));
    }

    public function testFailedUpdate(): void
    {
        $this->loadFixtures('updatedb_post_update', 'updatedb_failing');

        $tester = $this->updatedb();
        $display = $tester->getDisplay();
        $this->assertSame(Command::FAILURE, $tester->getStatusCode(), $display);
        $needles = [
            'Update completed: drush_empty_module_update_8001',
            'Fixture failure in drush_empty_module_update_8002',
            'Update failed: drush_empty_module_update_8002',
            'Skipped drush_empty_module_post_update_fixture',
            'Update aborted by: drush_empty_module_update_8002',
        ];
        foreach ($needles as $needle) {
            $this->assertStringContainsString($needle, $display);
        }
        $this->assertSame(8001, $this->hookRegistry()->getInstalledVersion('drush_empty_module'));
        $this->assertContains('drush_empty_module_post_update_fixture', $this->postUpdateRegistry()->getPendingUpdateFunctions());
        $this->assertFalse((bool) $this->container->get('state')->get('system.maintenance_mode'));
    }

    public function testFailedBatchedUpdate(): void
    {
        $this->loadFixtures('updatedb_failing_batched');

        $tester = $this->updatedb();
        $display = $tester->getDisplay();
        $this->assertSame(Command::FAILURE, $tester->getStatusCode(), $display);
        // The message of the pass that succeeded is not repeated on failure.
        $this->assertSame(1, substr_count($display, 'Fixture pass 1 message'), $display);
        $this->assertStringContainsString('Fixture failure on pass 2', $display);
        $this->assertStringContainsString('Update failed: drush_empty_module_update_8002', $display);
        // A skipped update is not announced as started.
        $this->assertStringContainsString('Skipped drush_empty_module_update_8003', $display);
        $this->assertStringNotContainsString('Update started: drush_empty_module_update_8003', $display);
        $this->assertSame(8001, $this->hookRegistry()->getInstalledVersion('drush_empty_module'));
    }

    public function testUpdateThrowingError(): void
    {
        $this->loadFixtures('updatedb_error');

        $tester = $this->updatedb();
        $display = $tester->getDisplay();
        $this->assertSame(Command::FAILURE, $tester->getStatusCode(), $display);
        $this->assertStringContainsString('Fixture error in drush_empty_module_update_8002', $display);
        $this->assertStringContainsString('Update failed: drush_empty_module_update_8002', $display);
        $this->assertStringNotContainsString('Skipped drush_empty_module_update_8002', $display);
        $this->assertStringContainsString('Update aborted by: drush_empty_module_update_8002', $display);
        $this->assertSame(8001, $this->hookRegistry()->getInstalledVersion('drush_empty_module'));
    }

    /**
     * A fatal error ends the worker process, not the command.
     */
    public function testFatalError(): void
    {
        $this->loadFixtures('updatedb_exit');

        $tester = $this->updatedb();
        $display = $tester->getDisplay();
        $this->assertSame(Command::FAILURE, $tester->getStatusCode(), $display);
        $this->assertStringContainsString('Update completed: drush_empty_module_update_8001', $display);
        $this->assertStringContainsString('The updates were not completed because a worker process failed.', $display);
        $this->assertSame(8001, $this->hookRegistry()->getInstalledVersion('drush_empty_module'));
        $this->assertFalse((bool) $this->container->get('state')->get('system.maintenance_mode'));
        $this->assertBatchRemoved();
    }

    /**
     * Updates run in another process, with the container of update.php, which
     * must not end up in the cache that the site uses.
     */
    public function testEnvironment(): void
    {
        $this->loadFixtures('updatedb_environment');

        $tester = $this->updatedb();
        $this->assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        $environment = $this->container->get('state')->get('drush_empty_module.environment');
        $this->assertNotSame(getmypid(), $environment['pid']);
        $this->assertSame(UpdateCacheBackendFactory::class, $environment['cache_factory']);
        $this->assertSame('update', $environment['maintenance_mode']);
        $this->assertFalse($environment['inherited']);
        $this->assertFalse($environment['cached']);
        $this->assertNotInstanceOf(UpdateCacheBackendFactory::class, $this->container->get('cache_factory'));
        $this->assertBatchRemoved();
    }

    /**
     * Loads files with update functions, here and in the batch workers.
     *
     * The registries discover updates by scanning defined functions.
     */
    protected function loadFixtures(string ...$names): void
    {
        $files = array_map(static fn(string $name): string => dirname(__DIR__) . "/kernel/resources/$name.php", $names);
        foreach ($files as $file) {
            require_once $file;
        }
        // The hook registry scans once, which it may have done before.
        $this->kernel->rebuildContainer();
        $this->refreshContainer();
        // Read by drush_empty_module.install in the workers.
        $_ENV['UNISH_UPDATE_FIXTURES'] = implode(PATH_SEPARATOR, $files);
    }

    protected function updatedb(): CommandTester
    {
        $tester = new CommandTester(new UpdatedbCommand($this->kernel));
        $tester->execute([], ['interactive' => false]);
        $this->refreshContainer();
        return $tester;
    }

    protected function hookRegistry(): UpdateHookRegistry
    {
        return $this->container->get('update.update_hook_registry');
    }

    protected function postUpdateRegistry(): UpdateRegistry
    {
        return $this->container->get('update.post_update_registry');
    }
}
