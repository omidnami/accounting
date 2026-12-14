<?php

namespace App\Services\Backup;

use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Support\Facades\Process;
use RuntimeException;

class EncryptedArchiveService
{
    private const MAGIC = 'ACCOUNTING-BACKUP-V1';

    /**
     * @return array{version: int, algorithm: string, hmac: string}
     */
    public function encrypt(string $source, string $destination, string $passphrase): array
    {
        $macKey = hash_hkdf('sha256', $passphrase, 32, 'accounting-backup-mac');
        $cipher = $destination.'.cipher.tmp';
        $result = Process::timeout(300)
            ->env(['BACKUP_PASSPHRASE' => $passphrase])
            ->run([
                'openssl',
                'enc',
                '-aes-256-cbc',
                '-salt',
                '-pbkdf2',
                '-iter',
                '200000',
                '-pass',
                'env:BACKUP_PASSPHRASE',
                '-in',
                $source,
                '-out',
                $cipher,
            ]);
        $this->throwIfFailed($result, 'Backup encryption failed.');
        $meta = [
            'version' => 1,
            'algorithm' => 'aes-256-cbc-pbkdf2',
            'hmac' => $this->hmac($cipher, $macKey),
        ];
        $metaJson = json_encode($meta, JSON_THROW_ON_ERROR);
        $ciphertext = file_get_contents($cipher);

        if ($ciphertext === false) {
            @unlink($cipher);
            throw new RuntimeException('Cannot read encrypted backup.');
        }

        file_put_contents($destination, self::MAGIC."\n".$metaJson."\n".$ciphertext);
        @unlink($cipher);
        file_put_contents($destination.'.meta.json', json_encode($meta, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));

        return $meta;
    }

    public function decrypt(string $source, string $destination, string $passphrase): void
    {
        $macKey = hash_hkdf('sha256', $passphrase, 32, 'accounting-backup-mac');
        $cipherPath = null;
        $meta = null;

        $raw = file_get_contents($source);

        if ($raw === false) {
            throw new RuntimeException('Cannot read backup file.');
        }

        if (str_starts_with($raw, self::MAGIC."\n")) {
            $parts = explode("\n", substr($raw, strlen(self::MAGIC) + 1), 2);

            if (count($parts) !== 2) {
                throw new RuntimeException('Backup metadata is invalid.');
            }

            $meta = json_decode($parts[0], true, 512, JSON_THROW_ON_ERROR);
            $cipherPath = tempnam(sys_get_temp_dir(), 'accounting-backup-cipher-');

            if ($cipherPath === false) {
                throw new RuntimeException('Cannot create temporary backup file.');
            }

            file_put_contents($cipherPath, $parts[1]);
            $input = $cipherPath;
        } else {
            $metaPath = $source.'.meta.json';

            if (! is_file($metaPath)) {
                throw new RuntimeException('Backup metadata not found.');
            }

            $meta = json_decode((string) file_get_contents($metaPath), true, 512, JSON_THROW_ON_ERROR);
            $input = $source;
        }

        try {
            if (! is_array($meta)
                || ($meta['version'] ?? null) !== 1
                || ($meta['algorithm'] ?? null) !== 'aes-256-cbc-pbkdf2'
                || ! is_string($meta['hmac'] ?? null)
                || ! hash_equals($meta['hmac'], $this->hmac($input, $macKey))) {
                throw new RuntimeException('Backup integrity check failed.');
            }

            $result = Process::timeout(300)
                ->env(['BACKUP_PASSPHRASE' => $passphrase])
                ->run([
                    'openssl',
                    'enc',
                    '-d',
                    '-aes-256-cbc',
                    '-pbkdf2',
                    '-iter',
                    '200000',
                    '-pass',
                    'env:BACKUP_PASSPHRASE',
                    '-in',
                    $input,
                    '-out',
                    $destination,
                ]);
            $this->throwIfFailed($result, 'Backup decryption failed.');
        } finally {
            if ($cipherPath !== null) {
                @unlink($cipherPath);
            }
        }
    }

    public function isSelfContained(string $source): bool
    {
        $handle = fopen($source, 'rb');

        if ($handle === false) {
            return false;
        }

        try {
            return fread($handle, strlen(self::MAGIC) + 1) === self::MAGIC."\n";
        } finally {
            fclose($handle);
        }
    }

    /**
     * @return array{path: string, temporary: bool}
     */
    public function prepareForDownload(string $source): array
    {
        if ($this->isSelfContained($source)) {
            return ['path' => $source, 'temporary' => false];
        }

        $metaPath = $source.'.meta.json';

        if (! is_file($metaPath)) {
            throw new RuntimeException('Backup metadata not found.');
        }

        $meta = json_decode((string) file_get_contents($metaPath), true, 512, JSON_THROW_ON_ERROR);
        $ciphertext = file_get_contents($source);

        if (! is_array($meta) || $ciphertext === false) {
            throw new RuntimeException('Backup metadata is invalid.');
        }

        $temporary = tempnam(sys_get_temp_dir(), 'accounting-backup-download-');

        if ($temporary === false) {
            throw new RuntimeException('Cannot create temporary download file.');
        }

        file_put_contents(
            $temporary,
            self::MAGIC."\n".json_encode($meta, JSON_THROW_ON_ERROR)."\n".$ciphertext,
        );

        return ['path' => $temporary, 'temporary' => true];
    }

    private function hmac(string $path, string $key): string
    {
        $stream = fopen($path, 'rb');

        if ($stream === false) {
            throw new RuntimeException('Cannot read backup file.');
        }

        try {
            $context = hash_init('sha256', HASH_HMAC, $key);
            hash_update_stream($context, $stream);

            return hash_final($context);
        } finally {
            fclose($stream);
        }
    }

    private function throwIfFailed(ProcessResult $result, string $message): void
    {
        if ($result->failed()) {
            throw new RuntimeException($message.' '.trim($result->errorOutput()));
        }
    }
}
