<?php
declare(strict_types=1);

/** One wrapped key per academic attempt. Transfers keep independent segment identities. */
final class AttemptMediaKey
{
    public static function obtain(array $target, string $secret, bool $create): ?string
    {
        $test = $target['kind'] === 'test';
        if ((!$test && $target['kind'] !== 'evaluation') || $target['attempt'] < 1
            || $target['company'] < 1 || $target['participant'] < 1 || $target['activity'] < 1
            || $target['process'] < 0) {
            return null;
        }
        $db = database($test ? 'tests' : 'evaluaciones_encuestas');
        $table = $test ? 'test_attempt_media_keys' : 'evaluation_survey_attempt_media_keys';
        // Zero is the canonical representation of a standalone activity without a process.
        $binding = [$target['attempt'], $target['company'], $target['participant'],
            $target['process'], $target['activity']];
        $context = 'av/attempt/v1/' . $target['kind'] . '/' . implode('/', $binding);
        $wrap = hash_hmac('sha256', $context, $secret, true);
        $sql = "SELECT wrapped_key FROM $table WHERE attempt_id=? AND company_id=?
            AND user_id=? AND process_id=? AND activity_id=? AND key_version=1";
        $stored = $db->fetch($sql, $binding);
        if (!$stored && $create) {
            $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
            $sealed = $nonce . sodium_crypto_secretbox(random_bytes(32), $nonce, $wrap);
            // A concurrent initializer may win. Never replace its key or rebind its owner.
            $db->execute("INSERT INTO $table
                (attempt_id,company_id,user_id,process_id,activity_id,key_version,wrapped_key)
                VALUES (?,?,?,?,?,1,?) ON DUPLICATE KEY UPDATE attempt_id=attempt_id",
                [...$binding, $sealed]);
            $stored = $db->fetch($sql, $binding);
        }
        $box = $stored['wrapped_key'] ?? null;
        $n = SODIUM_CRYPTO_SECRETBOX_NONCEBYTES;
        if (!is_string($box) || strlen($box) !== $n + SODIUM_CRYPTO_SECRETBOX_MACBYTES + 32) {
            return null;
        }
        $key = sodium_crypto_secretbox_open(substr($box, $n), substr($box, 0, $n), $wrap);
        return is_string($key) && strlen($key) === 32 ? $key : null;
    }
}
