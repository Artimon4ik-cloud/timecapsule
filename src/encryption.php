<?php

use Aws\Kms\KmsClient;

function encryption_kms_client(): KmsClient
{
    static $client = null;

    if ($client === null) {
        $client = new KmsClient([
            'version' => 'latest',
            'region' => config('AWS_REGION', 'eu-central-1'),
        ]);
    }

    return $client;
}

function encrypt_message(string $message): string
{
    $result = encryption_kms_client()->generateDataKey([
        'KeyId' => config('KMS_KEY_ARN'),
        'KeySpec' => 'AES_256',
    ]);

    $key = $result['Plaintext'];
    $iv = random_bytes(12);

    $ciphertext = openssl_encrypt(
        $message,
        'aes-256-gcm',
        $key,
        OPENSSL_RAW_DATA,
        $iv,
        $tag
    );

    if ($ciphertext === false) {
        throw new RuntimeException('Message encryption failed.');
    }

    return 'kms:v1:' . base64_encode(json_encode([
        'encrypted_key' => base64_encode($result['CiphertextBlob']),
        'iv' => base64_encode($iv),
        'tag' => base64_encode($tag),
        'ciphertext' => base64_encode($ciphertext),
    ], JSON_THROW_ON_ERROR));
}

function decrypt_message(string $message): string
{
    if (!str_starts_with($message, 'kms:v1:')) {
        return $message;
    }

    $decoded = base64_decode(substr($message, 7), true);

    if ($decoded === false) {
        throw new RuntimeException('Invalid encrypted message.');
    }

    $data = json_decode(
        $decoded,
        true,
        512,
        JSON_THROW_ON_ERROR
    );

    if (!is_array($data)) {
        throw new RuntimeException('Invalid encrypted message.');
    }

    $iv = base64_decode($data['iv'] ?? '', true);
    $tag = base64_decode($data['tag'] ?? '', true);
    $ciphertext = base64_decode($data['ciphertext'] ?? '', true);
    $encryptedKey = base64_decode($data['encrypted_key'] ?? '', true);

    if (
        $iv === false || strlen($iv) !== 12 ||
        $tag === false || strlen($tag) !== 16 ||
        $ciphertext === false ||
        $encryptedKey === false || $encryptedKey === ''
    ) {
        throw new RuntimeException('Invalid encrypted message.');
    }

    $result = encryption_kms_client()->decrypt([
        'KeyId' => config('KMS_KEY_ARN'),
        'CiphertextBlob' => $encryptedKey,
    ]);

    $plaintext = openssl_decrypt(
        $ciphertext,
        'aes-256-gcm',
        $result['Plaintext'],
        OPENSSL_RAW_DATA,
        $iv,
        $tag
    );

    if ($plaintext === false) {
        throw new RuntimeException('Message decryption failed.');
    }

    return $plaintext;
}