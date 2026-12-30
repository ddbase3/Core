# Privacy and data handling: Core

Core provides the BASE3 container, classmap, request, configuration, security, logging, session, usermanagement and other default services. Actual data handling depends on which implementations the host activates. Default implementations may read HTTP inputs, session state, environment variables and local configuration and can write logs, cached class metadata and, if chosen, state, settings and databases.

The active host is responsible for determining personal-data purposes, lawful bases, recipients, persistence, retention and deletion periods. Do not assume this module's presence alone means any particular backend is enabled. See the relevant subsystem documentation and the installation's own privacy documentation for verified details.

The database log readers include their existing row identity when returning a scoped tail. This exposes no additional message content, creates no new store and does not change retention or recipients. Consumers remain responsible for authorizing each retrieval.

The database StateStore exposes bounded physical cleanup of expired entries through its existing table and TTL field. Only entries whose non-null expiry has elapsed according to database time are eligible; retained entries and values are not read by cleanup. Core does not schedule retention by itself. Actual deletion timing depends on the configured worker and backend; deletion of backup copies is not implied.

## Fixed settings composition

CorePlugin registers a lazy in-memory availability helper that consumes the optional static container parameter of definition names and availability decisions; Core does not register the parameter itself. This adds no persistent storage, credentials, personal data or external requests. The domain services enforce effective availability independently of the existing authorization checks.

## Automatic module discovery

The standalone runtime selects present module manifests, not a persisted activation state. It no longer creates or writes the module lifecycle journal or its lock, performs owner removal, or deletes migration history. Existing private technical lifecycle evidence may still be read for authorized diagnostics and privacy coordination, including historical missing, interrupted and retained obligations. It is not proof of data deletion or compliance. Historic records must be retained or retired with the installation's evidence and backup policy; absence of a record does not establish that no data exists. Module removal leaves domain data and migration history intact. The responsible data owners retain existing rights and deletion duties; no new recipient or transfer is introduced.

## Retired native BASE3 accounts (5.1.3)

Native mode 3 is reserved for retained, anonymized account rows. Current
identity, explicit user lookup, active user catalogs and login reject this mode.
The historical data and role relations remain in the native database.
The existing XRM SessionAuth binding stores the native account ID alongside
the login and checks it at the next request; older unbound XRM sessions must
sign in again. The existing selected accesscontrol validates native login
candidates before retention. Other host compositions retain existing behavior.
No new session store, recipient or retention period is introduced.

## ClassMap interface discovery

The existing local classmap cache additionally contains technical interface names without implementations. No PHPDoc, user data, credentials, new storage or external recipients are introduced. Existing cache access, retention and deletion rules remain applicable.

## Mailing integration

Database StateStore errors now propagate rather than being treated as success. Usermanager populates existing trusted native group memberships for explicit user reads. No additional storage or recipient.

Weekly, monthly and yearly policies operate on technical scheduling data and the existing StateStore completion timestamps. They add no personal-data collection, database tables, transfer or recipients. Job owners retain responsibility for the content and consequences of the scheduled operations.

## Shared logical audience catalog

The moved AudienceCatalog processes the existing group criteria and feature audience
expressions, including user identifiers and host role metadata, through the configured
host ISettingsStore. It introduces no additional data store, network recipient,
transfer, or log of audience matches. Reads do not persist settings. Existing
host administration gates authorize changes; native grants remain outside this
catalog. Retention, backups, user-reference correction and authorized deletion remain
the operator's responsibility. Existing ILIAS and XRM datasets and migration
identities are preserved; no automatic relocation or retention period is introduced.

## Generic nested-set mutations

The new opt-in `INestedSetService` uses the project's existing `IDatabase`
connection. When invoked by a plugin, it reads the owning scope identifier,
node identifiers, parent links and interval bounds and updates only the
plugin-owned tables supplied in its trusted `NestedSetDefinition`. It can
also invoke a caller-supplied initializer inside the same transaction.
Core adds no tables, independent data store, network recipients, automatic
retention process or background job. The owning plugin is responsible for
authorizing mutations and defining data retention, deletion and auditing.


### Complete diagnostic findings

Source diagnostics retain all categorized findings in the diagnostic result, and the full diagnostic message. Only the ClientStack presentation preview is shortened; the JSON report retains the complete message. Findings must exclude personal data, secrets and sensitive content. The authorized diagnostics response and user-initiated JSON clipboard export include these findings; no new persistent storage or external recipient is introduced.

## Long-running request lifecycle

The MySQL liveness probe sends only SELECT 1 to the existing configured database. Reconnection uses the same configured endpoint and credentials and does not replay application SQL. Scope pinning protects existing connection-local locks. No additional recipients, storage areas or retention changes are introduced.

Native session release saves existing values to the configured handler earlier in the request, allowing other requests to acquire the lock. Short reopen operations reload current data; the established ID and existing authentication identity fields are retained in request memory for comparison only, not a new identity store. No new cookie is sent for a resume. Hosts must verify their own session handler, strict ID validation, access controls and session expiry/deletion behavior. This is not a mechanism to revoke all already authorized in-flight actions.

## Native password algorithm metadata

The existing native user table stores one password hash and its algorithm
label. The additive migration labels existing credentials as MD5 without
rewriting them. A verified login may replace the hash and algorithm together
with a salted Argon2id value. No plaintext or second hash is persisted by
this change. There is no account exception list, policy field or configuration switch.
Legacy Manager logins outside the native verifier retain their existing MD5
hash until a native password login or deliberate credential change; the
weaker protection remains a known security gap.
Retired accounts are denied and the existing invalidation marker is not a
valid hash. A failed password or malformed/unknown algorithm is never used
to derive another credential. No account data is added to the public API,
logs, or a new persistence/recipient path. Database-level SQL logging and
error handling must be configured by the host to avoid recording credential
hashes. The native account owner and existing backup/retention/deletion
processes remain responsible for credential data. The algorithm label is not
a secret or authentication factor. The existing remote login transport and
session behavior are unchanged.

## Native account lifecycle

Registration holds name, login, email, language, Argon2id hash and pending mode in the existing account row. Verification timestamp and credential revision remain until rectification/retirement. Codes are hashed by the existing token owner and expire (24 hours verification, 30 minutes reset); throttling uses expiring state. No password or plaintext code is stored in message history. Existing unverified accounts must confirm their address while signed in before recovery. The operator must configure transport and remove abandoned pending accounts under its retention policy.

Verification also requires the chosen password; no account activation is possible from possession of a code alone. Browser throttling hashes the observed connection address in expiring state.

## Account approval administration

Pending-account listing uses the existing native account directory, matching count, literal search and stable bounded ordering. It excludes unverified, active and reserved accounts and credential fields. Approval remains a conditional mode update. No additional data store or retention is introduced.

## Native account security

The native account table stores the optional encrypted factor record and recovery digests. AccountSecurity owns their lifecycle. No factor is projected through IUsermanager. Existing native mode 4 registrations are normalized without granting permissions.

## Remembered native sessions (optional)

When enabled, the existing session file also contains the absolute remembered
expiry or normal idle deadline. The browser receives the same opaque PHP session
identifier in a Secure, HttpOnly, host-only, SameSite=Lax cookie, with an expiry
only on explicit successful opt-in. No password, second factor, account data or
remote credential is added to the cookie. The configured duration is at most
30 days; account/credential revision verification and logout still revoke
authentication. Native garbage collection removes expired session files
asynchronously, not necessarily at the exact logical expiry. The web worker creates the site-local directory under the existing private
data directory with mode 0700; symlinks and non-private permissions are
rejected. Administrators must keep that data directory outside public roots,
ensure an appropriate cleanup schedule and backup retention, and remove
obsolete files on decommissioning. No new
processor or transfer is introduced. Session reuse is site-local; existing
remote account checks still apply.

## Internal request verification

The existing FileToken internalhmacauth scope retains nonce digests and expiry
only. A successful claim is serialized under the scope file lock for 601 seconds;
expired rows are pruned on the next claim. No new directories, tables, user
credentials or identity stores are introduced. A signed user request does not
create a logged-in browser session. Shared installation secrets confer the
ability to represent native users; restrict possession and rotate compromised
secrets. A shared writable token store is required for all workers serving
the same installation; multi-node storage and clock synchronization need
deployment verification.

## Native account switching and creation

A switched session retains two native identity bindings temporarily in the existing server-side PHP session, at most 30 minutes and never beyond the original deadline. Other session keys are cleared during each identity transition. Successful start/return are logged using the existing logger (scope accountsecurity); revocation/logout use the existing PHP security log to avoid re-entering authentication. Logs contain numeric native IDs and the event, not credentials. The existing session and log retention policies apply.

## Short-lived native login proof

The configured StateStore retains a hash-keyed random login challenge for 300 seconds, with native ID, exact login, mode, credential revision, initial-password flag, credential-hash fingerprint, verified caller binding, stage and absolute expiry. Only when needed for the existing rehash operation, the newly generated Argon2id replacement hash (sensitive password-derived material) is retained centrally for this duration. No plaintext password, submitted factor or recovery code is persisted. A challenge is consumed by atomic delete, cancelled when the valid current form abandons it, or expires; retries rotate the handle without extending the deadline. The existing XRM cleanup job physically removes expired rows on its configured interval; actual physical retention depends on worker availability, backlog and database backups. Authentication and remember cookies are issued only after full verification; existing transport, key management, backup, access and erasure responsibilities remain. No new table, store, recipient or authorization grant is introduced.
