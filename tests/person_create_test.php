<?php
/**
 * Run: php manager_main/tests/person_create_test.php [--mariadb]
 * SQLite runs in memory; MariaDB uses session-local temporary tables only.
 */
declare(strict_types=1);

$root = dirname(__DIR__);
require_once $root . '/app/Core/AuditsChanges.php';
require_once $root . '/app/Core/Model.php';
require_once $root . '/app/Core/ValidationException.php';
require_once $root . '/app/Models/Person.php';
require_once $root . '/app/Helpers/Helper.php';

class CreatePersonTestModel extends App\Models\Person
{
    public function __construct(PDO $db)
    {
        $this->db = $db;
    }
}

function check(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

if (in_array('--mariadb', $argv, true)) {
    require_once $root . '/app/Core/Config.php';
    require_once $root . '/app/Core/Database.php';
    $db = App\Core\Database::getInstance();
    // Provisioning uses a multi-statement connection. Any warning corrupts the HTTP JSON response.
    set_error_handler(static function (int $severity, string $message, string $file, int $line): never {
        throw new ErrorException($message, 0, $severity, $file, $line);
    });
    try {
        $multiStatementDb = App\Core\Database::getManagerConnection(true);
        check((int) $multiStatementDb->query('SELECT 1')->fetchColumn() === 1, 'Multi-statement connection must open without warnings.');
    } finally {
        restore_error_handler();
    }
    foreach (['people', 'users', 'phone_numbers', 'emails', 'addresses', 'tenants', 'tenant_users', 'neighborhoods', 'cities', 'states'] as $table) {
        $db->exec("CREATE TEMPORARY TABLE `test_$table` LIKE `$table`");
        $db->exec("ALTER TABLE `test_$table` RENAME TO `$table`");
    }
    $db->exec("SET SESSION sql_mode = 'STRICT_TRANS_TABLES,NO_ZERO_DATE,NO_ZERO_IN_DATE'");
} else {
    $db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $db->exec(<<<'SQL'
CREATE TABLE people (id INTEGER PRIMARY KEY, name TEXT NOT NULL, fantasy TEXT NOT NULL,
 type TEXT NOT NULL, role TEXT NOT NULL, document TEXT UNIQUE NOT NULL, active INTEGER,
 birthdate TEXT, created TEXT, modified TEXT);
CREATE TABLE users (id INTEGER PRIMARY KEY, person_id INTEGER, tenant_id INTEGER, username TEXT UNIQUE,
 password TEXT, type TEXT, active INTEGER, created TEXT, modified TEXT);
CREATE TABLE phone_numbers (id INTEGER PRIMARY KEY, person_id INTEGER, phone_number TEXT, observations TEXT, created TEXT, modified TEXT);
CREATE TABLE emails (id INTEGER PRIMARY KEY, person_id INTEGER, email TEXT, observations TEXT, is_login INTEGER, created TEXT, modified TEXT);
CREATE TABLE addresses (id INTEGER PRIMARY KEY, person_id INTEGER, zip_code TEXT, street TEXT, number TEXT,
 observations TEXT, neighborhood_id INTEGER, created TEXT, modified TEXT);
CREATE TABLE neighborhoods (id INTEGER PRIMARY KEY, name TEXT, city_id INTEGER);
CREATE TABLE cities (id INTEGER PRIMARY KEY, name TEXT, state_id INTEGER);
CREATE TABLE states (id INTEGER PRIMARY KEY, name TEXT);
CREATE TABLE tenants (id INTEGER PRIMARY KEY, database_number TEXT, status TEXT, observations TEXT);
CREATE TABLE tenant_users (tenant_id INTEGER, user_id INTEGER, role TEXT, created TEXT);
SQL);
}

$model = new CreatePersonTestModel($db);
$input = [
    'person' => ['name' => 'Cadastro teste', 'fantasy' => 'Teste', 'type' => 'individual', 'document' => '529.982.247-25', 'birthdate' => '10/12/1990'],
    'user' => ['username' => 'cadastro.teste', 'password' => 'test-password', 'type' => 'user'],
    'tenant' => ['mode' => 'none'],
    'phones' => [2 => ['number' => '(11) 99999-0000', 'notes' => 'Teste']],
    'emails' => [3 => ['address' => 'cadastro@example.test', 'is_login' => '1']],
    'addresses' => [4 => ['zip_code' => '01001-000', 'street' => 'Rua teste', 'number' => '10', 'neighborhood_id' => '1']],
];

$result = $model->create($input);
$saved = $model->findAllByPersonId($result['person_id']);
check($db->query('SELECT role FROM people')->fetchColumn() === 'user', 'Central person must have the user role.');
check($saved['person']['document'] === '52998224725', 'Document must be normalized.');
check($saved['person']['birthdate'] === '1990-12-10', 'Birthdate must be converted.');
check(count($saved['phones']) === 1 && count($saved['emails']) === 1 && count($saved['addresses']) === 1, 'Related records must persist with sparse indexes.');
check(password_verify('test-password', $db->query('SELECT password FROM users')->fetchColumn()), 'Password must be hashed.');

try {
    $model->create($input);
    throw new RuntimeException('Duplicate document was accepted.');
} catch (InvalidArgumentException $e) {
    check($e->getMessage() === 'Este documento já está cadastrado.', 'Duplicate must produce a validation error.');
    check($e instanceof App\Core\ValidationException && isset($e->getErrors()['person[document]']), 'Duplicate must identify its form control.');
}

foreach (['user[username]', 'phones[2][number]', 'emails[3][address]', 'tenant[mode]'] as $field) {
    $invalid = $input;
    $invalid['person']['document'] = '11144477735';
    $invalid['user']['username'] = 'outro.usuario';
    $invalid['phones'][2]['number'] = '11988880000';
    $invalid['emails'][3]['address'] = 'outro@example.test';
    if ($field === 'user[username]') {
        $invalid['user']['username'] = $input['user']['username'];
    } elseif ($field === 'phones[2][number]') {
        $invalid['phones'] = $input['phones'];
    } elseif ($field === 'emails[3][address]') {
        $invalid['emails'] = $input['emails'];
    } else {
        $invalid['user']['type'] = 'root';
        $invalid['tenant']['mode'] = 'new';
    }
    try {
        $model->create($invalid);
        throw new RuntimeException("Invalid value was accepted for $field.");
    } catch (App\Core\ValidationException $e) {
        check(isset($e->getErrors()[$field]), "Validation must identify $field.");
    }
}

// A failure after inserting the person must roll back every write.
$input['person']['document'] = '11144477735';
$input['user']['username'] = 'rollback.teste';
$input['user']['password'] = []; // password_hash throws TypeError after the person INSERT.
unset($input['phones'], $input['emails']);
try {
    $model->create($input);
    throw new RuntimeException('Invalid password was accepted.');
} catch (TypeError $e) {
    check(!$db->inTransaction(), 'Throwable must roll back the transaction.');
    check((int) $db->query('SELECT COUNT(*) FROM people')->fetchColumn() === 1, 'Failed create must not retain the person.');
}

echo "Person create regression checks passed.\n";
