<?php

declare(strict_types=1);

namespace Test\TinyBlocks\Outbox\Integration;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Exception;
use TinyBlocks\DockerContainer\GenericDockerContainer;
use TinyBlocks\DockerContainer\Waits\Conditions\CommandSuccessful;
use TinyBlocks\DockerContainer\Waits\ContainerWaitForCondition;
use TinyBlocks\EnvironmentVariable\EnvironmentVariable;
use TinyBlocks\Time\Duration;

final readonly class MariaDatabase
{
    private const int PORT = 3306;
    private const string ROOT_PASSWORD = 'root';

    private function __construct(
        private string $host,
        private string $network,
        private string $database,
        private string $password,
        private string $username
    ) {
    }

    public static function instance(): MariaDatabase
    {
        $template = 'outbox-test-mariadb-%s';

        return new MariaDatabase(
            host: sprintf($template, gethostname()),
            network: EnvironmentVariable::from(name: 'TEST_NETWORK')->toString(),
            database: TestDatabaseName::ofThisProcess(),
            password: EnvironmentVariable::from(name: 'DATABASE_PASSWORD')->toString(),
            username: EnvironmentVariable::from(name: 'DATABASE_USER')->toString()
        );
    }

    public function start(): void
    {
        try {
            $this->connection()->executeQuery('SELECT 1');
        } catch (Exception) {
            $healthCheck = CommandSuccessful::running(
                commands: ['healthcheck.sh', '--connect', '--innodb_initialized']
            );

            GenericDockerContainer::from(image: 'mariadb:11.8')
                ->withName(name: $this->host)
                ->withNetwork(name: $this->network)
                ->withTmpfsMount(pathOnContainer: '/var/lib/mysql')
                ->withWaitAfterStarted(
                    wait: ContainerWaitForCondition::untilSatisfied(condition: $healthCheck)
                        ->withTimeout(timeout: Duration::fromSeconds(seconds: 60))
                )
                ->withEnvironmentVariable(key: 'MARIADB_USER', value: $this->username)
                ->withEnvironmentVariable(key: 'MARIADB_DATABASE', value: $this->database)
                ->withEnvironmentVariable(key: 'MARIADB_PASSWORD', value: $this->password)
                ->withEnvironmentVariable(key: 'MARIADB_ROOT_PASSWORD', value: self::ROOT_PASSWORD)
                ->runIfNotExists();

            $this->createDatabase();
        }
    }

    public function connection(): Connection
    {
        return DriverManager::getConnection(params: [
            'host'     => $this->host,
            'port'     => self::PORT,
            'user'     => $this->username,
            'driver'   => 'pdo_mysql',
            'dbname'   => $this->database,
            'password' => $this->password
        ]);
    }

    private function createDatabase(): void
    {
        $administration = DriverManager::getConnection(params: [
            'host'     => $this->host,
            'port'     => self::PORT,
            'user'     => 'root',
            'driver'   => 'pdo_mysql',
            'password' => self::ROOT_PASSWORD
        ]);
        $createTemplate = 'CREATE DATABASE IF NOT EXISTS %s';
        $grantTemplate = "GRANT ALL ON %s.* TO '%s'@'%%'";

        $administration->executeStatement(sprintf($createTemplate, $this->database));
        $administration->executeStatement(sprintf($grantTemplate, $this->database, $this->username));
    }
}
