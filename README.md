# Core

Core contains the default BASE3 runtime implementations, container, classmap, module registry and standalone bootstrap. It depends on CoreFoundation and uses `Base3\Core` as PHP namespace.

The entry-point autoloader lives at the application root in `bootstrap/Autoloader.php`, before the plugin classmap is available. The existing PluginClassMap remains the sole discovery and instantiation implementation.

The global source folder `src/` is removed; all framework implementations and contracts live in their owning modules.

The existing `DatabaseLogger` and `ScopedDatabaseLogger` expose the database record's `id` as a string in `ILogger::getLogs()` results. Identity is stable within the requested scope and allows incremental rendering of bounded log snapshots. The existing tables, ordering, log operations and limit are unchanged; no new migration is required.

## DatabaseStateStore expiry maintenance

`DatabaseStateStore::deleteExpired(int $limit): int` removes a single bounded batch of expired rows from the table configured on that existing backend. The atomic SQL predicate is `expires_at IS NOT NULL AND expires_at <= NOW()`, ordered oldest first by expiration and key. It never reads stored values, never deletes persistent entries, and does not add a migration or another store. A database connection, successful initialization and successful deletion are required; failures propagate. `IStateStore` remains unchanged. The project chooses whether and how often to schedule this backend-specific maintenance; XRM uses its existing interval job policy.
