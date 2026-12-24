<?php

declare(strict_types=1);

namespace Unish\Functional;

use Drupal\Core\Batch\BatchSupervisor;
use Drush\Commands\user\UserCancelCommand;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Tests user:cancel, which cancels accounts in batch workers.
 */
#[Group('commands')]
#[RunTestsInSeparateProcesses]
#[CoversClass(UserCancelCommand::class)]
class UserCancelTest extends FunctionalTestBase
{
    protected static $modules = ['user'];

    public function testCancel(): void
    {
        $storage = $this->container->get('entity_type.manager')->getStorage('user');
        $deleted = [$this->drupalCreateUser([], 'alice'), $this->drupalCreateUser([], 'bob')];
        $blocked = $this->drupalCreateUser([], 'carol');

        $tester = $this->cancel(['names' => 'alice,bob', '--delete-content' => true]);
        $this->assertStringContainsString('All content created by alice will be deleted.', $tester->getDisplay());
        foreach ($deleted as $account) {
            $this->assertNull($storage->load($account->id()), $tester->getDisplay());
        }
        $this->assertBatchRemoved();

        $this->cancel(['names' => 'carol']);
        $this->assertTrue($storage->load($blocked->id())->isBlocked());
    }

    protected function cancel(array $input): CommandTester
    {
        $tester = new CommandTester(new UserCancelCommand(
            $this->container->get('entity_type.manager'),
            $this->container->get('logger.channel.default'),
            $this->container->get(BatchSupervisor::class),
        ));
        $this->assertSame(Command::SUCCESS, $tester->execute($input, ['interactive' => false]), $tester->getDisplay());
        return $tester;
    }
}
