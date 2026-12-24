<?php

declare(strict_types=1);

namespace Unish\Functional;

use Drupal\Tests\BrowserTestBase;

/**
 * Base class for commands that start other processes, such as batch workers.
 *
 * Those processes have to boot the site under test, which the in-memory site of
 * a kernel test does not allow. Core's BrowserTestBase installs a real one. No
 * test makes a request, so neither a web server nor a browser is needed.
 */
abstract class FunctionalTestBase extends BrowserTestBase
{
    protected $defaultTheme = 'stark';

    protected $profile = 'testing';

    /**
     * {@inheritdoc}
     */
    protected function prepareEnvironment()
    {
        // Core unsets this global, which holds Drush's service provider.
        // See src/Doctor/autoload_file.php.
        $providers = $GLOBALS['conf']['container_service_providers'];
        parent::prepareEnvironment();
        $GLOBALS['conf']['container_service_providers'] = $providers;
    }

    /**
     * {@inheritdoc}
     */
    protected function initMink()
    {
        // No browser.
    }

    /**
     * Takes over the container of a kernel that a command or worker changed.
     */
    protected function refreshContainer(): void
    {
        $this->container = $this->kernel->getContainer();
    }

    /**
     * Asserts that no batch is left in the database or in this process.
     */
    protected function assertBatchRemoved(): void
    {
        $this->assertEmpty(batch_get());
        $database = $this->container->get('database');
        $this->assertSame(0, (int) $database->select('batch')->countQuery()->execute()->fetchField());
        $this->assertSame(0, (int) $database->select('queue')->condition('name', 'drupal_batch:%', 'LIKE')->countQuery()->execute()->fetchField());
    }
}
