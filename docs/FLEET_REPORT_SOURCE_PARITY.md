# Fleet private report source parity

The existing enterprise report validates raw cost-center identity, currency,
precision and integer claim amounts before grouping. Historic exact decimal
sums remain strings and are never rounded through floating-point arithmetic.
Server CSV and web/native snapshots neutralize spreadsheet formula prefixes
after Unicode separator, control and format characters.

Web and native verify the report's requested fleet, period and cost center,
recorded-claim basis, simulation limits, exact group counts and unique historic
group identity before rendering. Edited filters remove previously accepted
results and export controls. Native current-session expiry uses the canonical
generation-aware predicate and inactive mounts cannot read. Web labels retain
editable fields across language switching.

Added backend Unicode CSV regression and client forged scope regressions.
No fleet/payment/claim mutation or physical charging proof is inferred.
Partial 8.1.8 and enterprise reporting scope; existing Agent 5 canonical
integration and fresh hosted gates remain mandatory.


Follow-up: native report data is projected onto deeply immutable validated
fields; arbitrary transport metadata is not retained or exported. Exact
fleet and cost-center identities and cumulative claim counts are checked
before arithmetic. The mounted private screen listens to actual session
generation changes and clears the accepted report, errors and CSV immediately;
a captured CSV callback cannot restore the former report. Browser submits are
single-flight and detached/hidden callbacks cannot initiate a report request.
Added native parser and live-widget logout regressions. Fresh CI required.

Current integration additionally normalizes validated integer grouping keys before exact decimal aggregation, bounds report cost-center identifiers to JSON-safe integers, makes directory pages explicit, clears native filter controllers at session loss, and rejects detached or duplicate browser report/directory callbacks.

Fleet report source scope now rejects a missing or foreign cost-center directory identity and decisions predating their submitted claim. Historic code/name snapshots remain the grouping authority; renaming a current center does not rewrite historic reports. Both JSON and CSV fail closed on contradictory scope rather than silently omitting claims. No invoice collection or physical charging proof is inferred.
