<?php

declare(strict_types=1);

namespace LexQ\Tests\Support;

/** A certificate authority, and a certificate for localhost that it signed, made for one run. */
final class Certificates
{
    private const string CONFIGURATION = <<<'INI'
        [req]
        distinguished_name = name
        [name]
        [authority]
        basicConstraints = critical,CA:TRUE
        keyUsage = critical,keyCertSign
        [server]
        basicConstraints = critical,CA:FALSE
        extendedKeyUsage = serverAuth
        subjectAltName = DNS:localhost
        INI;

    private const string LENIENT = <<<'INI'
        openssl_conf = modules
        [modules]
        ssl_conf = programs
        [programs]
        system_default = lenient
        [lenient]
        MinProtocol = TLSv1
        CipherString = DEFAULT@SECLEVEL=0
        INI;

    private static ?string $folder = null;

    /** Returns the file with the certificate of the authority. */
    public static function authority(): string
    {
        return self::folder() . '/authority.pem';
    }

    /** Returns the file with the certificate for localhost and its key. */
    public static function server(): string
    {
        return self::folder() . '/server.pem';
    }

    /** Returns the file with settings that let OpenSSL speak TLS 1.1. */
    public static function lenientSettings(): string
    {
        return self::folder() . '/lenient.cnf';
    }

    private static function folder(): string
    {
        if (self::$folder === null) {
            $folder = sys_get_temp_dir() . '/lexq-sdk-php-' . bin2hex(random_bytes(8));
            mkdir($folder, 0o700);
            register_shutdown_function(static function () use ($folder): void {
                array_map(unlink(...), glob("$folder/*") ?: []);
                rmdir($folder);
            });
            file_put_contents("$folder/openssl.cnf", self::CONFIGURATION);
            file_put_contents("$folder/lenient.cnf", self::LENIENT);
            [$authority, $authorityKey] = self::certificate($folder, 'authority', null, null);
            openssl_x509_export_to_file($authority, "$folder/authority.pem");
            [$server, $serverKey] = self::certificate($folder, 'server', $authority, $authorityKey);
            openssl_x509_export($server, $certificate);
            openssl_pkey_export($serverKey, $key, null, ['config' => "$folder/openssl.cnf"]);
            assert(is_string($certificate) && is_string($key));
            file_put_contents("$folder/server.pem", $certificate . $key);
            self::$folder = $folder;
        }
        return self::$folder;
    }

    /** @return array{\OpenSSLCertificate, \OpenSSLAsymmetricKey} */
    private static function certificate(string $folder, string $name, ?\OpenSSLCertificate $authority, ?\OpenSSLAsymmetricKey $authorityKey): array
    {
        $options = ['config' => "$folder/openssl.cnf", 'x509_extensions' => $name, 'digest_alg' => 'sha384'];
        $key = openssl_pkey_new($options + ['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'secp384r1', 'private_key_bits' => 384]);
        $request = openssl_csr_new(['commonName' => "LexQ test $name"], $key, $options);
        assert($request instanceof \OpenSSLCertificateSigningRequest && $key instanceof \OpenSSLAsymmetricKey);
        $certificate = openssl_csr_sign($request, $authority, $authorityKey ?? $key, 1, $options, random_int(1, PHP_INT_MAX));
        assert($certificate !== false);
        return [$certificate, $key];
    }
}
