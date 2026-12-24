<?php

declare(strict_types=1);

namespace Unish\Functional;

use Drupal\Core\Config\ConfigImporterFactory;
use Drupal\language\Entity\ConfigurableLanguage;
use Drush\Doctor\Commands\config\ConfigImportCommand;
use Drush\Doctor\Commands\ex\ExtensionInstallCommand;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Tests that Drush's copies of core commands run the batches they cause.
 *
 * With a translatable language, Locale defines a batch to update configuration
 * translations when a module is installed. Based on core's tests in merge
 * request 18334.
 */
#[Group('commands')]
#[RunTestsInSeparateProcesses]
#[CoversClass(ConfigImportCommand::class)]
#[CoversClass(ExtensionInstallCommand::class)]
class LocaleBatchTest extends FunctionalTestBase
{
    protected static $modules = ['locale'];

    protected function setUp(): void
    {
        parent::setUp();
        ConfigurableLanguage::createFromLangcode('de')->save();
        $this->config('locale.settings')->set('translation.import_enabled', false)->save();
        $this->rebuildContainer();
    }

    public function testExtensionInstall(): void
    {
        $tester = new CommandTester(new ExtensionInstallCommand(
            $this->container->get('module_installer'),
            $this->container->get('theme_installer'),
            $this->container->get('extension.list.module'),
            $this->container->get('extension.list.theme'),
            $this->container->get('messenger'),
        ));
        $this->assertSame(Command::SUCCESS, $tester->execute(['extensions' => 'automated_cron']), $tester->getDisplay());
        // The message of the batch's finished callback.
        $this->assertStringContainsString('configuration objects', $tester->getDisplay());
        $this->assertStringContainsString('Successfully installed 1 module', $tester->getDisplay());
        $this->refreshContainer();
        $this->assertBatchRemoved();
    }

    public function testConfigImport(): void
    {
        // Export a site that has automated_cron, then uninstall it.
        $this->container->get('module_installer')->install(['automated_cron']);
        $this->rebuildContainer();
        $this->copyConfig($this->container->get('config.storage'), $this->container->get('config.storage.sync'));
        $this->container->get('module_installer')->uninstall(['automated_cron']);
        $this->rebuildContainer();
        $batch = &batch_get();
        $batch = [];

        $tester = new CommandTester(new ConfigImportCommand(
            $this->container->get('config.storage'),
            $this->container->get('config.storage.sync'),
            $this->container->get('config.import_transformer'),
            $this->container->get(ConfigImporterFactory::class),
        ));
        $this->assertSame(Command::SUCCESS, $tester->execute(['--yes' => true]), $tester->getDisplay());
        $this->assertStringContainsString('configuration objects', $tester->getDisplay());
        $this->assertStringContainsString('The configuration was imported successfully.', $tester->getDisplay());
        $this->refreshContainer();
        $this->assertBatchRemoved();
    }
}
