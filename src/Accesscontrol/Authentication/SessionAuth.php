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
use Base3\CoreFoundation\Session\Api\IPersistentSession;

class SessionAuth extends AbstractAuth implements ICheck {

	/**
	 * @param ISession $session Existing host session.
	 * @param \Closure|null $nativeId Resolves an active native login to its stable ID or array{id:string,revision:string}
	 * when the host uses native accounts; null preserves non-native host sessions.
	 */
	public function __construct(private ISession $session, private readonly ?\Closure $nativeId = null) {}

	private ?array $resumedBinding = null;
	private ?string $resumedLogin = null;
	private string $loginSessionId = '';

	/**
	 * Existing session identity fields, used only to detect changes on resume.
	 * No account is authenticated or granted permissions by this comparison.
	 * @return array{mixed,mixed,mixed}
	 */
	public static function getSessionBinding(): array {
		$authentication = $_SESSION['authentication'] ?? [];
		return [$authentication['userid'] ?? null, $authentication['native_id'] ?? null, $authentication['credential_revision'] ?? null];
	}

	// Implementation of IBase

	public static function getName(): string {
		return "sessionauth";
	}

	// Implementation of IAuthentication

	public function login(?array $credentials = null) {
		if ($credentials !== null) return null;
		$this->resumedLogin = null;
		$this->resumedBinding = null;
		$this->loginSessionId = $this->nativeId !== null && $this->session instanceof IPersistentSession
			&& $this->session->getRememberLifetime() > 0 ? $this->session->getId() : '';
		if (!isset($_SESSION["authentication"]) || !isset($_SESSION["authentication"]["userid"])) return null;
		$userid = $_SESSION["authentication"]["userid"];
		if ($this->nativeId !== null) {
			if (!$this->sessionWithinLifetime()) {
				$this->clearAuthentication();
				return null;
			}
			$binding = $this->resolveBinding($userid);
			if ($binding === null || $binding !== $this->storedBinding()) {
				$this->clearAuthentication();
				return null;
			}
		}
		$this->resumedLogin = is_string($userid) ? $userid : null;
		$this->resumedBinding = $binding ?? null;
		if ($this->verbose) echo "User " . $userid . " loaded<br />";
		return $userid;
	}

	public function keep($userid) {
		if ($userid == null) return;
		if ($this->nativeId !== null) {
			$binding = $this->resumedLogin === $userid ? $this->resumedBinding : $this->resolveBinding($userid);
			if ($binding === null) {
				$this->clearAuthentication();
				return;
			}
			$authentication = ['userid' => $userid] + $binding;
			if ($this->session instanceof IPersistentSession && $this->session->getRememberLifetime() > 0) {
				// The guarded native and remote interactive providers renew the
				// active PHP ID only after successful password and factor verification.
				// A posted preference alone, CLI, and technical credentials cannot
				// turn a previously authenticated session into a remembered login.
				$fresh = $this->resumedLogin === null && $this->loginSessionId !== '' && $this->session->started()
					&& $this->session->getId() !== $this->loginSessionId
					&& ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && isset($_POST['login'])
					&& ($_POST['username'] ?? null) === $userid && isset($binding['credential_revision']);
				if ($fresh && ($_POST['remember_login'] ?? null) === '1') {
					$expires = time() + $this->session->getRememberLifetime();
					if ($this->session->setCookieExpiry($expires)) $authentication['remember_until'] = $expires;
				} elseif (!$fresh && $this->resumedLogin === $userid && isset($_SESSION['authentication']['remember_until'])) {
					// The fixed absolute expiry is not renewed by activity.
					$authentication['remember_until'] = $_SESSION['authentication']['remember_until'];
				}
				if (!isset($authentication['remember_until'])) {
					$authentication['idle_until'] = time() + $this->session->getIdleLifetime();
				}
			}
			$_SESSION['authentication'] = $authentication;
			return;
		}
		if (isset($_SESSION["authentication"]))
			$_SESSION["authentication"]["userid"] = $userid;
		else
			$_SESSION["authentication"] = array("userid" => $userid);
		if ($this->verbose) echo "User " . $userid . " keeped<br />";
	}

	/** The browser cookie is not proof of an unexpired or still valid login. */
	private function sessionWithinLifetime(): bool {
		$authentication = $_SESSION['authentication'];
		if (array_key_exists('remember_until', $authentication)) {
			return $this->session instanceof IPersistentSession
				&& $this->session->getRememberLifetime() > 0
				&& isset($authentication['credential_revision'])
				&& is_int($authentication['remember_until'])
				&& $authentication['remember_until'] > time();
		}
		return !array_key_exists('idle_until', $authentication)
			|| (is_int($authentication['idle_until']) && $authentication['idle_until'] > time());
	}

	private function clearAuthentication(): void {
		$remembered = isset($_SESSION['authentication']['remember_until']);
		unset($_SESSION['authentication']);
		if ($remembered && $this->session instanceof IPersistentSession) {
			// Even when a cookie header cannot be sent, its former authenticated
			// server-side identity is already gone.
			$this->session->setCookieExpiry(0);
		}
	}

	private function resolveBinding(mixed $login): ?array {
		if (!is_string($login)) return null;
		try { $value = ($this->nativeId)($login); } catch (\Throwable $e) {
			error_log('Native session validation failed: '.$e::class);
			return null;
		}
		if (is_int($value) && $value > 0) return ['native_id' => (string)$value];
		if (!is_array($value) || !isset($value['id'],$value['revision'])
			|| !ctype_digit((string)$value['id']) || (int)$value['id'] <= 1 || !ctype_digit((string)$value['revision'])) return null;
		return ['native_id' => (string)$value['id'], 'credential_revision' => (string)$value['revision']];
	}

	private function storedBinding(): array {
		$stored = ['native_id' => (string)($_SESSION['authentication']['native_id'] ?? '')];
		if (isset($_SESSION['authentication']['credential_revision'])) $stored['credential_revision'] = (string)$_SESSION['authentication']['credential_revision'];
		return $stored;
	}

	public function logout() {
		if (!isset($_REQUEST["logout"])) return;
		$this->clearAuthentication();
		if ($this->verbose) echo "Session logged out<br />";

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
