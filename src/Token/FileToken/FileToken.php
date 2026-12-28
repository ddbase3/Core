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

namespace Base3\Core\Token\FileToken;

use Base3\CoreFoundation\Token\Api\IReplayTokenStore;
use Base3\CoreFoundation\Api\ICheck;

class FileToken implements IReplayTokenStore, ICheck {

	private $dir;

	public function __construct() {
		$this->dir = DIR_LOCAL . DIRECTORY_SEPARATOR . "FileToken" . DIRECTORY_SEPARATOR;

		if (!is_dir($this->dir)) mkdir($this->dir);
	}

	private function getFilename($scope, $id) {
		return $this->dir . preg_replace('/[^\w]/', '', $scope) . "-" . md5($id) . ".json";
	}

	private function toFile($filename, $data) {
		$fp = fopen($filename, "w");
		fwrite($fp, json_encode($data));
		fclose($fp);
	}

	// Implementation of IToken

	public function create($scope, $id, $size = 32, $duration = 3600) {
		$filename = $this->getFilename($scope, $id);
		$time = time();

		$token = bin2hex(openssl_random_pseudo_bytes($size));
		$timeout = $time + $duration;

		$data = array();
		if (file_exists($filename)) {
			$content = file_get_contents($filename);
			if (strlen($content)) $data = json_decode($content, true);
		}
		foreach ($data as $key => $val) if ($val["timeout"] < $time) unset($data[$key]);
		$data[] = array("token" => sha1($token), "timeout" => $timeout);

		$this->toFile($filename, $data);

		return $token;
	}

	public function save($scope, $id, $token, $duration = 3600) {
		$filename = $this->getFilename($scope, $id);
		$time = time();

		$timeout = $time + $duration;

		$data = array();
		if (file_exists($filename)) {
			$content = file_get_contents($filename);
			if (strlen($content)) $data = json_decode($content, true);
		}
		foreach ($data as $key => $val) if ($val["timeout"] < $time) unset($data[$key]);
		$data[] = array("token" => sha1($token), "timeout" => $timeout);

		$this->toFile($filename, $data);
	}

	public function check($scope, $id, $token) {
		$filename = $this->getFilename($scope, $id);
		if (!file_exists($filename)) return false;

		$time = time();
		$hash = sha1($token);

		$data = array();
		$content = file_get_contents($filename);
		if (strlen($content)) $data = json_decode($content, true);
		foreach ($data as $key => $val) if ($val["timeout"] < $time) unset($data[$key]);

		foreach ($data as $key => $val) if ($val["token"] == $hash) return true;
		return false;
	}

	public function delete($scope, $id, $token) {
		$filename = $this->getFilename($scope, $id);
		if (!file_exists($filename)) return;

		$time = time();
		$hash = sha1($token);

		$data = array();
		$content = file_get_contents($filename);
		if (strlen($content)) $data = json_decode($content, true);

		foreach ($data as $key => $val) {
			if ($val["timeout"] < $time) unset($data[$key]);
			if ($val["token"] == $hash) unset($data[$key]);
		}

		$this->toFile($filename, $data);
	}

	public function clean($scope, $id) {
		$filename = $this->getFilename($scope, $id);
		unlink($filename);
	}

	/**
	 * Atomically claim a nonce in the existing FileToken scope file.
	 * All claim callers for that scope must use this operation, never check/save.
	 */
	public function claim(string $scope, string $id, string $token, int $duration): bool {
		if ($scope === '' || $id === '' || $token === '' || $duration <= 0) throw new \RuntimeException('Invalid token claim.');
		$filename = $this->getFilename($scope, $id);
		$fp = @fopen($filename, 'c+b');
		if ($fp === false) throw new \RuntimeException('Token storage unavailable.');
		try {
			if (!flock($fp, LOCK_EX)) throw new \RuntimeException('Token lock unavailable.');
			$content = stream_get_contents($fp);
			if ($content === false) throw new \RuntimeException('Token read failed.');
			$data = $content === '' ? [] : json_decode($content, true, 512, JSON_THROW_ON_ERROR);
			if (!is_array($data)) throw new \RuntimeException('Invalid token storage.');
			$now = time();
			$hash = sha1($token); // Existing FileToken representation; nonce is random, not a password.
			$active = [];
			foreach ($data as $row) {
				if (!is_array($row) || !isset($row['token'], $row['timeout']) || !is_string($row['token']) || !is_int($row['timeout'])) {
					throw new \RuntimeException('Invalid token storage.');
				}
				if ($row['timeout'] <= $now) continue;
				if (hash_equals($row['token'], $hash)) return false;
				$active[] = $row;
			}
			$active[] = ['token'=>$hash, 'timeout'=>$now+$duration];
			$encoded = json_encode($active, JSON_THROW_ON_ERROR);
			if (!rewind($fp) || fwrite($fp, $encoded) !== strlen($encoded)
				|| !ftruncate($fp, strlen($encoded)) || !fflush($fp) || !fsync($fp)) throw new \RuntimeException('Token write failed.');
			return true;
		} finally {
			flock($fp, LOCK_UN);
			fclose($fp);
		}
	}

	// Implementation of ICheck

	public function checkDependencies() {
		return array(
			"openssl_available" => extension_loaded('openssl') ? "Ok" : "OpenSSL extension not loaded",
			"filetoken_dir_writable" => is_dir(DIR_LOCAL . 'FileToken') && is_writable(DIR_LOCAL . 'FileToken') ? "Ok" : "filetoken dir not writable"
		);
	}

}
