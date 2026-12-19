<?php

namespace Evervault\Tests\Unit;

use Evervault\EvervaultCrypto;
use Evervault\EvervaultError;
use Mdanter\Ecc\EccFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Decrypts the SDK's output with OpenSSL, without the SDK's crypto code. The KDF input is the ephemeral key in a
 * SubjectPublicKeyInfo with explicit curve parameters. This test builds that DER from the curve parameters, not from
 * the SDK's hard-coded prefixes.
 */
class CurveTest extends TestCase
{
    // version segment, AAD version number, OpenSSL curve name, ANSI X9.62 seed (the curve parameters do not include it)
    // TODO(P-384): 'TODOP384' and 2 are placeholders. Keep them the same as in EvervaultCrypto::CURVES.
    private const CURVES = [
        'P-256' => ['QkTC', 1, 'prime256v1', 'c49d360886e704936a6678e1139d26b7819f7e90'],
        'P-384' => ['TODOP384', 2, 'secp384r1', 'a335926aa319a27a1d00896a6773a4827acdac73'],
    ];

    public static function curves(): array
    {
        return ['P-256' => ['P-256'], 'P-384' => ['P-384']];
    }

    #[DataProvider('curves')]
    public function testEncryptsWithTheCurve(string $curve): void
    {
        $appKey = self::generateKey($curve);
        $crypto = new EvervaultCrypto(base64_encode(self::compressedPublicKey($appKey)), $curve);

        $this->assertSame('Big Secret', self::decryptString($curve, $appKey, $crypto->encryptData('Big Secret')));
    }

    public function testEncryptsWithP384ByDefault(): void
    {
        $appKey = self::generateKey('P-384');
        $crypto = new EvervaultCrypto(base64_encode(self::compressedPublicKey($appKey)));

        $this->assertSame('Big Secret', self::decryptString('P-384', $appKey, $crypto->encryptData('Big Secret')));
    }

    public function testUsesTheKeyForTheChosenCurve(): void
    {
        $p256Key = self::generateKey('P-256');
        $appKeys = (object) [
            'appEcdhP256Key' => base64_encode(self::compressedPublicKey($p256Key)),
            'appEcdhP384Key' => base64_encode(self::compressedPublicKey(self::generateKey('P-384'))),
        ];
        $crypto = EvervaultCrypto::fromAppKeys($appKeys, 'P-256');

        $this->assertSame('Big Secret', self::decryptString('P-256', $p256Key, $crypto->encryptData('Big Secret')));
    }

    public function testFailsWhenTheAppHasNoKeyForTheCurve(): void
    {
        $appKeys = (object) [
            'appEcdhP256Key' => base64_encode(self::compressedPublicKey(self::generateKey('P-256'))),
            'appEcdhP384Key' => null,
        ];

        $this->expectException(EvervaultError::class);
        $this->expectExceptionMessage('do not include a P-384 key');
        EvervaultCrypto::fromAppKeys($appKeys);
    }

    public function testRejectsAnUnsupportedCurve(): void
    {
        $this->expectException(EvervaultError::class);
        $this->expectExceptionMessage('The curve must be one of');
        new EvervaultCrypto('key', 'P-521');
    }

    private static function generateKey(string $curve): \OpenSSLAsymmetricKey
    {
        return openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => self::CURVES[$curve][2]]);
    }

    private static function coordinateLength(\OpenSSLAsymmetricKey $key): int
    {
        return intdiv(openssl_pkey_get_details($key)['bits'] + 7, 8);
    }

    private static function uncompressedPublicKey(\OpenSSLAsymmetricKey $key): string
    {
        $ec = openssl_pkey_get_details($key)['ec'];
        $length = self::coordinateLength($key);

        return "\x04" . str_pad($ec['x'], $length, "\0", STR_PAD_LEFT) . str_pad($ec['y'], $length, "\0", STR_PAD_LEFT);
    }

    private static function compressedPublicKey(\OpenSSLAsymmetricKey $key): string
    {
        $point = self::uncompressedPublicKey($key);
        $length = self::coordinateLength($key);

        return chr(2 | (ord($point[strlen($point) - 1]) & 1)) . substr($point, 1, $length);
    }

    private static function der(int $tag, string $content): string
    {
        $length = strlen($content);
        if ($length < 0x80) {
            return chr($tag) . chr($length) . $content;
        }
        $lengthBytes = ltrim(pack('N', $length), "\0");

        return chr($tag) . chr(0x80 | strlen($lengthBytes)) . $lengthBytes . $content;
    }

    private static function derInteger(\GMP $value): string
    {
        $bytes = gmp_export($value);
        if (ord($bytes[0]) & 0x80) {
            $bytes = "\0" . $bytes;
        }

        return self::der(0x02, $bytes);
    }

    private static function derOid(string $hex): string
    {
        return self::der(0x06, hex2bin($hex));
    }

    private static function fixed(\GMP $value, int $length): string
    {
        return str_pad(gmp_export($value), $length, "\0", STR_PAD_LEFT);
    }

    private static function explicitSpki(string $curve, string $uncompressedPoint): string
    {
        $curves = EccFactory::getNistCurves();
        [$params, $generator] = $curve === 'P-384'
            ? [$curves->curve384(), $curves->generator384()]
            : [$curves->curve256(), $curves->generator256()];
        $length = intdiv(strlen($uncompressedPoint) - 1, 2);
        $p = $params->getPrime();

        $domain = self::der(0x30,
            self::derInteger(gmp_init(1))
            . self::der(0x30, self::derOid('2a8648ce3d0101') . self::derInteger($p)) // prime-field
            . self::der(0x30,
                self::der(0x04, self::fixed(gmp_mod($params->getA(), $p), $length))
                . self::der(0x04, self::fixed($params->getB(), $length))
                . self::der(0x03, "\0" . hex2bin(self::CURVES[$curve][3])))
            . self::der(0x04, "\x04" . self::fixed($generator->getX(), $length) . self::fixed($generator->getY(), $length))
            . self::derInteger($generator->getOrder())
            . self::derInteger(gmp_init(1)));

        return self::der(0x30,
            self::der(0x30, self::derOid('2a8648ce3d0201') . $domain) // id-ecPublicKey
            . self::der(0x03, "\0" . $uncompressedPoint));
    }

    private static function publicKeyFromCompressed(string $curve, string $compressed): \OpenSSLAsymmetricKey
    {
        $curveOid = $curve === 'P-384' ? '2b81040022' : '2a8648ce3d030107';
        $spki = self::der(0x30,
            self::der(0x30, self::derOid('2a8648ce3d0201') . self::derOid($curveOid))
            . self::der(0x03, "\0" . $compressed));
        $pem = "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($spki), 64, "\n") . "-----END PUBLIC KEY-----\n";

        return openssl_pkey_get_public($pem);
    }

    /** Decrypts an encrypted string value (datatype 0). */
    private static function decryptString(string $curve, \OpenSSLAsymmetricKey $appKey, string $encrypted): string
    {
        [$version, $aadVersion] = self::CURVES[$curve];
        $parts = explode(':', substr($encrypted, 0, -2));
        self::assertCount(5, $parts);
        self::assertSame($version, $parts[1]);
        [$iv, $ephemeral, $payload] = array_map('base64_decode', array_slice($parts, 2));

        $ephemeralKey = self::publicKeyFromCompressed($curve, $ephemeral);
        self::assertNotFalse($ephemeralKey, 'the ephemeral key is not a compressed point on the curve');
        $shared = openssl_pkey_derive($ephemeralKey, $appKey);
        $aesKey = hash('sha256',
            $shared . "\x00\x00\x00\x01" . self::explicitSpki($curve, self::uncompressedPublicKey($ephemeralKey)),
            true);

        $aad = chr($aadVersion) . $ephemeral . self::compressedPublicKey($appKey);
        $plaintext = openssl_decrypt(
            substr($payload, 0, -16), 'aes-256-gcm', $aesKey, OPENSSL_RAW_DATA, $iv, substr($payload, -16), $aad
        );
        self::assertNotFalse($plaintext, 'decryption failed');
        $metadataLength = unpack('v', $plaintext)[1];

        return substr($plaintext, 2 + $metadataLength);
    }
}
