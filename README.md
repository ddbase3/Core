# Core

Core contains the default BASE3 runtime implementations, container, classmap, module registry and standalone bootstrap. It depends on CoreFoundation and uses `Base3\Core` as PHP namespace.

The entry-point autoloader lives at the application root in `bootstrap/Autoloader.php`, before the plugin classmap is available. The existing PluginClassMap remains the sole discovery and instantiation implementation.

The global source folder `src/` is removed; all framework implementations and contracts live in their owning modules.

The existing `DatabaseLogger` and `ScopedDatabaseLogger` expose the database record's `id` as a string in `ILogger::getLogs()` results. Identity is stable within the requested scope and allows incremental rendering of bounded log snapshots. The existing tables, ordering, log operations and limit are unchanged; no new migration is required.

## DatabaseStateStore expiry maintenance

`DatabaseStateStore::deleteExpired(int $limit): int` removes a single bounded batch of expired rows from the table configured on that existing backend. The atomic SQL predicate is `expires_at IS NOT NULL AND expires_at <= NOW()`, ordered oldest first by expiration and key. It never reads stored values, never deletes persistent entries, and does not add a migration or another store. A database connection, successful initialization and successful deletion are required; failures propagate. `IStateStore` remains unchanged. The project chooses whether and how often to schedule this backend-specific maintenance; XRM uses its existing interval job policy.

## Fixed settings composition

`CorePlugin::init()` registers the lazy shared `FixedSettingsDefinitionAvailability` helper with `NOOVERWRITE`. The optional `fixedSettingsDefinitionOverrides` parameter is a flat map of exact definition names to booleans. Core deliberately does not register an empty parameter, so a host can supply its defaults with `IContainer::PARAMETER | IContainer::NOOVERWRITE` regardless of Core initialization order. The final project composition sets the same parameter with `IContainer::PARAMETER` (without `NOOVERWRITE`). The whole map is replaced, not merged. An omitted parameter or name leaves the definition default unchanged. Do not resolve runtime services before composition finishes. Custom bootstraps that bypass CorePlugin must provide the same lazy helper binding.

## Controlled module lifecycle

See [module lifecycle](docs/module-lifecycle.md) for deployment operations, ownership, prerequisites, recovery and verification. IPlugin initialization remains composition only.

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
