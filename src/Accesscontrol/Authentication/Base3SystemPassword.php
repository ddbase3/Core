<?php declare(strict_types=1);

/***********************************************************************
 * This file is part of BASE3 Framework.
 *
 * Developed by Daniel Dahme
 * Licensed under GPL-3.0-or-later
 * https://base3.de
 **********************************************************************/

namespace Base3\Core\Accesscontrol\Authentication;

/** Password format operations for the native BASE3 account owner. */
final class Base3SystemPassword {

	public const LEGACY = 'md5';
	public const CURRENT = 'argon2id';

	/**
	 * Verify the single stored password using precisely its declared algorithm.
	 * Unknown algorithms or malformed hashes fail closed. No format fallback.
	 * @param string $algorithm Stored algorithm identifier.
	 * @param string $hash Stored native credential hash.
	 * @param string $password Supplied plaintext password.
	 * @return bool Whether the supplied password matches.
	 */
	public static function verify(string $algorithm, #[\SensitiveParameter] string $hash, #[\SensitiveParameter] string $password): bool {
		if ($algorithm === self::LEGACY) {
			return preg_match('/^[0-9a-f]{32}$/iD', $hash) === 1
				&& hash_equals(strtolower($hash), md5($password));
		}
		if ($algorithm !== self::CURRENT) return false;
		self::requireCurrentAlgorithm();
		return (password_get_info($hash)['algoName'] ?? null) === self::CURRENT && password_verify($password, $hash);
	}

	/**
	 * Create a salted modern hash; do not silently select a weaker algorithm.
	 * @param string $password Verified or newly chosen plaintext password.
	 * @return string Encoded Argon2id hash for the native password field.
	 * @throws \RuntimeException If Argon2id is unavailable or hashing fails.
	 */
	public static function hash(#[\SensitiveParameter] string $password): string {
		self::requireCurrentAlgorithm();
		$hash = password_hash($password, PASSWORD_ARGON2ID);
		if (strlen($hash) > 255) throw new \RuntimeException('Native password hash exceeds storage limit.');
		return $hash;
	}

	private static function requireCurrentAlgorithm(): void {
		if (!in_array(self::CURRENT, password_algos(), true)) {
			throw new \RuntimeException('Native password algorithm not available.');
		}
	}

	/** @return bool Whether an already verified hash needs the current format or cost. */
	public static function needsRehash(string $algorithm, #[\SensitiveParameter] string $hash): bool {
		return $algorithm !== self::CURRENT || password_needs_rehash($hash, PASSWORD_ARGON2ID);
	}
}
