<?php
declare(strict_types=1);

/**
 * Local discovery uses the KB login. User SQL uses a separate loopback-only
 * account with SELECT on one application schema. Credentials stay in the KB.
 */
final class LocalDatabaseReader
{
    public static function connect(PDO $kb, string $schema, string $dsn, array $options): PDO
    {
        $host = $kb->query("SELECT SUBSTRING_INDEX(USER(), '@', -1)")->fetchColumn();
        if (!in_array($host, ['localhost', '127.0.0.1', '::1'], true)) {
            throw new RuntimeException('Automatic database readers require a local MySQL connection.');
        }

        try {
            [$user, $password] = self::credentials($kb, $schema, $host);
            if (!preg_match('/^mcp_ro_[a-f0-9]{20}$/D', $user)) {
                throw new RuntimeException('Invalid managed reader account in the knowledge database.');
            }
            $account = $kb->quote($user).'@'.$kb->quote($host);
            try {
                $reader = new PDO($dsn, $user, $password, $options);
            } catch (PDOException $e) {
                if (!in_array($e->errorInfo[1] ?? null, [1045, 1698], true)) {
                    throw $e;
                }
                // A concurrent first open can be creating the same account.
                $kb->exec("CREATE USER IF NOT EXISTS $account IDENTIFIED BY ".$kb->quote($password));
                $reader = new PDO($dsn, $user, $password, $options);
            }

            if ($reader->query('SELECT CURRENT_USER()')->fetchColumn() !== $user.'@'.$host) {
                throw new RuntimeException('Unexpected MySQL identity for the local reader.');
            }

            // A database-level GRANT treats _ and % as wildcards unless
            // MySQL partial_revokes is enabled. Grant the exact name only.
            $partial = $kb->query("SHOW VARIABLES LIKE 'partial_revokes'")->fetch(PDO::FETCH_NUM);
            $pattern = ($partial && $partial[1] === 'ON') ? $schema : addcslashes($schema, '\\\\_%');
            $scope = '`'.str_replace('`', '``', $pattern).'`.*';
            $hasSelect = false;
            foreach ($reader->query('SHOW GRANTS')->fetchAll(PDO::FETCH_COLUMN) as $grant) {
                if (str_starts_with($grant, "GRANT SELECT ON $scope TO ")) {
                    $hasSelect = true;
                } elseif (!str_starts_with($grant, 'GRANT USAGE ON *.* TO ')) {
                    throw new RuntimeException('The managed reader has unexpected privileges. Check its MySQL grants.');
                }
                if (str_contains($grant, ' WITH GRANT OPTION')) {
                    throw new RuntimeException('The managed reader has unexpected grant privileges.');
                }
            }
            if (!$hasSelect) {
                $kb->exec("GRANT SELECT ON $scope TO $account");
            }
            $reader->exec('USE `'.str_replace('`', '``', $schema).'`');
            return $reader;
        } catch (PDOException $e) {
            // Do not return CREATE USER text or credentials in server logs.
            throw new RuntimeException('Unable to open a local SELECT-only reader (MySQL '.
                ($e->errorInfo[1] ?? $e->getCode()).'). Check CREATE USER and SELECT WITH GRANT OPTION, or use a read-only profile.');
        }
    }

    private static function credentials(PDO $kb, string $schema, string $host): array
    {
        $lookup = 'SELECT username, password FROM mcp_database_readers WHERE schema_name = ? AND account_host = ?';
        try {
            $find = $kb->prepare($lookup);
            $find->execute([$schema, $host]);
            $saved = $find->fetch(PDO::FETCH_NUM);
            if ($saved !== false) {
                return $saved;
            }
        } catch (PDOException $e) {
            if (($e->errorInfo[1] ?? null) !== 1146) {
                throw $e;
            }
            $kb->exec('CREATE TABLE IF NOT EXISTS mcp_database_readers (
                schema_name VARBINARY(256) NOT NULL, account_host VARBINARY(64) NOT NULL,
                username VARCHAR(32) NOT NULL, password VARCHAR(64) NOT NULL,
                PRIMARY KEY (schema_name, account_host)
            ) ENGINE=InnoDB');
        }

        $save = $kb->prepare('INSERT INTO mcp_database_readers (schema_name, account_host, username, password)
            VALUES (?, ?, ?, ?) ON DUPLICATE KEY UPDATE schema_name = schema_name');
        $save->execute([$schema, $host, 'mcp_ro_'.bin2hex(random_bytes(10)), 'Aa1!'.bin2hex(random_bytes(30))]);
        $find = $kb->prepare($lookup);
        $find->execute([$schema, $host]);
        return $find->fetch(PDO::FETCH_NUM);
    }
}
