<?php

declare(strict_types=1);

/**
 * Tests of the DirectAdmin adapter, without dependencies, on DirectAdmin's own PHP and against a build (the adapter
 * sits inside the shared core there):
 *
 *   php -n tests/unit/run.php <build folder>        (tools/qa.sh unit; as root, so JobRunner can run as a user)
 *
 * Every tests/unit/*Test.php returns an array of name => closure; a closure fails by throwing.
 */

$build = rtrim((string)($argv[1] ?? ''), '/');
if ($build === '' || !is_file($build . '/core/src/Autoload.php')) {
    fwrite(STDERR, "Usage: php -n tests/unit/run.php <build folder>\n");
    exit(2);
}
define('SP_AUTOLOAD', realpath($build . '/core/src/Autoload.php'));
require SP_AUTOLOAD;
require __DIR__ . '/Helpers.php';

$failed  = 0;
$passed  = 0;
$skipped = 0;
foreach (glob(__DIR__ . '/*Test.php') ?: [] as $testFile) {
    $suite = basename($testFile, '.php');
    foreach (require $testFile as $name => $test) {
        try {
            $test();
            $passed++;
        } catch (SkipTest $e) {
            $skipped++;
            echo 'SKIP ', $suite, ' / ', $name, ': ', $e->getMessage(), "\n";
        } catch (Throwable $e) {
            $failed++;
            echo 'FAIL ', $suite, ' / ', $name, "\n     ", get_class($e), ': ', $e->getMessage(), ' (', basename($e->getFile()), ':', $e->getLine(), ")\n";
        }
    }
}
echo $failed === 0 ? "OK, $passed tests" : "$failed failed, $passed passed", $skipped > 0 ? ", $skipped skipped" : '', "\n";
exit($failed === 0 ? 0 : 1);
