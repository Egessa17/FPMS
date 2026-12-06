<?php

namespace App\Services;

use RuntimeException;

final class BackupCipher
{
    private const MAGIC = 'PFMSBK01';

    private const CHUNK = 1048576;

    public function key(): string
    {
        $path = config('operations.backup_key_path');
        $key = is_file($path) ? base64_decode(trim(file_get_contents($path)), true) : false;
        if ($key === false || strlen($key) !== SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_KEYBYTES) {
            throw new RuntimeException('A valid independent backup key is required.');
        }

        return $key;
    }

    public function initialize(): void
    {
        $path = config('operations.backup_key_path');
        if (file_exists($path)) {
            $this->key();

            return;
        }
        if (! is_dir(dirname($path))) {
            mkdir(dirname($path), 0700, true);
        }
        $handle = fopen($path, 'xb');
        if ($handle === false) {
            throw new RuntimeException('Cannot create backup key.');
        }
        $this->write($handle, base64_encode(sodium_crypto_secretstream_xchacha20poly1305_keygen()));
        fclose($handle);
        chmod($path, 0600);
    }

    /** @param resource $handle */
    private function write(mixed $handle, string $bytes): void
    {
        while ($bytes !== '') {
            $written = fwrite($handle, $bytes);
            if ($written === false || $written === 0) {
                throw new RuntimeException('Backup write failed.');
            }
            $bytes = substr($bytes, $written);
        }
    }

    /** @param resource $handle */
    private function read(mixed $handle, int $length): string
    {
        $bytes = '';
        while (strlen($bytes) < $length && ! feof($handle)) {
            $part = fread($handle, $length - strlen($bytes));
            if ($part === false) {
                throw new RuntimeException('Backup read failed.');
            }
            $bytes .= $part;
        }
        if (strlen($bytes) !== $length) {
            throw new RuntimeException('Backup is truncated.');
        }

        return $bytes;
    }

    public function encrypt(string $input, string $output): void
    {
        [$state,$header] = sodium_crypto_secretstream_xchacha20poly1305_init_push($this->key());
        $source = fopen($input, 'rb');
        $target = fopen($output, 'xb');
        if (! $source || ! $target) {
            throw new RuntimeException('Cannot open backup streams.');
        }
        chmod($output, 0600);
        try {
            $this->write($target, self::MAGIC.$header);
            while (! feof($source)) {
                $plain = fread($source, self::CHUNK);
                if ($plain === false) {
                    throw new RuntimeException('Backup read failed.');
                }
                if ($plain === '') {
                    break;
                }
                $cipher = sodium_crypto_secretstream_xchacha20poly1305_push($state, $plain, self::MAGIC);
                $this->write($target, pack('N', strlen($cipher)).$cipher);
            }
            $final = sodium_crypto_secretstream_xchacha20poly1305_push($state, '', self::MAGIC, SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL);
            $this->write($target, pack('N', strlen($final)).$final);
        } finally {
            sodium_memzero($state);
            fclose($source);
            fclose($target);
        }
    }

    public function decrypt(string $input, string $output): void
    {
        $source = fopen($input, 'rb');
        $target = fopen($output, 'xb');
        if (! $source || ! $target) {
            throw new RuntimeException('Cannot open restore streams.');
        }
        chmod($output, 0600);
        try {
            if ($this->read($source, 8) !== self::MAGIC) {
                throw new RuntimeException('Unknown backup format.');
            }
            $state = sodium_crypto_secretstream_xchacha20poly1305_init_pull($this->read($source, SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_HEADERBYTES), $this->key());
            while (true) {
                $size = unpack('Nsize', $this->read($source, 4))['size'];
                if ($size < SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_ABYTES || $size > self::CHUNK + SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_ABYTES) {
                    throw new RuntimeException('Invalid backup frame.');
                }
                $result = sodium_crypto_secretstream_xchacha20poly1305_pull($state, $this->read($source, $size), self::MAGIC);
                if ($result === false) {
                    throw new RuntimeException('Backup authentication failed.');
                }
                [$plain,$tag] = $result;
                $this->write($target, $plain);
                if ($tag === SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL) {
                    if (fread($source, 1) !== '') {
                        throw new RuntimeException('Unexpected trailing backup data.');
                    }
                    break;
                }
            }
        } finally {
            if (isset($state)) {
                sodium_memzero($state);
            }
            fclose($source);
            fclose($target);
        }
    }
}
