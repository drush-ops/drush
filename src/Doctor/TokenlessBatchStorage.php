<?php

declare(strict_types=1);

namespace Drush\Doctor;

use Drupal\Core\Batch\BatchStorage;
use Drupal\Core\Batch\BatchStorageInterface;
use Drupal\Core\Batch\TokenlessBatchStorageInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\ProxyClass\Batch\BatchStorage as BatchStorageProxy;

/**
 * Lets the batch worker load a batch from a core BatchStorage.
 *
 * Core merge request 18334 adds loadWithoutToken() to BatchStorage itself. Until
 * then this wraps the site's storage for BatchWorker only. Registered by
 * DoctorServiceProvider when core does not provide the batch runner. Remove it
 * together with the batch classes in src-drupal-compatibility/.
 *
 * @internal
 */
final class TokenlessBatchStorage implements BatchStorageInterface, TokenlessBatchStorageInterface
{
    public function __construct(
        private readonly BatchStorageInterface $storage,
        private readonly Connection $connection,
    ) {
    }

    public function loadWithoutToken(int $id): array|false
    {
        if ($this->storage instanceof TokenlessBatchStorageInterface) {
            return $this->storage->loadWithoutToken($id);
        }
        if (!$this->storage instanceof BatchStorage && !$this->storage instanceof BatchStorageProxy) {
            throw new \LogicException(sprintf('The batch storage has to implement %s to process a batch on the command line.', TokenlessBatchStorageInterface::class));
        }
        // The supervisor stored the batch, so the table exists.
        $batch = $this->connection->select(BatchStorage::TABLE_NAME, 'b')
            ->fields('b', ['batch'])
            ->condition('bid', $id)
            ->execute()
            ->fetchField();
        return $batch ? unserialize($batch) : false;
    }

    // @phpstan-ignore return.unusedType (core documents only array, but returns FALSE when there is no such batch)
    public function load($id): array|false
    {
        return $this->storage->load($id);
    }

    public function create(array $batch)
    {
        $this->storage->create($batch);
    }

    public function update(array $batch)
    {
        $this->storage->update($batch);
    }

    public function delete($id)
    {
        $this->storage->delete($id);
    }

    public function cleanup()
    {
        $this->storage->cleanup();
    }

    public function getId(): int
    {
        return $this->storage->getId();
    }
}
