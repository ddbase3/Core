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

namespace Base3\Core\Route\QueryLegacy;

use Base3\CoreFoundation\Route\Api\IRoute;
use Base3\CoreFoundation\Api\IContainer;
use Base3\CoreFoundation\Api\IRequest;
use Base3\CoreFoundation\Api\IClassMap;
use Base3\CoreFoundation\Accesscontrol\Api\IAccesscontrol;
use Base3\CoreFoundation\Configuration\Api\IConfiguration;
use Base3\Core\ServiceSelector\Standard\StandardServiceSelector;

/**
 * Legacy query-string based routing.
 *
 * This route activates when classic BASE3 parameters (?name=..., ?out=..., ?app=...)
 * are present. It delegates the entire execution to AbstractServiceSelector,
 * preserving all historical behaviour while coexisting with new path-based routes.
 */
class QueryLegacyRoute implements IRoute {

	public function __construct(
		private readonly IContainer $container
	) {}

	/**
	 * Match whenever legacy routing parameters are present.
	 *
	 * @param string $path Normalized path (ignored here).
	 * @return array|null Match data if legacy mode should be used.
	 */
	public function match(string $path): ?array {
		if (isset($_GET['name']) || isset($_GET['out']) || isset($_GET['app'])) {
			return ['legacy' => true];
		}
		return null;
	}

	/**
	 * Delegate completely to AbstractServiceSelector.
	 *
	 * @param array $match Always contains 'legacy' => true.
	 * @return string Response body produced by legacy selector.
	 */
	public function dispatch(array $match): string {
		// Create a selector instance on the fly
		$selector = new StandardServiceSelector($this->container);

		return $selector->process();
	}
}
