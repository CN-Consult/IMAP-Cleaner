<?php

namespace ImapCleaner\Storage;

use RuntimeException;

final readonly class AccountVault
{
    private function __construct(#[\SensitiveParameter] private string $key)
    {
    }

    public static function unlock(SqliteStore $db, bool $initialize = false): self
    {
        $password = getenv('IMAP_CLEANER_ENCRYPTION_PASSWORD');
        if (!$password || !extension_loaded('sodium')) {
            throw new RuntimeException('Account encryption unavailable');
        }
        $row = $db->query('SELECT salt,verifier FROM account_key WHERE id=1')->fetch();
        if (!$row && !$initialize) {
            throw new RuntimeException('Missing key metadata');
        }
        $salt = $row ? sodium_hex2bin($row['salt']) : random_bytes(SODIUM_CRYPTO_PWHASH_SALTBYTES);
        $vault = new self(sodium_crypto_pwhash(
            SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_KEYBYTES,
            $password,
            $salt,
            SODIUM_CRYPTO_PWHASH_OPSLIMIT_INTERACTIVE,
            SODIUM_CRYPTO_PWHASH_MEMLIMIT_INTERACTIVE,
            SODIUM_CRYPTO_PWHASH_ALG_ARGON2ID13
        ));
        if (!$row) {
            $db->query('INSERT INTO account_key VALUES(1,?,?)', [sodium_bin2hex($salt), $vault->seal('ok', 'vault')]);
        } elseif ($vault->open($row['verifier'], 'vault') !== 'ok') {
            throw new RuntimeException('Invalid encryption password');
        }
        return $vault;
    }

    public function seal(#[\SensitiveParameter] string $plain, string $identity): string
    {
        $nonce = random_bytes(SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);
        return base64_encode($nonce.sodium_crypto_aead_xchacha20poly1305_ietf_encrypt($plain, $identity, $nonce, $this->key));
    }

    public function open(string $sealed, string $identity): string
    {
        $bytes = base64_decode($sealed, true);
        $n = SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES;
        if (!$bytes || strlen($bytes) <= $n) {
            throw new RuntimeException('Invalid account secret');
        }
        $plain = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt(substr($bytes, $n), $identity, substr($bytes, 0, $n), $this->key);
        if ($plain === false) {
            throw new RuntimeException('Account locked');
        }
        return $plain;
    }
}
