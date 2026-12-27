<?php declare(strict_types=1);

namespace Base3\Core\Usermanager\Base3System;

use Base3\Core\Accesscontrol\Authentication\Base3SystemPassword;
use Base3\CoreFoundation\Accesscontrol\Api\IAccesscontrol;
use Base3\CoreFoundation\Authorization\Api\IAuthorizationService;
use Base3\CoreFoundation\Authorization\Dto\AuthorizationRequest;
use Base3\CoreFoundation\Database\Api\IDatabase;
use Base3\CoreFoundation\State\Api\IStateStore;
use Base3\CoreFoundation\Token\Api\IToken;
use Base3\CoreFoundation\Usermanager\Api\IAccountLifecycleService;
use Base3\CoreFoundation\Usermanager\Api\IAccountNotificationSender;
use Base3\CoreFoundation\Usermanager\Permission;

/** Native account lifecycle. Existing password format, state and token services are reused. */
final class Base3SystemAccountService implements IAccountLifecycleService {

	public function __construct(
		private readonly IDatabase $db,
		private readonly IAccesscontrol $access,
		private readonly IAuthorizationService $authorization,
		private readonly IStateStore $state,
		private readonly IToken $tokens,
		private readonly IAccountNotificationSender $sender
	) {}

	public function canSendMail(): bool {
		return $this->sender->isAvailable();
	}

	public function register(string $login, #[\SensitiveParameter] string $password, array $data): bool {
		if (($data['termsAccepted'] ?? false) !== true || !$this->canSendMail() || !preg_match('/^[a-zA-Z0-9][a-zA-Z0-9._-]{2,63}$/D', $login)
			|| strtolower($login) === 'internal' || !$this->validPassword($password)) return false;
		$first = $data['firstname'] ?? null;
		$last = $data['surname'] ?? null;
		$email = $data['email'] ?? null;
		$lang = $data['language'] ?? null;
		if (!is_string($first) || !is_string($last) || !is_string($email) || !is_string($lang)) return false;
		$name = trim(trim($first).' '.trim($last));
		$email = trim($email);
		if ($name === '' || strlen($name) > 255 || strlen($email) > 255 || !filter_var($email, FILTER_VALIDATE_EMAIL)) return false;
		if (!$this->throttle('register', strtolower($login), 60) || !$this->throttle('register-email', strtolower($email), 60)) return true;
		$this->db->connect();
		$language = $this->db->singleQuery("SELECT id FROM base3system_syslang WHERE short = ".$this->q($lang)." LIMIT 1");
		$this->check();
		if (!$language) return false;
		// Collation and UNIQUE(name) own duplicate detection; never overwrite an account.
		if ($this->row($login, false) !== null) return true;
		$hash = Base3SystemPassword::hash($password);
		try { $this->db->nonQuery("INSERT INTO base3system_sysuser (name,password,password_algorithm,fullname,email,lang_id,mode) VALUES ("
			. $this->q($login).",".$this->q($hash).",".$this->q(Base3SystemPassword::CURRENT).",".$this->q($name).",".$this->q($email).","
			. (int)$language['id'].",".Base3SystemUsermanager::MODE_PENDING.")");
		} catch (\mysqli_sql_exception $e) { if ($e->getCode() === 1062) return true; throw $e; }
		if ($this->db->isError() && $this->db->errorNumber() === 1062) return true;
		$this->check();
		$row = $this->row($login);
		if (!$row) throw new \RuntimeException('Native registration not confirmed.');
		$this->deliver('verification', $row, 86400);
		// A delivery failure leaves a pending account; resend is available.
		return true;
	}

	public function requestVerification(string $login): bool {
		if (!$this->canSendMail()) return false;
		if (!$this->throttle('verification', strtolower($login), 60)) return true;
		$row = $this->row($login);
		if ($row && $row['email_verified_at'] === null
			&& ((int)$row['mode'] === Base3SystemUsermanager::MODE_PENDING || ($this->active($row) && $this->access->getUserId() === $row['name']))) {
			$this->deliver('verification', $row, 86400);
		}
		return true;
	}

	public function verifyEmail(string $login, #[\SensitiveParameter] string $code, #[\SensitiveParameter] string $password): bool {
		$row = $this->row($login);
		if (!$row || $row['email_verified_at'] !== null || !($this->active($row) || (int)$row['mode'] === Base3SystemUsermanager::MODE_PENDING)
			|| !$this->validCode('verification', $row, $code) || strlen($password) > 4096
			|| !Base3SystemPassword::verify($row['password_algorithm'], $row['password'], $password)) return false;
		$this->db->nonQuery("UPDATE base3system_sysuser SET email_verified_at = UTC_TIMESTAMP() WHERE ".$this->condition($row)." AND email_verified_at IS NULL AND BINARY password = ".$this->q($row['password'])." AND BINARY password_algorithm = ".$this->q($row['password_algorithm']));
		$this->check();
		$ok = $this->db->affectedRows() === 1;
		if ($ok) $this->tokens->delete('accountverification', $this->tokenId($row), $code);
		return $ok;
	}

	public function requestReset(string $login): bool {
		if (!$this->canSendMail()) return false;
		if (!$this->throttle('reset', strtolower($login), 60)) return true;
		$row = $this->row($login);
		if ($row && $this->active($row) && $row['email_verified_at'] !== null) $this->deliver('reset', $row, 1800);
		return true;
	}

	public function resetPassword(string $login, #[\SensitiveParameter] string $code, #[\SensitiveParameter] string $password): bool {
		if (!$this->validPassword($password)) return false;
		$row = $this->row($login);
		if (!$row || !$this->active($row) || $row['email_verified_at'] === null || !$this->validCode('reset', $row, $code)) return false;
		$ok = $this->replacePassword($row, $password, true);
		if ($ok) $this->tokens->delete('accountreset', $this->tokenId($row), $code);
		return $ok;
	}

	public function changePassword(#[\SensitiveParameter] string $old, #[\SensitiveParameter] string $new): bool {
		$login = $this->access->getUserId();
		if (!is_string($login) || !$this->validPassword($new) || strlen($old) > 4096 || !$this->throttle('change', $login, 2)) return false;
		$row = $this->row($login);
		return $row && $this->active($row) && Base3SystemPassword::verify($row['password_algorithm'], $row['password'], $old)
			&& $this->replacePassword($row, $new, false);
	}

	public function pendingAccounts(int $page = 1, int $pageSize = 50, string $search = '', string $sort = 'name', string $direction = 'asc'): array {
		if (!$this->canApprove()) throw new \RuntimeException('Account administration denied.');
		if ($page < 1 || $page > 1000000 || $pageSize < 1 || $pageSize > 100 || strlen($search) > 255
			|| !in_array($sort, ['id','name','fullname','email','email_verified_at'], true)
			|| !in_array($direction, ['asc','desc'], true)) {
			throw new \InvalidArgumentException('Invalid account page.');
		}
		$this->db->connect();
		$where = " FROM base3system_sysuser WHERE id > 1 AND mode = ".Base3SystemUsermanager::MODE_PENDING
			." AND email_verified_at IS NOT NULL";
		if ($search !== '') {
			$pattern = $this->q('%'.strtr($search, ['!' => '!!', '%' => '!%', '_' => '!_']).'%');
			$where .= " AND (name LIKE ".$pattern." ESCAPE '!' OR fullname LIKE ".$pattern
				." ESCAPE '!' OR email LIKE ".$pattern." ESCAPE '!')";
		}
		$total = (int)$this->db->scalarQuery("SELECT COUNT(*)".$where);
		$this->check();
		$order = $sort.' '.strtoupper($direction).($sort === 'id' ? '' : ', id ASC');
		$offset = ($page - 1) * $pageSize;
		$rows = $this->db->multiQuery("SELECT id,name,fullname,email,email_verified_at".$where
			." ORDER BY ".$order." LIMIT ".$pageSize." OFFSET ".$offset);
		$this->check();
		return ['rows' => $rows, 'total' => $total];
	}

	public function approve(int $id): bool {
		if ($id <= 1 || !$this->canApprove()) return false;
		$this->db->connect();
		// No role, group or administrative grant is created by approval.
		$this->db->nonQuery("UPDATE base3system_sysuser SET mode = 0 WHERE id = ".$id." AND mode = "
			.Base3SystemUsermanager::MODE_PENDING." AND email_verified_at IS NOT NULL");
		$this->check();
		return $this->db->affectedRows() === 1;
	}

	private function canApprove(): bool {
		$login = $this->access->getUserId();
		return is_string($login) && $login !== '' && $login !== 'internal'
			&& $this->authorization->decide(new AuthorizationRequest('base3', Permission::for('system','admin')))->isAllowed();
	}

	private function validPassword(string $password): bool { return strlen($password) >= 12 && strlen($password) <= 1024; }
	private function active(array $row): bool { return in_array((int)$row['mode'], [0,1,2], true); }
	private function q(string $s): string { return "'".$this->db->escape($s)."'"; }
	private function check(): void { if ($this->db->isError()) throw new \RuntimeException('Native account operation failed.'); }
	private function throttle(string $purpose, string $key, int $ttl): bool {
		return $this->state->setIfNotExists('account.'.$purpose.'.'.hash('sha256',$key), true, $ttl);
	}

	private function row(string $login, bool $exact = true): ?array {
		if ($login === '' || strlen($login) > 255 || $login === 'internal') return null;
		$this->db->connect();
		$row = $this->db->singleQuery("SELECT u.id,u.name,u.password,u.password_algorithm,u.email,u.mode,u.email_verified_at,u.credential_revision,l.short AS lang
			FROM base3system_sysuser u JOIN base3system_syslang l ON u.lang_id = l.id WHERE u.name = ".$this->q($login)." LIMIT 1");
		$this->check();
		return $row && (int)$row['id'] > 1 && (!$exact || $row['name'] === $login) ? $row : null;
	}

	private function tokenId(array $row): string {
		return hash('sha256', json_encode([(int)$row['id'], $row['name'], $row['email'], (string)$row['credential_revision']], JSON_THROW_ON_ERROR));
	}

	private function deliver(string $purpose, array $row, int $ttl): void {
		if (!filter_var($row['email'], FILTER_VALIDATE_EMAIL)) return;
		$id = $this->tokenId($row);
		$code = $this->tokens->create('account'.$purpose, $id, 32, $ttl);
		try { $sent = $this->sender->send($purpose, $row['email'], $row['lang'], $code); } catch (\Throwable $e) { $sent = false; }
		if (!$sent) {
			$this->tokens->delete('account'.$purpose, $id, $code);
		}
	}

	private function validCode(string $purpose, array $row, #[\SensitiveParameter] string $code): bool {
		return preg_match('/^[a-f0-9]{64}$/D', $code) === 1 && $this->throttle('check-'.$purpose, (string)$row['id'], 2)
			&& $this->tokens->check('account'.$purpose, $this->tokenId($row), $code);
	}

	private function condition(array $row): string {
		return "id = ".(int)$row['id']." AND mode = ".(int)$row['mode']." AND BINARY name = ".$this->q($row['name'])
			." AND BINARY email = ".$this->q($row['email'])." AND credential_revision = ".(int)$row['credential_revision'];
	}

	private function replacePassword(array $row, #[\SensitiveParameter] string $password, bool $verifiedEmail): bool {
		$hash = Base3SystemPassword::hash($password);
		$this->db->nonQuery("UPDATE base3system_sysuser SET password = ".$this->q($hash).",password_algorithm = ".$this->q(Base3SystemPassword::CURRENT)
			.",credential_revision = credential_revision + 1 WHERE ".$this->condition($row)
			." AND BINARY password = ".$this->q($row['password'])." AND BINARY password_algorithm = ".$this->q($row['password_algorithm'])
			.($verifiedEmail ? " AND email_verified_at IS NOT NULL" : ""));
		$this->check();
		return $this->db->affectedRows() === 1;
	}
}
