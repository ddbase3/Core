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

namespace Base3\Core\Module;

use RuntimeException;

/**
 * Durable deployment evidence needed before the normal state-store composition.
 * This private ledger stores no source paths, accounts, credentials or payloads.
 */
final class ModuleLifecycleJournal {
	public function __construct(private readonly string $file) {}

	/**
	 * @return array<string,array> Lifecycle records; missing file is a legacy installation
	 */
	public function read(): array {
		if (is_link($this->file)) throw new RuntimeException('Lifecycle journal must not be a symbolic link.');
		if (!file_exists($this->file)) return [];
		$contents = file_get_contents($this->file);
		if ($contents === false) throw new RuntimeException('Cannot read lifecycle journal.');
		$data = json_decode($contents, true, 512, JSON_THROW_ON_ERROR);
		if (!is_array($data) || ($data['format'] ?? null) !== 1 || !is_array($data['modules'] ?? null)) {
			throw new RuntimeException('Invalid lifecycle journal.');
		}
		foreach ($data['modules'] as $name => $record) {
			if (!is_string($name) || !is_array($record)
				|| !in_array($record['state'] ?? null, ['legacy', 'available', 'active', 'inactive', 'removed'], true)
				|| !array_key_exists('version', $record) || ($record['version'] !== null && !is_string($record['version']))
				|| !array_key_exists('pending', $record)
				|| ($record['pending'] !== null && (!is_string($record['pending'])
					|| \Base3\CoreFoundation\Module\Dto\ModuleOperation::tryFrom($record['pending']) === null
					|| !is_string($record['targetVersion'] ?? null)))) {
				throw new RuntimeException('Invalid lifecycle record.');
			}
			if (in_array($record['state'], ['active', 'inactive', 'removed'], true) && $record['version'] === null) {
				throw new RuntimeException('Missing lifecycle version.');
			}
		}
		return $data['modules'];
	}

	/**
	 * Replace evidence atomically. Caller owns the deployment lock.
	 * @param array<string,array> $records Exact complete journal snapshot
	 * @return void
	 * @throws \Throwable If persistence fails; previous file remains authoritative
	 */
	public function write(array $records): void {
		$data = json_encode(['format' => 1, 'modules' => $records], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . "\n";
		$temp = tempnam(dirname($this->file), '.module-lifecycle-');
		if ($temp === false) throw new RuntimeException('Cannot create lifecycle journal.');
		if (realpath(dirname($temp)) !== realpath(dirname($this->file))) {
			unlink($temp);
			throw new RuntimeException('Lifecycle journal directory is not writable.');
		}
		try {
			$handle = fopen($temp, 'wb');
			if ($handle === false) throw new RuntimeException('Cannot open lifecycle journal.');
			try {
				if (fwrite($handle, $data) !== strlen($data) || !fflush($handle) || !fsync($handle)) {
					throw new RuntimeException('Cannot persist lifecycle journal.');
				}
			} finally {
				fclose($handle);
			}
			if (!rename($temp, $this->file)) throw new RuntimeException('Cannot commit lifecycle journal.');
		} finally {
			if (is_file($temp)) unlink($temp);
		}
	}
}
