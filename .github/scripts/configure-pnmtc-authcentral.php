<?php

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Http;

// Private environments are updated on the server; no service keys leave the host.
function pnmtcEnvironmentValues(string $contents, array $values): string
{
    $lines = preg_split('/\r?\n/', $contents);
    $result = [];
    foreach ($lines as $line) {
        $key = explode('=', $line, 2)[0];
        if (! array_key_exists($key, $values)) {
            $result[] = $line;
        }
    }
    while ($result && end($result) === '') {
        array_pop($result);
    }
    foreach ($values as $key => $value) {
        if (! preg_match('/^[A-Z_]+$/', $key) || preg_match('/[\r\n]/', $value)) {
            throw new RuntimeException('Invalid environment update.');
        }
        $result[] = $key.'='.$value;
    }

    return implode("\n", $result)."\n";
}
function pnmtcAtomicEnvironmentWrite(string $path, string $contents): void
{
    if (fileowner($path) !== posix_geteuid()) {
        throw new RuntimeException('Environment ownership mismatch.');
    }
    $temp = tempnam(dirname($path), '.canteen-env-');
    try {
        if (file_put_contents($temp, $contents) === false || ! chmod($temp, fileperms($path) & 0777) || ! chgrp($temp, filegroup($path)) || ! rename($temp, $path)) {
            throw new RuntimeException('Cannot safely update an application environment.');
        }
    } finally {
        if (file_exists($temp)) {
            unlink($temp);
        }
    }
}
function pnmtcCacheConfiguration(string $directory): void
{
    $process = proc_open([PHP_BINARY, 'artisan', 'config:cache'], [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $directory);
    if (! is_resource($process)) {
        throw new RuntimeException('Cannot refresh application configuration.');
    }
    stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    stream_get_contents($pipes[2]);
    fclose($pipes[2]);
    if (proc_close($process) !== 0) {
        throw new RuntimeException('Application configuration cache failed.');
    }
}
if (defined('PNMTC_AUTH_ENV_TEST')) {
    return;
}
// Deliberately stop before resolving production paths, reading secrets, writing
// environment files, rotating service credentials or running configuration commands.
// A separately reviewed cutover must use the verified identity endpoint and current domains.
fwrite(STDERR, "Legacy AuthCentral configuration is on hold pending reviewed paired cutover.\n");
exit(1);
