<?php

declare(strict_types=1);

namespace Unish;

use Drupal\TestTools\Attribute\ShareEnvironment;
use Drush\Doctor\Commands\sql\SanitizeCommand;
use Drush\EventSubscriber\sanitize\SanitizeSessionsSubscriber;
use Drush\EventSubscriber\sanitize\SanitizeUserFieldsSubscriber;
use Drush\EventSubscriber\sanitize\SanitizeUserTableSubscriber;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\ApplicationTester;

/**
 * Tests sql:sanitize and the subscribers that need no optional module.
 */
#[Group('commands')]
#[RunTestsInSeparateProcesses]
#[ShareEnvironment]
#[CoversClass(SanitizeCommand::class)]
#[CoversClass(SanitizeSessionsSubscriber::class)]
#[CoversClass(SanitizeUserFieldsSubscriber::class)]
#[CoversClass(SanitizeUserTableSubscriber::class)]
class SqlSanitizeTest extends SqlSanitizeTestBase
{
    protected function resetEnvironment(): void
    {
        parent::resetEnvironment();
        // Remove the table that ::createSessionsTable() added.
        $schema = $this->container->get('database')->schema();
        if ($schema->tableExists('sessions')) {
            $schema->dropTable('sessions');
        }
    }

    public function testSummaryAndDefaults(): void
    {
        $tester = $this->sanitize();
        $display = $tester->getDisplay();
        $this->assertStringContainsString('The following operations will be performed:', $display);
        foreach (['Sanitize user passwords.', 'Sanitize user emails.', 'Sanitize text fields associated with users.'] as $line) {
            $this->assertStringContainsString("* $line", $display);
        }
        // No such table, no ignored roles, and no comment module.
        $this->assertStringNotContainsString('Truncate sessions table.', $display);
        $this->assertStringNotContainsString('Preserve user emails', $display);
        $this->assertStringNotContainsString('comment', $display);
        $this->assertStringContainsString('User passwords sanitized.', $display);
        $this->assertStringContainsString('user__field_bio table sanitized.', $display);

        $anonymous = $this->account(0);
        $this->assertNull($anonymous->getEmail());
        $this->assertNull($anonymous->getPassword());

        foreach ([$this->joe => 'joe user', $this->ed => 'ed'] as $uid => $name) {
            $account = $this->account($uid);
            $this->assertSame($name, $account->getAccountName());
            $this->assertSame("user+$uid@localhost.localdomain", $account->getEmail());
            $this->assertSame("user+$uid@localhost.localdomain", $account->getInitialEmail());
            $this->assertFalse($this->passwordMatches($account, 'secret'));
            $this->assertNotSame('Private bio', $account->get('field_bio')->value);
            $this->assertNotSame('Joey', $account->get('field_nickname')->value);
            $this->assertNotSame('private@example.com', $account->get('field_alt_mail')->value);
        }
    }

    public function testAbort(): void
    {
        $this->createSessionsTable();
        $tester = $this->sanitize([], interactive: true, inputs: ['no'], expected: Command::FAILURE);
        $this->assertStringContainsString('Do you want to sanitize the current database?', $tester->getDisplay());
        $this->assertStringNotContainsString('sanitized.', $tester->getDisplay());

        $account = $this->account($this->joe);
        $this->assertSame('joe@example.com', $account->getEmail());
        $this->assertTrue($this->passwordMatches($account, 'secret'));
        $this->assertSame('Private bio', $account->get('field_bio')->value);
        $this->assertSame(1, $this->countSessions());
    }

    public function testConfirm(): void
    {
        $this->sanitize([], interactive: true, inputs: ['yes']);
        $this->assertSame("user+{$this->joe}@localhost.localdomain", $this->account($this->joe)->getEmail());
    }

    public function testKeepEmailAndPassword(): void
    {
        $tester = $this->sanitize(['--sanitize-email' => 'no', '--sanitize-password' => 'no']);
        $this->assertStringNotContainsString('Sanitize user passwords.', $tester->getDisplay());
        $this->assertStringNotContainsString('Sanitize user emails.', $tester->getDisplay());
        $this->assertStringContainsString('Sanitize text fields associated with users.', $tester->getDisplay());

        $account = $this->account($this->joe);
        $this->assertSame('joe@example.com', $account->getEmail());
        $this->assertTrue($this->passwordMatches($account, 'secret'));
        // The other sanitizers still ran.
        $this->assertNotSame('Private bio', $account->get('field_bio')->value);
    }

    public function testKeepEmailOnly(): void
    {
        $this->sanitize(['--sanitize-email' => 'no']);
        $account = $this->account($this->joe);
        $this->assertSame('joe@example.com', $account->getEmail());
        $this->assertFalse($this->passwordMatches($account, 'secret'));
    }

    public function testFixedEmailAndPassword(): void
    {
        $this->sanitize(['--sanitize-email' => 'user@mysite.org', '--sanitize-password' => 'known']);
        foreach ([$this->joe, $this->ed] as $uid) {
            $account = $this->account($uid);
            $this->assertSame('user@mysite.org', $account->getEmail());
            $this->assertTrue($this->passwordMatches($account, 'known'));
        }
    }

    public function testEmailPattern(): void
    {
        // Every replacement pattern, and a quote in the literal part.
        $this->sanitize(['--sanitize-email' => "%uid-%name-%mail+o'neil@test.invalid"]);
        $this->assertSame("{$this->joe}-joe_user-joe_example.com+o'neil@test.invalid", $this->account($this->joe)->getEmail());
        $this->assertSame("{$this->joe}-joe_user-joe_example.com+o'neil@test.invalid", $this->account($this->joe)->getInitialEmail());
        $this->assertSame("{$this->ed}-ed-ed_example.com+o'neil@test.invalid", $this->account($this->ed)->getEmail());
    }

    public function testIgnoredRoles(): void
    {
        $tester = $this->sanitize(['--ignored-roles' => 'missing, editor']);
        $this->assertStringContainsString('Preserve user emails and passwords for the specified roles.', $tester->getDisplay());
        $this->assertStringContainsString('User emails and passwords for the specified roles preserved.', $tester->getDisplay());

        $editor = $this->account($this->ed);
        $this->assertSame('ed@example.com', $editor->getEmail());
        $this->assertTrue($this->passwordMatches($editor, 'secret'));

        $other = $this->account($this->joe);
        $this->assertSame("user+{$this->joe}@localhost.localdomain", $other->getEmail());
        $this->assertFalse($this->passwordMatches($other, 'secret'));
    }

    public function testSessions(): void
    {
        $this->createSessionsTable();
        $tester = $this->sanitize();
        $this->assertStringContainsString('* Truncate sessions table.', $tester->getDisplay());
        $this->assertStringContainsString('Sessions table truncated.', $tester->getDisplay());
        $this->assertSame(0, $this->countSessions());
    }

    public function testAllowlistFields(): void
    {
        $tester = $this->sanitize(['--allowlist-fields' => 'field_nickname,field_alt_mail']);
        $this->assertStringContainsString('user__field_bio table sanitized.', $tester->getDisplay());
        $this->assertStringNotContainsString('user__field_nickname', $tester->getDisplay());

        $account = $this->account($this->joe);
        $this->assertSame('Joey', $account->get('field_nickname')->value);
        $this->assertSame('private@example.com', $account->get('field_alt_mail')->value);
        $this->assertNotSame('Private bio', $account->get('field_bio')->value);

        $tester = $this->sanitize(['--allowlist-fields' => 'field_nickname,field_alt_mail,field_bio']);
        $this->assertStringContainsString('No text fields for users need sanitizing.', $tester->getDisplay());
    }

    /**
     * Subscribers add their options whichever command runs, so help has them.
     */
    public function testHelp(): void
    {
        $tester = new ApplicationTester($this->application());
        $tester->run(['command' => SanitizeCommand::NAME, '--help' => true]);
        $tester->assertCommandIsSuccessful();
        foreach (['--sanitize-email=SANITIZE-EMAIL', '--sanitize-password', '--ignored-roles', '--allowlist-fields'] as $option) {
            $this->assertStringContainsString($option, $tester->getDisplay());
        }
        $this->assertStringContainsString('[default: "user+%uid@localhost.localdomain"]', $tester->getDisplay());

        // Nothing was sanitized.
        $this->assertSame('joe@example.com', $this->account($this->joe)->getEmail());

        $tester = new ApplicationTester($this->application());
        $this->assertSame(Command::FAILURE, $tester->run(['command' => SanitizeCommand::NAME, '--no-such-option' => true]));
    }

    protected function createSessionsTable(): void
    {
        $database = $this->container->get('database');
        $database->schema()->createTable('sessions', [
            'fields' => ['sid' => ['type' => 'varchar_ascii', 'length' => 128, 'not null' => true]],
            'primary key' => ['sid'],
        ]);
        $database->insert('sessions')->fields(['sid' => 'abc'])->execute();
    }

    protected function countSessions(): int
    {
        return (int) $this->container->get('database')->select('sessions')->countQuery()->execute()->fetchField();
    }
}
