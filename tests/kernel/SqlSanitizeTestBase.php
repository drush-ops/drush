<?php

declare(strict_types=1);

namespace Unish;

use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\KernelTests\KernelTestBase;
use Drupal\user\Entity\Role;
use Drupal\user\Entity\User;
use Drush\Doctor\Commands\sql\SanitizeCommand;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\ApplicationTester;

/**
 * Shared setup for the sql:sanitize kernel tests.
 *
 * The subscribers add the options and do the work on console events, so the
 * command runs through an Application that has the container's command
 * loader and event dispatcher, as dr does.
 */
abstract class SqlSanitizeTestBase extends KernelTestBase
{
    protected static $modules = ['system', 'user', 'field', 'text', 'filter'];

    /**
     * The uids of the two accounts. Serial values differ between drivers.
     */
    protected int $joe;
    protected int $ed;

    protected function setUpEnvironment(): void
    {
        $this->installEntitySchema('user');
        // Deleting an account cleans up users_data.
        $this->installSchema('user', ['users_data']);
        $this->installConfig(['system', 'user']);

        foreach (['field_bio' => 'text_long', 'field_nickname' => 'string', 'field_alt_mail' => 'email'] as $name => $type) {
            FieldStorageConfig::create(['field_name' => $name, 'entity_type' => 'user', 'type' => $type])->save();
            FieldConfig::create(['field_name' => $name, 'entity_type' => 'user', 'bundle' => 'user'])->save();
        }
        Role::create(['id' => 'editor', 'label' => 'Editor'])->save();

        // uid 0, as on an installed site.
        User::create(['uid' => 0, 'name' => '', 'status' => 0])->save();
    }

    /**
     * Every test method sanitizes accounts of its own.
     */
    protected function setUp(): void
    {
        parent::setUp();
        $this->joe = $this->createAccount('joe user', 'joe@example.com');
        $this->ed = $this->createAccount('ed', 'ed@example.com', ['editor']);
    }

    protected function resetEnvironment(): void
    {
        parent::resetEnvironment();
        $storage = $this->container->get('entity_type.manager')->getStorage('user');
        $storage->delete($storage->loadMultiple([$this->joe, $this->ed]));
    }

    /**
     * Runs sql:sanitize the way dr does.
     *
     * @param string[] $inputs
     */
    protected function sanitize(array $options = [], bool $interactive = false, array $inputs = [], int $expected = Command::SUCCESS): ApplicationTester
    {
        $tester = new ApplicationTester($this->application());
        $tester->setInputs($inputs);
        $code = $tester->run(['command' => SanitizeCommand::NAME] + $options, ['interactive' => $interactive]);
        $this->assertSame($expected, $code, $tester->getDisplay());
        return $tester;
    }

    protected function application(): Application
    {
        $application = new Application();
        $application->setAutoExit(false);
        $application->setCommandLoader($this->container->get('console.command_loader'));
        $application->setDispatcher($this->container->get('event_dispatcher'));
        return $application;
    }

    /**
     * @param string[] $roles
     */
    protected function createAccount(string $name, string $mail, array $roles = []): int
    {
        $account = User::create([
            'name' => $name,
            'mail' => $mail,
            'init' => $mail,
            'pass' => 'secret',
            'status' => 1,
            'roles' => $roles,
            'field_bio' => 'Private bio',
            'field_nickname' => 'Joey',
            'field_alt_mail' => 'private@example.com',
        ]);
        $account->save();
        return (int) $account->id();
    }

    protected function account(int $uid): User
    {
        return $this->container->get('entity_type.manager')->getStorage('user')->loadUnchanged($uid);
    }

    protected function passwordMatches(User $account, string $password): bool
    {
        return $this->container->get('password')->check($password, $account->getPassword());
    }
}
