<?php
/**
 * Lightweight dependency-free unit tests for pure helpers in include/config.php.
 * Run: php tests/php/run_tests.php
 */

require_once __DIR__ . '/../../source/usr/local/emhttp/plugins/aspire-unraid/include/config.php';

$tests = 0;
$failures = 0;

function test(string $name, callable $fn): void {
    global $tests, $failures;
    $tests++;
    try {
        $fn();
        echo "PASS  {$name}\n";
    } catch (Throwable $e) {
        $failures++;
        echo "FAIL  {$name}: {$e->getMessage()}\n";
    }
}

function assert_true(bool $cond, string $msg = 'expected true'): void {
    if (!$cond) {
        throw new RuntimeException($msg);
    }
}

function assert_same($expected, $actual, string $msg = ''): void {
    if ($expected !== $actual) {
        throw new RuntimeException(($msg ? $msg . ' — ' : '') . 'expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
    }
}

test('default config contains cron/backup keys', function () {
    $cfg = aspire_default_config();
    assert_true(array_key_exists('WATCHDOG_CRON_ENABLED', $cfg));
    assert_true(array_key_exists('WATCHDOG_CRON_SCHEDULE', $cfg));
    assert_true(array_key_exists('AUTO_BACKUP_ENABLED', $cfg));
    assert_true(array_key_exists('AUTO_BACKUP_SCHEDULE', $cfg));
    assert_true(array_key_exists('AUTO_BACKUP_KEEP', $cfg));
    assert_same('false', $cfg['WATCHDOG_CRON_ENABLED']);
    assert_same('5', $cfg['AUTO_BACKUP_KEEP']);
});

test('validate_unraid_path accepts /mnt paths and rejects invalid ones', function () {
    assert_same(null, aspire_validate_unraid_path('/mnt/user/appdata/aspire-unraid'));
    assert_same(null, aspire_validate_unraid_path('/mnt/cache/appdata/demo/'));
    assert_true(aspire_validate_unraid_path('/boot/config/plugins') !== null);
    assert_true(aspire_validate_unraid_path('/mnt/user/../etc') !== null);
    assert_true(aspire_validate_unraid_path('') !== null);
});

test('is_safe_delete_path protects core directories', function () {
    $cfg = aspire_default_config();
    assert_true(!aspire_is_safe_delete_path('/mnt/user', $cfg));
    assert_true(!aspire_is_safe_delete_path('/mnt/user/appdata', $cfg));
    assert_true(!aspire_is_safe_delete_path('/mnt/user/appdata/aspire-unraid', $cfg));
    assert_true(!aspire_is_safe_delete_path('/mnt/user/appdata/aspire-unraid/projects', $cfg));
    assert_true(aspire_is_safe_delete_path('/mnt/user/appdata/aspire-unraid/projects/demo-app', $cfg));
    assert_true(!aspire_is_safe_delete_path('/tmp/demo', $cfg));
});

test('allocate_port skips already used ports', function () {
    $projects = [
        ['dashboard_port' => 18888],
        ['dashboard_port' => 18889],
    ];
    assert_same(18890, aspire_allocate_port($projects, 18888));
    assert_same(19000, aspire_allocate_port($projects, 19000));
});

test('sanitize_resource_name produces unique slug', function () {
    $used = [];
    assert_same('my-app', aspire_sanitize_resource_name('My App', $used));
    assert_same('my-app-2', aspire_sanitize_resource_name('My App', $used));
    assert_same('app-123', aspire_sanitize_resource_name('123', $used));
});

test('parse_docker_image_ref handles tags and registries', function () {
    assert_same(['image' => 'nginx', 'tag' => 'latest'], aspire_parse_docker_image_ref('nginx'));
    assert_same(['image' => 'nginx', 'tag' => '1.27'], aspire_parse_docker_image_ref('nginx:1.27'));
    assert_same(['image' => 'localhost:5000/app', 'tag' => 'latest'], aspire_parse_docker_image_ref('localhost:5000/app'));
    assert_same(['image' => 'localhost:5000/app', 'tag' => 'v2'], aspire_parse_docker_image_ref('localhost:5000/app:v2'));
});

test('parse_env_file parses exports, comments and quotes', function () {
    $tmp = tempnam(sys_get_temp_dir(), 'aspire-env-');
    file_put_contents($tmp, "# comment\nFOO=bar\nexport BAZ=\"hello world\"\nQUX='single'\nINVALID LINE\n");
    $parsed = aspire_parse_env_file($tmp);
    @unlink($tmp);
    assert_same('bar', $parsed['FOO'] ?? null);
    assert_same('hello world', $parsed['BAZ'] ?? null);
    assert_same('single', $parsed['QUX'] ?? null);
    assert_same(false, array_key_exists('INVALID LINE', $parsed));
});

test('infer_port_scheme maps known ports', function () {
    assert_same('https', aspire_infer_port_scheme(443));
    assert_same('https', aspire_infer_port_scheme(8443));
    assert_same('tcp', aspire_infer_port_scheme(5432));
    assert_same('tcp', aspire_infer_port_scheme(6379));
    assert_same('http', aspire_infer_port_scheme(8080));
});

test('normalize_path collapses slashes and backslashes', function () {
    assert_same('/mnt/user/appdata/a', aspire_normalize_path('/mnt/user//appdata/a'));
    assert_same('/mnt/user/appdata/a', aspire_normalize_path('\\mnt\\user\\appdata\\a'));
});

test('cron schedule validation accepts 5-field expressions and rejects injection', function () {
    assert_true(aspire_cron_schedule_valid('*/5 * * * *'));
    assert_true(aspire_cron_schedule_valid('0 3 * * 1-5'));
    assert_true(!aspire_cron_schedule_valid('* * * *'));
    assert_true(!aspire_cron_schedule_valid('*/5 * * * *; rm -rf /'));
    assert_true(!aspire_cron_schedule_valid(''));
});

test('csrf token validation compares constant-time against expected token', function () {
    assert_true(aspire_validate_csrf_token('abc123', 'abc123'));
    assert_true(!aspire_validate_csrf_token('abc124', 'abc123'));
    assert_true(!aspire_validate_csrf_token('', 'abc123'));
    assert_true(!aspire_validate_csrf_token('abc123', ''));
});

test('validate_file_under_root blocks traversal and outside roots', function () {
    assert_same(null, aspire_validate_file_under_root('/mnt/user/projects/app/.env', '/mnt/user/projects/app'));
    assert_same(null, aspire_validate_file_under_root('/mnt/user/projects/app/sub/appsettings.json', '/mnt/user/projects/app'));
    assert_true(aspire_validate_file_under_root('/mnt/user/projects/app/../../etc/passwd', '/mnt/user/projects/app') !== null);
    assert_true(aspire_validate_file_under_root('/etc/passwd', '/mnt/user/projects/app') !== null);
    assert_true(aspire_validate_file_under_root('/mnt/user/projects/other/.env', '/mnt/user/projects/app') !== null);
    assert_true(aspire_validate_file_under_root('/mnt/user/projects/app/.env', '') !== null);
});

test('backup_file_safe rejects traversal and accepts real files', function () {
    $dir = sys_get_temp_dir() . '/aspire-backup-test-' . bin2hex(random_bytes(4));
    mkdir($dir, 0700, true);
    $good = $dir . '/demo-20260101-000000.tar.gz';
    file_put_contents($good, 'x');
    assert_true(aspire_backup_file_safe($dir, 'demo-20260101-000000.tar.gz'));
    assert_true(!aspire_backup_file_safe($dir, '../demo-20260101-000000.tar.gz'));
    assert_true(!aspire_backup_file_safe($dir, 'missing.tar.gz'));
    assert_true(!aspire_backup_file_safe($dir, 'notes.txt'));
    @unlink($good);
    @rmdir($dir);
});

echo "\n{$tests} tests, {$failures} failures\n";
exit($failures > 0 ? 1 : 0);
