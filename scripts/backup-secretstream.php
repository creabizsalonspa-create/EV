<?php
/** Offline authenticated streaming backup encryption. No Laravel or network boot. */
const BACKUP_MAGIC = "CREABIZ-BACKUP-1\n";
const BACKUP_CHUNK = 1048576;

function privateInput(string $path)
{
    $before = @lstat($path);
    if (!$before || realpath($path) !== $path || ($before['mode'] & 0170000) !== 0100000
        || $before['nlink'] !== 1 || ($before['mode'] & 0077) !== 0
        || $before['uid'] !== posix_geteuid()) throw new RuntimeException();
    $stream = @fopen($path, 'rb');
    $opened = $stream ? fstat($stream) : false;
    if (!$before || !$opened || ($before['mode'] & 0170000) !== 0100000
        || ($opened['mode'] & 0170000) !== 0100000 || $before['ino'] !== $opened['ino']
        || $before['dev'] !== $opened['dev'] || $opened['nlink'] !== 1
        || ($opened['mode'] & 0077) !== 0 || $opened['uid'] !== posix_geteuid()) {
        if ($stream) fclose($stream);
        throw new RuntimeException();
    }
    return $stream;
}

// A backup is a finite snapshot, not a stream that may grow during publication.
// This detects ordinary concurrent mutation; trusted immutable snapshots are
// still required against a writer capable of restoring timestamps.
function requireStableInput($stream, string $path, array $initial): void
{
    clearstatcache(true, $path);
    $current = fstat($stream);
    $named = @lstat($path);
    if (!$current || !$named || realpath($path) !== $path) throw new RuntimeException();
    foreach (['dev', 'ino', 'mode', 'nlink', 'uid', 'gid', 'size', 'mtime', 'ctime'] as $field) {
        if ($current[$field] !== $initial[$field] || $named[$field] !== $initial[$field]) throw new RuntimeException();
    }
}

function snapshotBytes($stream, int $size, int $total): string
{
    $position = ftell($stream);
    if ($position === false || $size < 0 || $position > $total || $size > $total - $position) throw new RuntimeException();
    return exactBytes($stream, $size);
}

function exactBytes($stream, int $size): string
{
    $result = '';
    while (strlen($result) < $size) {
        $chunk = @fread($stream, $size - strlen($result));
        if ($chunk === false || $chunk === '') throw new RuntimeException();
        $result .= $chunk;
    }
    return $result;
}

function writeBytes($stream, string $bytes): void
{
    while ($bytes !== '') {
        $written = @fwrite($stream, $bytes);
        if ($written === false || $written === 0) throw new RuntimeException();
        $bytes = substr($bytes, $written);
    }
}

// Expose the pure I/O guards to the offline regression harness without
// executing the CLI or opening any backup.
if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') !== __FILE__) return;

$input = $output = $keyStream = null;
$candidate = null;
$key = null;
try {
    if (PHP_SAPI !== 'cli' || count($argv) !== 5 || !extension_loaded('sodium')
        || !function_exists('posix_geteuid') || !in_array($argv[1], ['encrypt', 'decrypt', 'verify'], true)) throw new RuntimeException();
    [, $action, $source, $destination, $keyPath] = $argv;
    $verifyOnly = $action === 'verify';
    if ($verifyOnly && $destination !== '-') throw new RuntimeException();
    $folder = dirname($destination);
    $parent = @lstat($folder);
    if (!$verifyOnly && (!$parent || realpath($folder) !== $folder || ($parent['mode'] & 0170000) !== 0040000
        || ($parent['mode'] & 0077) !== 0 || $parent['uid'] !== posix_geteuid()
        || @lstat($destination) !== false)) throw new RuntimeException();
    $keyStream = privateInput($keyPath);
    $keyStat = fstat($keyStream);
    if (!$keyStat || $keyStat['size'] !== SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_KEYBYTES) throw new RuntimeException();
    $key = exactBytes($keyStream, SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_KEYBYTES);
    if (fread($keyStream, 1) !== '') throw new RuntimeException();
    requireStableInput($keyStream, $keyPath, $keyStat);
    fclose($keyStream); $keyStream = null;
    $input = privateInput($source);
    $initial = fstat($input);
    if (!$initial || $initial['size'] < 0) throw new RuntimeException();
    requireStableInput($input, $source, $initial);
    $total = $initial['size'];
    if (!$verifyOnly) {
        $candidate = $folder.'/.backup-'.bin2hex(random_bytes(16)).'.pending';
        $previousMask = umask(0077);
        try { $output = @fopen($candidate, 'x+b'); } finally { umask($previousMask); }
        if (!$output || !@chmod($candidate, 0600)) throw new RuntimeException();
    }
    if ($action === 'encrypt') {
        [$state, $header] = sodium_crypto_secretstream_xchacha20poly1305_init_push($key);
        writeBytes($output, BACKUP_MAGIC.$header);
        $remaining = $total;
        while ($remaining > 0) {
            $plain = snapshotBytes($input, min(BACKUP_CHUNK, $remaining), $total);
            $remaining -= strlen($plain);
            requireStableInput($input, $source, $initial);
            $cipher = sodium_crypto_secretstream_xchacha20poly1305_push($state, $plain, BACKUP_MAGIC);
            writeBytes($output, pack('N', strlen($cipher)).$cipher);
        }
        if (fread($input, 1) !== '') throw new RuntimeException();
        $final = sodium_crypto_secretstream_xchacha20poly1305_push($state, '', BACKUP_MAGIC, SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL);
        writeBytes($output, pack('N', strlen($final)).$final);
    } else {
        if (snapshotBytes($input, strlen(BACKUP_MAGIC), $total) !== BACKUP_MAGIC) throw new RuntimeException();
        $header = snapshotBytes($input, SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_HEADERBYTES, $total);
        $state = sodium_crypto_secretstream_xchacha20poly1305_init_pull($header, $key);
        while (true) {
            $length = unpack('Nlength', snapshotBytes($input, 4, $total))['length'];
            if ($length < SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_ABYTES
                || $length > BACKUP_CHUNK + SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_ABYTES) throw new RuntimeException();
            $decoded = sodium_crypto_secretstream_xchacha20poly1305_pull($state, snapshotBytes($input, $length, $total), BACKUP_MAGIC);
            requireStableInput($input, $source, $initial);
            if ($decoded === false) throw new RuntimeException();
            [$plain, $tag] = $decoded;
            if ($tag === SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL) {
                if ($plain !== '' || ftell($input) !== $total || fread($input, 1) !== '') throw new RuntimeException();
                break;
            }
            if ($tag !== SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_MESSAGE || $plain === '') throw new RuntimeException();
            if (!$verifyOnly) writeBytes($output, $plain);
            sodium_memzero($plain);
        }
    }
    if (!$verifyOnly) {
        if (!fflush($output) || !fsync($output)) throw new RuntimeException();
        fclose($output); $output = null;
    }
    requireStableInput($input, $source, $initial);
    fclose($input); $input = null;
    // Atomic publish without replacing another operation's destination.
    if (!$verifyOnly) {
        if (!@link($candidate, $destination)) throw new RuntimeException();
        unlink($candidate); $candidate = null;
    }
    echo "PASS: offline authenticated backup stream; key custody and production restore acceptance remain separate.\n";
} catch (Throwable) {
    fwrite(STDERR, "FAIL: backup encryption input, private storage or stream integrity rejected; details withheld.\n");
    $failed = true;
} finally {
    foreach ([$input, $output, $keyStream] as $stream) if (is_resource($stream)) fclose($stream);
    if ($candidate !== null) @unlink($candidate);
    if (is_string($key)) sodium_memzero($key);
}
exit(isset($failed) ? 1 : 0);
