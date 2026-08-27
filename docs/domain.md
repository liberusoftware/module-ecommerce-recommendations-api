# Domain, as this surface presents it

Every decision this package took, and why. None of them is a business rule — the rules are all in
`liberusoftware/ecommerce-recommendations`. These are decisions about what a rule looks like over
HTTP.

## 1. An empty placement is never an empty array and a 200

This is the whole shape of the package.

A recommender's failure mode is silence, and silence is indistinguishable from an empty result unless
somebody makes it distinguishable. The application this module was extracted from proved it: ask for
recommendations for a shopper with no history and it fell back to trending; trending joined a table
nothing had ever written to; so the answer was an empty collection, and *this shopper is new*,
*nothing has ever been recorded* and *the generator has never run* were one output.

So every placement carries why it is what it is:

```json
{
  "id": 41,
  "slot": "product-page",
  "anchor_ref": "sku-a",
  "subject_ref": "person-1",
  "requested": 10,
  "returned": 0,
  "seed": null,
  "refusal": "no_generation_run",
  "entries": [],
  "excluded": [],
  "explanation": {
    "candidates_examined": 0,
    "catalogue_checked": false,
    "cart_checked": false,
    "by_strategy": {},
    "exclusions": {}
  }
}
```

Five refusals, five different things to do about it:

| `refusal` | What is actually wrong |
|---|---|
| `no_signal_source_bound` | This deployment feeds the module nothing. Bind a `SignalSource`, or post signals directly |
| `no_signals_recorded` | A source is bound and this merchant has no interactions yet |
| `no_generation_run` | Interactions exist and nothing has turned them into claims. Run generation |
| `no_affinities_for_anchor` | Generation ran and no active claim names this anchor. Nothing is broken |
| `all_candidates_excluded` | Claims exist and every one was removed. `explanation.exclusions` says by what |

And `refusal: null` with `entries: []` cannot happen: the domain sets one whenever the shown list is
empty.

**There is no fallback from an anchored slot to popularity.** A fallback is what made an empty answer
unfalsifiable in the first place. A surface that wants popularity asks for it by omitting
`anchor_ref`.

### The exclusions are named, not counted away

Every candidate the domain removed is in `excluded`, by reference, with `excluded_for`. That is what
answers "I asked for ten and got four". The host filtered soft-deleted products out after hydration
and then took what was left, so the shortfall had no explanation anywhere.

### An unchecked exclusion is not a passed one

`catalogue_checked` and `cart_checked` are false when the seam behind them is unbound. With no
catalogue, out-of-stock, suppressed and unresolvable are **not evaluated** — a reference is never
dropped for having gone unchecked, and the placement records that it went unchecked. "In stock" and
"nobody asked" are different answers and this surface will not merge them.

## 2. A refusal is an error status when nothing was written, and a field on a 200 when something was

One rule decides every status here.

`ServePlacement` writes the placement before it returns it, and `RunGeneration` writes the run row
before it decides anything. Both therefore answer **200 with the refusal as data**, because a 4xx
would throw away an id an operator can audit — and because the refusal is part of what the row says,
not a reason the request failed.

Everything else refuses with a status, having written nothing: `POST /ingestions` with no source
bound is a 503, `POST /signal-prunings` with no window configured is a 503, an empty product
reference is a 422.

`RefusalReason::NoSignalSourceBound` sits on both sides of that line, which is the rule in one enum
case: it ends an ingestion, and it annotates a placement.

`Http\Failure::carriedOnSuccess()` is the written-down list of the seven that travel on a 200, and
the OpenAPI document's `PlacementRefusal` and `RunFailure` enums are asserted equal to it.

### `resubmittable` is about the identical request

True only when sending exactly this request again could work: a correctable input (422), or a seam or
setting this deployment has not supplied (503). Nothing here is transient — there is no 429, no 423
and no retry header — so a courtesy "try again shortly" would be a lie the surface told on the
domain's behalf.

## 3. There is no idempotency key

Three different reasons, and none of them is "we forgot":

- **A signal already has a natural key.** `(merchant, subject_ref, source_ref)` is enforced by a
  unique index, and a repeat answers `already_recorded` with the id already written. A key a client
  holds is a key a client can change, so one layered on top would be strictly weaker than the
  constraint already there. The same is true of a manual claim, on `(merchant, manual, from, to)`.
- **A placement is a record of something that happened.** Serving the same slot twice is two events,
  and an operator reading a shopper's history wants both. Suppressing the second would be losing
  data, not preventing a duplicate.
- **A generation run is the same.** Two runs are two runs.

## 4. The merchant is never accepted, and the shopper sometimes is

The merchant comes from the credential, always. It appears in no path, no query string and no body,
and the suite asserts that over the route table *and* over the OpenAPI document.

The shopper is different, and the difference is the domain's: **this module never calls `session()`**
and never asks a request who the shopper is. The cause of a signal is outside the module, so
`subject_ref` legitimately arrives in a body — on `POST /signals` and on `POST /placements`, under
`recommendations:operate`.

So the split is by route rather than by a branch: `recommendations:read` acts for the credential
holder and **cannot name a subject at all**. `Controller::namedSubject()` throws under a self-only
ability, so a shopper endpoint that grew a `subject_ref` fails rather than quietly widening into one
that acts on strangers. `tests/Fixtures/SelfOnlyProbe.php` exists to prove that guard fires.

A signal with no subject is not an error. It is a popularity input.

## 5. Three operations reach past the merchant, and the ability says so

`recommendations:platform-privacy` is not a merchant's ability, for three separate reasons:

- `ExportSubjectRecord` walks one person across every tenant.
- `ForgetSubject` walks the same set, deleting.
- `PruneExpiredSignals` takes **no tenant at all** and sweeps the deployment.

The tenant on the credential is not consulted by any of the three. Do not issue this ability to a
storefront credential.

Both person-wide calls are POSTs, the export included: a subject reference in a query string is a
subject reference in the access log, the referrer and the proxy cache.

### Erasure keeps the arithmetic, and says how much

`affinities_retained` is on the face of the erasure answer. The person's signals and placements go;
the aggregate claims their behaviour contributed to stay, because an affinity is a statement about a
pair of products rather than about a person.

That is defensible only under GDPR's anonymisation carve-out, which holds only if the aggregate
cannot single the person out — which is what the anonymity floor enforces. So the count is published
rather than left to be discovered, and `withheld_below_floor` is on every generation answer, because
an operator who cannot see the floor working has to infer it from an empty table.

## 6. Two wrong answers are indistinguishable

A placement belonging to another merchant, a placement belonging to another shopper, a placement
served to nobody at all, and an id nobody ever served are **one 404 with one body**, byte for byte.
A status that differed, or a body that differed, would publish the existence of the row.

The domain's own custody refusal is the one entry in the failure map whose error code is not its own
name: `not_this_tenants` arrives as `not_found`, for exactly that reason.

## 7. A score never leaves without its scale

Every entry carries `raw_score`, `normalised_score`, `strategy` and `evidence_count`. The host stored
a co-occurrence frequency divided by an assumed maximum of 100, so a pair bought together 100 times
and one bought together 5,000 times both scored 1.0 — and the comment above it said
`// Assume max frequency`.

Here the raw score is a ratio the strategy can defend, the normalised score is that ratio against the
peak of its own strategy in the candidate set actually read, and the evidence count says how much
stood behind it. `by_strategy` says how many entries each strategy contributed. A curated claim
outranks a computed one of any score, and the entry names which produced it.

Scores are JSON numbers rather than decimal strings. There is no money on this surface, and a ratio
in [0, 1] at six decimal places is exact as a double.

## 8. There is no update path and no delete path

Nothing this module stores is edited. A claim is retracted by the next successful run for its
strategy, which supersedes it and appends an audit row; a placement is a record of something that
happened; a signal leaves by retention or by erasure.

The absent `DELETE` is an absence rather than a principle, and `docs/adoption.md` gap 2 says which:
`WithdrawAffinity` takes an Eloquent model, which this package may not import.
