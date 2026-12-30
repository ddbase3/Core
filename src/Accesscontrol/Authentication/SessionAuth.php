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
use Base3\CoreFoundation\Accesscontrol\InteractiveLoginSession;
use Base3\CoreFoundation\Api\ICheck;
use Base3\CoreFoundation\Session\Api\ISession;
use Base3\CoreFoundation\Session\Api\IPersistentSession;
use Base3\CoreFoundation\Session\Api\IAccountSwitchSession;
use Base3\CoreFoundation\Logger\Api\ILogger;

class SessionAuth extends AbstractAuth implements ICheck, IAccountSwitchSession {

	/**
	 * @param ISession $session Existing host session.
	 * @param \Closure|null $nativeId Resolves an active native login to its stable ID or array{id:string,revision:string}
	 * when the host uses native accounts; null preserves non-native host sessions.
	 * @param \Closure|null $authorizeOriginal Checks the trusted original native ID through the host authorization service.
	 * @param \Closure|null $audit Resolves the existing logger after authentication, not during login.
	 */
	public function __construct(
		private ISession $session,
		private readonly ?\Closure $nativeId = null,
		private readonly ?\Closure $authorizeOriginal = null,
		private readonly ?\Closure $audit = null
	) {}

	private ?array $resumedBinding = null;
	private ?string $resumedLogin = null;
	private string $loginSessionId = '';

	/**
	 * Existing session identity fields, used only to detect changes on resume.
	 * No account is authenticated or granted permissions by this comparison.
	 * @return array{mixed,mixed,mixed,mixed}
	 */
	public static function getSessionBinding(): array {
		$authentication = $_SESSION['authentication'] ?? [];
		return [$authentication['userid'] ?? null, $authentication['native_id'] ?? null, $authentication['credential_revision'] ?? null, $authentication['switch'] ?? null];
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
		if (isset($_SESSION['authentication']['switch']) && !$this->validSwitch($_SESSION['authentication'])) {
			$this->auditSwitch('revoked', $_SESSION['authentication']);
			$this->clearAuthentication();
			return null;
		}
		if ($this->nativeId !== null) {
			if (!$this->sessionWithinLifetime()) {
				$this->clearAuthentication();
				return null;
			}
			$binding = $this->resolveBinding($userid);
			if ($binding === null || $binding !== $this->storedBinding()) {
				if (isset($_SESSION['authentication']['switch'])) $this->auditSwitch('revoked', $_SESSION['authentication']);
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
		$remember = InteractiveLoginSession::takeRememberPreference($userid);
		if ($userid == null) return;
		if ($this->nativeId !== null) {
			$binding = $this->resumedLogin === $userid ? $this->resumedBinding : $this->resolveBinding($userid);
			if ($binding === null) {
				$this->clearAuthentication();
				return;
			}
			$authentication = ['userid' => $userid] + $binding;
			if ($this->resumedLogin === $userid && isset($_SESSION['authentication']['switch'])) {
				// Temporary identity is never converted into a remembered or independent login.
				$authentication['switch'] = $_SESSION['authentication']['switch'];
				$authentication['idle_until'] = $authentication['switch']['expires'];
				$_SESSION['authentication'] = $authentication;
				return;
			}
			if ($this->session instanceof IPersistentSession && $this->session->getRememberLifetime() > 0) {
				// The guarded native and remote interactive providers renew the
				// active PHP ID only after successful password and factor verification.
				// A posted preference alone, CLI, and technical credentials cannot
				// turn a previously authenticated session into a remembered login.
				$fresh = $this->resumedLogin === null && $this->loginSessionId !== '' && $this->session->started()
					&& $this->session->getId() !== $this->loginSessionId
					&& ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && isset($_POST['login'])
					&& ($remember !== null || (!isset($_POST['login_step']) && ($_POST['username'] ?? null) === $userid))
					&& isset($binding['credential_revision']);
				if ($fresh && ($remember ?? (($_POST['remember_login'] ?? null) === '1'))) {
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
		$remembered = isset($_SESSION['authentication']['remember_until']) || isset($_SESSION['authentication']['switch']);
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

	/** @inheritDoc */
	public function accountSwitch(): ?array {
		$authentication = $_SESSION['authentication'] ?? [];
		$switch = $authentication['switch'] ?? null;
		return is_array($switch) && isset($switch['original']['userid'], $authentication['userid'], $switch['expires'])
			? ['original'=>$switch['original']['userid'], 'current'=>$authentication['userid'], 'expires'=>$switch['expires']] : null;
	}

	/** @inheritDoc */
	public function switchAccount(array $target): bool {
		if ($this->nativeId === null || $this->authorizeOriginal === null || $this->audit === null
			|| !$this->session->started() || session_status() !== PHP_SESSION_ACTIVE || headers_sent()) return false;
		$original = $_SESSION['authentication'] ?? [];
		if (isset($original['switch']) || !is_string($original['userid'] ?? null)
			|| $this->resumedLogin !== $original['userid'] || $this->resumedBinding === null
			|| !is_string($target['login'] ?? null) || $target['login'] === $original['userid']) return false;
		$binding = $this->resolveBinding($target['login']);
		if ($binding === null || $binding !== ['native_id'=>$target['id'] ?? null, 'credential_revision'=>$target['revision'] ?? null]
			|| !$this->validOriginal($original) || !$this->sessionWithinLifetime()) return false;
		$expires = min(time() + 1800, $original['remember_until'] ?? $original['idle_until'] ?? PHP_INT_MAX);
		if ($expires <= time() || !session_regenerate_id(true)) return false;
		$authentication = ['userid'=>$target['login']] + $binding;
		$authentication['switch'] = ['original'=>$original, 'expires'=>$expires];
		$authentication['idle_until'] = $expires;
		// Session renewal and a single canonical active identity. No administrator access survives in the active principal.
		$_SESSION = ['authentication'=>$authentication];
		if ($this->session instanceof IPersistentSession && !$this->session->setCookieExpiry(0)) {
			$this->clearAuthentication();
			return false;
		}
		$this->auditSwitch('started', $authentication);
		return true;
	}

	/** @inheritDoc */
	public function returnToAccount(): bool {
		if (!$this->session->started() || session_status() !== PHP_SESSION_ACTIVE || headers_sent()) return false;
		$authentication = $_SESSION['authentication'] ?? [];
		if (!isset($authentication['switch'])) return false;
		if (!$this->validSwitch($authentication)) {
			$this->auditSwitch('revoked', $authentication);
			$this->clearAuthentication();
			return false;
		}
		$original = $authentication['switch']['original'];
		if (!session_regenerate_id(true)) return false;
		$_SESSION = ['authentication'=>$original];
		if ($this->session instanceof IPersistentSession && !$this->session->setCookieExpiry($original['remember_until'] ?? 0)) {
			$this->clearAuthentication();
			return false;
		}
		$this->auditSwitch('returned', $authentication);
		return true;
	}

	private function validSwitch(array $authentication): bool {
		$switch = $authentication['switch'] ?? null;
		return is_array($switch) && is_int($switch['expires'] ?? null) && $switch['expires'] > time()
			&& is_array($switch['original'] ?? null) && $this->validOriginal($switch['original']);
	}

	private function validOriginal(array $original): bool {
		if ($this->authorizeOriginal === null || $this->nativeId === null || isset($original['switch'])
			|| !is_string($original['userid'] ?? null) || !is_string($original['native_id'] ?? null)
			|| !is_string($original['credential_revision'] ?? null)) return false;
		$expiry = $original['remember_until'] ?? $original['idle_until'] ?? PHP_INT_MAX;
		if (!is_int($expiry) || $expiry <= time()) return false;
		$binding = $this->resolveBinding($original['userid']);
		if ($binding !== ['native_id'=>$original['native_id'], 'credential_revision'=>$original['credential_revision']]) return false;
		try { return ($this->authorizeOriginal)($original['native_id']) === true; } catch (\Throwable) { return false; }
	}

	private function auditSwitch(string $event, array $authentication): void {
		$from = (int)($authentication['switch']['original']['native_id'] ?? 0);
		$to = (int)($authentication['native_id'] ?? 0);
		$message = 'Account switch '.$event.' origin='.$from.' target='.$to;
		// During authentication or logout, a remotely backed logger must not
		// invoke accesscontrol recursively. Use the existing PHP security log.
		if ($event === 'revoked' || $event === 'logout') {
			error_log($message);
			return;
		}
		try {
			$logger = $this->audit === null ? null : ($this->audit)();
			if (!$logger instanceof ILogger) throw new \RuntimeException('Logger unavailable.');
			$logger->notice($message, ['scope'=>'accountsecurity']);
		} catch (\Throwable) { error_log($message); }
	}

	public function logout() {
		if (!isset($_REQUEST["logout"])) return;
		if (isset($_SESSION['authentication']['switch'])) $this->auditSwitch('logout', $_SESSION['authentication']);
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
