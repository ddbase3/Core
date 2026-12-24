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

namespace Base3\Core\Diagnostics\Scope;

use Base3\CoreFoundation\Diagnostics\Api\IDiagnosticScope;

/**
 * Default Installation diagnostic category.
 */
final class InstallationDiagnosticScope implements IDiagnosticScope {

	public static function getName(): string {
		return 'installationdiagnosticscope';
	}

	public function getPriority(): int {
		return 20;
	}

	public function getDisplayName(): string {
		return 'diagnosticscopedisplay';
	}

}
