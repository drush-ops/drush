<?php

declare(strict_types=1);

namespace Drush\Commands\user;

use Drupal\Core\Batch\BatchSupervisor;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * @internal
 */
#[AsCommand(
    name: self::NAME,
    description: 'Block or delete user account(s) with the specified name(s).',
    aliases: ['ucan', 'user-cancel'],
    usages: [
        'user:cancel alice',
        'user:cancel --delete-content alice',
        'user:cancel --reassign-content --uid=12',
    ],
)]
class UserCancelCommand
{
    use UserTrait;

    public const string NAME = 'user:cancel';

    public function __construct(
        protected EntityTypeManagerInterface $entityTypeManager,
        protected LoggerInterface $logger,
        protected BatchSupervisor $batchSupervisor,
    ) {
    }

    public function __invoke(
        InputInterface $input,
        OutputInterface $output,
        #[Argument('A comma delimited list of user names.')]
        string $names = '',
        #[Option('A comma delimited list of user ids to lookup (an alternative to names).')]
        ?string $uid = null,
        #[Option('A comma delimited list of emails to lookup (an alternative to names).')]
        ?string $mail = null,
        #[Option('Delete the user and make its content belong to the anonymous user.')]
        bool $reassignContent = false,
        #[Option('Delete the user, and delete all content created by that user.')]
        bool $deleteContent = false,
    ): int {
        $io = new SymfonyStyle($input, $output);
        $method = $deleteContent ? 'user_cancel_delete' : ($reassignContent ? 'user_cancel_reassign' : 'user_cancel_block');
        foreach ($this->getAccounts($names, $uid, $mail) as $account) {
            if ($deleteContent) {
                $io->warning((string) $this->t('All content created by @name will be deleted.', ['@name' => $account->getAccountName()]));
            } elseif ($reassignContent) {
                $io->warning((string) $this->t('All content created by @name will be assigned to anonymous user.', ['@name' => $account->getAccountName()]));
            }
            if (!$io->confirm((string) $this->t('Cancel user account?'))) {
                continue;
            }
            // user_cancel() defines a batch, which runs in worker processes.
            // Drupal logs a message for us.
            user_cancel([], (int) $account->id(), $method);
            $success = $this->batchSupervisor->run($output);
            // This process still holds the account as it was.
            $this->entityTypeManager->getStorage('user')->resetCache([$account->id()]);
            if (!$success) {
                $io->error((string) $this->t('The account @name was not cancelled completely.', ['@name' => $account->getAccountName()]));
                return Command::FAILURE;
            }
        }

        return Command::SUCCESS;
    }
}
