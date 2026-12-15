# Privacy and data handling: Core

Core provides the BASE3 container, classmap, request, configuration, security, logging, session, usermanagement and other default services. Actual data handling depends on which implementations the host activates. Default implementations may read HTTP inputs, session state, environment variables and local configuration and can write logs, cached class metadata and, if chosen, state, settings and databases.

The active host is responsible for determining personal-data purposes, lawful bases, recipients, persistence, retention and deletion periods. Do not assume this module's presence alone means any particular backend is enabled. See the relevant subsystem documentation and the installation's own privacy documentation for verified details.

The database log readers include their existing row identity when returning a scoped tail. This exposes no additional message content, creates no new store and does not change retention or recipients. Consumers remain responsible for authorizing each retrieval.

The database StateStore exposes bounded physical cleanup of expired entries through its existing table and TTL field. Only entries whose non-null expiry has elapsed according to database time are eligible; retained entries and values are not read by cleanup. Core does not schedule retention by itself. Actual deletion timing depends on the configured worker and backend; deletion of backup copies is not implied.

## Fixed settings composition

CorePlugin registers a lazy in-memory availability helper that consumes the optional static container parameter of definition names and availability decisions; Core does not register the parameter itself. This adds no persistent storage, credentials, personal data or external requests. The domain services enforce effective availability independently of the existing authorization checks.
