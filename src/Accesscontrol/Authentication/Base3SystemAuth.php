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

	public function __construct() {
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
			if (!isset($_REQUEST["login"])) return null;
			if (!isset($_REQUEST["username"]) || !isset($_REQUEST["password"])) return null;
			$username = $_REQUEST["username"];
			$password = $_REQUEST["password"];
		} else {
			if (!isset($credentials["username"], $credentials["password"])) return null;
			$username = $credentials["username"];
			$password = $credentials["password"];
		}
		if (!is_string($username) || !is_string($password)) return null;

		$this->database->connect();
		$row = $this->findAccount($username);
		if (!$this->verified($row, $password)) return null;

		$algorithm = $row['password_algorithm'];
		if (Base3SystemPassword::needsRehash($algorithm, $row['password'])) {
			$replacement = Base3SystemPassword::hash($password);
			if (!$this->replaceHash($row, $replacement)) {
				// A concurrent login may already have upgraded the hash. Re-read
				// and verify, without retrying the write or authenticating stale data.
				$current = $this->findAccount($row['name']);
				if (!$this->verified($current, $password) || (int)$current['id'] !== (int)$row['id']) return null;
				$row = $current;
			}
		}

		// The existing local switch-user behavior must never apply to remote credentials.
		if ($credentials === null && isset($_REQUEST["switchuser"]) && is_string($_REQUEST["switchuser"]) && (int)$row["mode"] === 2) {
			if ($this->verbose) echo "User " . $_REQUEST["switchuser"] . " loaded<br />";
			return $_REQUEST["switchuser"];
		}

		if ($this->verbose) echo "User " . $row["name"] . " loaded<br />";
		return $row["name"];
	}

	/** Read the one native account, leaving algorithm dispatch to the password owner. */
	private function findAccount(string $username): ?array {
		$row = $this->database->singleQuery("SELECT `id`, `name`, `mode`, `password`, `password_algorithm`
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
			. " AND BINARY `password_algorithm` = " . $quote($row['password_algorithm']));
		if ($this->database->isError()) throw new \RuntimeException('Native password upgrade failed.');
		$affected = $this->database->affectedRows();
		if ($affected !== 0 && $affected !== 1) throw new \RuntimeException('Native password upgrade not confirmed.');
		return $affected === 1;
	}

	// Implementation of ICheck

	public function checkDependencies() {
		return array(
			"depending_services" => $this->database == null ? "Fail" : "Ok"
		);
	}

}
