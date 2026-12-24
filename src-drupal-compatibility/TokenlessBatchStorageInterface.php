<?php

declare(strict_types=1);

namespace Drupal\Core\Batch;

/**
 * Defines a batch storage that can load a batch without its session token.
 *
 * A copy of the interface that core merge request 18334 adds.
 *
 * BatchStorageInterface::load() only returns a batch to the session that
 * created it, which keeps a visitor from processing the batch of another one.
 * On the command line a batch is processed by other processes than the one that
 * created it, and those do not share a session.
 */
interface TokenlessBatchStorageInterface
{
    /**
     * Loads a batch, whichever session created it.
     *
     * Only use this where the caller is trusted with every batch, as on the
     * command line. Never use it with a batch ID that comes from a request.
     *
     * @param int $id
     *   The ID of the batch to load.
     *
     * @return array|false
     *   An array representing the batch, or FALSE if no batch was found.
     */
    public function loadWithoutToken(int $id): array|false;
}
