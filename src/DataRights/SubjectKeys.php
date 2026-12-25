<?php

declare(strict_types=1);

namespace FancyCompliance\DataRights;

use InvalidArgumentException;

/**
 * Every identifier the host says belongs to one subject, by name. A package
 * reads the key it stores data under and never derives one key from another
 * (no `user_id` to `member_id` guess).
 *
 * Read a key with {@see self::require()}: it throws when the key is missing.
 * {@see self::get()} returns null then, and `where('owner_id', null)` means
 * `owner_id IS NULL`, which is other people's rows.
 *
 * An erasure stores these keys (encrypted) when it is requested and reuses
 * them on every run, so values are strings, numbers, booleans, or arrays of
 * them. Cast a key object (a UUID, say) to a string.
 *
 * The consent ledger reads {@see self::CONSENT_USER}: the auth identifier its
 * `user` rows were recorded under. Without a host key resolver the keys are
 * `[type => id]` of the subject, so a `user` subject reads its own rows.
 */
final readonly class SubjectKeys
{
    /** The key the consent ledger's `user` rows are found under. */
    public const CONSENT_USER = 'user';

    /** @param array<string, mixed> $keys */
    private function __construct(private array $keys, private ?DataSubject $subject = null) {}

    /** @param array<string, mixed> $keys null values are dropped, so {@see self::require()} throws for them */
    public static function of(array $keys): self
    {
        $keys = array_filter($keys, static fn (mixed $value): bool => $value !== null);
        foreach ($keys as $name => $value) {
            self::assertPlain((string) $name, $value);
        }

        return new self($keys);
    }

    public static function defaultFor(DataSubject $subject): self
    {
        return new self([$subject->type => $subject->id]);
    }

    public function has(string $name): bool
    {
        return array_key_exists($name, $this->keys);
    }

    /**
     * The identifier stored under `$name`. An empty string counts as missing.
     *
     * @throws MissingSubjectKey
     */
    public function require(string $name): mixed
    {
        $value = $this->keys[$name] ?? null;
        if ($value === null || $value === '') {
            throw new MissingSubjectKey("The subject has no [{$name}] key. Return it from DataRights::resolveFor().");
        }

        return $value;
    }

    /** Null when missing. Never put this straight into a query: use {@see self::require()}. */
    public function get(string $name): mixed
    {
        return $this->keys[$name] ?? null;
    }

    /** @return array<string, mixed> */
    public function all(): array
    {
        return $this->keys;
    }

    /** @return array<string, mixed> without the empty strings, which count as missing */
    public function present(): array
    {
        return array_filter($this->keys, static fn (mixed $value): bool => $value !== '');
    }

    /**
     * The subject these keys were resolved for, when they came from
     * `DataRights::keysFor()`. For a package's own records keyed by the subject
     * itself; a registrant reading the host's tables uses the named keys.
     */
    public function subject(): ?DataSubject
    {
        return $this->subject;
    }

    /** A copy carrying the subject it was resolved for. */
    public function forSubject(DataSubject $subject): self
    {
        return new self($this->keys, $subject);
    }

    private static function assertPlain(string $name, mixed $value): void
    {
        if (is_array($value)) {
            foreach ($value as $inner) {
                self::assertPlain($name, $inner);
            }

            return;
        }
        if (! is_scalar($value) && $value !== null) {
            throw new InvalidArgumentException("The subject key [{$name}] must be a string, a number, a boolean or an array of them; cast objects to a string.");
        }
    }
}
