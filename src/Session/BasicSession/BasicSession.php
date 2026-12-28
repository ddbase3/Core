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

namespace Base3\Core\Session\BasicSession;

use Base3\CoreFoundation\Session\AbstractSession;
use Base3\CoreFoundation\Configuration\Api\IConfiguration;
use Base3\CoreFoundation\Session\Api\IPersistentSession;

class BasicSession extends AbstractSession implements IPersistentSession {

	private ?int $idleLifetime = null;
	private bool $persistenceConfigured = false;

	public function __construct(
		private readonly IConfiguration $configuration
	) {}

	public function start(): bool {
		return $this->startNativeSession(function(): void {
			if ($this->configuration->hasValue('session', 'remember_days')) {
				$this->configurePersistence();
			}
		});
	}

	public function getRememberLifetime(): int {
		$days = $this->configuration->getInt('session', 'remember_days', 0);
		if ($days < 0 || $days > 30) throw new \RuntimeException('session.remember_days must be between 0 and 30.');
		return $days * 86400;
	}

	public function getIdleLifetime(): int {
		return $this->idleLifetime ?? max(1, (int)ini_get('session.gc_maxlifetime'));
	}

	private function configurePersistence(): void {
		// All requests continue to use this one native PHP file session store.
		// Do not increase retention in a shared system session directory.
		$duration = $this->getRememberLifetime();
		if (ini_get('session.save_handler') !== 'files') {
			throw new \RuntimeException('Native session persistence requires the PHP files handler.');
		}
		$data = $this->configuration->getString('directories', 'data');
		$directory = $data === '' ? false : realpath($data);
		if ($directory === false || !is_dir($directory) || $directory === DIRECTORY_SEPARATOR) {
			throw new \RuntimeException('Native session persistence requires a valid data directory.');
		}
		$path = rtrim($directory, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'sessions';
		foreach ([defined('DIR_ROOT') ? DIR_ROOT : '', $_SERVER['DOCUMENT_ROOT'] ?? ''] as $root) {
			$root = $root === '' ? false : realpath($root);
			if ($root !== false && ($directory === $root || $path === $root
				|| str_starts_with($directory, rtrim($root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR)
				|| str_starts_with($path, rtrim($root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR))) {
				throw new \RuntimeException('Native session files must be outside the document root.');
			}
		}

		// The web worker creates the sole site-local session directory. A
		// concurrent first request may have created it in the meantime.
		if (is_link($path)) throw new \RuntimeException('Native session directory must not be a symbolic link.');
		if (!is_dir($path)) {
			@mkdir($path, 0700);
			clearstatcache(true, $path);
		}
		$mode = is_dir($path) ? fileperms($path) : false;
		if (is_link($path) || realpath($path) !== $path || $mode === false
			|| ($mode & 0777) !== 0700 || !is_readable($path) || !is_writable($path) || !is_executable($path)) {
			throw new \RuntimeException('Native session persistence requires a private writable session directory.');
		}

		$this->idleLifetime = max(1, (int)ini_get('session.gc_maxlifetime'));
		foreach ([
			'session.save_path' => $path,
			'session.gc_maxlifetime' => (string)max($this->idleLifetime, $duration),
			'session.gc_probability' => '1',
			'session.gc_divisor' => '100',
			'session.use_strict_mode' => '1',
			'session.use_cookies' => '1',
			'session.use_only_cookies' => '1',
			'session.use_trans_sid' => '0'
		] as $key => $value) {
			if (ini_get($key) !== $value && ini_set($key, $value) === false) {
				throw new \RuntimeException('Could not configure native session persistence.');
			}
		}
		if (!session_set_cookie_params([
			'lifetime' => 0, 'path' => '/', 'domain' => '', 'secure' => true,
			'httponly' => true, 'samesite' => 'Lax'
		])) throw new \RuntimeException('Could not configure native session cookie.');
		$this->persistenceConfigured = true;
	}

	public function setCookieExpiry(int $expiresAt): bool {
		if (!$this->started() || headers_sent()) return false;
		if ($expiresAt !== 0 && (!$this->persistenceConfigured || $expiresAt <= time()
			|| $expiresAt > time() + $this->getRememberLifetime())) return false;
		$params = session_get_cookie_params();
		return setcookie(session_name(), session_id(), [
			'expires' => $expiresAt,
			'path' => $params['path'],
			'domain' => $params['domain'],
			'secure' => $params['secure'],
			'httponly' => $params['httponly'],
			'samesite' => $params['samesite']
		]);
	}

	protected function resumeIdentityBinding(): mixed {
		return \Base3\Core\Accesscontrol\Authentication\SessionAuth::getSessionBinding();
	}

}
