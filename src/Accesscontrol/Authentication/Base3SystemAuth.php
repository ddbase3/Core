<?php declare(strict_types=1);

/***********************************************************************
 * This file is part of BASE3 Framework.
 *
 * BASE3 Framework is a lightweight, modular PHP framework for scalable
 * and maintainable web applications. Built for extensibility,
 * performance, and modern development, it can run standalone or
 * integrate as a subsystem within a host system.
 *
 * Developed by Daniel Dahme
 * Licensed under GPL-3.0-or-later
 * https://www.gnu.org/licenses/gpl-3.0.en.html
 *
 * https://base3.de
 * https://github.com/ddbase3/Base3Framework
 **********************************************************************/

namespace Base3\Core\Accesscontrol\Authentication;

use Base3\Core\ServiceLocator;
use Base3\CoreFoundation\Accesscontrol\AbstractAuth;
use Base3\CoreFoundation\Api\ICheck;

class Base3SystemAuth extends AbstractAuth implements ICheck {

	private $servicelocator;
	private $database;

	public function __construct(private readonly ?\Base3\CoreFoundation\Accesscontrol\Api\IAccountLoginGuard $guard = null) {
		$this->servicelocator = ServiceLocator::getInstance();
		$this->database = $this->servicelocator->get('database');
	}

	// Implementation of IBase

	public static function getName(): string {
		return "base3systemauth";
	}

	// Implementation of IAuthentication

	public function login(#[\SensitiveParameter] ?array $credentials = null) {
		if ($this->database == null) return null;

		if ($credentials === null) {
			if ($this->guard !== null && !$this->isProtectedLoginPost()) return null;
			if (!isset($_REQUEST["login"])) return null;
			if (!isset($_REQUEST["username"]) || !isset($_REQUEST["password"])) return null;
			$username = $this->guard !== null ? ($_POST["username"] ?? null) : $_REQUEST["username"];
			$password = $this->guard !== null ? ($_POST["password"] ?? null) : $_REQUEST["password"];
		} else {
			if (!isset($credentials["username"], $credentials["password"])) return null;
			$username = $credentials["username"];
			$password = $credentials["password"];
		}
		if (!is_string($username) || !is_string($password)) return null;
		$factor = $credentials === null ? ($_POST['factor'] ?? '') : ($credentials['factor'] ?? '');
		if ($this->guard !== null && (!is_string($factor) || strlen($factor) > 128 ||
			$username === '' || strlen($username) > 255 || strlen($password) > 4096 ||
			!$this->guard->allowAttempt($username))) return null;

		$this->database->connect();
		$row = $this->findAccount($username);
		if (!$this->verified($row, $password)) return null;
		if ($this->guard !== null && ($row['name'] !== $username || !isset($row['credential_revision']) ||
			!$this->guard->verifyAfterPassword((int)$row['id'], $row['name'], (int)$row['credential_revision'], $factor))) return null;

		$flag = (string)($row['password_change_required'] ?? '0');
		if (!in_array($flag, ['0','1'], true)) return null;
		$required = $flag === '1';
		if ($required) {
			$new = $credentials === null ? ($_POST['initial_new_password'] ?? null) : ($credentials['initial_new_password'] ?? null);
			if (!is_string($new) || strlen($new) < 12 || strlen($new) > 1024 || $new === $password) {
				if ($credentials === null && $this->guard !== null) $_SESSION['base3_login_initial_password'] = $username;
				// Opt-in structured denial is consumed by the existing remote interactive login adapter only.
				return $credentials !== null && ($credentials['initial_password_challenge'] ?? false) === true
					? ['passwordChangeRequired'=>true] : null;
			}
			if (!$this->replaceInitialPassword($row, $new)) return null;
			$row['password_algorithm'] = Base3SystemPassword::CURRENT;
			$row['password'] = null;
		}
		$algorithm = $row['password_algorithm'];
		if (!$required && Base3SystemPassword::needsRehash($algorithm, $row['password'])) {
			$replacement = Base3SystemPassword::hash($password);
			if (!$this->replaceHash($row, $replacement)) {
				if ($this->guard !== null) return null;
				// A concurrent login may already have upgraded the hash. Re-read
				// and verify, without retrying the write or authenticating stale data.
				$current = $this->findAccount($row['name']);
				if (!$this->verified($current, $password) || (int)$current['id'] !== (int)$row['id']) return null;
				$row = $current;
			}
		}

		// The existing local switch-user behavior must never apply to remote credentials.
		if ($this->guard === null && $credentials === null && isset($_REQUEST["switchuser"]) && is_string($_REQUEST["switchuser"]) && (int)$row["mode"] === 2) {
			if ($this->verbose) echo "User " . $_REQUEST["switchuser"] . " loaded<br />";
			return $_REQUEST["switchuser"];
		}

		if ($this->guard !== null && $credentials === null) {
			if (!session_regenerate_id(true)) return null;
			unset($_SESSION['base3_login_csrf'], $_SESSION['base3_login_initial_password']);
		}
		if ($this->verbose) echo "User " . $row["name"] . " loaded<br />";
		return $row["name"];
	}

	/** Read the one native account, leaving algorithm dispatch to the password owner. */
	private function findAccount(string $username): ?array {
		$row = $this->database->singleQuery("SELECT `id`, `name`, `mode`, `password`, `password_algorithm`, `password_change_required`".($this->guard !== null ? ", `credential_revision`" : "")."
			FROM `base3system_sysuser`
			WHERE `name` = '" . $this->database->escape($username) . "' LIMIT 1");
		if ($this->database->isError()) throw new \RuntimeException('Native password lookup failed.');
		return $row;
	}

	private function verified(#[\SensitiveParameter] ?array $row, #[\SensitiveParameter] string $password): bool {
		return $row !== null && isset($row['id'], $row['name'], $row['mode'], $row['password'], $row['password_algorithm'])
			&& (int)$row['id'] > 1 && in_array((string)$row['mode'], ['0', '1', '2'], true)
			&& is_string($row['name']) && $row['name'] !== '' && $row['name'] !== 'internal' && is_string($row['password']) && is_string($row['password_algorithm'])
			&& Base3SystemPassword::verify($row['password_algorithm'], $row['password'], $password);
	}

	/** Atomically replace only the credential that was verified. No plaintext enters SQL. */
	private function replaceHash(#[\SensitiveParameter] array $row, #[\SensitiveParameter] string $replacement): bool {
		$quote = fn(string $value): string => "'" . $this->database->escape($value) . "'";
		$this->database->nonQuery("UPDATE `base3system_sysuser` SET `password` = " . $quote($replacement)
			. ", `password_algorithm` = " . $quote(Base3SystemPassword::CURRENT)
			. " WHERE `id` = " . (int)$row['id'] . " AND `mode` = " . (int)$row['mode']
			. " AND BINARY `name` = " . $quote($row['name'])
			. " AND BINARY `password` = " . $quote($row['password'])
			. " AND BINARY `password_algorithm` = " . $quote($row['password_algorithm'])
			. ($this->guard !== null ? " AND credential_revision = ".(int)$row['credential_revision'] : ""));
		if ($this->database->isError()) throw new \RuntimeException('Native password upgrade failed.');
		$affected = $this->database->affectedRows();
		if ($affected !== 0 && $affected !== 1) throw new \RuntimeException('Native password upgrade not confirmed.');
		return $affected === 1;
	}

	/** Atomic initial-password replacement: never authenticate the old credential after a concurrent change. */
	private function replaceInitialPassword(array $row, #[\SensitiveParameter] string $password): bool {
		$quote = fn(string $value): string => "'" . $this->database->escape($value) . "'";
		$this->database->nonQuery("UPDATE base3system_sysuser SET password = ".$quote(Base3SystemPassword::hash($password))
			.",password_algorithm = ".$quote(Base3SystemPassword::CURRENT).",password_change_required = 0,credential_revision = credential_revision + 1"
			." WHERE id = ".(int)$row['id']." AND mode = ".(int)$row['mode']." AND BINARY name = ".$quote($row['name'])
			." AND password_change_required = 1 AND BINARY password = ".$quote($row['password'])
			." AND BINARY password_algorithm = ".$quote($row['password_algorithm'])
			.($this->guard !== null ? " AND credential_revision = ".(int)$row['credential_revision'] : ""));
		if ($this->database->isError()) throw new \RuntimeException('Initial password replacement failed.');
		return $this->database->affectedRows() === 1;
	}

	private function isProtectedLoginPost(): bool {
		$expected = $_SESSION['base3_login_csrf'] ?? null;
		$provided = $_POST['login_csrf'] ?? null;
		return session_status() === PHP_SESSION_ACTIVE && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST'
			&& isset($_POST['login']) && is_string($expected) && strlen($expected) === 64 && is_string($provided) && hash_equals($expected, $provided);
	}

	public function logout() {
		if ($this->guard !== null && $this->isProtectedLoginPost()) unset($_SESSION['authentication'], $_SESSION['base3_login_initial_password']);
	}

	// Implementation of ICheck

	public function checkDependencies() {
		return array(
			"depending_services" => $this->database == null ? "Fail" : "Ok"
		);
	}

}
