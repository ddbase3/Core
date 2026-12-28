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

namespace Base3\Core\Accesscontrol\Selected;

use Base3\CoreFoundation\Accesscontrol\Api\ISelectedAuthentication;
use Base3\Core\Accesscontrol\Authentication\InternalHmacAuth;
use Base3\CoreFoundation\Microservice\InternalHmacSignature;
use Base3\CoreFoundation\Accesscontrol\Api\IAuthentication;
use Base3\CoreFoundation\Api\ICheck;

class SelectedAccesscontrol implements ISelectedAuthentication, ICheck {

	private array $authenticationClosures;
	private ?array $authentications = null;
	private mixed $userid = null;
	private bool $authenticated = false;
	private ?IAuthentication $selectedAuthentication = null;

	/**
	 * @param array $authentications Existing authentication participants.
	 * @param \Closure|null $validateIdentity Optional host-owned validation of the
	 * selected identity before it is retained or exposed to the request.
	 */
	public function __construct(array $authentications, private readonly ?\Closure $validateIdentity = null) {
		$this->authenticationClosures = $authentications;
	}

	private function resolveAuthentications(): array {
		if ($this->authentications !== null) {
			return $this->authentications;
		}

		$this->authentications = array_map(
			fn($auth) => is_callable($auth) ? $auth() : $auth,
			$this->authenticationClosures
		);

		foreach ($this->authentications as $auth) {
			if (!$auth instanceof IAuthentication) {
				throw new \InvalidArgumentException("Invalid authentication object");
			}
		}

		return $this->authentications;
	}

	public function authenticate(): void {
		if ($this->authenticated) return;

		$authentications = $this->resolveAuthentications();
		// Internal requests are stateless and cannot select a browser/CLI or
		// external credential identity when the signature fails.
		if (InternalHmacSignature::isRequested($_SERVER)) {
			if (!InternalHmacSignature::hasOtherAuthentication($_SERVER)) {
				foreach ($authentications as $auth) {
					if (!$auth instanceof InternalHmacAuth) continue;
					$userid = $auth->login();
					if ($userid !== null && ($this->validateIdentity === null || ($this->validateIdentity)($userid))) {
						$this->userid = $userid;
						$this->selectedAuthentication = $auth;
					}
					break;
				}
			}
			$this->authenticated = true;
			return;
		}
		$verbose = isset($_REQUEST["checkaccesscontrol"]);

		foreach ($authentications as $auth) $auth->setVerbose($verbose);

		if ($verbose) echo "=================================<br />LOGOUT<br />";
		foreach ($authentications as $auth) {
			if ($verbose) echo "---------------------------------<br />" . $auth->getName() . "<br />";
			$auth->logout();
		}

		if ($verbose) echo "=================================<br />LOGIN<br />";
		foreach ($authentications as $auth) {
			if ($verbose) echo "---------------------------------<br />" . $auth->getName() . "<br />";
			$userid = $auth->login();
			if ($userid !== null) {
				$this->userid = $userid;
				$this->selectedAuthentication = $auth;
			}
			if ($verbose) echo "&bullet; user: " . ($userid ?? "null") . "<br />";
		}

		if ($this->userid !== null && $this->validateIdentity !== null
			&& !($this->validateIdentity)($this->userid)) {
			$this->userid = null;
			$this->selectedAuthentication = null;
		}

		if ($verbose) echo "=================================<br />KEEP<br />";
		foreach ($authentications as $auth) {
			if ($verbose) echo "---------------------------------<br />" . $auth->getName() . "<br />";
			if ($this->userid !== null) $auth->keep($this->userid);
		}

		if ($verbose) echo "=================================<br />FINISH<br />";
		foreach ($authentications as $auth) {
			if ($verbose) echo "---------------------------------<br />" . $auth->getName() . "<br />";
			$auth->finish($this->userid);
		}

		if ($verbose) exit;

		$this->authenticated = true;
	}

	public function getUserId(): mixed {
		// Embedded hosts can resolve identity without passing through the BASE3 request middleware.
		// Use the same authentication lifecycle once for both direct and routed requests.
		$this->authenticate();
		return $this->userid;
	}

	public function getAuthenticationName(): ?string {
		$this->authenticate();
		return $this->selectedAuthentication === null ? null : $this->selectedAuthentication::getName();
	}

	public function checkDependencies(): array {
		return [
			"authentication_methods_given" => count($this->authenticationClosures) > 0 ? "Ok" : "Fail"
		];
	}
}
