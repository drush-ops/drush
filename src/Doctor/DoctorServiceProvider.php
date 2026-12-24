<?php

namespace Drush\Doctor;

use Drupal\Core\Batch\BatchSupervisor;
use Drupal\Core\Batch\BatchWorker;
use Drupal\Core\Batch\Command\BatchProcessCommand;
use Drupal\Core\Config\Command\ConfigExportCommand as CoreConfigExportCommand;
use Drupal\Core\Config\Command\ConfigImportCommand as CoreConfigImportCommand;
use Drupal\Core\Config\ConfigImporterFactory;
use Drupal\Core\Config\SyncFactory;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\DependencyInjection\ServiceProviderInterface;
use Drupal\Core\Extension\Command\ExtensionInstallCommand as CoreExtensionInstallCommand;
use Drupal\Core\Extension\Command\ExtensionUninstallCommand as CoreExtensionUninstallCommand;
use Drupal\Core\Extension\ModuleInstallerInterface;
use Drupal\Core\Image\Image;
use Drupal\Core\Update\DatabaseUpdate;
use Drush\Commands\cache\CacheRebuildCommand;
use Drush\Commands\cache\CacheTagsCommand;
use Drush\Commands\config\ConfigDeleteCommand;
use Drush\Commands\config\ConfigGetCommand;
use Drush\Commands\config\ConfigSetCommand;
use Drush\Commands\config\ConfigStatusCommand;
use Drush\Commands\core\BrowseCommand;
use Drush\Commands\core\ImageCommands;
use Drush\Commands\core\ImageDeriveCommand;
use Drush\Commands\core\ImageFlushCommand;
use Drush\Commands\core\JsonapiGetCommand;
use Drush\Commands\core\MkDocsCommand;
use Drush\Commands\core\PhpCommands;
use Drush\Commands\core\PhpEvalCommand;
use Drush\Commands\core\PhpScriptCommand;
use Drush\Commands\core\RouteCommand;
use Drush\Commands\core\WhyConfigCommand;
use Drush\Commands\core\WhyModuleCommand;
use Drush\Commands\core\WorkspacePublishCommand;
use Drush\Commands\entity\EntityDeleteCommand;
use Drush\Commands\entity\EntitySaveCommand;
use Drush\Commands\state\StateGetCommand;
use Drush\Commands\user\UserLoginCommand;
use Drush\Doctor\Commands\config\ConfigExportCommand;
use Drush\Doctor\Commands\config\ConfigImportCommand;
use Drush\Doctor\Commands\deploy\DeployCommand;
use Drush\Doctor\Commands\deploy\DeployHookCommand;
use Drush\Doctor\Commands\deploy\DeployHookStatusCommand;
use Drush\Doctor\Commands\deploy\DeployMarkCompleteCommand;
use Drush\Doctor\Commands\ex\ExtensionInstallCommand;
use Drush\Doctor\Commands\ex\ExtensionUninstallCommand;
use Drush\Doctor\Commands\maint\MaintDisableCommand;
use Drush\Doctor\Commands\maint\MaintEnableCommand;
use Drush\Doctor\Commands\maint\MaintStatusCommand;
use Drush\Doctor\Commands\sql\SanitizeCommand;
use Drush\Doctor\Commands\sql\SqlCliCommand;
use Drush\Doctor\Commands\sql\SqlConnectCommand;
use Drush\Doctor\Commands\sql\SqlDropCommand;
use Drush\Doctor\Commands\sql\SqlDumpCommand;
use Drush\Doctor\Commands\sql\SqlQueryCommand;
use Drush\Doctor\Commands\updatedb\UpdatedbCommand;
use Drush\Doctor\Commands\updatedb\UpdatedbStatusCommand;
use Drush\EventSubscriber\sanitize\SanitizeCommentsSubscriber;
use Drush\EventSubscriber\sanitize\SanitizeSessionsSubscriber;
use Drush\EventSubscriber\sanitize\SanitizeUserFieldsSubscriber;
use Drush\EventSubscriber\sanitize\SanitizeUserTableSubscriber;
use Grasmash\YamlCli\Command\GetValueCommand;
use Grasmash\YamlCli\Command\LintCommand;
use Grasmash\YamlCli\Command\UnsetKeyCommand;
use Grasmash\YamlCli\Command\UpdateKeyCommand;
use Grasmash\YamlCli\Command\UpdateValueCommand;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;

class DoctorServiceProvider implements ServiceProviderInterface
{
    public function register(ContainerBuilder $container): void
    {
        //
        $container->addAliases([LoggerInterface::class => 'logger.channel.default']);

        // Add Drush commands Drupal's container so that dr loads them.
        $modules = $container->getParameter('container.modules');
        $classes = self::getClassesEarly();
        if (isset($modules['system'])) {
            // Drupal is installed, so add classes that require it.
            $classes = array_merge($classes, self::getClassesStandard($modules));
            // Core merge request 18334 adds the batch runner. Look for the service,
            // because the autoloader falls back to Drush's copy of the class.
            if (!$container->hasDefinition(BatchSupervisor::class)) {
                self::registerBatchRunner($container);
                $classes[] = BatchProcessCommand::class;
            }
            // Core has its own config:export from 12.1. The copy needs the
            // SyncFactory service.
            if (!class_exists(CoreConfigExportCommand::class) && $container->hasDefinition(SyncFactory::class)) {
                $classes[] = ConfigExportCommand::class;
            }
            // Core has its own config:import from 12.1.
            if (!class_exists(CoreConfigImportCommand::class) && $container->hasDefinition(ConfigImporterFactory::class)) {
                $classes[] = ConfigImportCommand::class;
            }
            // Core has its own ex:install (alias pm:install) from 11.5. It is
            // discovered by a compiler pass that runs after this method, so
            // look for the class, not for a definition. The copy needs
            // getModulesToInstall().
            if (!class_exists(CoreExtensionInstallCommand::class) && (new \ReflectionClass(ModuleInstallerInterface::class))->hasMethod('getModulesToInstall')) {
                $classes[] = ExtensionInstallCommand::class;
            }
            // Core has its own ex:uninstall (alias pm:uninstall) from 12.1.
            if (!class_exists(CoreExtensionUninstallCommand::class)) {
                $classes[] = ExtensionUninstallCommand::class;
            }
            // Core merge request 17320 adds the maint commands to the system
            // module under the same class names. No core version has them yet.
            foreach ([MaintDisableCommand::class, MaintEnableCommand::class, MaintStatusCommand::class] as $copy) {
                if (!class_exists('Drupal\\system\\Command\\' . (new \ReflectionClass($copy))->getShortName())) {
                    $classes[] = $copy;
                }
            }
            // The dr-only updatedb commands need core's DatabaseUpdate (11.5+).
            if ($container->hasDefinition(DatabaseUpdate::class)) {
                $classes[] = UpdatedbCommand::class;
                $classes[] = UpdatedbStatusCommand::class;
                $classes[] = DeployCommand::class;
            }
        }

        // These definitions are further processed by AddConsoleCommandPass.
        foreach ($classes as $className) {
            $definition = (new Definition($className))
                ->setAutowired(true)
                ->setPublic(true)
                ->addTag('console.command');
            $container->setDefinition($className, $definition);
        }

        // Event subscribers. The ones for sql:sanitize do its work.
        foreach (isset($modules['system']) ? self::getSubscribers($modules) : [] as $className) {
            $definition = (new Definition($className))
                ->setAutowired(true)
                ->setPublic(true)
                ->addTag('event_subscriber');
            $container->setDefinition($className, $definition);
        }
    }

    /**
     * Registers the copy of core's batch runner in src-drupal-compatibility/.
     */
    private static function registerBatchRunner(ContainerBuilder $container): void
    {
        $container->setDefinition(BatchSupervisor::class, (new Definition(BatchSupervisor::class))
            ->setAutowired(true)
            ->setPublic(true));
        $container->setDefinition(TokenlessBatchStorage::class, (new Definition(TokenlessBatchStorage::class))
            ->setAutowired(true));
        $container->setDefinition(BatchWorker::class, (new Definition(BatchWorker::class))
            ->setAutowired(true)
            ->setArgument('$storage', new Reference(TokenlessBatchStorage::class)));
    }

    /**
     * @param array $modules
     *   The container.modules parameter, keyed by module name.
     */
    public static function getSubscribers(array $modules): array
    {
        $classes = [SanitizeSessionsSubscriber::class];
        // See the note about the user module in getClassesStandard().
        if (isset($modules['user'])) {
            $classes[] = SanitizeUserTableSubscriber::class;
            $classes[] = SanitizeUserFieldsSubscriber::class;
        }
        if (isset($modules['comment'])) {
            $classes[] = SanitizeCommentsSubscriber::class;
        }
        return $classes;
    }

    public static function getClassesEarly(): array
    {
        $core = [
            PhpEvalCommand::class,
            PhpScriptCommand::class,
        ];

        // Need settings.php and a reachable database, not an installed site.
        $sql = [
            SqlCliCommand::class,
            SqlConnectCommand::class,
            SqlDropCommand::class,
            SqlDumpCommand::class,
            SqlQueryCommand::class,
        ];

        return array_merge(
            $core,
            $sql,
        );
    }

    /**
     * @param array $modules
     *   The container.modules parameter, keyed by module name.
     */
    public static function getClassesStandard(array $modules): array
    {
        $core = [
            BrowseCommand::class,
            MkDocsCommand::class,
            RouteCommand::class,
            WhyConfigCommand::class,
            WhyModuleCommand::class,
        ];

        $config = [
            ConfigDeleteCommand::class,
            ConfigGetCommand::class,
            ConfigSetCommand::class,
            ConfigStatusCommand::class,
        ];

        $entity = [
            EntitySaveCommand::class,
            EntityDeleteCommand::class,
        ];

        $sql = [
            SanitizeCommand::class,
        ];

        $deploy = [
            DeployHookCommand::class,
            DeployHookStatusCommand::class,
            DeployMarkCompleteCommand::class,
        ];

        $classes = array_merge(
            $core,
            $config,
            $entity,
            $sql,
            $deploy,
            FindClasses::findClasses('Drush\\Commands\\cache'),
            FindClasses::findClasses('Drush\\Commands\\queue'),
            FindClasses::findClasses('Drush\\Commands\\state'),
        );

        // The user module cannot be uninstalled, but it is missing from the
        // container while site:install is still running and in kernel tests
        // that enable only system. Without this guard those containers fail
        // to compile, because the role commands autowire user services.
        if (isset($modules['user'])) {
            $classes = array_merge(
                $classes,
                FindClasses::findClasses('Drush\\Commands\\role'),
                FindClasses::findClasses('Drush\\Commands\\user'),
            );
        }

        // These commands need a module that is not always installed.
        if (isset($modules['dblog'])) {
            $classes = array_merge($classes, FindClasses::findClasses('Drush\\Commands\\watchdog'));
        }
        if (isset($modules['image'])) {
            $classes[] = ImageDeriveCommand::class;
            $classes[] = ImageFlushCommand::class;
        }
        if (isset($modules['jsonapi'])) {
            $classes[] = JsonapiGetCommand::class;
        }
        if (isset($modules['workspaces'])) {
            $classes[] = WorkspacePublishCommand::class;
        }

        $skip = [];
        return array_diff($classes, $skip);
    }
}
