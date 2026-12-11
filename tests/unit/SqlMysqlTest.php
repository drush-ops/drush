<?php

declare(strict_types=1);

namespace Unish;

use Drush\Sql\SqlMysql;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('base')]
#[Group('sql')]
class SqlMysqlTest extends TestCase
{
    public function testCreatedbSqlCreatesUserWithServerDefaultAuthPlugin(): void
    {
        $dbSpec = [
            'host' => 'db.example.com',
            'database' => 'drupal',
            'username' => 'drupal',
            'password' => 'secret',
        ];
        $sql = new SqlMysql($dbSpec, ['db-su' => 'root']);

        $statements = $sql->createdbSql('drupal');

        $this->assertStringContainsString("CREATE USER 'drupal'@'%';", $statements);
        $this->assertStringNotContainsString('mysql_native_password', $statements);
    }
}
