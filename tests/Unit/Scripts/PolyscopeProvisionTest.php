<?php

declare(strict_types=1);

use Symfony\Component\Process\Process;

/**
 * Polyscope provisioning must not report success over a failed copy (#2610).
 *
 * @command  php artisan test --compact tests/Unit/Scripts/PolyscopeProvisionTest.php
 */
it('exits non-zero and names the file when a copy fails', function () {
    $root = sys_get_temp_dir().'/polyscope-'.bin2hex(random_bytes(6));
    mkdir($root.'/source', 0777, true);
    mkdir($root.'/workspace/.env', 0777, true);
    file_put_contents($root.'/source/.env', 'APP_KEY=x');

    $process = new Process(
        [PHP_BINARY, dirname(__DIR__, 3).'/scripts/polyscope-provision.php'],
        $root.'/workspace',
        ['POLYSCOPE_ROOT_PATH' => $root.'/source'],
    );

    try {
        $process->run();

        expect($process->getExitCode())->toBe(1)
            ->and($process->getErrorOutput())->toContain('copy failed');
    } finally {
        unlink($root.'/source/.env');
        rmdir($root.'/source');
        rmdir($root.'/workspace/.env');
        rmdir($root.'/workspace');
        rmdir($root);
    }
})->coversNothing();
