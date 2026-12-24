<?php

/**
 * @file
 * An update recording how it runs, for tests/functional/UpdatedbTest.php.
 */

declare(strict_types=1);

/**
 * Records the process and the container that the update runs with.
 */
function drush_empty_module_update_8002(): void
{
    \Drupal::state()->set('drush_empty_module.environment', [
        'pid' => getmypid(),
        'cache_factory' => \Drupal::service('cache_factory')::class,
        'maintenance_mode' => defined('MAINTENANCE_MODE') ? MAINTENANCE_MODE : null,
        // Commands that an update starts must not inherit the variable.
        'inherited' => getenv('DRUSH_UPDATE_CONTAINER') !== false || isset($_ENV['DRUSH_UPDATE_CONTAINER']),
        'cached' => \Drupal::service('kernel')->getCachedContainerDefinition() !== null,
    ]);
}
