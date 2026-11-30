<?php

declare(strict_types=1);

namespace Unish;

use Drupal\TestTools\Attribute\ShareEnvironment;
use Drush\EventSubscriber\sanitize\SanitizeCommentsSubscriber;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the sql:sanitize subscriber that is registered once the comment
 * module is installed.
 *
 * A class of its own, because a class that shares its environment cannot
 * install a module for one test method.
 */
#[Group('commands')]
#[RunTestsInSeparateProcesses]
#[ShareEnvironment]
#[CoversClass(SanitizeCommentsSubscriber::class)]
class SqlSanitizeCommentsTest extends SqlSanitizeTestBase
{
    protected static $modules = ['system', 'user', 'field', 'text', 'filter', 'comment'];

    protected function setUpEnvironment(): void
    {
        parent::setUpEnvironment();
        $this->installEntitySchema('comment');
        // Deleting an account cleans up the comment statistics.
        $this->installSchema('comment', ['comment_entity_statistics']);
    }

    protected function resetEnvironment(): void
    {
        parent::resetEnvironment();
        $this->container->get('database')->truncate('comment_field_data')->execute();
    }

    public function testComments(): void
    {
        $database = $this->container->get('database');
        foreach ([0 => 'Visitor', $this->joe => 'joe user'] as $uid => $name) {
            $cid = $uid ? 2 : 1;
            $database->insert('comment_field_data')
                ->fields([
                    'cid' => $cid,
                    'comment_type' => 'comment',
                    'langcode' => 'en',
                    'default_langcode' => 1,
                    'status' => 1,
                    'created' => 1,
                    'changed' => 1,
                    'thread' => '01/',
                    'uid' => $uid,
                    'entity_type' => 'node',
                    'field_name' => 'comment',
                    'name' => $name,
                    'mail' => 'commenter@example.com',
                    'homepage' => 'https://private.example.com',
                ])
                ->execute();
        }

        $tester = $this->sanitize();
        $this->assertStringContainsString('* Remove comment display names and emails.', $tester->getDisplay());
        $this->assertStringContainsString('Comment display names and emails removed.', $tester->getDisplay());

        $rows = $database->select('comment_field_data', 'c')->fields('c', ['cid', 'name', 'mail', 'homepage'])->orderBy('cid')->execute()->fetchAll();
        $this->assertEquals([
            ['cid' => 1, 'name' => 'Anonymous', 'mail' => '', 'homepage' => 'http://example.com'],
            ['cid' => 2, 'name' => "User{$this->joe}", 'mail' => "user+{$this->joe}@example.com", 'homepage' => 'http://example.com'],
        ], array_map(fn(object $row): array => (array) $row, $rows));
    }
}
