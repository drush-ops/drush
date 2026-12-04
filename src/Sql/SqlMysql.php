<?php

declare(strict_types=1);

namespace Drush\Sql;

use Drush\Drush;
use Drush\Exec\ExecTrait;
use PDO;

class SqlMysql extends SqlBase
{
    use ExecTrait;

    protected string $version;

    public string $queryExtra = '-A';

    /**
     * A factory method which creates a mysql or mariadb instance as needed.
     */
    public static function make(array $dbSpec, array $options)
    {
        // If the mysql version reports that it is MariaDB, use MariaDB as client.
        $process = Drush::shell('mysql --version');
        $process->setSimulated(false);
        $process->run();
        if ((!$process->isSuccessful() || str_contains($process->getOutput(), 'MariaDB')) && self::programExists('mariadb') && self::programExists('mariadb-dump')) {
            $instance = new SqlMariaDB($dbSpec, $options);
        } else {
            $instance = new self($dbSpec, $options);
        }

        $sql = 'SELECT VERSION();"';
        $instance->alwaysQuery($sql);
        $out = trim($instance->getProcess()->getOutput());
        $instance->setVersion($out);
        return $instance;
    }

    public function command(): string
    {
        return 'mysql';
    }

    public function dumpProgram(): string
    {
        return 'mysqldump';
    }

    /**
     * The server version.
     */
    public function getVersion(): string
    {
        return $this->version;
    }

    public function setVersion(string $version): void
    {
        $this->version = $version;
    }

    public function creds($hide_password = true, $delete_defaults_file_on_exit = true): string
    {
        $dbSpec = $this->getDbSpec();
        if ($hide_password) {
            // Default to unix socket if configured.
            $unixSocket = empty($dbSpec['unix_socket']) ? '' : 'socket="' . $dbSpec['unix_socket'] . '"';

            // EMPTY password is not the same as NO password, and is valid.
            $contents = <<<EOT
#This file was written by Drush's Sqlmysql.php.
[client]
user="{$dbSpec['username']}"
password="{$dbSpec['password']}"
{$unixSocket}
EOT;

            if ($delete_defaults_file_on_exit) {
                $file = drush_save_data_to_temp_file($contents);
            }
            else {
                $file = tempnam(Drush::config()->tmp(), 'drush_sql_connect_');
                if ($file === false) {
                    throw new \RuntimeException('Could not create a temporary defaults file for mysql.');
                }
                file_put_contents($file, $contents);
                chmod($file, 0600);
            }
            $parameters['defaults-file'] = $file;
        } else {
            // User is required. Drupal calls it 'username'. MySQL calls it 'user'.
            $parameters['user'] = $dbSpec['username'];
            // EMPTY password is not the same as NO password, and is valid.
            if (isset($dbSpec['password'])) {
                $parameters['password'] = $dbSpec['password'];
            }
        }

        // Some Drush commands (e.g. site-install) want to connect to the
        // server, but not the database.  Connect to the built-in database.
        $parameters['database'] = empty($dbSpec['database']) ? 'information_schema' : $dbSpec['database'];

        // Default to unix socket if configured.
        if (!empty($dbSpec['unix_socket'])) {
            $parameters['socket'] = $dbSpec['unix_socket'];
        } elseif (isset($dbSpec['host'])) {
            // EMPTY host is not the same as NO host, and is valid (see unix_socket).
            $parameters['host'] = $dbSpec['host'];
        }

        if (!empty($dbSpec['port'])) {
            $parameters['port'] = $dbSpec['port'];
        }

        if (!empty($dbSpec['pdo']['unix_socket'])) {
            $parameters['socket'] = $dbSpec['pdo']['unix_socket'];
        }

        // PHP 8.5 moved the MySQL driver constants from PDO::MYSQL_ATTR_* to
        // Pdo\Mysql::ATTR_*. Pdo\Mysql is referenced fully qualified because the
        // `use PDO` import above would otherwise make `Pdo\Mysql` resolve to
        // `PDO\Mysql`, which phpstan flags as a class name case mismatch.
        $attribs = [
            'ssl_ca' => (defined('Pdo\Mysql::ATTR_SSL_CA') ? \Pdo\Mysql::ATTR_SSL_CA : PDO::MYSQL_ATTR_SSL_CA),
            'ssl_capath' => (defined('Pdo\Mysql::ATTR_SSL_CAPATH') ? \Pdo\Mysql::ATTR_SSL_CAPATH : PDO::MYSQL_ATTR_SSL_CAPATH),
            'ssl_cert' => (defined('Pdo\Mysql::ATTR_SSL_CERT') ? \Pdo\Mysql::ATTR_SSL_CERT : PDO::MYSQL_ATTR_SSL_CERT),
            'ssl_cipher' => (defined('Pdo\Mysql::ATTR_SSL_CIPHER') ? \Pdo\Mysql::ATTR_SSL_CIPHER : PDO::MYSQL_ATTR_SSL_CIPHER),
            'ssl_key' => (defined('Pdo\Mysql::ATTR_SSL_KEY') ? \Pdo\Mysql::ATTR_SSL_KEY : PDO::MYSQL_ATTR_SSL_KEY),
        ];
        if (defined('Pdo\Mysql::ATTR_SSL_VERIFY_SERVER_CERT')) {
            // Looked up by name because phpstan's PHP 8.5 stubs do not yet
            // declare this constant, although it exists at runtime.
            $attribs['ssl_verify_server_cert'] = constant('Pdo\Mysql::ATTR_SSL_VERIFY_SERVER_CERT');
        } elseif (defined('PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT')) {
            $attribs['ssl_verify_server_cert'] = PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT;
        }

        if (!empty($dbSpec['pdo'][$attribs['ssl_ca']])) {
            $parameters['ssl-ca'] = $dbSpec['pdo'][$attribs['ssl_ca']];
        }

        if (!empty($dbSpec['pdo'][$attribs['ssl_capath']])) {
            $parameters['ssl-capath'] = $dbSpec['pdo'][$attribs['ssl_capath']];
        }

        if (!empty($dbSpec['pdo'][$attribs['ssl_cert']])) {
            $parameters['ssl-cert'] = $dbSpec['pdo'][$attribs['ssl_cert']];
        }

        if (!empty($dbSpec['pdo'][$attribs['ssl_cipher']])) {
            $parameters['ssl-cipher'] = $dbSpec['pdo'][$attribs['ssl_cipher']];
        }

        if (!empty($dbSpec['pdo'][$attribs['ssl_key']])) {
            $parameters['ssl-key'] = $dbSpec['pdo'][$attribs['ssl_key']];
        }

        if (isset($attribs['ssl_verify_server_cert']) && isset($dbSpec['pdo'][$attribs['ssl_verify_server_cert']])) {
            $parameters['ssl-verify-server-cert'] = (bool) $dbSpec['pdo'][$attribs['ssl_verify_server_cert']];
        }

        return $this->paramsToOptions($parameters);
    }

    public function silent(): string
    {
        return '--silent';
    }

    public function createdbSql($dbname, $quoted = false): string
    {
        $dbSpec = $this->getDbSpec();
        if ($quoted) {
            $dbname = '`' . $dbname . '`';
        }
        $sql[] = sprintf('DROP DATABASE IF EXISTS %s;', $dbname);
        $sql[] = sprintf('CREATE DATABASE %s /*!40100 DEFAULT CHARACTER SET utf8 */;', $dbname);
        $db_superuser = $this->getOption('db-su');
        if (isset($db_superuser)) {
            // - For a localhost database, create a localhost user.  This is important for security.
            //   localhost is special and only allows local Unix socket file connections.
            // - If the database is on a remote server, create a wildcard user with %.
            //   We can't easily know what IP address or hostname would represent our server.
            $domain = ($dbSpec['host'] == 'localhost') ? 'localhost' : '%';
            $user = sprintf("'%s'@'%s'", $dbSpec['username'], $domain);
            $sql[] = sprintf("DROP USER IF EXISTS %s;", $user);
            $sql[] = sprintf("CREATE USER %s IDENTIFIED WITH mysql_native_password;", $user);

            // For MariaDB, ALTER USER was introduced in version 10.2. Support
            // for 10.1 ended in October 2020.
            $sql[] = sprintf("ALTER USER %s IDENTIFIED BY '%s';", $user, $dbSpec['password']);
            $sql[] = sprintf('GRANT ALL PRIVILEGES ON %s.* TO %s;', $dbname, $user);
            $sql[] = 'FLUSH PRIVILEGES;';
        }
        return implode(' ', $sql);
    }

    /**
     * @inheritdoc
     */
    public function dbExists(): bool
    {
        // Suppress output. We only care about return value.
        return $this->alwaysQuery("SELECT 1;");
    }

    public function listTables(): array
    {
        $tables = [];
        $this->alwaysQuery('SHOW TABLES;');
        if ($out = trim($this->getProcess()->getOutput())) {
            $tables = explode(PHP_EOL, $out);
        }
        return $tables;
    }

    public function listTablesQuoted(): array
    {
        $tables = $this->listTables();
        foreach ($tables as &$table) {
            $table = "`$table`";
        }
        return $tables;
    }

    public function dumpCmd($table_selection): string
    {
        $dbSpec = $this->getDbSpec();
        $parens = false;
        $skip_tables = $table_selection['skip'];
        $structure_tables = $table_selection['structure'];
        $tables = $table_selection['tables'];

        $ignores = [];
        $skip_tables  = array_merge($structure_tables, $skip_tables);
        $data_only = $this->getOption('data-only');
        // The ordered-dump option is only supported by MySQL for now.
        $ordered_dump = $this->getOption('ordered-dump');

        $exec = $this->dumpProgram() . ' ';
        // mysqldump wants 'databasename' instead of 'database=databasename' for no good reason.
        $only_db_name = str_replace('--database=', ' ', $this->creds());
        $exec .= $only_db_name;

        // We had --skip-add-locks here for a while to help people with insufficient permissions,
        // but removed it because it slows down the import a lot.  See http://drupal.org/node/1283978
        $extra = ' --no-autocommit --single-transaction --opt -Q';
        if ($data_only) {
            $extra .= ' --no-create-info';
        }
        if ($ordered_dump) {
            $extra .= ' --skip-extended-insert --order-by-primary';
        }
        if ($option = $this->getOption('extra-dump')) {
            $extra .= " $option";
        }
        $exec .= $extra;

        if (!empty($tables)) {
            $exec .= ' ' . implode(' ', $tables);
        } else {
            // Append the ignore-table options.
            foreach ($skip_tables as $table) {
                $ignores[] = '--ignore-table=' . $dbSpec['database'] . '.' . $table;
                $parens = true;
            }
            $exec .= ' ' . implode(' ', $ignores);

            // Run mysqldump again and append output if we need some structure only tables.
            if (!empty($structure_tables)) {
                $exec .= " && " . $this->dumpProgram() . " " . $only_db_name . " --no-data $extra " . implode(' ', $structure_tables);
                $parens = true;
            }
        }
        return $parens ? "($exec)" : $exec;
    }
}
