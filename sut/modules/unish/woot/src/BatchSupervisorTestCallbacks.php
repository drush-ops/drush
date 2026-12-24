<?php

declare(strict_types=1);

namespace Drupal\woot;

/**
 * Batch callbacks for testing batches that run in worker processes.
 *
 * From core merge request 18334.
 */
class BatchSupervisorTestCallbacks {

    /**
     * The state key under which the 'finished' callback stores what it received.
     */
    public const string STATE_KEY = 'woot.supervisor';

    /**
     * Implements callback_batch_operation().
     *
     * Performs an operation in several steps, and records the process of each.
     */
    public static function multistep(int $steps, int $sleep, array &$context): void {
        $context['sandbox']['step'] = ($context['sandbox']['step'] ?? 0) + 1;
        // A worker only checks whether it has to stop once a second.
        usleep($sleep);
        $context['results']['steps'][] = $context['sandbox']['step'];
        $context['results']['processes'][] = getmypid();
        $context['message'] = sprintf('Step <em>%d</em>', $context['sandbox']['step']);
        $context['finished'] = $context['sandbox']['step'] / $steps;
    }

    /**
     * Implements callback_batch_operation().
     *
     * Writes to the output and sets a message.
     */
    public static function talk(array &$context): void {
        print "Printed by an operation\n";
        \Drupal::messenger()->addWarning('Warning from an <em>operation</em>');
        $context['results']['processes'][] = getmypid();
    }

    /**
     * Implements callback_batch_operation().
     *
     * Throws an exception.
     */
    public static function fail(): void {
        throw new \RuntimeException('Operation failure');
    }

    /**
     * Implements callback_batch_finished().
     */
    public static function finished(bool $success, array $results, array $operations, $elapsed): void {
        \Drupal::state()->set(static::STATE_KEY, [
            'success' => $success,
            'results' => $results,
            'operations' => count($operations),
        ]);
        \Drupal::messenger()->addStatus($success ? 'Batch finished' : 'Batch failed');
    }

}
