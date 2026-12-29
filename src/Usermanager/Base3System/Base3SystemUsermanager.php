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

namespace Base3\Core\Usermanager\Base3System;

use Base3\Core\ServiceLocator;
use Base3\CoreFoundation\Usermanager\Api\IUsermanager;
use Base3\CoreFoundation\Usermanager\Group;
use Base3\CoreFoundation\Usermanager\Permission;
use Base3\CoreFoundation\Usermanager\Role;
use Base3\CoreFoundation\Usermanager\User;
use Base3\CoreFoundation\Api\ICheck;

class Base3SystemUsermanager implements IUsermanager, ICheck, \Base3\CoreFoundation\Usermanager\Api\IAccountLifecycleService {

	/**
	 * Retired native account; its row and all references remain intact.
	 */
	public const MODE_ANONYMIZED = 3;

	/** Registered but not approved; never a trusted identity. */
	public const MODE_PENDING = 4;

	private $servicelocator;
	private $database;
	private $accesscontrol;
	private $session;

	private $user;
	private $userrow;
	private $groups;
	private $roles;
	private $permissions;
	private $allgroups;
	private $allroles;
	private $allpermissions;

	public function __construct(private readonly ?\Closure $accountLifecycle = null) {
		$this->servicelocator = ServiceLocator::getInstance();
		$this->database = $this->servicelocator->get('database');
		$this->accesscontrol = $this->servicelocator->get('accesscontrol');
		$this->session = $this->servicelocator->get('session');

	}

	// Implementation of IUsermanager

	public function getUser() {
		if ($this->user) return $this->user;

		$userid = $this->accesscontrol->getUserId();
		if (!$userid) return null;

		if ($userid == "internal") {
			$this->user = $this->createInternalUser($this->getRoles());
		} else {
			$row = $this->getCurrentUserRow();
			if ($row == null) return null;

			$this->user = $this->createUserFromRow($row, $this->getRoles());
			$this->user->groups = $this->getGroups();
		}


		return $this->user;
	}

	public function getUserById(int|string $id): ?User {
		if ((string)$id === "internal") {
			return $this->createInternalUser();
		}

		if (!is_numeric($id) || (int)$id <= 0) return null;

		$userId = (int)$id;
		$row = $this->getUserRowById($userId);
		if ($row == null || !in_array((int)$row['mode'], [0, 1, 2], true)) return null;

		$user = $this->createUserFromRow($row);
		$user->groups = $this->getGroupsForUserId($userId);
		return $user;
	}

	/**
	 * Resolve the authoritative XRM user and effective membership metadata for
	 * an explicit trusted login. Uses existing native user, group and role reads.
	 * This is read-only; identity is not an authorization decision.
	 *
	 * @param int|string $login Exact native login or positive numeric user ID
	 * @return User|null Verified native user context, or null if absent
	 * @throws \Throwable On native database failures
	 */
	public function getUserContextById(int|string $login): ?User {
		if ((string)$login === '' || (string)$login === 'internal') return null;
		$id = is_int($login) ? $login : $this->resolveUserId($login, true);
		if (!$id || $id <= 1) return null;
		$user = $this->getUserById($id);
		if ($user === null) return null;
		$user->permissions = $this->getPermissionsForRoles($user->roles);
		$binding = $this->getActiveNativeSessionBindingForLogin((string)$user->userid);
		if ($binding === null || $binding['id'] !== (string)$user->id) return null;
		$user->credentialRevision = $binding['revision'];
		return $user;
	}

	/**
	 * Resolve an active native login without consulting the current authentication.
	 * @param string $login Exact authenticated login key, never a numeric ID.
	 * @return int|null Active native account ID; null for absent or retired accounts.
	 */
	public function getActiveNativeIdForLogin(string $login): ?int {
		if ($login === '' || $login === 'internal') return null;
		return $this->resolveUserId($login, true);
	}

	public function getGroups() {
		$userid = $this->accesscontrol->getUserId();

		if (!$userid) return array();
		if ($this->groups) return $this->groups;
		if ($userid == "internal") return array();

		$userId = $this->getCurrentUserDatabaseId();
		if (!$userId) return array();

		$this->groups = $this->getGroupsForUserId((int)$userId);
		return $this->groups;
	}

	public function getRoles() {
		$userid = $this->accesscontrol->getUserId();

		if (!$userid) return array();
		if ($this->roles) return $this->roles;

		if ($userid == "internal") {
			$role = Role::named("admin");
			$this->roles = array($role);
			return $this->roles;
		}

		$userId = $this->getCurrentUserDatabaseId();
		if (!$userId) return array();

		$this->database->connect();

		$sql = "SELECT DISTINCT r.`id`, r.`name`, r.`label`, r.`info`, r.`archive`
			FROM `base3system_sysrole` r
			INNER JOIN `base3system_sysuserrole` ur ON ur.`role_id` = r.`id`
			WHERE ur.`user_id` = " . (int)$userId . "
			  AND r.`archive` = 0
			UNION
			SELECT DISTINCT r.`id`, r.`name`, r.`label`, r.`info`, r.`archive`
			FROM `base3system_sysrole` r
			INNER JOIN `base3system_sysgrouprole` gr ON gr.`role_id` = r.`id`
			INNER JOIN `base3system_sysusergroup` ug ON ug.`group_id` = gr.`group_id`
			WHERE ug.`user_id` = " . (int)$userId . "
			  AND r.`archive` = 0
			ORDER BY `name`";

		$rows = $this->database->multiQuery($sql);
		$this->roles = array();
		foreach ($rows as $row) {
			$this->roles[] = Role::fromArray($row);
		}


		return $this->roles;
	}

	public function getPermissions() {
		$userid = $this->accesscontrol->getUserId();

		if (!$userid) return array();
		if ($this->permissions) return $this->permissions;

		if ($userid == "internal") {
			$this->permissions = array(Permission::for("system", "admin"));
			return $this->permissions;
		}

		$this->permissions = $this->getPermissionsForRoles($this->getRoles());
		return $this->permissions;
	}

	public function hasRole(Role $role): bool {
		$userid = $this->accesscontrol->getUserId();
		if ($userid == "internal" && $role->name == "admin") return true;

		foreach ($this->getRoles() as $currentRole) {
			if (isset($role->id, $currentRole->id) && $role->id && $currentRole->id == $role->id) return true;
			if (isset($role->name, $currentRole->name) && $role->name && $currentRole->name == $role->name) return true;
		}

		return false;
	}

	public function registUser($userid, $password, $data = null) {
		return $this->accountLifecycle !== null && is_string($userid) && is_string($password) && is_array($data)
			&& $this->register($userid, $password, $data);
	}

	public function changePassword($oldpassword, $newpassword): bool {
		return $this->accountLifecycle !== null && is_string($oldpassword) && is_string($newpassword)
			&& ($this->accountLifecycle)()->changePassword($oldpassword, $newpassword);
	}

	// Optional native lifecycle capability. All writes remain in the one native account service.
	public function canSendMail(): bool { return $this->accountLifecycle !== null && ($this->accountLifecycle)()->canSendMail(); }
	public function register(string $login, #[\SensitiveParameter] string $password, array $data): bool {
		return $this->accountLifecycle !== null && ($this->accountLifecycle)()->register($login,$password,$data);
	}
	public function requestVerification(string $login): bool { return $this->accountLifecycle !== null && ($this->accountLifecycle)()->requestVerification($login); }
	public function verifyEmail(string $login, #[\SensitiveParameter] string $code, #[\SensitiveParameter] string $password): bool {
		return $this->accountLifecycle !== null && ($this->accountLifecycle)()->verifyEmail($login,$code,$password);
	}
	public function requestReset(string $login): bool { return $this->accountLifecycle !== null && ($this->accountLifecycle)()->requestReset($login); }
	public function resetPassword(string $login, #[\SensitiveParameter] string $code, #[\SensitiveParameter] string $password): bool {
		return $this->accountLifecycle !== null && ($this->accountLifecycle)()->resetPassword($login,$code,$password);
	}
	public function pendingAccounts(int $page = 1, int $pageSize = 50, string $search = '', string $sort = 'name', string $direction = 'asc'): array {
		if ($this->accountLifecycle === null) throw new \RuntimeException('Account administration unavailable.');
		return ($this->accountLifecycle)()->pendingAccounts($page, $pageSize, $search, $sort, $direction);
	}
	public function approve(int $id): bool { return $this->accountLifecycle !== null && ($this->accountLifecycle)()->approve($id); }


	/** @return array{id:string,revision:string}|null Active native session binding, no password data. */
	public function getActiveNativeSessionBindingForLogin(string $login): ?array {
		$id = $this->getActiveNativeIdForLogin($login);
		if ($id === null || $id <= 1) return null;
		$row = $this->database->singleQuery("SELECT credential_revision FROM base3system_sysuser WHERE id = ".(int)$id
			." AND mode IN (0,1,2) AND password_change_required = 0 AND BINARY name = '".$this->database->escape($login)."'");
		return isset($row['credential_revision']) && !$this->database->isError() ? ['id'=>(string)$id,'revision'=>(string)$row['credential_revision']] : null;
	}

	public function getAllUsers() {

		$this->database->connect();

		$sql = "SELECT u.`id`, u.`name` AS `userid`, u.`fullname`, u.`email`, u.`mode`, l.`short` AS `lang`
			FROM `base3system_sysuser` u
			INNER JOIN `base3system_syslang` l ON u.`lang_id` = l.`id`
			WHERE u.`id` != 1 AND u.`mode` IN (0,1,2)
			ORDER BY u.`fullname`";
		$rows = $this->database->multiQuery($sql);

		$users = array();
		foreach ($rows as $row) {
			$users[] = $this->createUserFromRow($row);
		}

		return $users;
	}

	public function searchUsers(string $query, int $limit = 20, int $offset = 0): array {
		if ($limit < 1 || $limit > 100 || $offset < 0) {
			throw new \InvalidArgumentException('User search requires limit 1..100 and offset >= 0.');
		}

		$query = trim($query);
		if ($query === '') return array();

		$this->database->connect();

		// The pattern is literal user input: escape LIKE wildcards independently
		// from SQL string escaping, using an explicit, cross-database escape char.
		$pattern = '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $query) . '%';
		$escapedPattern = $this->database->escape($pattern);
		$where = [
			"LOWER(u.`name`) LIKE LOWER('" . $escapedPattern . "') ESCAPE '!'",
			"LOWER(u.`fullname`) LIKE LOWER('" . $escapedPattern . "') ESCAPE '!'",
			"LOWER(u.`email`) LIKE LOWER('" . $escapedPattern . "') ESCAPE '!'"
		];

		// Avoid numeric conversion overflow; IDs in this backend are integer keys.
		if (ctype_digit($query) && strlen(ltrim($query, '0')) <= 18) {
			$where[] = 'u.`id` = ' . (int)$query;
		}

		$sql = "SELECT u.`id`, u.`name` AS `userid`, u.`fullname`, u.`email`, l.`short` AS `lang`
			FROM `base3system_sysuser` u
			INNER JOIN `base3system_syslang` l ON u.`lang_id` = l.`id`
			WHERE u.`id` != 1 AND u.`mode` IN (0,1,2)
			  AND (" . implode(' OR ', $where) . ")
			ORDER BY u.`fullname`, u.`id`
			LIMIT " . $limit . " OFFSET " . $offset;

		$rows = $this->database->multiQuery($sql);
		$users = array();
		foreach ($rows as $row) {
			// Search results carry identity only. Do not load roles per result.
			$users[] = $this->createUserIdentityFromRow($row);
		}

		return $users;
	}

	public function getAllGroups() {
		if ($this->allgroups) return $this->allgroups;

		$this->database->connect();

		$sql = "SELECT g.`id`, g.`name`, g.`info`, g.`archive`
			FROM `base3system_sysgroup` g
			WHERE g.`archive` = 0
			ORDER BY g.`name`";

		$rows = $this->database->multiQuery($sql);
		$this->allgroups = array();
		foreach ($rows as $row) {
			$this->allgroups[] = Group::fromArray($row);
		}

		return $this->allgroups;
	}

	public function getAllRoles() {
		if ($this->allroles) return $this->allroles;

		$this->database->connect();

		$sql = "SELECT r.`id`, r.`name`, r.`label`, r.`info`, r.`archive`
			FROM `base3system_sysrole` r
			WHERE r.`archive` = 0
			ORDER BY r.`name`";

		$rows = $this->database->multiQuery($sql);
		$this->allroles = array();
		foreach ($rows as $row) {
			$this->allroles[] = Role::fromArray($row);
		}

		return $this->allroles;
	}

	public function getAllPermissions() {
		if ($this->allpermissions) return $this->allpermissions;

		$this->database->connect();

		$sql = "SELECT p.`id`, p.`scope`, p.`permission`, p.`label`, p.`info`, p.`archive`
			FROM `base3system_syspermission` p
			WHERE p.`archive` = 0
			ORDER BY p.`scope`, p.`permission`";

		$rows = $this->database->multiQuery($sql);
		$this->allpermissions = array();
		foreach ($rows as $row) {
			$this->allpermissions[] = Permission::fromArray($row);
		}

		return $this->allpermissions;
	}

	public function assignRoleToUser($userid, Role $role): bool {
		$userId = $this->resolveUserId($userid);
		$roleId = $this->resolveRoleId($role);

		if (!$userId || !$roleId) return false;

		$this->database->connect();
		$sql = "INSERT IGNORE INTO `base3system_sysuserrole` (`user_id`, `role_id`)
			VALUES (" . (int)$userId . ", " . (int)$roleId . ")";
		$this->database->nonQuery($sql);
		$this->clearAuthorizationCache();

		return !$this->database->isError();
	}

	public function revokeRoleFromUser($userid, Role $role): bool {
		$userId = $this->resolveUserId($userid);
		$roleId = $this->resolveRoleId($role);

		if (!$userId || !$roleId) return false;

		$this->database->connect();
		$sql = "DELETE FROM `base3system_sysuserrole`
			WHERE `user_id` = " . (int)$userId . "
			  AND `role_id` = " . (int)$roleId;
		$this->database->nonQuery($sql);
		$this->clearAuthorizationCache();

		return !$this->database->isError();
	}

	public function assignRoleToGroup($groupid, Role $role): bool {
		$groupId = $this->resolveGroupId($groupid);
		$roleId = $this->resolveRoleId($role);

		if (!$groupId || !$roleId) return false;

		$this->database->connect();
		$sql = "INSERT IGNORE INTO `base3system_sysgrouprole` (`group_id`, `role_id`)
			VALUES (" . (int)$groupId . ", " . (int)$roleId . ")";
		$this->database->nonQuery($sql);
		$this->clearAuthorizationCache();

		return !$this->database->isError();
	}

	public function revokeRoleFromGroup($groupid, Role $role): bool {
		$groupId = $this->resolveGroupId($groupid);
		$roleId = $this->resolveRoleId($role);

		if (!$groupId || !$roleId) return false;

		$this->database->connect();
		$sql = "DELETE FROM `base3system_sysgrouprole`
			WHERE `group_id` = " . (int)$groupId . "
			  AND `role_id` = " . (int)$roleId;
		$this->database->nonQuery($sql);
		$this->clearAuthorizationCache();

		return !$this->database->isError();
	}

	public function addPermissionToRole(Role $role, Permission $permission): bool {
		$roleId = $this->resolveRoleId($role);
		$permissionId = $this->resolvePermissionId($permission);

		if (!$roleId || !$permissionId) return false;

		$this->database->connect();
		$sql = "INSERT IGNORE INTO `base3system_sysrolepermission` (`role_id`, `permission_id`)
			VALUES (" . (int)$roleId . ", " . (int)$permissionId . ")";
		$this->database->nonQuery($sql);
		$this->clearAuthorizationCache();

		return !$this->database->isError();
	}

	public function removePermissionFromRole(Role $role, Permission $permission): bool {
		$roleId = $this->resolveRoleId($role);
		$permissionId = $this->resolvePermissionId($permission);

		if (!$roleId || !$permissionId) return false;

		$this->database->connect();
		$sql = "DELETE FROM `base3system_sysrolepermission`
			WHERE `role_id` = " . (int)$roleId . "
			  AND `permission_id` = " . (int)$permissionId;
		$this->database->nonQuery($sql);
		$this->clearAuthorizationCache();

		return !$this->database->isError();
	}

	// Implementation of ICheck

	public function checkDependencies() {
		return array(
			"depending_services" => $this->database == null || $this->accesscontrol == null ? "Fail" : "Ok"
		);
	}

	private function createInternalUser(?array $roles = null): User {
		$user = new User;
		$user->id = "internal";
		$user->userid = "internal";
		$user->name = "internal";
		$user->role = "admin";
		$user->roles = $roles ?? array(Role::named("admin"));

		return $user;
	}

	private function createUserIdentityFromRow(array $row): User {
		$user = new User;
		$user->id = $row["id"];
		$user->userid = $row["userid"];
		$user->name = $row["fullname"];
		$user->email = $row["email"];
		$user->lang = $row["lang"];

		return $user;
	}

	private function createUserFromRow(array $row, ?array $roles = null): User {
		$legacyRoles = array(0 => "visit", 1 => "member", 2 => "admin");

		$user = $this->createUserIdentityFromRow($row);
		$user->role = $legacyRoles[(int)$row["mode"]] ?? "visit";
		$user->roles = $roles ?? $this->getRolesForUserId((int)$row["id"]);
		$user->role = $this->resolveCompatibilityRole($user->roles, $user->role);

		return $user;
	}

	private function getUserRowById(int $userId) {
		if ($userId <= 0) return null;

		$this->database->connect();

		$sql = "SELECT u.`id`, u.`name` AS `userid`, u.`fullname`, u.`email`, u.`mode`, l.`short` AS `lang`
			FROM `base3system_sysuser` u
			INNER JOIN `base3system_syslang` l ON u.`lang_id` = l.`id`
			WHERE u.`id` = " . $userId;

		return $this->database->singleQuery($sql);
	}

	private function getCurrentUserRow() {
		if ($this->userrow) return $this->userrow;

		$userid = $this->accesscontrol->getUserId();
		if (!$userid || $userid == "internal") return null;

		$this->database->connect();

		$sql = "SELECT u.`id`, u.`name` AS `userid`, u.`fullname`, u.`email`, u.`mode`, l.`short` AS `lang`
			FROM `base3system_sysuser` u
			INNER JOIN `base3system_syslang` l ON u.`lang_id` = l.`id`
			WHERE u.`name` = '" . $this->database->escape((string)$userid) . "'
			  AND u.`mode` IN (0,1,2)";

		$this->userrow = $this->database->singleQuery($sql);

		return $this->userrow;
	}

	private function getCurrentUserDatabaseId() {
		$row = $this->getCurrentUserRow();
		return $row && isset($row["id"]) ? (int)$row["id"] : null;
	}

	/**
	 * Native group memberships for an explicit trusted XRM user ID.
	 */
	private function getGroupsForUserId(int $userId): array {
		$this->database->connect();
		$sql = "SELECT g.`id`, g.`name`, g.`info`, g.`archive`
			FROM `base3system_sysusergroup` ug
			INNER JOIN `base3system_sysgroup` g ON ug.`group_id` = g.`id`
			WHERE ug.`user_id` = " . (int)$userId . "
			  AND g.`archive` = 0
			ORDER BY g.`name`";
		$rows = $this->database->multiQuery($sql);
		return array_map(static fn($row) => Group::fromArray($row), $rows);
	}

	/**
	 * Effective global permission metadata from the native roles (not access decisions).
	 */
	private function getPermissionsForRoles(array $roles): array {
		$roleIds = array();
		foreach ($roles as $role) {
			if (isset($role->id) && is_numeric($role->id)) $roleIds[] = (int)$role->id;
		}
		if (!$roleIds) return array();

		$this->database->connect();
		$sql = "SELECT DISTINCT p.`id`, p.`scope`, p.`permission`, p.`label`, p.`info`, p.`archive`
			FROM `base3system_syspermission` p
			INNER JOIN `base3system_sysrolepermission` rp ON rp.`permission_id` = p.`id`
			WHERE rp.`role_id` IN (" . implode(",", $roleIds) . ")
			  AND p.`archive` = 0
			ORDER BY p.`scope`, p.`permission`";
		$rows = $this->database->multiQuery($sql);
		return array_map(static fn($row) => Permission::fromArray($row), $rows);
	}

	private function getRolesForUserId(int $userId): array {
		$this->database->connect();

		$sql = "SELECT DISTINCT r.`id`, r.`name`, r.`label`, r.`info`, r.`archive`
			FROM `base3system_sysrole` r
			INNER JOIN `base3system_sysuserrole` ur ON ur.`role_id` = r.`id`
			WHERE ur.`user_id` = " . (int)$userId . "
			  AND r.`archive` = 0
			UNION
			SELECT DISTINCT r.`id`, r.`name`, r.`label`, r.`info`, r.`archive`
			FROM `base3system_sysrole` r
			INNER JOIN `base3system_sysgrouprole` gr ON gr.`role_id` = r.`id`
			INNER JOIN `base3system_sysusergroup` ug ON ug.`group_id` = gr.`group_id`
			WHERE ug.`user_id` = " . (int)$userId . "
			  AND r.`archive` = 0
			ORDER BY `name`";

		$rows = $this->database->multiQuery($sql);
		$roles = array();
		foreach ($rows as $row) {
			$roles[] = Role::fromArray($row);
		}

		return $roles;
	}

	private function resolveCompatibilityRole(array $roles, string $fallback): string {
		foreach ($roles as $role) {
			if ($role->name == "admin") return "admin";
		}

		foreach ($roles as $role) {
			if ($role->name == "member") return "member";
		}

		foreach ($roles as $role) {
			if ($role->name == "visit") return "visit";
		}

		return $fallback;
	}

	private function resolveUserId($userid, bool $exactLogin = false) {
		if ($userid === null || $userid === "") return null;

		$this->database->connect();

		if (is_numeric($userid) && !$exactLogin) {
			$sql = "SELECT `id` FROM `base3system_sysuser` WHERE `id` = " . (int)$userid . " AND `mode` IN (0,1,2)";
		} else {
			$sql = "SELECT `id`, `name` FROM `base3system_sysuser` WHERE `name` = '" . $this->database->escape((string)$userid) . "' AND `mode` IN (0,1,2)";
		}

		$row = $this->database->singleQuery($sql);
		if ($exactLogin && ($row['name'] ?? null) !== $userid) return null;
		return $row && isset($row["id"]) ? (int)$row["id"] : null;
	}

	private function resolveGroupId($groupid) {
		if ($groupid === null || $groupid === "") return null;

		$this->database->connect();

		if (is_numeric($groupid)) {
			$sql = "SELECT `id` FROM `base3system_sysgroup` WHERE `id` = " . (int)$groupid;
		} else {
			$sql = "SELECT `id` FROM `base3system_sysgroup` WHERE `name` = '" . $this->database->escape((string)$groupid) . "'";
		}

		$row = $this->database->singleQuery($sql);
		return $row && isset($row["id"]) ? (int)$row["id"] : null;
	}

	private function resolveRoleId(Role $role) {
		if (isset($role->id) && $role->id !== null && $role->id !== "") return (int)$role->id;
		if (!isset($role->name) || !$role->name) return null;

		$this->database->connect();

		$sql = "SELECT `id` FROM `base3system_sysrole`
			WHERE `name` = '" . $this->database->escape((string)$role->name) . "'
			  AND `archive` = 0";

		$row = $this->database->singleQuery($sql);
		return $row && isset($row["id"]) ? (int)$row["id"] : null;
	}

	private function resolvePermissionId(Permission $permission) {
		if (isset($permission->id) && $permission->id !== null && $permission->id !== "") return (int)$permission->id;
		if (!isset($permission->scope, $permission->permission) || !$permission->scope || !$permission->permission) return null;
		$this->database->connect();

		$sql = "SELECT `id` FROM `base3system_syspermission`
			WHERE `scope` = '" . $this->database->escape((string)$permission->scope) . "'
			  AND `permission` = '" . $this->database->escape((string)$permission->permission) . "'
			  AND `archive` = 0";

		$row = $this->database->singleQuery($sql);
		return $row && isset($row["id"]) ? (int)$row["id"] : null;
	}

	private function clearAuthorizationCache(): void {
		$this->roles = null;
		$this->permissions = null;
		$this->allroles = null;
		$this->allpermissions = null;

		if ($this->user) {
			$this->user->roles = $this->getRoles();
			$this->user->role = $this->resolveCompatibilityRole($this->user->roles, $this->user->role ?? "visit");
		}

	}

}
