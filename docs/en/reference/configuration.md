---
doc_id: reference.configuration
contract_revision: 8
---

# Configuration reference

The library reads no environment variables. The host explicitly composes registry, service map, routes, context factories, middleware, and an optional durable runtime in PHP.

- Orchestration-only requires registry, handlers, and routes.

- Durable requires `#[Delivery(profileEnum, policyEnum)]` on each Command
  handler and on only those Event subscriptions that must be durable. Event
  subscriptions without the attribute execute inline. Add a backend,
  `DeliveryPolicies`, `WorkerProfiles`, worker control, and observation as
  required. Standard codecs and routes are derived from the compiled registry
  by `PostgresRuntime`.

- Pass an explicit `DeliveryRoutes` only for tests or an intentional dynamic
  override. It replaces attribute-derived routes as a complete map and is
  validated before PostgreSQL runtime construction.

- Handler execution composes global middleware objects, durable-policy class
  references, and classes compiled from `#[Handler(middleware: [...])]` in that
  order. Referenced classes resolve through the handler application scope.

- An unknown handler, context factory, route, codec, policy enum case, or worker
  profile enum case blocks construction/bootstrap. Policy/profile backed values
  must be non-empty and unique in their registries.

- For a quick start, `ComposerDirectoryClassSource::fromComposerJson()` reads
  only root production `psr-4`, `classmap`, and `exclude-from-classmap`.
  Setup and the required explicit path are documented in
  [Composer discovery](../getting-started/composer-directory-discovery.md).

- A host already using `romanfedorskij/class-discovery` may pass an explicit
  `DescribedDiscoverySource` through `ClassDiscoveryRegistrySource`. The bridge
  selects MessageBus candidates; MessageBus remains the owner of its registry
  artifact, refresh policy, locking, and validation.

- The host explicitly selects `RegistryRefreshPolicy`: `PrecompiledOnly` for
  production without a source and `WhenStale` for development with a
  refreshable source. The library does not read `APP_ENV` or rebuild inside
  dispatch.

- Pass `PayloadLimits` to `MessageCodecs` when the host needs a maximum encoded
  byte size or tighter JSON/native decode depth. Zero maximum bytes and native
  depth retain the compatibility default: no application byte limit and PHP's
  default `unserialize` depth. Custom codecs own additional parser shape/count
  limits. Exceeding a built-in JSON/native depth produces
  `PayloadDepthExceeded` before message construction; set both limits from
  measured production payloads rather than accepting unbounded input.

Exact signatures are listed in the [public API](../reference/public-api.md); if they conflict, the source manifest is normative.
