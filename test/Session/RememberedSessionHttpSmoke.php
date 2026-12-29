<?php declare(strict_types=1);

/**
 * Isolated HTTP session smoke: no database, production users or remote calls.
 * A test-only credential verifier exercises the existing successful-login
 * session renewal invariant. No fixture is served on production PHP SAPIs.
 */
use Base3\Core\Accesscontrol\Authentication\SessionAuth;
use Base3\Core\Session\BasicSession\BasicSession;
use Base3\CoreFoundation\Configuration\AbstractConfiguration;

if (PHP_SAPI === 'cli-server' && getenv('BASE3_REMEMBER_TEST_DATA')) {
	require dirname(__DIR__, 4) . '/test/bootstrap.php';
	$config = new class extends AbstractConfiguration {
		protected function load(): array {
			$data = (string)getenv('BASE3_REMEMBER_TEST_DATA');
			$root = dirname($data);
			$data = match ($_GET['storage'] ?? '') {
				'link' => $root . '/link-data',
				'insecure' => $root . '/insecure-data',
				'public' => $root . '/www',
				default => $data
			};
			$configuration = ['directories' => ['data' => $data]];
			if (!isset($_GET['unconfigured'])) {
				$configuration['session'] = ['remember_days' => isset($_GET['disable']) ? 0 : 7];
			}
			return $configuration;
		}
		protected function saveData(array $data): bool { return false; }
	};
	$session = new BasicSession($config);
	try {
		if (!$session->start()) throw new RuntimeException('Session failed.');
	} catch (RuntimeException $e) {
		http_response_code(500);
		header('Content-Type: application/json');
		echo json_encode(['error' => $e->getMessage()], JSON_THROW_ON_ERROR);
		return;
	}
	$auth = new SessionAuth($session, fn(string $login): ?array => match ($login) {
		'synthetic' => ['id'=>'42','revision'=>isset($_GET['revoke']) ? '8' : '7'],
		'target' => ['id'=>'43','revision'=>isset($_GET['revoke_target']) ? '2' : '1'],
		default => null
	}, fn(string $id): bool => $id === '42' && !isset($_GET['revoke_admin']), fn() => null);
	$auth->logout();
	$user = $auth->login();
	if (($_POST['login'] ?? '') === '1' && ($_POST['username'] ?? '') === 'synthetic' && ($_POST['password'] ?? '') === 'synthetic-test'
		&& ($_POST['login_csrf'] ?? '') === ($_SESSION['test_csrf'] ?? null)) {
		unset($_SESSION['authentication'], $_SESSION['test_csrf']);
		if (!session_regenerate_id(true)) throw new RuntimeException('ID renewal failed.');
		$user = 'synthetic';
	}
	$auth->keep($user);
	$switchResult = null;
	if (isset($_POST['switch']) && ($_POST['csrf'] ?? null) === ($_SESSION['test_csrf'] ?? null)) {
		$switchResult = $session->withSession(fn() => $auth->switchAccount(['id'=>'43','login'=>'target','revision'=>'1']));
	} elseif (isset($_POST['return']) && ($_POST['csrf'] ?? null) === ($_SESSION['test_csrf'] ?? null)) {
		$switchResult = $session->withSession(fn() => $auth->returnToAccount());
	}
	$_SESSION['test_csrf'] ??= bin2hex(random_bytes(32));
	header('Content-Type: application/json');
	echo json_encode([
		'user' => $user,
		'switchResult' => $switchResult,
		'active' => $auth->accountSwitch(),
		'csrf' => $_SESSION['test_csrf'],
		'expiry' => $_SESSION['authentication']['remember_until'] ?? null,
		'idle' => $_SESSION['authentication']['idle_until'] ?? null,
		'gc' => (int)ini_get('session.gc_maxlifetime'),
		'store' => session_save_path()
	], JSON_THROW_ON_ERROR);
	return;
}

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

function checkRemember(bool $condition, string $what): void {
	if (!$condition) throw new RuntimeException($what);
}

$root = sys_get_temp_dir() . '/base3-remember-test-' . bin2hex(random_bytes(12));
checkRemember(mkdir($root, 0700), 'Temporary root failed.');
$root = realpath($root);
checkRemember(is_string($root), 'Temporary root path failed.');
foreach (['data', 'www', 'native', 'link-data', 'insecure-data', 'link-target'] as $directory) {
	checkRemember(mkdir($root . '/' . $directory, 0700), 'Temporary subdirectory failed.');
}
checkRemember(symlink($root . '/link-target', $root . '/link-data/sessions'), 'Test symlink creation failed.');
checkRemember(mkdir($root . '/insecure-data/sessions', 0755)
	&& chmod($root . '/insecure-data/sessions', 0755), 'Test insecure directory creation failed.');
$server = null;
try {
	$socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
	checkRemember(is_resource($socket), 'Local socket failed.');
	$address = stream_socket_get_name($socket, false);
	fclose($socket);
	$env = array_merge(getenv(), ['BASE3_REMEMBER_TEST_DATA' => $root . '/data']);
	$server = proc_open([PHP_BINARY, '-d', 'session.gc_maxlifetime=1440', '-d', 'session.save_handler=files',
		'-d', 'session.save_path=' . $root . '/native', '-S', $address, '-t', $root . '/www', __FILE__],
		[0 => ['pipe','r'], 1 => ['file',$root.'/server.log','a'], 2 => ['file',$root.'/server.log','a']], $pipes, null, $env);
	checkRemember(is_resource($server), 'Server did not start.');
	fclose($pipes[0]);
	$ready = false;
	for ($i = 0; $i < 100; $i++) {
		$probe = @stream_socket_client('tcp://' . $address, $errno, $errstr, 0.1);
		if ($probe !== false) { fclose($probe); $ready = true; break; }
		usleep(50000);
	}
	checkRemember($ready, 'Server never became ready.');

	$request = function(string $cookie = '', array $post = [], string $query = '', int $expectedStatus = 200) use ($address): array {
		$headers = $cookie !== '' ? ['Cookie: ' . $cookie] : [];
		$options = ['method' => $post ? 'POST' : 'GET', 'timeout' => 5, 'ignore_errors' => true];
		if ($post) {
			$headers[] = 'Content-Type: application/x-www-form-urlencoded';
			$options['content'] = http_build_query($post);
		}
		$options['header'] = implode("\r\n", $headers);
		$body = file_get_contents('http://' . $address . '/' . $query, false, stream_context_create(['http' => $options]));
		checkRemember(is_string($body), 'HTTP request failed.');
		$headersIn = $http_response_header ?? [];
		checkRemember(str_contains($headersIn[0] ?? '', ' ' . $expectedStatus . ' '), 'Unexpected HTTP status.');
		$data = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
		$last = '';
		foreach ($headersIn as $header) {
			if (stripos($header, 'Set-Cookie: ') === 0) $last = substr($header, 12);
		}
		return [$data, $last, explode(';', $last, 2)[0]];
	};
	// An unconfigured installation retains its original PHP session store.
	[$unconfigured] = $request('', [], '?unconfigured=1');
	checkRemember($unconfigured['store'] === $root . '/native', 'Unconfigured session storage changed.');
	checkRemember(!file_exists($root . '/data/sessions'), 'Unconfigured request created a directory.');
	// The same private directory is created lazily by the worker.
	[$initial, $initialSetCookie, $initialCookie] = $request();
	clearstatcache(true, $root . '/data/sessions');
	checkRemember(is_dir($root . '/data/sessions') && (fileperms($root . '/data/sessions') & 0777) === 0700,
		'Private session directory was not created with mode 0700.');
	checkRemember($initial['user'] === null && $initialCookie !== '', 'Anonymous session not created.');
	checkRemember(!str_contains(strtolower($initialSetCookie), 'expires='), 'Anonymous cookie is persistent.');
	$post = ['login' => '1', 'username' => 'synthetic', 'password' => 'synthetic-test', 'login_csrf' => $initial['csrf'], 'remember_login' => '1'];
	[$signed, $setCookie, $cookie] = $request($initialCookie, $post);
	checkRemember($signed['user'] === 'synthetic' && $cookie !== '' && $cookie !== $initialCookie, 'Verified login did not renew ID.');
	checkRemember($signed['expiry'] > time() + 604700 && $signed['gc'] >= 604800, 'Retention or deadline incorrect.');
	checkRemember($signed['store'] === $root . '/data/sessions', 'Unexpected session store.');
	foreach (['expires=', 'secure', 'httponly', 'samesite=lax', 'path=/'] as $attribute) {
		checkRemember(str_contains(strtolower($setCookie), $attribute), 'Missing cookie attribute: ' . $attribute);
	}
	checkRemember(!str_contains(strtolower($setCookie), 'domain='), 'Cookie must be host-only.');
	[$resumed, $resumedCookie] = $request($cookie);
	checkRemember($resumed['user'] === 'synthetic' && $resumed['expiry'] === $signed['expiry'] && $resumedCookie === '', 'Resume renewed or lost expiry.');
	[$old] = $request($initialCookie);
	checkRemember($old['user'] === null, 'Old pre-login ID retained access.');
	[$changed, $switchedHeader, $switchedCookie] = $request($cookie,['switch'=>'1','csrf'=>$resumed['csrf']]);
	checkRemember($changed['switchResult'] === true && $changed['active']['current'] === 'target' && $switchedCookie !== $cookie, 'Switch did not renew and replace the active identity.');
	checkRemember(!str_contains(strtolower($switchedHeader),'expires='), 'Target received remembered login.');
	[$oldAdmin] = $request($cookie);
	checkRemember($oldAdmin['user'] === null,'Former administrator session remains active.');
	[$target] = $request($switchedCookie);
	checkRemember($target['user'] === 'target' && $target['active']['original'] === 'synthetic' && $target['expiry'] === null,'Target not active independently of original.');
	[$nested] = $request($switchedCookie,['switch'=>'1','csrf'=>$target['csrf']]);
	checkRemember($nested['switchResult'] === false,'Nested switch accepted.');
	[$returned, $returnedHeader, $cookie] = $request($switchedCookie,['return'=>'1','csrf'=>$target['csrf']]);
	checkRemember($returned['switchResult'] === true && $returned['active'] === null && $cookie !== $switchedCookie && str_contains(strtolower($returnedHeader),'expires='),'Original session not restored.');
	[$oldTarget] = $request($switchedCookie);
	checkRemember($oldTarget['user'] === null,'Former target session remains active.');
	[$restored] = $request($cookie);
	checkRemember($restored['user'] === 'synthetic' && $restored['expiry'] === $signed['expiry'],'Original identity or deadline changed.');
	[$revoked] = $request($cookie, [], '?revoke=1');
	checkRemember($revoked['user'] === null, 'Changed revision retained access.');
	[$after] = $request($cookie);
	checkRemember($after['user'] === null, 'Revoked session resumed.');
	[$anon, , $anonCookie] = $request();
	[$ordinary, $ordinarySetCookie, $ordinaryCookie] = $request($anonCookie, ['login'=>'1','username'=>'synthetic','password'=>'synthetic-test','login_csrf'=>$anon['csrf']]);
	checkRemember($ordinary['user'] === 'synthetic' && $ordinary['expiry'] === null && $ordinary['idle'] > time(), 'Normal login lost idle deadline.');
	checkRemember(!str_contains(strtolower($ordinarySetCookie), 'expires='), 'Normal cookie persisted.');
	[$ordinaryLogout] = $request($ordinaryCookie, [], '?logout=1');
	checkRemember($ordinaryLogout['user'] === null, 'Logout did not clear identity.');
	[$again, , $againCookie] = $request();
	[$remembered, , $rememberedCookie] = $request($againCookie, ['login'=>'1','username'=>'synthetic',
		'password'=>'synthetic-test','login_csrf'=>$again['csrf'],'remember_login'=>'1']);
	checkRemember($remembered['user'] === 'synthetic' && $remembered['expiry'] > time(), 'Remembered login failed.');
	[$disabled] = $request($rememberedCookie, [], '?disable=1');
	checkRemember($disabled['store'] === $root . '/data/sessions' && $disabled['user'] === null,
		'Disabled preference changed storage or retained access.');
	[$reenabled] = $request($rememberedCookie);
	checkRemember($reenabled['user'] === null, 'Previously rejected session resumed.');
	foreach (['link', 'insecure', 'public'] as $invalid) {
		[$failure] = $request('', [], '?storage=' . $invalid, 500);
		checkRemember(isset($failure['error']), 'Unsafe session directory was accepted.');
	}
	checkRemember(!file_exists($root . '/www/sessions'), 'A public session directory was created.');
	checkRemember(count(glob($root . '/link-target/*') ?: []) === 0, 'Session was written through a symlink.');
	echo "Native remembered-session HTTP smoke: OK\n";
} finally {
	if (is_resource($server)) { proc_terminate($server); proc_close($server); }
	foreach (['data/sessions', 'native'] as $sessionDirectory) {
		foreach (glob($root . '/' . $sessionDirectory . '/sess_*') ?: [] as $file) unlink($file);
	}
	if (is_file($root . '/server.log')) unlink($root . '/server.log');
	if (is_link($root . '/link-data/sessions')) unlink($root . '/link-data/sessions');
	foreach (['data/sessions', 'insecure-data/sessions', 'data', 'www', 'native', 'link-data', 'insecure-data', 'link-target'] as $directory) {
		if (is_dir($root . '/' . $directory)) rmdir($root . '/' . $directory);
	}
	rmdir($root);
}
