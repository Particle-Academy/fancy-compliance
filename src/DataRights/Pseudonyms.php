<?php

declare(strict_types=1);

namespace FancyCompliance\DataRights;

/**
 * Keyed hashes that stand in for a subject, so a table can find a person's
 * rows without naming them.
 *
 * - **Erasure**: HMAC-SHA256 of the subject with the dedicated erasure key
 *   (`FANCY_COMPLIANCE_ERASURE_KEY`). Stable for as long as that key is, which
 *   is what lets a re-keyed consent row and the audit trail be matched to a
 *   later request. Rotating the key orphans every earlier pseudonym.
 * - **Exports**: HMAC-SHA256 under a subkey of the app key. Export records are
 *   short-lived, so they follow the app key and need no key of their own. An
 *   unfinished erasure request has one too, under another subkey.
 */
final class Pseudonyms
{
    private const SEPARATOR = "\x1F";

    public static function erasure(DataSubject $subject, string $key): string
    {
        return hash_hmac('sha256', $subject->type.self::SEPARATOR.$subject->id, $key);
    }

    public static function exportSubject(DataSubject $subject, mixed $appKey): string
    {
        return hash_hmac('sha256', $subject->type.self::SEPARATOR.$subject->id, self::subkey('fancy-compliance.exports', $appKey));
    }

    /** Finds a subject's unfinished erasure requests whatever erasure key they were made under. Cleared when one ends. */
    public static function openErasure(DataSubject $subject, mixed $appKey): string
    {
        return hash_hmac('sha256', $subject->type.self::SEPARATOR.$subject->id, self::subkey('fancy-compliance.erasures', $appKey));
    }

    /**
     * The single-use download token of an export: 43 URL-safe characters. The
     * same until a download moves the generation on, so reading the export
     * again does not break a link that is already open. Nothing to store.
     */
    public static function downloadToken(string $exportId, int $generation, mixed $appKey): string
    {
        $token = hash_hmac('sha256', $exportId.self::SEPARATOR.$generation, self::subkey('fancy-compliance.download', $appKey), true);

        return rtrim(strtr(base64_encode($token), '+/', '-_'), '=');
    }

    private static function subkey(string $use, mixed $appKey): string
    {
        if (! is_string($appKey) || $appKey === '') {
            throw new InvalidDataRightsConfiguration('Exports need the application key (app.key).');
        }
        if (str_starts_with($appKey, 'base64:')) {
            $appKey = (string) base64_decode(substr($appKey, 7), true);
        }

        return hash_hmac('sha256', $use, $appKey, true);
    }

    /** A record id: 16 random bytes as 32 lowercase hex characters. */
    public static function id(): string
    {
        return bin2hex(random_bytes(16));
    }

    public static function isId(mixed $value): bool
    {
        return is_string($value) && preg_match('/^[0-9a-f]{32}$/', $value) === 1;
    }
}
