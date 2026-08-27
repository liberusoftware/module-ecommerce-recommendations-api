# Changelog

## 0.1.0

First release. The HTTP surface over `liberusoftware/ecommerce-recommendations` 0.1.0. Ten endpoints,
three abilities, GET and POST only.

### The shape

- **An empty placement is never an empty array and a 200.** Five refusals name five different
  operational states, and the application this module was extracted from published all five as one
  empty collection.
- **Every removed candidate is published by name** with the reason it was removed, and every removal
  is counted on the placement. `catalogue_checked` and `cart_checked` say which exclusions went
  unevaluated because their seam is unbound.
- **A placement is persisted before it is transmitted**, so the `id` on the answer addresses the row
  `GET /placements/{placement}` reads back.
- **Every entry carries its scale**: raw score, score normalised per strategy against the set
  actually read, evidence count, and the strategy that produced it.

### Decisions

- **A refusal is an error status when nothing was written, and a field on a 200 when something was.**
  Serving and generating write a row first and answer 200 with the refusal as data; ingesting,
  pruning and every direct write refuse with a status. `Http\Failure::carriedOnSuccess()` is the
  written-down list of the seven that travel on a 200, and the OpenAPI enums are asserted equal to it.
- **The refusal table is a `match` over the domain's enum**, so a reason added to the domain fails
  static analysis here rather than arriving as a 500.
- **A custody refusal is collapsed into the shared 404.** `not_this_tenants` under its own name would
  publish that the row exists.
- **The merchant is derived from the credential; the shopper may be named in a body**, because the
  cause of a signal is outside this module and the module never asks a session who the shopper was.
  The split is by route and `recommendations:read` cannot name a subject at all.
- **`recommendations:platform-privacy` is not a merchant's ability**: export and erasure walk every
  tenant and pruning takes no tenant at all.
- **`present, nullable` rather than `required`** on the references whose emptiness the domain judges,
  so `product_reference_required` and `anchor_required` reach a caller under the domain's own name.
- **`limit` above 100 is refused rather than clamped**, because a silently truncated list is the same
  confusion between silence and absence this package is shaped around.

### Deliberately not shipped

- **No affinity listing and no withdrawal.** `ListAffinities` returns Eloquent models and
  `WithdrawAffinity` takes one, which `BoundaryAssertions::apiAdapterAvoidsDomainModels` forbids this
  package from importing. Recorded as domain gaps in `docs/adoption.md`.
- **No route through `PlanPlacement`.** It computes a placement without writing one, which decision 7
  forbids. The suite asserts no controller so much as names it.
- **No idempotency key.** A signal's natural key is the occurrence it came from; a placement and a run
  are records of attempts a retry is meant to repeat rather than suppress.
- **No throttle and no retry header.** Nothing in this domain is transient.
- **No `as_of` on a generation run.** Backdating an audit row on a caller's say-so is worth more
  thought than an adapter should give it.
