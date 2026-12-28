<?php declare(strict_types=1);

/**
 * Isolated HTTP session smoke: no database, production users or remote calls.
 * A test-only credential verifier exercises the existing successful-login
 * session renewal invariant. No fixture is served on production PHP SAPIs.
 */
use Base3\Core\Accesscontrol\Authentication\SessionAuth;
use Base3\Core\Session\BasicSession\BasicSession;
use Base3\CoreFoundation\Configuration\AbstractConfiguration;

if (PHP_SAPI === 'cli-server' && getenv('BASE3_REMEMBER_TEST_PATH')) {
	require dirname(__DIR__, 4) . '/test/bootstrap.php';
	$config = new class extends AbstractConfiguration {
		protected function load(): array {
			return ['session' => ['remember_days' => 7, 'save_path' => getenv('BASE3_REMEMBER_TEST_PATH')]];
		}
		protected function saveData(array $data): bool { return false; }
	};
	$session = new BasicSession($config);
	if (!$session->start()) throw new RuntimeException('Session failed.');
	$auth = new SessionAuth($session, fn(string $login): ?array => $login === 'synthetic'
		? ['id' => '42', 'revision' => isset($_GET['revoke']) ? '8' : '7'] : null);
	$auth->logout();
	$user = $auth->login();
	if (($_POST['login'] ?? '') === '1' && ($_POST['username'] ?? '') === 'synthetic' && ($_POST['password'] ?? '') === 'synthetic-test'
		&& ($_POST['login_csrf'] ?? '') === ($_SESSION['test_csrf'] ?? null)) {
		unset($_SESSION['authentication'], $_SESSION['test_csrf']);
		if (!session_regenerate_id(true)) throw new RuntimeException('ID renewal failed.');
		$user = 'synthetic';
	}
	$auth->keep($user);
	$_SESSION['test_csrf'] ??= bin2hex(random_bytes(32));
	header('Content-Type: application/json');
	echo json_encode([
		'user' => $user,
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
checkRemember(mkdir($root . '/sessions', 0700) && mkdir($root . '/www', 0700), 'Temporary subdirectory failed.');
$server = null;
try {
	$socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
	checkRemember(is_resource($socket), 'Local socket failed.');
	$address = stream_socket_get_name($socket, false);
	fclose($socket);
	$env = array_merge(getenv(), ['BASE3_REMEMBER_TEST_PATH' => $root . '/sessions']);
	$server = proc_open([PHP_BINARY, '-d', 'session.gc_maxlifetime=1440', '-d', 'session.save_handler=files',
		'-S', $address, '-t', $root . '/www', __FILE__],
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

	$request = function(string $cookie = '', array $post = [], string $query = '') use ($address): array {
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
		checkRemember(str_contains($headersIn[0] ?? '', '200'), 'Unexpected HTTP status.');
		$data = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
		$last = '';
		foreach ($headersIn as $header) {
			if (stripos($header, 'Set-Cookie: ') === 0) $last = substr($header, 12);
		}
		return [$data, $last, explode(';', $last, 2)[0]];
	};
	[$initial, $initialSetCookie, $initialCookie] = $request();
	checkRemember($initial['user'] === null && $initialCookie !== '', 'Anonymous session not created.');
	checkRemember(!str_contains(strtolower($initialSetCookie), 'expires='), 'Anonymous cookie is persistent.');
	$post = ['login' => '1', 'username' => 'synthetic', 'password' => 'synthetic-test', 'login_csrf' => $initial['csrf'], 'remember_login' => '1'];
	[$signed, $setCookie, $cookie] = $request($initialCookie, $post);
	checkRemember($signed['user'] === 'synthetic' && $cookie !== '' && $cookie !== $initialCookie, 'Verified login did not renew ID.');
	checkRemember($signed['expiry'] > time() + 604700 && $signed['gc'] >= 604800, 'Retention or deadline incorrect.');
	checkRemember($signed['store'] === $root . '/sessions', 'Unexpected session store.');
	foreach (['expires=', 'secure', 'httponly', 'samesite=lax', 'path=/'] as $attribute) {
		checkRemember(str_contains(strtolower($setCookie), $attribute), 'Missing cookie attribute: ' . $attribute);
	}
	checkRemember(!str_contains(strtolower($setCookie), 'domain='), 'Cookie must be host-only.');
	[$resumed, $resumedCookie] = $request($cookie);
	checkRemember($resumed['user'] === 'synthetic' && $resumed['expiry'] === $signed['expiry'] && $resumedCookie === '', 'Resume renewed or lost expiry.');
	[$old] = $request($initialCookie);
	checkRemember($old['user'] === null, 'Old pre-login ID retained access.');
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
	echo "Native remembered-session HTTP smoke: OK\n";
} finally {
	if (is_resource($server)) { proc_terminate($server); proc_close($server); }
	foreach (glob($root . '/sessions/sess_*') ?: [] as $file) unlink($file);
	if (is_file($root . '/server.log')) unlink($root . '/server.log');
	rmdir($root . '/sessions');
	rmdir($root . '/www');
	rmdir($root);
}
