<?php

declare(strict_types=1);

// Exercise the real release seeder without loading .env, Artisan or a remote connection.
use Illuminate\Database\Capsule\Manager;
use Illuminate\Support\Facades\Facade;

require __DIR__.'/../backend/vendor/autoload.php';
require __DIR__.'/kps-migrate.php';

$db = new Manager;
$db->addConnection(['driver' => 'sqlite', 'database' => ':memory:']);
$db->bootEloquent();
$db->getContainer()->instance('db', $db->getDatabaseManager());
Facade::setFacadeApplication($db->getContainer());
$conn = $db->getConnection();
$pdo = $conn->getPdo();
$pdo->exec(<<<'SQL'
    CREATE TABLE roles (id INTEGER PRIMARY KEY, code TEXT UNIQUE);
    CREATE TABLE permissions (id INTEGER PRIMARY KEY, code TEXT UNIQUE, name TEXT, module TEXT, created_at TEXT, updated_at TEXT);
    CREATE TABLE role_permissions (role_id INTEGER, permission_id INTEGER, data_scope TEXT, created_at TEXT, updated_at TEXT,
        UNIQUE(role_id, permission_id));
    INSERT INTO roles (id, code) VALUES (1, 'OWNER'), (2, 'ADMIN'), (3, 'SALES_MANAGER'), (4, 'SALES_STAFF'),
        (5, 'EXECUTIVE_ASSISTANT'), (6, 'HR_MANAGER');
    INSERT INTO permissions (code, name, module) VALUES ('other.view', 'Other', 'other');
    INSERT INTO role_permissions (role_id, permission_id, data_scope) VALUES (6, 1, 'DEPARTMENT');
    SQL);

$check = static function (bool $pass, string $case): void {
    if (!$pass) {
        throw new LogicException("Failed: $case");
    }
};
$reject = static function (callable $action, string $case): void {
    try {
        $action();
    } catch (PDOException $e) {
        throw $e;
    } catch (RuntimeException) {
        return;
    }
    throw new LogicException("Expected rejection: $case");
};
$changes = static fn (): int => (int) $pdo->query('SELECT total_changes()')->fetchColumn();
$grants = static fn (): array => $pdo->query(<<<'SQL'
    SELECT r.code || ' ' || p.code || ' ' || COALESCE(rp.data_scope, 'NULL')
    FROM role_permissions rp JOIN roles r ON r.id = rp.role_id JOIN permissions p ON p.id = rp.permission_id
    ORDER BY 1
    SQL)->fetchAll(PDO::FETCH_COLUMN);

$pdo->exec('PRAGMA query_only = ON');
$plan = kpsWebsiteSeedPlan($pdo);
$pdo->exec('PRAGMA query_only = OFF');
$check(count($plan['missing_permissions']) === 3 && count($plan['missing_grants']) === 13, 'initial read-only plan');
$apply = static fn () => kpsApplyWebsiteSeed($pdo, $plan['sha256']);

// Neither a mismatched default connection nor a separate read connection is a safe target.
$other = new PDO('sqlite::memory:');
$conn->setReadPdo($other);
$reject($apply, 'different read PDO');
$conn->setReadPdo($pdo)->setPdo($other);
$reject($apply, 'different write PDO');
$conn->setPdo($pdo);

// INSERT OR IGNORE may silently skip a grant. Postflight must roll back the whole operation.
$pdo->exec('CREATE TRIGGER skip_grant BEFORE INSERT ON role_permissions WHEN NEW.role_id = 5 BEGIN SELECT RAISE(IGNORE); END');
$reject($apply, 'incomplete grant set');
$check(!$pdo->inTransaction() && $conn->transactionLevel() === 0, 'transaction closed');
$check($grants() === ['HR_MANAGER other.view DEPARTMENT'] && (int) $pdo->query('SELECT COUNT(*) FROM permissions')->fetchColumn() === 1, 'rollback');
$pdo->exec('DROP TRIGGER skip_grant');

$after = $apply();
$check($after['missing_permissions'] === [] && $after['missing_grants'] === [], 'verified postflight');
$expected = ['HR_MANAGER other.view DEPARTMENT'];
foreach (['OWNER', 'ADMIN', 'SALES_MANAGER', 'SALES_STAFF', 'EXECUTIVE_ASSISTANT'] as $role) {
    $suffixes = match ($role) {
        'SALES_STAFF' => ['view', 'receive'],
        'EXECUTIVE_ASSISTANT' => ['view', 'manage'],
        default => ['view', 'manage', 'receive'],
    };
    foreach ($suffixes as $suffix) {
        $expected[] = "$role leads.website.$suffix ".($role === 'SALES_STAFF' ? 'OWN' : 'ORGANIZATION');
    }
}
sort($expected);
$check($grants() === $expected, 'exact scopes and unrelated permissions preserved');

$pdo->exec('DELETE FROM role_permissions WHERE role_id = 5');
$upgrade = kpsWebsiteSeedPlan($pdo);
$check($upgrade['missing_permissions'] === [] && $upgrade['missing_grants'] === [
    'EXECUTIVE_ASSISTANT leads.website.manage ORGANIZATION',
    'EXECUTIVE_ASSISTANT leads.website.view ORGANIZATION',
], 'exact preview on existing installation');
$before = $changes();
$reject($apply, 'stale plan');
$check($before === $changes(), 'stale plan made no writes');
$done = kpsApplyWebsiteSeed($pdo, $upgrade['sha256']);
$check($changes() === $before + 2 && $grants() === $expected, 'only two assistant grants inserted');
$pdo->exec('PRAGMA query_only = ON');
kpsApplyWebsiteSeed($pdo, $done['sha256']);
$pdo->exec('PRAGMA query_only = OFF');

foreach ([
    'missing role' => 'DELETE FROM roles WHERE id = 5',
    'wrong module' => "UPDATE permissions SET module = 'other' WHERE code = 'leads.website.view'",
    'wrong scope' => "UPDATE role_permissions SET data_scope = 'ORGANIZATION' WHERE role_id = 4",
    'null scope' => 'UPDATE role_permissions SET data_scope = NULL WHERE role_id = 5',
    'sales manage' => "INSERT INTO role_permissions SELECT 4, id, 'OWN', NULL, NULL FROM permissions WHERE code = 'leads.website.manage'",
    'assistant receive' => "INSERT INTO role_permissions SELECT 5, id, 'ORGANIZATION', NULL, NULL FROM permissions WHERE code = 'leads.website.receive'",
] as $case => $sql) {
    $pdo->beginTransaction();
    $pdo->exec($sql);
    $reject(fn () => kpsWebsiteSeedPlan($pdo), $case);
    $pdo->rollBack();
}

echo "PASS: SQLite-only website seeder plan, guards, rollback and exact grant checks.\n";
