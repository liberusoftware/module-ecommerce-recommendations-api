# Runbook

What breaks, what it looks like, and what to do.

## Every placement comes back empty

Read `refusal`. It is never null on an empty placement, and each value is a different job:

| `refusal` | Do this |
|---|---|
| `no_signal_source_bound` | Bind `recommendations.seams.signal_source`, or have the storefront `POST /signals` directly. Nothing is feeding the module |
| `no_signals_recorded` | A source is bound and this merchant has nothing. `POST /ingestions` with a window, and check `offered` |
| `no_generation_run` | `POST /generation-runs`. Nothing has turned the interactions into claims |
| `no_affinities_for_anchor` | Nothing is wrong. This anchor has no active claim. Check the last run's `asserted` and `withheld_below_floor` |
| `all_candidates_excluded` | Read `explanation.exclusions`. Something is removing everything — usually an unbound catalogue is not the cause, because unbound means unevaluated |

## `POST /ingestions` reports `offered` far above `recorded`

`recorded + already_recorded + refused_refs` always equals `offered`.

- High `already_recorded` is normal on an overlapping window. The natural key is
  `(merchant, subject_ref, source_ref)` and a repeat is free.
- High `refused_refs` means the bound source is offering interactions with no product reference or no
  occurrence reference. That is an adapter bug on the host's side, not here.

## A generation run succeeds and asserts nothing

Read `withheld_below_floor` and `candidates_in` on the same answer.

- `candidates_in` high, `withheld_below_floor` equal to it: the anonymity floor withheld everything.
  Fewer than `k_anonymity_floor` distinct shoppers stand behind each claim. Either the store is small
  or the window is short. Lowering `recommendations.k_anonymity.minimum_subjects` produces more
  recommendations from thinner evidence and weakens the argument that an affinity is anonymous —
  which is what makes erasure keeping the aggregate defensible. It is an operator's decision.
- `candidates_in` zero: the window saw nothing. Check `window_days` against when the signals'
  `occurred_at` actually is — the module stamps nothing with "now", so a host backfilling old
  interactions puts them outside a 30-day window.

## A generation run answers 200 with `state: failed`

That is the design, not a bug. The run row was written before the refusal, so an operator gets an id
to audit rather than a discarded 4xx.

- `manual_is_not_generated`: a curated claim is recorded with `POST /affinities`, not generated.
- `no_catalogue_reader_bound`: content similarity is a statement about the catalogue and there is no
  catalogue bound.

## Recommendations went stale and nothing retracts them

Retraction is a run's job. A claim the newest **successful** run for its strategy did not reassert is
superseded. So a strategy whose runs keep failing keeps its last claims standing at their last
scores. Check the most recent run per strategy and look at `state`, not at `asserted`.

Manual claims are never superseded by a run, and there is no withdrawal endpoint — see
`docs/adoption.md` gap 2.

## A shopper says the list changes every time they reload

It should not. Same merchant, same shopper, same catalogue state, same claims gives the same list.

- If `seed` is non-null on the placement, somebody is sending one. Variety takes an explicit seed and
  the seed is stored, so two requests with the same seed agree.
- If `seed` is null and the list still moves, the claims underneath moved: check whether a generation
  run landed between the two requests.

## `POST /signal-prunings` answers 503 `retention_window_unknown`

`recommendations.retention.signal_days` is null, which is a host that never said rather than a window
of zero. Set it. Nothing was deleted.

## `unbounded` on a prune report is large and never goes down

Those are subject-keyed signals written while no window was configured. The window is stamped at
write time, so they carry no expiry and pruning will never reach them. They need a migration of their
own or a deliberate deletion; this surface will not invent a retroactive window for them.

## A storefront token gets 403 `actor_has_no_subject`

`recommendations-api.actor.subject_attribute` names a column the credential does not fill. Either
fill it or set the key back to `null`, which falls back to the authentication identifier. A service
account with no person on it cannot use `recommendations:read` — which is correct, because that
ability acts for a shopper.

## An operator says they cannot see a merchant's placements

Check the credential's tenant attribute first: `recommendations-api.actor.tenant_attribute` must name
the column holding the same value the placements were written under. A mismatch reads as a 404 on
every id, because another merchant's placement and one nobody served are the same answer.

## A privacy call answers 403 `insufficient_scope`

All three privacy operations need `recommendations:platform-privacy`, and a merchant's
`recommendations:operate` credential deliberately cannot reach them. Export and erasure walk every
tenant and pruning sweeps the deployment.

## A 500 with no error body

Something this surface does not own was thrown. It is meant to bubble: `Http\Failure::for()` returns
null for an unmapped throwable rather than dressing a defect as a plausible 4xx. Read the
application log. If it is a domain exception, it belongs in `Http\Failure::EXCEPTIONS` and
`tests/Unit/FailureMapTest.php` should have caught the omission.
