<?php
declare(strict_types=1);

namespace Rookery\Security;

use Rookery\Http\HttpError;

final class Passwords
{
    public const MIN_LENGTH = 12;
    public const MAX_LENGTH = 256;

    /** Pre-computed hash used to equalise timing when the account does not exist. */
    private const DUMMY = '$argon2id$v=19$m=65536,t=4,p=1$VUxWN1loc2NZYWh6MkVnNg$W3HbXg6J4d84eoyTHnNg3LFwAvL1YTgl0FgkT2yOZys';

    public static function algo(): string
    {
        return defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_BCRYPT;
    }

    public static function hash(string $password): string
    {
        self::validate($password);
        return password_hash($password, self::algo());
    }

    public static function validate(string $password): void
    {
        $len = mb_strlen($password);
        if ($len < self::MIN_LENGTH) {
            throw HttpError::badRequest('Password must be at least ' . self::MIN_LENGTH . ' characters. A short sentence works well.', 'weak_password');
        }
        if ($len > self::MAX_LENGTH) {
            throw HttpError::badRequest('Password is too long.', 'weak_password');
        }
        if (count(array_unique(mb_str_split($password))) < 5) {
            throw HttpError::badRequest('Password is too repetitive.', 'weak_password');
        }
    }

    public static function verify(string $password, ?string $hash): bool
    {
        if ($hash === null) {
            password_verify($password, self::DUMMY);
            return false;
        }
        return password_verify($password, $hash);
    }

    public static function needsRehash(string $hash): bool
    {
        return password_needs_rehash($hash, self::algo());
    }
}
