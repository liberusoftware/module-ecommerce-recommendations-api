# Ecommerce Recommendations — HTTP API

[![Tests](https://github.com/liberusoftware/module-ecommerce-recommendations-api/actions/workflows/tests.yml/badge.svg)](https://github.com/liberusoftware/module-ecommerce-recommendations-api/actions/workflows/tests.yml)

The HTTP surface over
[`liberusoftware/ecommerce-recommendations`](https://github.com/liberusoftware/module-ecommerce-recommendations):
the claim that one product is worth showing next to another, and the evidence behind it.

It presents the domain. It reimplements none of it, holds no business rule, and reads none of the
domain's Eloquent models — everything goes through the actions, queries and value objects that
package publishes.

## The four things worth knowing before you call it

**An empty placement is never an empty array and a 200.** A recommender's failure mode is silence,
and silence is indistinguishable from an empty result unless somebody makes it distinguishable. Every
empty placement names the precondition that failed — `no_signal_source_bound`, `no_signals_recorded`,
`no_generation_run`, `no_affinities_for_anchor`, `all_candidates_excluded` — and every removed
candidate is published by name with the reason it was removed, so "I asked for ten and got four" is
answerable from the response alone. `catalogue_checked` and `cart_checked` say which exclusions were
never evaluated, because "in stock" and "nobody asked" are different answers.

**A refusal is an error status when nothing was written, and a field on a 200 when something was.**
That one rule decides every status here. Serving a placement and running a generation both write a
row first, so both answer 200 and carry their refusal as data — a 4xx would throw away an id an
operator can audit. Ingesting, pruning and every direct write refuse with a status and write nothing.

**No session is invented and none is read.** A signal carries whatever `subject_ref` the caller sends,
and one with no subject is a legitimate popularity input. `occurred_at` is required for the same
reason: a module that stamps "now" on a signal it was told about later has mistimed every window that
reads it.

**The merchant is never accepted; the shopper sometimes is.** The merchant comes from the credential
and appears in no path, no query string and no body. `subject_ref` does arrive in a body, because the
cause of a signal is outside this module — so the split is by route, and `recommendations:read`
cannot name a subject at all.

## The endpoints

Mounted at `api/recommendations` by default.

| | Ability | |
| --- | --- | --- |
| `POST /signals` | `recommendations:operate` | Record one interaction |
| `POST /ingestions` | `recommendations:operate` | Pull a window from the bound source |
| `POST /affinities` | `recommendations:operate` | Curate one claim by hand |
| `POST /generation-runs` | `recommendations:operate` | Run one strategy over one window |
| `POST /placements` | `recommendations:operate` | Serve a slot — and record it before returning it |
| `GET /placements/{placement}` | `recommendations:operate` | Read back what this merchant was served |
| `GET /my-placements/{placement}` | `recommendations:read` | A shopper reading their own |
| `POST /subject-records` | `recommendations:platform-privacy` | Export one person, across every merchant |
| `POST /erasures` | `recommendations:platform-privacy` | Erase them, keeping the aggregate |
| `POST /signal-prunings` | `recommendations:platform-privacy` | Sweep expired signals, deployment-wide |

The OpenAPI 3.1 document is at `resources/openapi/openapi.json`, and the suite asserts parity with
the router in **both** directions — including that every operation documents the ability the
controller actually enforces, that the error-code enum is exactly the set of codes this surface can
produce, and that the two 200-carried refusal enums stay equal to `Http\Failure::carriedOnSuccess()`.

## Failures

One body shape, everywhere:

```json
{"error": {"code": "no_signal_source_bound", "message": "…", "resubmittable": true}}
```

`code` is the domain's own name for the decision. Branch on it, never on the prose. The one exception
is a custody refusal, which arrives as `not_found` — publishing `not_this_tenants` would say the row
exists, and another merchant's placement, another shopper's, and one nobody ever served are the same
404 with the same body.

`resubmittable` is true only when the *identical* request could succeed later: a correctable input,
or a seam or setting this deployment has not supplied. Nothing here is transient — no 429, no 423, no
retry header.

## What it does not publish

- **No affinity listing**, because `ListAffinities` returns Eloquent models an `-api` package may not
  import.
- **No withdrawal**, because `WithdrawAffinity` takes one, and no query finds one from a reference.
- **No unpersisted serve**, because `PlanPlacement` computes a placement without writing one, which is
  the one thing the domain's decision 7 forbids.
- **No idempotency key**, anywhere.

The first three are recorded in [`docs/adoption.md`](docs/adoption.md) as gaps in the domain package,
with six more, rather than improvised here.

## Documentation

| | |
|---|---|
| [`docs/adoption.md`](docs/adoption.md) | Installing it, the three seams, which ability goes on which credential, and nine gaps in the domain |
| [`docs/domain.md`](docs/domain.md) | Every decision this surface took, and why |
| [`docs/runbook.md`](docs/runbook.md) | What breaks, what it looks like, what to do |
