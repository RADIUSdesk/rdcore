<?php
declare(strict_types=1);

namespace App\Service\Mdu;

use Cake\Core\Configure;
use Cake\Utility\Security;
use RuntimeException;

/**
 * Cryptographic helper for MDU PPSK generation, AES-256-GCM secret protection,
 * HMAC indexing, and canonical intent hashing.
 */
class MduSecretCipher
{
    private const PPSK_ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz23456789';

    private string $encryptionKey;
    private string $hmacKey;

    public function __construct(?string $configuredKey = null)
    {
        $rawKey = $configuredKey ?? (string)Configure::read('Mdu.encryptionKey', '');
        if ($rawKey !== '') {
            $masterKey = $this->decodeKey($rawKey);
        } else {
            $salt = Security::getSalt();
            if ($salt === '') {
                throw new RuntimeException('Security salt must be configured for MDU secret encryption.');
            }
            $masterKey = hash_hkdf('sha256', $salt, 32, 'mdu-ppsk-master-key');
        }

        $this->encryptionKey = hash_hkdf('sha256', $masterKey, 32, 'mdu-ppsk-aes-256-gcm');
        $this->hmacKey = hash_hkdf('sha256', $masterKey, 32, 'mdu-ppsk-hmac-sha256');
    }

    public function generatePpsk(?int $length = null): string
    {
        $len = $length ?? (int)Configure::read('Mdu.ppskLength', 16);
        if ($len < 8) {
            $len = 8;
        }
        $alphabetLen = strlen(self::PPSK_ALPHABET);
        $out = '';
        for ($i = 0; $i < $len; $i++) {
            $out .= self::PPSK_ALPHABET[random_int(0, $alphabetLen - 1)];
        }

        return $out;
    }

    public function generatePassword(int $bytes = 18): string
    {
        return bin2hex(random_bytes($bytes));
    }

    /**
     * Encrypt a plaintext PPSK with AES-256-GCM bound to optional AAD (e.g. credential_ref + occupancy_id).
     *
     * @return array{ciphertext:string,iv:string,tag:string,hmac:string}
     */
    public function encrypt(string $plaintext, string $aad = ''): array
    {
        $iv = random_bytes(12);
        $tag = '';
        $ciphertext = openssl_encrypt(
            $plaintext,
            'aes-256-gcm',
            $this->encryptionKey,
            OPENSSL_RAW_DATA,
            $iv,
            $tag,
            $aad,
            16
        );

        if ($ciphertext === false || $tag === '') {
            throw new RuntimeException('Failed to encrypt MDU PPSK secret.');
        }

        return [
            'ciphertext' => base64_encode($ciphertext),
            'iv' => base64_encode($iv),
            'tag' => base64_encode($tag),
            'hmac' => $this->hmac($plaintext),
        ];
    }

    public function decrypt(string $ciphertextB64, string $ivB64, string $tagB64, string $aad = ''): string
    {
        $ciphertext = base64_decode($ciphertextB64, true);
        $iv = base64_decode($ivB64, true);
        $tag = base64_decode($tagB64, true);

        if ($ciphertext === false || $iv === false || $tag === false || $iv === '' || $tag === '') {
            throw new RuntimeException('Invalid encrypted MDU PPSK payload.');
        }

        $plaintext = openssl_decrypt(
            $ciphertext,
            'aes-256-gcm',
            $this->encryptionKey,
            OPENSSL_RAW_DATA,
            $iv,
            $tag,
            $aad
        );

        if ($plaintext === false) {
            throw new RuntimeException('Failed to decrypt or authenticate MDU PPSK secret.');
        }

        return $plaintext;
    }

    public function hmac(string $plaintext): string
    {
        return hash_hmac('sha256', $plaintext, $this->hmacKey);
    }

    public function canonicalHash(array $payload): string
    {
        $normalized = $this->normalizeForHash($payload);
        $encoded = json_encode($normalized, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($encoded === false) {
            throw new RuntimeException('Failed to encode canonical request intent.');
        }

        return hash('sha256', $encoded);
    }

    private function normalizeForHash($value)
    {
        if (!is_array($value)) {
            return $value;
        }
        if (array_is_list($value)) {
            return array_map([$this, 'normalizeForHash'], $value);
        }
        ksort($value);
        foreach ($value as $k => $v) {
            $value[$k] = $this->normalizeForHash($v);
        }

        return $value;
    }

    private function decodeKey(string $rawKey): string
    {
        if (str_starts_with($rawKey, 'hex:')) {
            $decoded = hex2bin(substr($rawKey, 4));
            if ($decoded === false || strlen($decoded) < 16) {
                throw new RuntimeException('Invalid hex MDU encryption key.');
            }

            return hash('sha256', $decoded, true);
        }
        if (str_starts_with($rawKey, 'base64:')) {
            $decoded = base64_decode(substr($rawKey, 7), true);
            if ($decoded === false || strlen($decoded) < 16) {
                throw new RuntimeException('Invalid base64 MDU encryption key.');
            }

            return hash('sha256', $decoded, true);
        }

        return hash('sha256', $rawKey, true);
    }
}
