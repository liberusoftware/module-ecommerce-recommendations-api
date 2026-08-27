# Adoption

The HTTP surface over `liberusoftware/ecommerce-recommendations`. It presents that module and no
other, holds no business rule, and reads none of its Eloquent models.

## Install

```bash
composer require liberusoftware/ecommerce-recommendations-api
```

The domain package is not on Packagist yet, so this package carries a `repositories` entry pointing
at its repository. That entry's presence is information: it goes away when the domain package is
published.

Installing boots nothing: `extra.laravel.providers` is absent on purpose, and the host's module
manager registers `RecommendationsApiServiceProvider` when `ecommerce-recommendations-api` is named
in `MODULES_ENABLED`. Then:

```bash
php artisan vendor:publish --tag=recommendations-api-config
```

## What the host must decide

### 1. The middleware stack

`recommendations-api.route.middleware` ships as `[]` — an empty stack is a host that has not opted in
to one, where `null` would be Laravel substituting one. Put your API stack there: authentication,
CORS, whatever rate limiting you run. **This package adds no throttle**, and therefore promises no
wait; nothing in the domain is transient and no response carries `Retry-After`.

### 2. Where the merchant lives on the credential

`recommendations-api.actor.tenant_attribute` defaults to `team_id`. The value it reads becomes the
domain's `tenant_id` on every call. Commerce in the host scopes on `store_id`, and that is the value
to pass: a recommendation is a claim about one shopfront's catalogue, and there is no cross-store
recommendation and no global trending.

A credential whose tenant attribute is empty is refused with `actor_has_no_tenant`. The merchant is
never accepted from a path, a query string or a body.

### 3. Where the person lives on the credential

`recommendations-api.actor.subject_attribute` defaults to `null`, which means the authentication
identifier. Set it to a column name if you hold an opaque person reference of your own. It is used
for one thing: deciding whose placement `GET /my-placements/{placement}` may return.

### 4. Which abilities go on which credential

| Ability | Reaches | Put it on |
|---|---|---|
| `recommendations:read` | The credential holder's own placements | A shopper token |
| `recommendations:operate` | One merchant's signals, runs, claims and placements | A storefront or merchandising service account |
| `recommendations:platform-privacy` | **Every merchant, and the deployment** | A privacy service account, never a storefront |

`operate` is not a superset of `read`: the read ability acts for the credential holder as a shopper,
which a service account is not.

The third one is the sharp line. Export and erasure walk one person across every tenant because the
domain's do, and `PruneExpiredSignals` takes no tenant at all and sweeps the deployment. None of the
three consults the merchant on the credential.

## What the host must bind

Nothing, and with nothing bound the module is inert rather than wrong. This package binds none of the
domain's three seams and does not publish them — they are configured on the domain package, in
`config/recommendations.php`:

| Key | Contract | Unbound, on this surface |
|---|---|---|
| `recommendations.seams.signal_source` | `Contracts\SignalSource` | `POST /ingestions` answers 503 `no_signal_source_bound`; a placement carries the same reason as a field |
| `recommendations.seams.catalogue` | `Contracts\CatalogueReader` | `catalogue_checked` is false on every placement, and out-of-stock, suppressed and unresolvable go unevaluated; content-similarity runs fail by name |
| `recommendations.seams.shopper` | `Contracts\ShopperContext` | `cart_checked` is false and already-in-cart is not evaluated |

Binding a default here would be worse than leaving them out. A signal source answering nothing looks
exactly like a shopper with no history, which is the defect the domain was extracted to remove.

Set `recommendations.retention.signal_days` before the first signal is recorded. The window is
stamped at write time, so a signal written under a null window has no expiry and pruning will never
reach it — `POST /signal-prunings` reports how many such signals are standing.

## What it replaces in a host

Nothing yet. The application this module was extracted from has no recommendation surface at all: no
Filament resource, no policy, no API controller, no GraphQL field and no Blade partial mentions one.
`ProductController::show()` still injects `UserHistoryRecommender` for a block that is entirely
commented out. That injection and its import go with the service, per the domain package's own
adoption notes.

The host's GDPR paths do reach these tables, and repointing them is the one live migration:

- Export: `POST /subject-records`, or `Queries\ExportSubjectRecord` in process.
- Erasure: `POST /erasures`, or `Actions\ForgetSubject` in process.

## Gaps in the domain package this surface had to work around

Reported rather than closed here. An adapter that implemented any of these would be holding a
business rule, which is the one thing it may not do.

1. **`Queries\ListAffinities` returns `list<Models\Affinity>`.** An `-api` package may not import a
   domain model — `BoundaryAssertions::apiAdapterAvoidsDomainModels` forbids it — so **there is no
   affinity listing on this surface**. A merchandiser cannot ask what the module currently claims
   about a product without serving a placement. The fix is a `Data\` projection, the way
   `ExplainPlacement` already returns `Data\Placement` rather than the model.

2. **`Actions\WithdrawAffinity` takes a `Models\Affinity`**, and no published query finds one from a
   tenant and a reference. So **there is no withdrawal on this surface**, and a merchandiser who
   curated a claim by hand cannot retract it: only the next successful generation run supersedes,
   and it supersedes nothing manual, because manual has no run. A `WithdrawAffinity(string $tenantId,
   string $fromRef, string $toRef, Strategy $strategy)` overload would close it.

3. **`Policies\CustodyPolicy::subjectMayRead()` takes a `Models\Placement`.** `MyPlacementController`
   restates its subject comparison over `Data\Placement` instead — two field comparisons, and the
   tenant half is still the domain's, in `ExplainPlacement`. A `Data\Placement` overload would put
   the whole rule back where it belongs.

4. **`Actions\RecordManualAffinity` refuses an anchorless claim.** `from_ref === ''` answers
   `anchor_required`, so a merchandiser cannot curate an unanchored slot by hand — even though
   `Models\Affinity::ANCHORLESS` exists, popularity writes exactly that shape, and decision 13 says a
   curated claim outranks a computed one. A hand-picked homepage list is the obvious use and it is
   not expressible.

5. **A placement cannot say "withheld below the anonymity floor".** `Queries\PlanPlacement` answers
   `no_affinities_for_anchor` whether generation found nothing or withheld everything, and only
   `Data\RunReport` carries `withheld_below_floor`. So over HTTP the five states an empty placement
   distinguishes do not include that one, and an operator has to correlate with the last run. Given
   §2 of the wave brief asks for exactly that distinction, it is the gap worth closing first.

6. **`Actions\RunGeneration` accepts a negative `windowDays`** and builds an inverted window, which
   succeeds with zero candidates and says nothing. This surface validates `min:1`, which is a
   transport guard over a hole rather than a fix.

7. **The domain mints no opaque reference for anything.** A placement is addressed by its
   primary key, so this API publishes an auto-increment integer, which is a running count of the
   deployment's placements. Every other module in the fleet publishes a reference instead.

8. **`recommendations_affinities` has a four-column `varchar(255)` unique key.** Under utf8mb4 that
   is 4080 bytes against InnoDB's 3072-byte limit, so the migration raises *"Specified key was too
   long"* on the MySQL the stack deploys against. The domain's suite runs on sqlite, which does not
   enforce it. Shortening the four columns, or hashing the pair, fixes it.

9. **Three enum cases are unreachable.** `RefusalReason::RunAlreadyFinished` and
   `RefusalReason::SubjectReferenceRequired` are constructed nowhere in the domain's `src/`;
   `ExclusionReason::IsAnchor` cannot fire, because `PlanPlacement::read()` filters on
   `from_ref = anchor` and every producer already refuses or skips `from === to`. All three are
   mapped and documented here so a path to one could not arrive as a 500.

## What this surface deliberately does not publish

- **`Queries\PlanPlacement`.** It computes a placement without writing one, which is exactly what
  decision 7 forbids. Every serve goes through `ServePlacement`, and the suite asserts no controller
  so much as names `PlanPlacement`.
- **`RunGeneration`'s `$asOf`.** Backdating a run is a replay tool, not a request a storefront makes,
  and a caller-supplied "now" on an audit row is worth more thought than an adapter should give it.
- **An idempotency key**, anywhere. See `docs/domain.md` §3.
