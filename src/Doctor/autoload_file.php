<?php

use Drupal\Core\Update\UpdateServiceProvider;
use Drush\Doctor\DoctorServiceProvider;

// This allows php code to add service providers to Drupal core since Drupal 8.
$GLOBALS['conf']['container_service_providers']['DrushServiceProvider'] = DoctorServiceProvider::class;

// The batch workers of updatedb run with the container that update.php uses.
// Its provider has to be known before Drupal boots, because the standard
// container may not compile until the updates have run. Unset the variable, so
// that commands which an update starts get the standard container.
// @see \Drush\Doctor\Commands\updatedb\UpdatedbCommand::runUpdates()
if (PHP_SAPI === 'cli' && getenv('DRUSH_UPDATE_CONTAINER')) {
    $GLOBALS['conf']['container_service_providers']['drush_updatedb'] = UpdateServiceProvider::class;
    putenv('DRUSH_UPDATE_CONTAINER');
    unset($_ENV['DRUSH_UPDATE_CONTAINER'], $_SERVER['DRUSH_UPDATE_CONTAINER']);
}

// Classes that older versions of Drupal core lack. OutputFormat ships with
// 12.1, the batch classes are added by core merge request 18334. This loader is
// appended, so it is only asked when Composer cannot find the class in core.
spl_autoload_register(static function (string $class): void {
    $file = match ($class) {
        'Drupal\Core\Command\OutputFormat' => 'OutputFormat.php',
        'Drupal\Core\Batch\BatchSupervisor' => 'BatchSupervisor.php',
        'Drupal\Core\Batch\BatchWorker' => 'BatchWorker.php',
        'Drupal\Core\Batch\Command\BatchProcessCommand' => 'BatchProcessCommand.php',
        'Drupal\Core\Batch\TokenlessBatchStorageInterface' => 'TokenlessBatchStorageInterface.php',
        default => null,
    };
    if ($file) {
        require __DIR__ . '/../../src-drupal-compatibility/' . $file;
    }
});
