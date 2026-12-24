<?php

/**
 * @file
 * An update ending the process, for tests/functional/UpdatedbTest.php.
 */

declare(strict_types=1);

/**
 * Ends the process, as a fatal error does.
 */
function drush_empty_module_update_8002(): never
{
    exit(255);
}
