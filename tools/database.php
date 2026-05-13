<?php
/**
 * Database Tools — read-only access via configured connection profiles
 */

declare (strict_types = 1);

class DatabaseTools
{
    private array $profileConfigs;
    private array $connections = [];
    private array $schemaCache = [];
    private int $defaultLimit;
    private int $maxLimit;
    private int $queryTimeoutSeconds;
    private array $blockedDatabases;
    private bool $enabled;
    private string $defaultCharset;

    /**
     * @param array $config
     */
    public function __construct(private array $config)
    {
        $settings = $config['db_tools'] ?? [];

        $this->enabled = (bool) ($settings['enabled'] ?? true);
        $this->profileConfigs = $settings['profiles'] ?? [];
        $this->defaultLimit = max(1, (int) ($settings['default_limit'] ?? 100));
        $this->maxLimit = max($this->defaultLimit, (int) ($settings['max_limit'] ?? 500));
        $this->queryTimeoutSeconds = max(1, (int) ($settings['query_timeout_seconds'] ?? 10));
        $this->defaultCharset = (string) ($config['db']['charset'] ?? 'utf8mb4');

        $blocked = $settings['blocked_databases'] ?? [];
        $internalDb = $config['db']['dbname'] ?? null;
        if (is_string($internalDb) && $internalDb !== '') {
            $blocked[] = $internalDb;
        }

        $this->blockedDatabases = array_values(array_unique(array_filter(array_map(
            static fn($name): string => trim((string) $name),
            $blocked
        ))));
    }

    public function getToolDefinitions(): array
    {
        return [
            [
                'name' => 'db_list_profiles',
                'description' => 'แสดงรายชื่อ database profiles ที่เปิดให้ AI ใช้งานแบบ read-only',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => (object) []
                ]
            ],
            [
                'name' => 'db_list_schemas',
                'description' => 'แสดงรายการ schema/database ที่ profile นี้เข้าถึงได้',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'profile' => ['type' => 'string', 'description' => 'ชื่อ connection profile']
                    ],
                    'required' => ['profile']
                ]
            ],
            [
                'name' => 'db_list_tables',
                'description' => 'แสดงรายการ tables ใน schema ของ profile ที่กำหนด',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'profile' => ['type' => 'string', 'description' => 'ชื่อ connection profile'],
                        'schema' => ['type' => 'string', 'description' => 'schema/database ที่ต้องการดู'],
                        'database' => ['type' => 'string', 'description' => 'alias ของ schema/database ที่ต้องการดู (optional)'],
                        'databaseOrSchemaName' => ['type' => 'string', 'description' => 'alias ของ schema/database ที่ต้องการดู (optional)']
                    ],
                    'required' => ['profile', 'schema']
                ]
            ],
            [
                'name' => 'db_describe_table',
                'description' => 'ดูรายละเอียด columns ของ table หนึ่งตัวแบบ read-only',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'profile' => ['type' => 'string', 'description' => 'ชื่อ connection profile'],
                        'table' => ['type' => 'string', 'description' => 'ชื่อตาราง'],
                        'schema' => ['type' => 'string', 'description' => 'schema/database ที่ต้องการดู'],
                        'database' => ['type' => 'string', 'description' => 'alias ของ schema/database ที่ต้องการดู (optional)'],
                        'databaseOrSchemaName' => ['type' => 'string', 'description' => 'alias ของ schema/database ที่ต้องการดู (optional)']
                    ],
                    'required' => ['profile', 'table', 'schema']
                ]
            ],
            [
                'name' => 'db_query',
                'description' => 'รันเฉพาะ SELECT/SHOW/DESCRIBE แบบ read-only พร้อมบังคับ limit',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'profile' => ['type' => 'string', 'description' => 'ชื่อ connection profile'],
                        'schema' => ['type' => 'string', 'description' => 'schema/database ที่ต้องการใช้เป็น default สำหรับ query'],
                        'database' => ['type' => 'string', 'description' => 'alias ของ schema/database ที่ต้องการใช้เป็น default สำหรับ query (optional)'],
                        'databaseOrSchemaName' => ['type' => 'string', 'description' => 'alias ของ schema/database ที่ต้องการใช้เป็น default สำหรับ query (optional)'],
                        'query' => ['type' => 'string', 'description' => 'SQL แบบ read-only เท่านั้น'],
                        'limit' => ['type' => 'integer', 'description' => 'จำนวน rows สูงสุดที่ต้องการ (optional)']
                    ],
                    'required' => ['profile', 'schema', 'query']
                ]
            ],
            [
                'name' => 'db_explain',
                'description' => 'ดู execution plan ของ SELECT query โดยไม่แตะข้อมูล',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'profile' => ['type' => 'string', 'description' => 'ชื่อ connection profile'],
                        'schema' => ['type' => 'string', 'description' => 'schema/database ที่ต้องการใช้เป็น default สำหรับ query'],
                        'database' => ['type' => 'string', 'description' => 'alias ของ schema/database ที่ต้องการใช้เป็น default สำหรับ query (optional)'],
                        'databaseOrSchemaName' => ['type' => 'string', 'description' => 'alias ของ schema/database ที่ต้องการใช้เป็น default สำหรับ query (optional)'],
                        'query' => ['type' => 'string', 'description' => 'SELECT query ที่ต้องการ EXPLAIN']
                    ],
                    'required' => ['profile', 'schema', 'query']
                ]
            ]
        ];
    }

    /**
     * @param string $name
     * @param array $args
     */
    public function handle(string $name, array $args): mixed
    {
        $this->ensureEnabled();

        return match ($name) {
            'db_list_profiles' => $this->listProfiles(),
            'db_list_schemas' => $this->listSchemas($args),
            'db_list_tables' => $this->listTables($args),
            'db_describe_table' => $this->describeTable($args),
            'db_query' => $this->query($args),
            'db_explain' => $this->explain($args),
            default => throw new InvalidArgumentException("Unknown database tool: $name"),
        };
    }

    /**
     * @return mixed
     */
    private function listProfiles(): array | string
    {
        $inspection = $this->inspectProfiles();
        if (empty($inspection['profiles'])) {
            $message = "⚠️ ยังไม่มี database profile แบบ read-only ที่ใช้งานได้";
            if ($inspection['errors']) {
                $message .= "\n\n".implode("\n", $inspection['errors']);
            }
            return $message;
        }

        return [
            'profiles' => array_map(
                static fn(array $profile): array=> [
                    'name' => $profile['name'],
                    'label' => $profile['label'],
                    'database' => $profile['dbname'],
                    'default_database' => $profile['dbname'],
                    'allow_all_databases' => $profile['allow_all_databases'],
                    'allowed_schemas' => $profile['allowed_schemas'],
                    'readonly' => true
                ],
                $inspection['profiles']
            ),
            'blocked_databases' => $this->blockedDatabases,
            'warnings' => $inspection['errors']
        ];
    }

    /**
     * @param array $args
     */
    private function listSchemas(array $args): array
    {
        $profile = $this->getProfile((string) $args['profile']);
        $schemas = $this->getAccessibleSchemas($profile);

        return [
            'profile' => $profile['name'],
            'default_database' => $profile['dbname'],
            'allow_all_databases' => $profile['allow_all_databases'],
            'schemas' => array_map(
                static fn(string $schema): array=> ['name' => $schema],
                $schemas
            )
        ];
    }

    /**
     * @param array $args
     */
    private function listTables(array $args): array
    {
        $profile = $this->getProfile((string) $args['profile']);
        $schema = $this->resolveSchema($profile, $this->getSchemaArg($args), true);
        $pdo = $this->connectProfile($profile, $schema);

        $stmt = $pdo->prepare(
            'SELECT table_name, table_type
             FROM information_schema.tables
             WHERE table_schema = ?
             ORDER BY table_name'
        );
        $stmt->execute([$schema]);

        return [
            'profile' => $profile['name'],
            'schema' => $schema,
            'tables' => $stmt->fetchAll()
        ];
    }

    /**
     * @param array $args
     */
    private function describeTable(array $args): array | string
    {
        $profile = $this->getProfile((string) $args['profile']);
        $schema = $this->resolveSchema($profile, $this->getSchemaArg($args), true);
        $table = $this->validateIdentifier((string) $args['table'], 'table');
        $pdo = $this->connectProfile($profile, $schema);

        $stmt = $pdo->prepare(
            'SELECT column_name, data_type, column_type, is_nullable, column_default,
                    column_key, extra, character_maximum_length, numeric_precision,
                    numeric_scale, column_comment
             FROM information_schema.columns
             WHERE table_schema = ? AND table_name = ?
             ORDER BY ordinal_position'
        );
        $stmt->execute([$schema, $table]);
        $columns = $stmt->fetchAll();

        if (empty($columns)) {
            return "❌ ไม่พบ table '$table' ใน schema '$schema'";
        }

        return [
            'profile' => $profile['name'],
            'schema' => $schema,
            'table' => $table,
            'columns' => $columns
        ];
    }

    /**
     * @param array $args
     */
    private function query(array $args): array
    {
        $profile = $this->getProfile((string) $args['profile']);
        $schema = $this->resolveSchema($profile, $this->getSchemaArg($args), $profile['dbname'] === null);
        $limit = $this->normalizeLimit($args['limit'] ?? null);
        $prepared = $this->prepareReadOnlyQuery((string) $args['query'], $limit, false);
        $pdo = $this->connectProfile($profile, $schema);

        $startedAt = microtime(true);
        $stmt = $pdo->query($prepared['sql']);
        $rows = $stmt->fetchAll();
        $elapsedMs = (int) round((microtime(true) - $startedAt) * 1000);

        $truncated = false;
        if (($prepared['limit_applied'] || $prepared['truncate_after_fetch']) && count($rows) > $limit) {
            $rows = array_slice($rows, 0, $limit);
            $truncated = true;
        }

        return [
            'profile' => $profile['name'],
            'schema' => $schema,
            'query_type' => $prepared['query_type'],
            'sql' => $prepared['sql'],
            'limit' => $limit,
            'truncated' => $truncated,
            'row_count' => count($rows),
            'columns' => $this->extractColumns($stmt, $rows),
            'rows' => $rows,
            'execution_ms' => $elapsedMs
        ];
    }

    /**
     * @param array $args
     */
    private function explain(array $args): array
    {
        $profile = $this->getProfile((string) $args['profile']);
        $schema = $this->resolveSchema($profile, $this->getSchemaArg($args), $profile['dbname'] === null);
        $prepared = $this->prepareReadOnlyQuery((string) $args['query'], $this->defaultLimit, true);
        $pdo = $this->connectProfile($profile, $schema);

        $startedAt = microtime(true);
        $stmt = $pdo->query('EXPLAIN '.$prepared['sql']);
        $plan = $stmt->fetchAll();
        $elapsedMs = (int) round((microtime(true) - $startedAt) * 1000);

        return [
            'profile' => $profile['name'],
            'schema' => $schema,
            'sql' => $prepared['sql'],
            'plan' => $plan,
            'execution_ms' => $elapsedMs
        ];
    }

    private function ensureEnabled(): void
    {
        if (!$this->enabled) {
            throw new RuntimeException('Database tools are disabled in config.php');
        }
    }

    private function inspectProfiles(): array
    {
        $profiles = [];
        $errors = [];

        foreach ($this->profileConfigs as $name => $profileConfig) {
            try {
                $profile = $this->normalizeProfile((string) $name, $profileConfig);
                $profiles[] = $profile;
            } catch (Throwable $e) {
                $errors[] = "- profile '$name': {$e->getMessage()}";
            }
        }

        return ['profiles' => $profiles, 'errors' => $errors];
    }

    /**
     * @param string $name
     * @return mixed
     */
    private function getProfile(string $name): array
    {
        if ($name === '') {
            throw new InvalidArgumentException('Missing required param: profile');
        }

        if (!array_key_exists($name, $this->profileConfigs)) {
            throw new InvalidArgumentException("Unknown database profile: $name");
        }

        return $this->normalizeProfile($name, $this->profileConfigs[$name]);
    }

    /**
     * @param string $name
     * @param mixed $profileConfig
     */
    private function normalizeProfile(string $name, mixed $profileConfig): array
    {
        if (!is_array($profileConfig)) {
            throw new InvalidArgumentException('profile config must be an array');
        }

        $allowAllDatabases = (bool) ($profileConfig['allow_all_databases'] ?? false);

        $dbname = trim((string) ($profileConfig['dbname'] ?? ''));
        if ($dbname === '' && !$allowAllDatabases) {
            throw new InvalidArgumentException('missing dbname');
        }

        if ($dbname !== '' && in_array($dbname, $this->blockedDatabases, true)) {
            throw new InvalidArgumentException("database '$dbname' is blocked");
        }

        $allowedSchemas = $profileConfig['allowed_schemas'] ?? null;
        if ($allowedSchemas === ['*']) {
            $allowedSchemas = null;
        }

        $normalizedSchemas = [];
        if (is_array($allowedSchemas) && $allowedSchemas !== []) {
            foreach ($allowedSchemas as $schema) {
                $schemaName = $this->validateIdentifier((string) $schema, 'schema');
                if (in_array($schemaName, $this->blockedDatabases, true)) {
                    throw new InvalidArgumentException("schema '$schemaName' is blocked");
                }
                $normalizedSchemas[] = $schemaName;
            }
        } elseif (!$allowAllDatabases && $dbname !== '') {
            $normalizedSchemas[] = $this->validateIdentifier($dbname, 'schema');
        }

        return [
            'name' => $name,
            'label' => (string) ($profileConfig['label'] ?? $name),
            'host' => (string) ($profileConfig['host'] ?? 'localhost'),
            'port' => (int) ($profileConfig['port'] ?? 3306),
            'dbname' => $dbname !== '' ? $this->validateIdentifier($dbname, 'database') : null,
            'user' => (string) ($profileConfig['user'] ?? ''),
            'pass' => (string) ($profileConfig['pass'] ?? ''),
            'charset' => (string) ($profileConfig['charset'] ?? $this->defaultCharset),
            'allow_all_databases' => $allowAllDatabases,
            'allowed_schemas' => array_values(array_unique($normalizedSchemas))
        ];
    }

    /**
     * @param array $profile
     * @param string $schema
     * @return mixed
     */
    private function connectProfile(array $profile, ?string $schema = null): PDO
    {
        $schemaKey = $schema ?? $profile['dbname'] ?? '__server__';
        $cacheKey = $profile['name'].'::'.$schemaKey;
        if (isset($this->connections[$cacheKey])) {
            return $this->connections[$cacheKey];
        }

        $dsn = sprintf(
            'mysql:host=%s;port=%d',
            $profile['host'],
            $profile['port']
        );

        $schemaToUse = $schema ?? $profile['dbname'];
        if ($schemaToUse !== null && $schemaToUse !== '') {
            $dsn .= ';dbname='.$schemaToUse;
        }
        $dsn .= ';charset='.$profile['charset'];

        $pdo = new PDO($dsn, $profile['user'], $profile['pass'], [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_TIMEOUT => $this->queryTimeoutSeconds,
            PDO::MYSQL_ATTR_INIT_COMMAND => 'SET NAMES '.$profile['charset']
        ]);

        $this->applySessionTimeout($pdo);
        $this->connections[$cacheKey] = $pdo;
        return $pdo;
    }

    /**
     * @param array $profile
     * @return mixed
     */
    private function getAccessibleSchemas(array $profile): array
    {
        if (!$profile['allow_all_databases']) {
            return $profile['allowed_schemas'];
        }

        if (isset($this->schemaCache[$profile['name']])) {
            return $this->schemaCache[$profile['name']];
        }

        $pdo = $this->connectProfile($profile, null);
        $schemas = $pdo->query('SHOW DATABASES')->fetchAll(PDO::FETCH_COLUMN);
        $schemas = array_values(array_filter(array_map(
            fn($schema): string => $this->validateIdentifier((string) $schema, 'schema'),
            $schemas
        ), fn(string $schema): bool => !in_array($schema, $this->blockedDatabases, true)));

        if ($profile['allowed_schemas'] !== []) {
            $schemas = array_values(array_filter(
                $schemas,
                fn(string $schema): bool => in_array($schema, $profile['allowed_schemas'], true)
            ));
        }

        $this->schemaCache[$profile['name']] = $schemas;
        return $schemas;
    }

    /**
     * @param PDO $pdo
     */
    private function applySessionTimeout(PDO $pdo): void
    {
        try {
            $pdo->exec('SET SESSION MAX_EXECUTION_TIME = '.($this->queryTimeoutSeconds * 1000));
        } catch (Throwable) {
        }

        try {
            $pdo->exec('SET SESSION max_statement_time = '.$this->queryTimeoutSeconds);
        } catch (Throwable) {
        }
    }

    /**
     * @param array $args
     */
    private function getSchemaArg(array $args): mixed
    {
        foreach (['schema', 'database', 'databaseOrSchemaName'] as $key) {
            if (array_key_exists($key, $args)) {
                return $args[$key];
            }
        }

        return null;
    }

    /**
     * @param array $profile
     * @param mixed $schemaArg
     * @param bool $requireExplicit
     */
    private function resolveSchema(array $profile, mixed $schemaArg, bool $requireExplicit = false): string
    {
        $schema = null;
        if ($schemaArg !== null && $schemaArg !== '') {
            $schema = $this->validateIdentifier((string) $schemaArg, 'schema');
        } elseif ($profile['dbname'] !== null) {
            $schema = $profile['dbname'];
        }

        if ($schema === null || $schema === '') {
            if ($requireExplicit) {
                throw new InvalidArgumentException(
                    "Missing required param: schema for profile '{$profile['name']}'"
                );
            }
            throw new InvalidArgumentException(
                "Profile '{$profile['name']}' requires a schema/database selection"
            );
        }

        if (in_array($schema, $this->blockedDatabases, true)) {
            throw new InvalidArgumentException("schema '$schema' is blocked");
        }

        $allowedSchemas = $this->getAccessibleSchemas($profile);
        if (!in_array($schema, $allowedSchemas, true)) {
            throw new InvalidArgumentException(
                "schema '$schema' is not allowed for profile '{$profile['name']}'"
            );
        }

        return $schema;
    }

    /**
     * @param mixed $limit
     * @return mixed
     */
    private function normalizeLimit(mixed $limit): int
    {
        if ($limit === null || $limit === '') {
            return $this->defaultLimit;
        }

        return max(1, min($this->maxLimit, (int) $limit));
    }

    /**
     * @param string $sql
     * @param int $limit
     * @param bool $forExplain
     */
    private function prepareReadOnlyQuery(string $sql, int $limit, bool $forExplain): array
    {
        $normalized = $this->sanitizeSql($sql);
        $queryType = $this->getQueryType($normalized);
        $this->assertReadOnlyQuery($normalized, $queryType, $forExplain);

        $limitApplied = false;
        $truncateAfterFetch = false;
        if (!$forExplain && !$this->hasLimitClause($normalized)) {
            if ($queryType === 'SELECT') {
                $normalized .= ' LIMIT '.($limit + 1);
                $limitApplied = true;
            } elseif ($queryType === 'SHOW') {
                $truncateAfterFetch = true;
            }
        }

        return [
            'sql' => $normalized,
            'query_type' => $queryType,
            'limit_applied' => $limitApplied,
            'truncate_after_fetch' => $truncateAfterFetch
        ];
    }

    /**
     * @param string $sql
     * @return mixed
     */
    private function sanitizeSql(string $sql): string
    {
        $sql = trim($sql);
        if ($sql === '') {
            throw new InvalidArgumentException('Query must not be empty');
        }

        $sql = preg_replace('/;+\s*$/', '', $sql) ?? $sql;
        if (preg_match('/;/', $sql)) {
            throw new InvalidArgumentException('Only a single SQL statement is allowed');
        }

        return $this->stripLeadingComments($sql);
    }

    /**
     * @param string $sql
     * @return mixed
     */
    private function stripLeadingComments(string $sql): string
    {
        $trimmed = ltrim($sql);

        while ($trimmed !== '') {
            if (str_starts_with($trimmed, '--') || str_starts_with($trimmed, '#')) {
                $newlinePos = strpos($trimmed, "\n");
                if ($newlinePos === false) {
                    return '';
                }
                $trimmed = ltrim(substr($trimmed, $newlinePos + 1));
                continue;
            }

            if (str_starts_with($trimmed, '/*')) {
                $endPos = strpos($trimmed, '*/');
                if ($endPos === false) {
                    throw new InvalidArgumentException('Unclosed SQL comment');
                }
                $trimmed = ltrim(substr($trimmed, $endPos + 2));
                continue;
            }

            break;
        }

        if ($trimmed === '') {
            throw new InvalidArgumentException('Query must not be empty');
        }

        return $trimmed;
    }

    /**
     * @param string $sql
     */
    private function getQueryType(string $sql): string
    {
        if (!preg_match('/^([A-Z]+)/i', $sql, $matches)) {
            throw new InvalidArgumentException('Unable to detect SQL command');
        }

        return strtoupper($matches[1]);
    }

    /**
     * @param string $sql
     * @param string $queryType
     * @param bool $forExplain
     */
    private function assertReadOnlyQuery(string $sql, string $queryType, bool $forExplain): void
    {
        $allowed = $forExplain
            ? ['SELECT']
            : ['SELECT', 'SHOW', 'DESCRIBE', 'DESC'];

        if (!in_array($queryType, $allowed, true)) {
            throw new InvalidArgumentException(
                'Only '.implode(', ', $allowed).' statements are allowed'
            );
        }

        $blockedPatterns = [
            '/\b(INSERT|UPDATE|DELETE|REPLACE|ALTER|DROP|TRUNCATE|CREATE|GRANT|REVOKE|CALL|LOCK|UNLOCK|HANDLER|LOAD|SET|USE|DO)\b/i',
            '/\bINTO\s+(OUTFILE|DUMPFILE)\b/i',
            '/\bFOR\s+UPDATE\b/i'
        ];

        foreach ($blockedPatterns as $pattern) {
            if (preg_match($pattern, $sql)) {
                throw new InvalidArgumentException('Only read-only SQL is allowed');
            }
        }
    }

    /**
     * @param string $sql
     */
    private function hasLimitClause(string $sql): bool
    {
        return (bool) preg_match('/\blimit\b/i', $sql);
    }

    /**
     * @param PDOStatement $stmt
     * @param array $rows
     * @return mixed
     */
    private function extractColumns(PDOStatement $stmt, array $rows): array
    {
        $columns = [];
        $columnCount = $stmt->columnCount();
        for ($index = 0; $index < $columnCount; $index++) {
            $meta = $stmt->getColumnMeta($index) ?: [];
            $columns[] = [
                'name' => $meta['name'] ?? $this->fallbackColumnName($rows, $index),
                'native_type' => $meta['native_type'] ?? null,
                'table' => $meta['table'] ?? null
            ];
        }

        return $columns;
    }

    /**
     * @param array $rows
     * @param int $index
     */
    private function fallbackColumnName(array $rows, int $index): string
    {
        if (!empty($rows)) {
            $keys = array_keys($rows[0]);
            if (isset($keys[$index])) {
                return (string) $keys[$index];
            }
        }

        return 'column_'.($index + 1);
    }

    /**
     * @param string $value
     * @param string $label
     * @return mixed
     */
    private function validateIdentifier(string $value, string $label): string
    {
        $value = trim($value);
        if ($value === '') {
            throw new InvalidArgumentException("Invalid $label name: $value");
        }

        if (preg_match('/[\x00-\x1F\x7F]/', $value) || str_contains($value, '`') || str_contains($value, ';')) {
            throw new InvalidArgumentException("Invalid $label name: $value");
        }

        return $value;
    }
}