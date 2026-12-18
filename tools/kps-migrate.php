<?php

declare(strict_types=1);

/** Return an append-only plan; never bootstrap an empty or unknown database. */
function kpsMigrationPlan(array $files, array $ledger): array
{
    $names = [];
    foreach ($files as $file) {
        $name = basename($file['path'], '.php');
        if (!preg_match('/^\d{4}_\d{2}_\d{2}_\d{6}_[a-z0-9_]+$/D', $name) || isset($names[$name])) {
            throw new RuntimeException('Invalid or duplicate migration filename.');
        }
        if (!is_file($file['path']) || !hash_equals($file['sha256'], hash_file('sha256', $file['path']))) {
            throw new RuntimeException('Migration file checksum mismatch.');
        }
        $names[$name] = $file['path'];
    }
    ksort($names);
    if (count($ledger) < 24 || count(array_unique($ledger)) !== count($ledger)) {
        throw new RuntimeException('Expected an existing KPS database with at least 24 unique migrations.');
    }
    if (array_diff($ledger, array_keys($names))) {
        throw new RuntimeException('Database has migrations absent from this release; stop and inspect.');
    }
    sort($ledger);
    // Pending migrations must be a suffix, not a hole in the applied history.
    if (array_slice(array_keys($names), 0, count($ledger)) !== $ledger) {
        throw new RuntimeException('Migration history has a gap; stop and inspect.');
    }
    return [
        'pending' => array_values(array_diff(array_keys($names), $ledger)),
        'applied_count' => count($ledger),
        'ledger_sha256' => hash('sha256', json_encode($ledger, JSON_THROW_ON_ERROR)),
        'paths' => $names,
    ];
}

const KPS_WEBSITE_SEEDER = 'WebsiteLeadPermissionSeeder';
const KPS_WEBSITE_MIGRATION = '2026_12_18_000000_add_website_lead_workflow';

/** Only the reviewed grant seeder is callable. No class or path is taken from the console. */
function kpsCheckSeedSource(string $backend, array $request, array $paths): string
{
    if (($request['seeder'] ?? null) !== KPS_WEBSITE_SEEDER || !isset($paths[KPS_WEBSITE_MIGRATION])) {
        throw new RuntimeException('Unsupported seeder or release missing the website lead workflow migration.');
    }
    $file = $backend.'/database/seeders/WebsiteLeadPermissionSeeder.php';
    if (!is_file($file) || !hash_equals(hash_file('sha256', $file), (string) ($request['seeder_sha256'] ?? ''))) {
        throw new RuntimeException('Seeder file checksum mismatch.');
    }
    return realpath($file);
}

/** Read-only. Describe all intended grants, including missing permission definitions. */
function kpsWebsiteSeedPlan(PDO $pdo): array
{
    $roles = ['ADMIN', 'EXECUTIVE_ASSISTANT', 'OWNER', 'SALES_MANAGER', 'SALES_STAFF'];
    $permissions = ['leads.website.manage', 'leads.website.receive', 'leads.website.view'];
    $roleIds = $pdo->query("SELECT code, id FROM roles WHERE code IN ('ADMIN','EXECUTIVE_ASSISTANT','OWNER','SALES_MANAGER','SALES_STAFF') ORDER BY code")
        ->fetchAll(PDO::FETCH_KEY_PAIR);
    $missingRoles = array_diff($roles, array_keys($roleIds));
    if ($missingRoles) {
        throw new RuntimeException('Missing roles: '.implode(', ', $missingRoles).'. No roles will be created.');
    }
    $definitions = $pdo->query("SELECT code, id, module FROM permissions WHERE code IN ('leads.website.manage','leads.website.receive','leads.website.view') ORDER BY code")
        ->fetchAll(PDO::FETCH_ASSOC);
    $permissionIds = [];
    foreach ($definitions as $row) {
        if ($row['module'] !== 'website_leads' || !in_array($row['code'], $permissions, true)) {
            throw new RuntimeException('Unexpected website permission definition. Review before seeding.');
        }
        $permissionIds[$row['code']] = $row['id'];
    }
    $existing = [];
    if ($permissionIds) {
        $query = $pdo->prepare('SELECT role_id, permission_id, data_scope FROM role_permissions WHERE role_id IN (?,?,?,?,?) AND permission_id IN ('
            .implode(',', array_fill(0, count($permissionIds), '?')).') ORDER BY role_id, permission_id');
        $query->execute([...array_values($roleIds), ...array_values($permissionIds)]);
        foreach ($query->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $existing[$row['role_id']][$row['permission_id']] = $row['data_scope'];
        }
    }
    $missing = [];
    foreach ($roles as $role) {
        $grants = $existing[$roleIds[$role]] ?? [];
        $scope = $role === 'SALES_STAFF' ? 'OWN' : 'ORGANIZATION';
        foreach ($permissions as $code) {
            $required = !($role === 'SALES_STAFF' && $code === 'leads.website.manage')
                && !($role === 'EXECUTIVE_ASSISTANT' && $code === 'leads.website.receive');
            $id = $permissionIds[$code] ?? null;
            if ($id !== null && array_key_exists($id, $grants)) {
                if (!$required || $grants[$id] !== $scope) {
                    throw new RuntimeException("Conflicting grant: $role $code. No existing grant will be changed.");
                }
            } elseif ($required) {
                $missing[] = "$role $code $scope";
            }
        }
    }
    return [
        'missing_permissions' => array_values(array_diff($permissions, array_keys($permissionIds))),
        'missing_grants' => $missing,
        'sha256' => hash('sha256', json_encode([$roleIds, $permissionIds, $existing], JSON_THROW_ON_ERROR)),
    ];
}

function kpsVerifySeedPlan(array $plan, string $expectedHash): void
{
    if (!hash_equals($plan['sha256'], $expectedHash)) {
        throw new RuntimeException('Permissions changed after preview. Preview again.');
    }
}

function kpsCheckSeedExecution(array $plan, string $mode, string $expectedHash): void
{
    kpsVerifySeedPlan($plan['seed'], $expectedHash);
    if ($mode === 'seed-execute' && $plan['pending']) {
        throw new RuntimeException('Pending migrations. Apply migrations before seeding.');
    }
}

/** Check the same connection and verify all 13 grants before committing the seeder transaction. */
function kpsApplyWebsiteSeed(PDO $pdo, string $expectedHash): array
{
    $connection = Illuminate\Support\Facades\DB::connection();
    if ($connection->getPdo() !== $pdo || $connection->getReadPdo() !== $pdo) {
        throw new RuntimeException('Seeder connection differs from the verified target.');
    }
    return $connection->transaction(static function () use ($pdo, $expectedHash): array {
        $before = kpsWebsiteSeedPlan($pdo);
        kpsVerifySeedPlan($before, $expectedHash);
        if ($before['missing_grants'] === []) {
            return $before;
        }
        (new Database\Seeders\WebsiteLeadPermissionSeeder())->run();
        $after = kpsWebsiteSeedPlan($pdo);
        if ($after['missing_permissions'] || $after['missing_grants']) {
            throw new RuntimeException('Website grant verification failed. Rolling back permission changes.');
        }
        return $after;
    });
}

function kpsRunMigrationTool(array $p, string $backend): array
{
    $profile = $p['profile'];
    if (!in_array($profile['environment'], ['staging', 'production'], true)
        || $profile['database'] !== 'kps_internal'
        || (int) $profile['port'] !== 4000
        || !preg_match('/^[a-zA-Z0-9.-]+$/D', $profile['host'])
        || !preg_match('/^[a-zA-Z0-9]+\.kps_(ci_)?migrator$/D', $profile['username'])) {
        throw new RuntimeException('Invalid target profile.');
    }
    if (!is_file($profile['ca']) || !hash_equals($profile['ca_sha256'], hash_file('sha256', $profile['ca']))) {
        throw new RuntimeException('CA file missing or changed.');
    }
    $seedMode = in_array($p['mode'], ['seed-plan', 'seed-migrate', 'seed-execute'], true);
    if (!$seedMode && (!in_array($p['mode'], ['plan', 'execute'], true) || isset($p['seeder']))) {
        throw new RuntimeException('Unsupported mode.');
    }
    $pdo = new PDO(
        "mysql:host={$profile['host']};port=4000;dbname=kps_internal;charset=utf8mb4",
        $profile['username'], $p['password'], [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_TIMEOUT => 20,
            PDO::MYSQL_ATTR_SSL_CA => $profile['ca'],
            PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT => true,
        ]
    );
    $identity = $pdo->query('SELECT DATABASE() AS db, CURRENT_USER() AS account')->fetch(PDO::FETCH_ASSOC);
    if ($identity['db'] !== 'kps_internal' || explode('@', $identity['account'])[0] !== $profile['username']) {
        throw new RuntimeException('Authenticated database/account does not match profile.');
    }
    $tls = $pdo->query("SHOW SESSION STATUS LIKE 'Ssl_cipher'")->fetch(PDO::FETCH_ASSOC);
    if (empty($tls['Value'])) {
        throw new RuntimeException('TLS required.');
    }
    $readLedger = static fn (): array => $pdo->query('SELECT migration FROM migrations ORDER BY migration')->fetchAll(PDO::FETCH_COLUMN);
    $plan = kpsMigrationPlan($p['files'], $readLedger());
    $plan['account'] = $identity['account'];
    if ($seedMode) {
        $seedFile = kpsCheckSeedSource($backend, $p, $plan['paths']);
        $plan['seed'] = kpsWebsiteSeedPlan($pdo);
    }
    if (in_array($p['mode'], ['plan', 'seed-plan'], true)) {
        unset($plan['paths']);
        return $plan;
    }
    if (!hash_equals($plan['ledger_sha256'], (string) $p['expected_ledger'])) {
        throw new RuntimeException('Ledger changed after plan; no migrations executed.');
    }
    if ($seedMode) {
        kpsCheckSeedExecution($plan, $p['mode'], (string) ($p['expected_seed'] ?? ''));
    }
    if ($p['mode'] !== 'seed-execute' && $plan['pending'] === []) {
        return ['executed' => [], 'applied_count' => $plan['applied_count']];
    }
    require $backend.'/vendor/autoload.php';
    $app = require $backend.'/bootstrap/app.php';
    $kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
    $kernel->bootstrap();
    if ($p['mode'] === 'seed-execute') {
        // Do not inherit a local .env connection prefix or read/write replicas.
        config(['database.connections.mysql.prefix' => '', 'database.connections.mysql.read' => null,
            'database.connections.mysql.write' => null]);
    }
    config([
        'database.default' => 'mysql',
        'database.connections.mysql.url' => null,
        'database.connections.mysql.host' => $profile['host'],
        'database.connections.mysql.port' => 4000,
        'database.connections.mysql.database' => 'kps_internal',
        'database.connections.mysql.username' => $profile['username'],
        'database.connections.mysql.password' => $p['password'],
        'database.connections.mysql.unix_socket' => '',
        'database.connections.mysql.options' => [
            PDO::MYSQL_ATTR_SSL_CA => $profile['ca'],
            PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT => true,
        ],
    ]);
    Illuminate\Support\Facades\DB::purge('mysql');
    $connection = Illuminate\Support\Facades\DB::connection('mysql');
    $connection->setPdo($pdo)->setReadPdo($pdo);
    if ($p['mode'] === 'seed-execute') {
        $connection->setReconnector(static function (): never {
            throw new RuntimeException('Verified seeder connection lost. Preview again.');
        });
        $loaded = new ReflectionClass(Database\Seeders\WebsiteLeadPermissionSeeder::class);
        if (realpath($loaded->getFileName()) !== $seedFile || kpsCheckSeedSource($backend, $p, $plan['paths']) !== $seedFile) {
            throw new RuntimeException('Unexpected seeder implementation.');
        }
        $seed = kpsApplyWebsiteSeed($pdo, $p['expected_seed']);
        return ['seed' => $seed, 'applied_count' => $plan['applied_count']];
    }
    $executed = [];
    foreach ($plan['pending'] as $name) {
        $file = $plan['paths'][$name];
        // Recheck every file immediately before invoking the migrator.
        kpsMigrationPlan($p['files'], $readLedger());
        $exit = $kernel->call('migrate', [
            '--database' => 'mysql', '--path' => [$file], '--realpath' => true,
            '--force' => true, '--no-interaction' => true,
        ]);
        if ($exit !== 0 || !in_array($name, $readLedger(), true)) {
            throw new RuntimeException('Migration failed: '.$name.'. Inspect schema and ledger before retrying.');
        }
        $executed[] = $name;
    }
    $after = kpsMigrationPlan($p['files'], $readLedger());
    if ($after['pending'] !== []) {
        throw new RuntimeException('Pending migrations remain after execution.');
    }
    return ['executed' => $executed, 'applied_count' => $after['applied_count']];
}

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    try {
        $input = json_decode(base64_decode(trim(stream_get_contents(STDIN)), true), true, 512, JSON_THROW_ON_ERROR);
        echo json_encode(kpsRunMigrationTool($input, $argv[1]), JSON_THROW_ON_ERROR).PHP_EOL;
    } catch (Throwable $e) {
        // Never print a connection string, credential input, stack, or SQL to logs.
        $message = $e instanceof PDOException
            ? 'Database connection/SQL failed (code '.$e->getCode().'). Check account, grants, endpoint and schema.'
            : ($e instanceof RuntimeException && !($e instanceof Illuminate\Database\QueryException)
                ? $e->getMessage() : 'Runner failed. Inspect database schema/ledger before retrying.');
        if (isset($input['password']) && $input['password'] !== '') {
            $message = str_replace($input['password'], '[REDACTED]', $message);
        }
        fwrite(STDERR, 'STOP: '.$message.PHP_EOL);
        exit(1);
    }
}
