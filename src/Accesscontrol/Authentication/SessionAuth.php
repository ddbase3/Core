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

use Base3\CoreFoundation\Accesscontrol\AbstractAuth;
use Base3\CoreFoundation\Api\ICheck;
use Base3\CoreFoundation\Session\Api\ISession;

class SessionAuth extends AbstractAuth implements ICheck {

	/**
	 * @param ISession $session Existing host session.
	 * @param \Closure|null $nativeId Resolves an active native login to its stable ID
	 * when the host uses native accounts; null preserves non-native host sessions.
	 */
	public function __construct(private ISession $session, private readonly ?\Closure $nativeId = null) {}

	/**
	 * Existing session identity fields, used only to detect changes on resume.
	 * No account is authenticated or granted permissions by this comparison.
	 * @return array{mixed,mixed}
	 */
	public static function getSessionBinding(): array {
		$authentication = $_SESSION['authentication'] ?? [];
		return [$authentication['userid'] ?? null, $authentication['native_id'] ?? null];
	}

	// Implementation of IBase

	public static function getName(): string {
		return "sessionauth";
	}

	// Implementation of IAuthentication

	public function login(?array $credentials = null) {
		if ($credentials !== null) return null;
		if (!isset($_SESSION["authentication"]) || !isset($_SESSION["authentication"]["userid"])) return null;
		$userid = $_SESSION["authentication"]["userid"];
		if ($this->nativeId !== null) {
			$id = is_string($userid) ? ($this->nativeId)($userid) : null;
			if ($id === null || (string)$id !== (string)($_SESSION['authentication']['native_id'] ?? '')) {
				unset($_SESSION['authentication']);
				return null;
			}
		}
		if ($this->verbose) echo "User " . $userid . " loaded<br />";
		return $userid;
	}

	public function keep($userid) {
		if ($userid == null) return;
		if ($this->nativeId !== null) {
			$id = is_string($userid) ? ($this->nativeId)($userid) : null;
			if ($id === null) {
				unset($_SESSION['authentication']);
				return;
			}
			$_SESSION['authentication'] = ['userid' => $userid, 'native_id' => (string)$id];
			return;
		}
		if (isset($_SESSION["authentication"]))
			$_SESSION["authentication"]["userid"] = $userid;
		else
			$_SESSION["authentication"] = array("userid" => $userid);
		if ($this->verbose) echo "User " . $userid . " keeped<br />";
	}

	public function logout() {
		if (!isset($_REQUEST["logout"])) return;
		unset($_SESSION["authentication"]);
		if ($this->verbose) echo "User " . $user->getData("id") . " logged out<br />";

/*
// So kann sich CookieAuth nicht ausloggen !!! Daher auskommentiert
		$url = strtok($_SERVER["REQUEST_URI"],'?');
		session_write_close();
		header('Location: ' . $url);
		exit;
*/
	}

	// Implementation of ICheck

	public function checkDependencies() {
		return array(
						"session_started" => $this->session->started() ? "Ok" : "Fail"
		);
	}

}
