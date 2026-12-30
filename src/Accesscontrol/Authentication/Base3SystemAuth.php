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
use Base3\CoreFoundation\Accesscontrol\InteractiveLoginSession;
use Base3\CoreFoundation\Accesscontrol\Api\IAccountLoginGuard;
use Base3\CoreFoundation\State\Api\IStateStore;

class Base3SystemAuth extends AbstractAuth implements ICheck {

	private $servicelocator;
	private $database;

	private const LOGIN_TTL = 300;

	public function __construct(
		private readonly ?IAccountLoginGuard $guard = null,
		private readonly ?IStateStore $state = null
	) {
		$this->servicelocator = ServiceLocator::getInstance();
		$this->database = $this->servicelocator->get('database');
	}

	// Implementation of IBase

	public static function getName(): string {
		return "base3systemauth";
	}

	// Implementation of IAuthentication

	public function login(#[\SensitiveParameter] ?array $credentials = null) {
		if ($this->database === null) return null;
		if ($credentials !== null) return $this->authenticateCredentials($credentials, null, false);
		if ($this->guard !== null) {
			return InteractiveLoginSession::submit(
				fn(#[\SensitiveParameter] array $input) => $this->authenticateCredentials($input, 'local', false), true
			);
		}
		if (!isset($_REQUEST['login'], $_REQUEST['username'], $_REQUEST['password'])) return null;
		// Unguarded local hosts still use their established one-step input.
		$input = $_REQUEST;
		if (($input['login_step'] ?? null) === 'password') unset($input['login_step']);
		return $this->authenticateCredentials($input, null, true);
	}

	/**
	 * Continue the existing explicit native login under an already authenticated
	 * technical caller. The binding is supplied by the owning microservice,
	 * never from the user's submitted credentials or the XRM browser session.
	 * @param array<string,mixed> $credentials Explicit login material.
	 * @param string $caller Verified technical credential binding.
	 * @return string|array|null Exact verified login, continuation or denial.
	 * @throws \Throwable On infrastructure failure.
	 */
	public function loginForCaller(#[\SensitiveParameter] array $credentials, string $caller): string|array|null {
		if ($this->database === null || $caller === '' || $caller === 'local') return null;
		return $this->authenticateCredentials($credentials, $caller, false);
	}

	/** The single password verification and finalization path, also for existing complete credential calls. */
	private function authenticateCredentials(#[\SensitiveParameter] array $credentials, ?string $caller, bool $localLegacy): string|array|null {
		$step = $credentials['login_step'] ?? null;
		if ($step !== null) {
			if ($this->guard === null || $this->state === null || $caller === null) return null;
			if (in_array($step, ['factor','initial_password','cancel'], true)) {
				return $this->continueLogin($credentials, $caller, $step);
			}
			if ($step !== 'password') return null;
		}
		$username = $credentials['username'] ?? null;
		$password = $credentials['password'] ?? null;
		if (!is_string($username) || !is_string($password)) return null;
		$factor = $credentials['factor'] ?? '';
		if ($this->guard !== null && (!is_string($factor) || strlen($factor) > 128 ||
			$username === '' || strlen($username) > 255 || strlen($password) > 4096 ||
			!$this->guard->allowAttempt($username))) return null;

		$this->database->connect();
		$row = $this->findAccount($username);
		if (!$this->verified($row, $password)) return null;
		if ($this->guard !== null && ($row['name'] !== $username || !isset($row['credential_revision']))) return null;

		$flag = (string)($row['password_change_required'] ?? '0');
		if (!in_array($flag, ['0','1'], true)) return null;
		$required = $flag === '1';

		if ($step === 'password') {
			// A continuation may only be issued after correct password verification.
			// The existing remote initial-password policy is not changed.
			$initialEnabled = ($credentials['initial_password_challenge'] ?? false) === true;
			if ($required && !$initialEnabled) return null;
			$needsFactor = $this->guard->requiresFactorAfterPassword((int)$row['id'], $row['name'], (int)$row['credential_revision']);
			if ($needsFactor === null) return null;
			if ($needsFactor) {
				return $this->issueChallenge($this->proof($row, $caller, $password, 'factor'));
			}
			// Even when not enrolled, the guard revalidates the account/revision.
			if (!$this->guard->verifyAfterPassword((int)$row['id'], $row['name'], (int)$row['credential_revision'], '')) return null;
			if ($required) return $this->issueChallenge($this->proof($row, $caller, $password, 'initial_password'));
		} elseif ($this->guard !== null &&
			!$this->guard->verifyAfterPassword((int)$row['id'], $row['name'], (int)$row['credential_revision'], $factor)) return null;

		if ($required) {
			$new = $credentials['initial_new_password'] ?? null;
			if (!$this->validInitialPassword($row, $new)) {
				return ($credentials['initial_password_challenge'] ?? false) === true ? ['passwordChangeRequired'=>true] : null;
			}
			if (!$this->replaceInitialPassword($row, $new)) return null;
		} elseif (Base3SystemPassword::needsRehash($row['password_algorithm'], $row['password'])) {
			if (!$this->replaceHash($row, Base3SystemPassword::hash($password))) {
				if ($this->guard !== null) return null;
				// Preserve the existing unguarded concurrent rehash behavior.
				$current = $this->findAccount($row['name']);
				if (!$this->verified($current, $password) || (int)$current['id'] !== (int)$row['id']) return null;
				$row = $current;
			}
		}
		if ($this->guard === null && $localLegacy && isset($_REQUEST['switchuser']) && is_string($_REQUEST['switchuser']) && (int)$row['mode'] === 2) {
			if ($this->verbose) echo "User " . $_REQUEST['switchuser'] . " loaded<br />";
			return $_REQUEST['switchuser'];
		}
		return $this->identity($row);
	}

	private function validInitialPassword(#[\SensitiveParameter] array $row, #[\SensitiveParameter] mixed $password): bool {
		return is_string($password) && strlen($password) >= 12 && strlen($password) <= 1024
			&& !Base3SystemPassword::verify($row['password_algorithm'], $row['password'], $password);
	}

	private function identity(array $row): string {
		if ($this->verbose) echo "User " . htmlspecialchars($row['name'], ENT_QUOTES, 'UTF-8') . " loaded<br />";
		return $row['name'];
	}

	private function key(string $challenge): string {
		return 'base3.login.challenge.'.hash('sha256', $challenge);
	}

	/** Password proof contains neither the password nor a usable session identity. */
	private function proof(#[\SensitiveParameter] array $row, string $caller, #[\SensitiveParameter] string $password, string $step): array {
		$required = (string)($row['password_change_required'] ?? '0') === '1';
		return ['id'=>(int)$row['id'],'login'=>$row['name'],'mode'=>(int)$row['mode'],
			'revision'=>(int)$row['credential_revision'],'required'=>$required,'credential'=>$this->fingerprint($row),
			'caller'=>$caller,'step'=>$step,'expiresAt'=>time()+self::LOGIN_TTL,
			// Only the pending replacement hash is retained, and only when a rehash is needed.
			'replacement'=>!$required && Base3SystemPassword::needsRehash($row['password_algorithm'], $row['password'])
				? Base3SystemPassword::hash($password) : null];
	}

	private function fingerprint(#[\SensitiveParameter] array $row): string {
		return hash('sha256', json_encode([$row['password_algorithm'],$row['password']], JSON_THROW_ON_ERROR));
	}

	private function matchesProof(?array $row, #[\SensitiveParameter] array $proof): bool {
		return $row !== null && isset($row['id'],$row['name'],$row['mode'],$row['credential_revision'],$row['password'],$row['password_algorithm'])
			&& (int)$row['id'] === $proof['id'] && $row['name'] === $proof['login']
			&& (int)$row['mode'] === $proof['mode'] && in_array((int)$row['mode'], [0,1,2], true)
			&& (int)$row['credential_revision'] === $proof['revision']
			&& (string)($row['password_change_required'] ?? '0') === ($proof['required'] ? '1' : '0')
			&& hash_equals($proof['credential'], $this->fingerprint($row));
	}

	/** Rotate the single-use handle on retry, without extending the original deadline. */
	private function issueChallenge(#[\SensitiveParameter] array $proof, bool $rejected = false): ?array {
		$ttl = $proof['expiresAt'] - time();
		if ($ttl <= 0) return null;
		$challenge = bin2hex(random_bytes(32));
		if (!$this->state->setIfNotExists($this->key($challenge), $proof, $ttl)) {
			throw new \RuntimeException('Could not reserve interactive login challenge.');
		}
		return [($proof['step'] === 'factor' ? 'factorRequired' : 'passwordChangeRequired')=>true,
			'challenge'=>$challenge,'expiresAt'=>$proof['expiresAt'],'rejected'=>$rejected];
	}

	private function continueLogin(#[\SensitiveParameter] array $credentials, string $caller, string $step): string|array|null {
		$challenge = $credentials['challenge'] ?? null;
		if (!is_string($challenge) || !preg_match('/^[a-f0-9]{64}$/D', $challenge)) return null;
		$key = $this->key($challenge);
		$proof = $this->state->get($key);
		if (!is_array($proof) || ($proof['caller'] ?? null) !== $caller ||
			!is_int($proof['expiresAt'] ?? null) || $proof['expiresAt'] <= time()) return null;
		if ($step !== 'cancel' && ($proof['step'] ?? null) !== $step) return null;
		// Atomically claim this unique, never-recreated key before consuming a factor.
		// A second parallel request cannot perform any verification or write.
		if (!$this->state->delete($key) || $proof['expiresAt'] <= time() || $step === 'cancel') return null;
		$this->database->connect();
		$row = $this->findAccount($proof['login']);
		if (!$this->matchesProof($row, $proof)) return null;
		if (!$this->guard->allowAttempt($proof['login'])) return $this->issueChallenge($proof, true);

		if ($step === 'factor') {
			if ($this->guard->requiresFactorAfterPassword($proof['id'], $proof['login'], $proof['revision']) !== true) return null;
			$factor = $credentials['factor'] ?? null;
			if (!is_string($factor) || strlen($factor) > 128 ||
				!$this->guard->verifyAfterPassword($proof['id'], $proof['login'], $proof['revision'], $factor)) {
				return $this->matchesProof($this->findAccount($proof['login']), $proof) ? $this->issueChallenge($proof, true) : null;
			}
			$row = $this->findAccount($proof['login']);
			if (!$this->matchesProof($row, $proof) || $proof['expiresAt'] <= time()) return null;
			if ($proof['required']) {
				$proof['step'] = 'initial_password';
				return $this->issueChallenge($proof);
			}
			if ($proof['replacement'] !== null && !$this->replaceHash($row, $proof['replacement'])) return null;
		} else {
			if (!$proof['required']) return null;
			$new = $credentials['initial_new_password'] ?? null;
			if (!$this->validInitialPassword($row, $new)) return $this->issueChallenge($proof, true);
			if (!$this->replaceInitialPassword($row, $new)) return null;
		}
		return $this->identity($row);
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

	public function logout() {
		if ($this->guard === null) return;
		InteractiveLoginSession::clearIdentityForPost();
		if (isset($_POST['logout']) && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && InteractiveLoginSession::hasValidCsrf()) {
			InteractiveLoginSession::discard(fn(#[\SensitiveParameter] array $input) => $this->authenticateCredentials($input, 'local', false));
		}
	}

	// Implementation of ICheck

	public function checkDependencies() {
		return array(
			"depending_services" => $this->database == null ? "Fail" : "Ok"
		);
	}

}
