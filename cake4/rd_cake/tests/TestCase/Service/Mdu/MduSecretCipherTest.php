<?php
declare(strict_types=1);

namespace App\Test\TestCase\Service\Mdu;

use App\Service\Mdu\MduSecretCipher;
use Cake\TestSuite\TestCase;
use RuntimeException;

class MduSecretCipherTest extends TestCase
{
    public function testEncryptDecryptWithAadAndTamperDetection(): void
    {
        $cipher = new MduSecretCipher('hex:' . str_repeat('ab', 32));
        $secret = $cipher->generatePpsk(20);
        $this->assertSame(20, strlen($secret));

        $aad = 'cred_1|occ_1';
        $enc = $cipher->encrypt($secret, $aad);

        $this->assertNotSame($secret, $enc['ciphertext']);
        $this->assertSame($secret, $cipher->decrypt($enc['ciphertext'], $enc['iv'], $enc['tag'], $aad));
        $this->assertSame($cipher->hmac($secret), $enc['hmac']);

        $this->expectException(RuntimeException::class);
        $cipher->decrypt($enc['ciphertext'], $enc['iv'], $enc['tag'], 'wrong-aad');
    }

    public function testCanonicalHashIsKeyOrderIndependent(): void
    {
        $cipher = new MduSecretCipher('test-key-material');
        $h1 = $cipher->canonicalHash(['b' => 2, 'a' => ['y' => 1, 'x' => 0]]);
        $h2 = $cipher->canonicalHash(['a' => ['x' => 0, 'y' => 1], 'b' => 2]);
        $this->assertSame($h1, $h2);
    }
}
