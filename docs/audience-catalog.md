# Shared BASE3 audience catalog

## Contracts and composition

The only runtime catalog for logical groups and feature audiences is
Base3\Core\Usermanager\AudienceCatalog. Consumers of audience membership inject
Base3\CoreFoundation\Usermanager\Api\IAudienceCatalog. The catalog discovers
IGroup and IFeature declarations via IClassMap, delegates all criterion validation
and evaluation to the existing UserCriterionEvaluator and uses the host ISettingsStore.
No native role or permission grants are stored here.

CorePlugin provides default registrations; a project may bind the existing concrete
catalog before or after CorePlugin init, before resolving services. The API alias
resolves the selected instance. The storage addresses are independent constructor
arguments, so pre-existing hosts do not need to copy data into a new dataset.

| Host | Group dataset | Feature dataset | Default group eligibility |
| --- | --- | --- | --- |
| Neutral standalone | base3_audiences/authorization_groups | base3_audiences/authorization_features | managed |
| XRM | base3xrmwebsite/authorization_groups | base3xrmwebsite/authorization_features | managed |
| ILIAS | base3ilias/groups | base3_authorization_features/catalog | editable code or managed |

Locked groups, development and administration cannot be implicit default groups.
Fixed criteria are always OR-combined with permitted additive host rules. A stored
empty feature override means deny, not use defaults. An unavailable or malformed
criterion is not an implicit default group grant. Legacy assignments/grants require
their existing versioned migrations.

## Authorization and UI

matchesAudience() uses the supplied authoritative subject, not a request actor.
The host IAuthorizationService owns operation decisions, including explicit
recipient feature checks. Group and feature administration is still guarded by the
host's IAuthorizationAudienceAdministrationService and native administrator decisions.
The ClientStack AudienceEditor owns the common row grammar, using current criteria
and host IUsermanager catalogs. No BASE3 audience membership grants native roles.

## Verification

Run the Core AudienceCatalogTest, the ClientStack editor tests, the host
authorization/administration and migration tests, and MessageHub mailing tests.
Check both registration orders and identity of the API and concrete catalog.
Verify existing settings values before/after installation, a recipient not matching
an audience, a recipient matching it, and withdrawal before queued delivery.
A worker must not use a system administrator or current request user as a substitute
for an explicitly addressed recipient.
