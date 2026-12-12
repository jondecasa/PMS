<?php

namespace App\Tenancy\Transfer;

use Illuminate\Encryption\Encrypter;
use RuntimeException;

/**
 * Fichero de traslado de un cliente. Primera línea: la marca del formato.
 * Después, un registro por línea (JSON comprimido y cifrado con AES-256-GCM
 * con una clave de un solo uso que no va en el fichero). Cada registro lleva
 * su número de orden y el último cuenta todos: se detecta un fichero
 * truncado, reordenado o manipulado.
 */
class Bundle
{
    public const MAGIC = 'KAKU-TENANT-TRANSFER-1';

    private Encrypter $encrypter;

    /** @var resource */
    private $handle;

    private int $seq = 0;

    private function __construct(string $key, $handle)
    {
        $raw = base64_decode($key, true);
        if ($raw === false || strlen($raw) !== 32) {
            throw new RuntimeException('Clave de traslado no válida.');
        }
        $this->encrypter = new Encrypter($raw, 'aes-256-gcm');
        $this->handle = $handle;
    }

    public static function newKey(): string
    {
        return base64_encode(Encrypter::generateKey('aes-256-gcm'));
    }

    public static function create(string $path, string $key): self
    {
        $h = fopen($path, 'wb') ?: throw new RuntimeException("No se puede escribir {$path}.");
        fwrite($h, self::MAGIC."\n");

        return new self($key, $h);
    }

    public static function open(string $path, string $key): self
    {
        $h = @fopen($path, 'rb') ?: throw new RuntimeException("No se puede leer {$path}.");
        if (rtrim((string) fgets($h)) !== self::MAGIC) {
            throw new RuntimeException('No es un fichero de traslado de Kaku.');
        }

        return new self($key, $h);
    }

    public function write(array $record): void
    {
        $record['seq'] = $this->seq++;
        fwrite($this->handle, $this->encrypter->encryptString(gzencode(json_encode($record, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)))."\n");
    }

    /** @return \Generator<int, array> */
    public function records(): \Generator
    {
        while (($line = fgets($this->handle)) !== false) {
            $line = rtrim($line);
            if ($line === '') {
                continue;
            }
            try {
                $record = json_decode(gzdecode($this->encrypter->decryptString($line)), true, 512, JSON_THROW_ON_ERROR);
            } catch (\Illuminate\Contracts\Encryption\DecryptException) {
                throw new RuntimeException('La clave de traslado no corresponde a este fichero, o el fichero está dañado.');
            }
            if (($record['seq'] ?? null) !== $this->seq++) {
                throw new RuntimeException('El fichero de traslado está desordenado o le faltan partes.');
            }
            yield $record;
        }
    }

    public function close(): void
    {
        if (is_resource($this->handle)) {
            fclose($this->handle);
        }
    }
}
