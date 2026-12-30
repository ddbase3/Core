# Core

Core contains the default BASE3 runtime implementations, container, classmap, module registry and standalone bootstrap. It depends on CoreFoundation and uses `Base3\Core` as PHP namespace.

The entry-point autoloader lives at the application root in `bootstrap/Autoloader.php`, before the plugin classmap is available. The existing PluginClassMap remains the sole discovery and instantiation implementation.

The global source folder `src/` is removed; all framework implementations and contracts live in their owning modules.

The existing `DatabaseLogger` and `ScopedDatabaseLogger` expose the database record's `id` as a string in `ILogger::getLogs()` results. Identity is stable within the requested scope and allows incremental rendering of bounded log snapshots. The existing tables, ordering, log operations and limit are unchanged; no new migration is required.

## DatabaseStateStore expiry maintenance

`DatabaseStateStore::deleteExpired(int $limit): int` removes a single bounded batch of expired rows from the table configured on that existing backend. The atomic SQL predicate is `expires_at IS NOT NULL AND expires_at <= NOW()`, ordered oldest first by expiration and key. It never reads stored values, never deletes persistent entries, and does not add a migration or another store. A database connection, successful initialization and successful deletion are required; failures propagate. `IStateStore` remains unchanged. The project chooses whether and how often to schedule this backend-specific maintenance; XRM uses its existing interval job policy.

## Fixed settings composition

`CorePlugin::init()` registers the lazy shared `FixedSettingsDefinitionAvailability` helper with `NOOVERWRITE`. The optional `fixedSettingsDefinitionOverrides` parameter is a flat map of exact definition names to booleans. Core deliberately does not register an empty parameter, so a host can supply its defaults with `IContainer::PARAMETER | IContainer::NOOVERWRITE` regardless of Core initialization order. The final project composition sets the same parameter with `IContainer::PARAMETER` (without `NOOVERWRITE`). The whole map is replaced, not merged. An omitted parameter or name leaves the definition default unchanged. Do not resolve runtime services before composition finishes. Custom bootstraps that bypass CorePlugin must provide the same lazy helper binding.

## Automatic module discovery

All present valid module manifests participate in the ordinary composition in dependency order. No install, activate, update, deactivate or uninstall command is required. The configured migration runner remains responsible for versioned schema changes. See [module discovery](docs/module-lifecycle.md). IPlugin initialization remains composition only.

## ClassMap interface discovery

`IClassMap::getInterfaces()` lists unique interface names in the existing scan scope, including declarations without implementations. `getClassesByInterface()` returns indexed concrete class names without constructing instances. Neither method resolves container assignments. Existing module selection and Composer scope remain unchanged. Refresh the classmap with `generate(true)` after source changes. The XRM cache identity is advanced for the extended index.

## Calendar execution policies

See [Calendar execution policies](docs/calendar-job-policies.md) for weekly, monthly (including quarterly), and yearly recurrence through the existing job execution policy API.

## Shared BASE3 audience catalog

CorePlugin registers AudienceCatalog and the existing UserCriterionEvaluator
lazily with NOOVERWRITE. The API alias points to the host's selected catalog.
Logical group and feature audiences share this owner. Native authorization
and settings storage remain host-owned. See [audience catalog](docs/audience-catalog.md).

## Nested-set tree service

`CorePlugin` registers `Base3\CoreFoundation\Tree\Api\INestedSetService` as a lazy,
`NOOVERWRITE` default. The concrete implementation lives in
`Core/src/Tree/Database/`, with an independent, deterministic planner.
Each tree scope is protected by a database row lock and transaction.
Insert, move, subtree deletion, and rebuild reject missing scope rows,
invalid parent targets and cyclic trees. The application owns the schema
and all domain-specific data columns; Core creates no domain tables.

CLI verification: `php plugin/Core/test/Tree/NestedSetSmoke.php`.
The migration history remains owned by the existing `DatabaseMigrationRunner`.

## Framework MVC registration and URL handling

`CorePlugin` supplies the generic `IMvcView` registration with `NOOVERWRITE`.
`ModuledPage` no longer owns this generic binding. The existing
`RoutingServiceSelector` normalizes a standalone application's mount path
before matching its configured route list. `BaseAssetResolver` resolves
logical plugin asset addresses against that mount path, not the current
pretty-URL depth. Deployment-specific asset publication remains an
`IAssetResolver` implementation choice.


### Complete diagnostic findings

Source diagnostics retain all categorized findings in the diagnostic result, and the full diagnostic message. Only the ClientStack presentation preview is shortened; the JSON report retains the complete message. Findings must exclude personal data, secrets and sensitive content. The authorized diagnostics response and user-initiated JSON clipboard export include these findings; no new persistent storage or external recipient is introduced.

## Long-running request lifecycle

The MySQL driver probes idle connections before dispatching new work outside transactions and connection scopes, and reconnects only when known lost. A failed application statement is never replayed. Commit and rollback use the original connection; an uncertain commit is reported as a failure. The PostgreSQL driver checks known connection status, pins scoped work and rejects enabled PHP PostgreSQL automatic reset. A first statement failure on a previously undetected lost PostgreSQL connection is surfaced, not replayed. Use `withConnectionScope()` for session variables, temporary tables, advisory locks and other connection-local state. Database migration locks are held inside such a scope.

Native PHP sessions can be saved and unlocked before response streaming and reopened in short scopes on the same established session ID. Cookie and cache headers are suppressed for subsequent openings within the current request; strict-mode resume and the existing authentication binding reject changed identity. Custom session handlers must support identity validation and actual locking. Release must occur before output. A host whose handler cannot resume safely must reject that operation.

From the application root, against a staging installation with the same PHP version and configured MySQL/MariaDB:

```sh
php plugin/Core/test/Database/MysqlConnectionLifecycleSmoke.php
php plugin/Core/test/Session/NativeSessionLifecycleSmoke.php
```

The MySQL smoke uses session-local timeout changes, temporary SQL state and a unique advisory lock, not permanent tables. It needs permission to create a temporary table. The session smoke uses a private temporary directory and a separate PHP process. These tests complement the existing PHPUnit suites and real parallel HTTP tests.

## Native BASE3 password algorithms (5.1.9)

The native `Base3SystemAuth` reads one stored credential and verifies it
according to `base3system_sysuser.password_algorithm`. Existing MD5 hashes
remain verifiable. The current algorithm is Argon2id, generated by PHP
`password_hash()` and checked with `password_verify()`. Unknown labels
and mismatching hash formats deny authentication without trying another
algorithm. New hashes use PHP's Argon2id defaults and can be rehashed
when the configured PHP parameters change. Argon2id support is required
on the native authentication host, including the web PHP runtime.

The native account migration provider activates only for
`Base3SystemUsermanager`, never for WordPress, Moodle, ILIAS or an XRM
proxy usermanager. The migration runner adds `password_algorithm` with
`md5` as the legacy default. The existing native password field is already
VARCHAR(255) and is not modified. The supplied live schema has a unique
login, non-null password and InnoDB storage. The migration does not rewrite
any existing password, ID, role, group or mode. Other native installations
must have at least VARCHAR(255) and an enabled database migration runner.
An unexpected schema is rejected without modifying the existing field.

The stored algorithm label is the sole authority for selecting the verifier.
There is no account exception list, additional policy field or configuration
switch. A successful native password login, whether local or through the
existing explicit XRM authentication microservice, upgrades a verified MD5
hash to Argon2id, or rehashes an existing Argon2id hash when PHP's parameters
change. The native owner writes the password and algorithm in one statement
with a compare-and-swap on the verified ID, mode, login, password and
algorithm. A competing writer causes one fresh verification of the account;
it cannot overwrite a concurrent password change or retirement.
Unknown formats and failed passwords are never rewritten.

Existing Manager legacy logins do not call this verifier; their credentials
remain MD5 until they successfully authenticate through the native verifier
or are otherwise deliberately changed. A Manager account requiring legacy
MD5 must therefore not be used for native XRM/Contourz password logins while
the legacy transport still requires MD5. There are no account-specific
exceptions in Core. Do not copy credentials or introduce a second hash store.
The old MD5-only implementation cannot authenticate a modern credential.

Regression: `plugin/Core/test/Accesscontrol/Base3SystemPasswordMigrationTest.php`,
`plugin/Core/test/Migration/Base3SystemAccountMigrationTest.php` and the existing
standalone native authentication tests. Verify the migration, CLI and web
Argon2id availability, a disposable or selected non-Manager native login,
subsequent login with the same password and continued Manager compatibility.
Every native password writer must write the new hash and its algorithm
together. Real concurrent login and account revocation require verification
on the native target installation.

## Native account lifecycle

The account lifecycle uses the native user table, existing password verifier, token and state services. Migration 002 adds email_verified_at and credential_revision. Pending mode 4 is excluded from all trusted native identities. Approval changes only mode to 0; existing roles and grants remain authoritative. Password changes require the old password; recovery requires a confirmed address and a time-limited single-use code. Credential revision changes on explicit credential replacement, not hash upgrade. Hosts without local account lifecycle retain their existing IUsermanager methods. Existing native bindings that use the new revision require a fresh login.

## Account approval administration

Pending-account listing uses the existing native account directory, matching count, literal search and stable bounded ordering. It excludes unverified, active and reserved accounts and credential fields. Approval remains a conditional mode update. No additional data store or retention is introduced.

## Native account security

The optional IAccountLoginGuard is invoked at the existing Base3SystemAuth password boundary. Native schema migration 003 adds a nullable factor column and normalizes legacy mode 4 to mode 0. Account lifecycle implementation moved to optional AccountSecurity; usermanager delegation and migrations 001/002 remain.

## Remembered login

Standalone projects using `BasicSession` and native revision-bound `SessionAuth`
can opt in via static deployment configuration. Disabled by default:

```ini
[session]
remember_days = 7
```

Set 0 to disable or 1 to 30 days to enable. BasicSession creates a private
`sessions/` directory (mode 0700) in the existing `[directories] data` location
on the first web request. The data directory must already be site-specific,
outside all document roots and writable by the PHP worker. Symlinks and
insecure session directory permissions are rejected. The native PHP files
handler is used; no additional path configuration is needed. The session store
changes once on configuration, so existing sessions must sign in again.
Do not share the data directory with another site or unrelated PHP applications.
HTTPS is required; the session cookie is Secure, HttpOnly, SameSite=Lax and
host-only. The ordinary unchecked login retains the previous PHP idle limit;
the opted-in session has a fixed absolute expiration and is not extended on
requests. The existing safeguarded native login and remote XRM login renew
the ID after credential verification; only that interactive renewal accepts
the preference. Each subsequent request still validates the native account
ID and credential revision. Logout or failed validation clears the existing
authenticated session. The checkbox does not bypass password or 2FA, and
does not share sessions across domains. No database migration or extra token
store is required. Native PHP GC removes old session files; do not apply a shorter external
cleanup policy or copy old session files into this directory. To disable
remembered login without changing the session store, keep the setting and set
`remember_days = 0`. Existing remembered identities are rejected on their
next request. Without the setting, the pre-existing PHP session configuration
remains unchanged. Changes to a positive duration apply to subsequent sign-ins. Before
reverting the code, disable remembered login and retire that private session
directory after signing out. Do not copy session files back to the old store.

## Stateless internal Microservice authentication

InternalHmacAuth verifies the complete signed request before claiming its nonce
through the existing FileToken store. The existing nonce scope is unchanged.
Both past and future timestamps outside 300 seconds are rejected. The selected
accesscontrol accepts only the internal participant on these requests; no browser
session, CLI identity or external credential may replace it. The native identity
validation callback still applies. No actor is authenticated when Auth is absent.
All existing legacy masterpass clients must upgrade with their receiving server.
The normal interactive and external credential authentication lifecycles are unchanged.

## Native account switching and creation

SessionAuth switches the existing active login to the target, regenerates the PHP session ID and retains only the original authentication record for explicit return. Every resumed switched session checks the original native administrator permission and both credential bindings. Migration 004 adds the native initial-password replacement flag; no existing account is marked. Native login requires an atomic password replacement before issuing the first authenticated identity.

## Two-step native login

Base3SystemAuth remains the single native password owner. The guarded local form and the existing explicit signed remote login can start with login_step=password, then use factor (or the existing mandatory initial-password replacement) and cancel. A valid password without an enrolled factor is sufficient for ordinary accounts. The guard determines requirement and verifies/consumes codes. An opaque, random, 300-second challenge is stored by the already configured IStateStore; each continuation is claimed by atomic delete before any factor is consumed. A wrong code rotates the handle with the original absolute deadline and uses the existing per-login attempt throttle. No session identity is returned while pending. Password hash, account ID, exact login, mode, initial-password flag and credential revision are rechecked before accepting the continuation. A password rehash is applied only after successful full authentication. Existing complete-credentials callers, unguarded standalone behavior and permissions are retained. SessionAuth recognizes only the verified completed interactive remember preference, while retaining the existing native session binding and absolute expiry. See the XRM deployment documentation for the release order and test gates.
