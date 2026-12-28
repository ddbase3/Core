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
use Base3\CoreFoundation\Configuration\Api\IConfiguration;
use Base3\CoreFoundation\Microservice\InternalHmacSignature;
use Base3\CoreFoundation\Token\Api\IReplayTokenStore;

class InternalHmacAuth extends AbstractAuth implements ICheck {

	private $configuration;
	private $authtoken;

	public function __construct() {
		$container = ServiceLocator::getInstance();
		$this->configuration = $container->get('configuration');
		$this->authtoken = $container->get('authtoken');
	}

	public static function getName(): string {
		return 'internalhmacauth';
	}

	public function login(?array $credentials = null) {
		if ($credentials !== null || !InternalHmacSignature::isRequested($_SERVER)) return null;
		if (!$this->configuration instanceof IConfiguration || !$this->authtoken instanceof IReplayTokenStore) return null;
		try {
			$secret = $this->configuration->getString('microservice','masterpass');
			$body = $this->readRequestBody();
			if (!is_string($body) || !InternalHmacSignature::verify($_SERVER,$body,$secret,time())) return null;
			// Reject replays atomically, only after authenticating the entire request.
			if (!$this->authtoken->claim(self::getName(),'internal',$_SERVER['HTTP_TOKEN'],2 * InternalHmacSignature::CLOCK_WINDOW + 1)) return null;
			return isset($_SERVER['HTTP_AUTH']) ? rawurldecode($_SERVER['HTTP_AUTH']) : null;
		} catch (\Throwable $e) {
			error_log('Internal Microservice authentication failed: '.$e::class);
			return null;
		}
	}

	/** Actual body bytes, shared with the existing HTTP dispatcher. */
	protected function readRequestBody(): string|false {
		return file_get_contents('php://input');
	}

	public function checkDependencies(): array {
		return ['depending_services' => $this->configuration instanceof IConfiguration && $this->authtoken instanceof IReplayTokenStore ? 'Ok' : 'Fail'];
	}
}
