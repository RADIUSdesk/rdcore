# Mango Cloud MDU — RADIUS Requirements Specification

**Version:** 0.1  |  **Status:** For engineering review  
**Target repository:** `routerarchitects/rdcore`
**Design baseline:** Mango Cloud MDU – Subscriber Lifecycle and Network Activation Design Specification v0.2 (27 November 2026)

## 1. Purpose and scope

Provide direct credential management integration for MDU and RADIUS authentication/VLAN assignment for APs. This follows the agreed direct API approach, not Kafka-based credential provisioning.

This document specifies required behavior, not verified existing functionality. New API paths, schemas and event names are proposed unless identified as existing in the baseline. Implementation details remain subject to contract finalization.

## 2. Functional requirements

### Credential provisioning

- **MDU-RAD-01:** Expose one authenticated idempotent create/ensure-active operation for an occupancy-associated private PPSK and existing apartment VLAN. MDU invokes it only after actual application of the required authorized gateway policy and immediate authorization/isolation revalidation. No mandatory disabled-credential preparation or separate enablement call. Reuse the existing `permanent_users.active` mechanism where sufficient for credential authorization/revocation. Atomically persist credential creation/activation, VLAN mapping and the durable successful operation outcome/evidence in one local database transaction. Validate existing management capabilities and extend only where required.
- **MDU-RAD-02:** Require MDU-owned immutable occupancyId and accessGeneration for create/ensure-active, replacement and revocation. Persist the latest applicable MDU-issued occupancyId/accessGeneration and authorization state as a durable fence independent of credential existence, and credential state across restart; serialize fence validation and credential mutation atomically, including concurrent creation and revocation when no row exists; persist terminal REVOKED even if no PPSK exists, never reopen revoked occupancy even with a higher generation, never allocate accessGeneration locally, and atomically reject stale/revoked/replaced-occupancy mutations across replicas/restarts. Bind each stable operationId to its immutable authorization/request intent; reject conflicting reuse and serialize concurrent duplicate or distinct initial creation requests for the same occupancy so at most one usable initial credential is established. Completed replay returns the original outcome and separate current credential/fence status without mutation or reactivation, even after expiry or revocation; uncertain outcomes reconcile the original credential, never create a duplicate.
- **MDU-RAD-03:** Do not create a private PPSK merely on registration, pending payment, gateway submission or unconfirmed application. Require authenticated MDU authorization with stable operationId, occupancyId/accessGeneration, existing VLAN, original effective Billing resourceVersion and accessValidUntil, and actual applied gateway-policy/authorization evidence correlation. Enforce the original creation deadline at the mutation boundary using reliable authoritative time; reject new creation at or after accessValidUntil, invalid time or stale/revoked/superseded authorization known at that boundary. Do not rely solely on MDU pre-checks or a creation timestamp. Coordinate propagation/fencing of superseding effective authorization and reconcile uncertain in-flight effects; do not query Billing directly or extend the deadline. Disabled/revoked credentials must not authenticate or return private VLAN attributes, and default/shared PPSK fallback must never grant unauthorized private VLAN access. Gateway forwarding restrictions are insufficient Layer 2 isolation.

### Authentication and lifecycle

- **MDU-RAD-04:** Support AP RADIUS authentication and return authorized VLAN mapping for a valid private PPSK. The initial credential creation authorization deadline is enforced for the initial mutation, not as a recurring PPSK authentication expiry. Do not manage commercial plans, bandwidth, grace calculation or internet forwarding/deadline enforcement; OLG enforces internet access independently.
- **MDU-RAD-05:** Successful authorized PPSK creation/activation establishes the initial private LAN authorization milestone; MDU workflow COMPLETED records historical provisioning success, not an independent access grant. Retain the same credential during ordinary renewal, plan change, suspension, internet expiry and reactivation of still-authorized occupancy, including when MDU recovers a proven authorized pre-expiry creation after losing its response. Retain after termination only while occupancy and independent LAN policy permit. No new credential operation for ordinary post-provisioning commercial changes. Expiry before authorized creation grants no initial LAN; unauthorized/post-deadline or unverifiable creation requires fail-closed corrective credential/session enforcement, not retention based solely on existence. Occupancy revocation always overrides the milestone. Gateway controls internet forwarding independently.
- **MDU-RAD-06:** Own the single asynchronous Wi-Fi revocation workflow. Support authenticated idempotent revocation and authorized replacement using occupancyId/accessGeneration and stable operation correlation. On occupancy invalidation, atomically persist the terminal REVOKED fence and revoke any existing credential even when no credential row exists; reject delayed create/ensure-active or replacement for revoked occupancy at the mutation boundary across replicas/restarts. Reconcile uncertain in-flight effects; absence alone is insufficient without persisted fence and authoritative absence of credentials/sessions or confirmed enforcement/isolation. Acknowledge fence persistence separately from enforcement completion; MDU invalidation and RADIUS persistence are separate local transactions. For corrective revocation of an unauthorized credential while occupancy remains eligible, fence the invalid credential/operation intent and reconcile session enforcement without marking the occupancy terminally revoked; permit a later newly authorized initial mutation only after definitive resolution and required correction, without duplicate usable credentials. RADIUSDesk identifies currently connected clients and serving APs using authoritative session/accounting records, maps NAS identity to a reachable enforcement endpoint, issues targeted Disconnect-Requests (RFC 5176) or equivalent supported mechanism, retries unresolved work and confirms actual session enforcement or independently verified secure isolation. Reconcile concurrent authentication/roaming and incomplete or stale records. Verify OpenWiFi/AX835 accounting completeness, endpoint mapping, transport/reachability, disconnect, PPSK/PMK and roaming-cache behavior before release. If testing establishes fresh authentication checks RADIUS and cached authorization cannot bypass revocation, no historical AP cleanup or mandatory OWPROV topology lookup is required. Otherwise implement additional discovery/cache/session enforcement or verified isolation, including previously visited APs where necessary; incomplete coverage blocks completion. OWPROV may supply topology when needed but does not own a second Wi-Fi revocation workflow. RADIUSDesk durably owns per-client/per-AP execution, retries, confirmation and diagnostics; MDU tracks only operation-level intent/reference and authoritative aggregate enforcement status. Offline affected APs remain pending unless securely isolated with required fences; reconcile before affected private access on reconnect/restart. Disconnect-ACK alone, credential deletion, request acceptance or controller unreachability is not proof of complete isolation. Reject stale work against replacement credentials and preserve unrelated residents.
- **MDU-RAD-07:** Expose authenticated read-only operation status/reconciliation keyed by the original operationId, including after creation authorization expiry or occupancy revocation. Return the durable original outcome, safe credential reference, immutable authorization binding/evidence (including authoritative mutation/commit time, effective commercial version/deadline, occupancy fence, VLAN and gateway-policy correlation) and separately current credential/fence status. Distinguish authoritative absence, pending/unknown, success and definitive failure; missing or ambiguous evidence is not proof of success or absence. Status must never create/reactivate a credential or expose plaintext PPSK. MDU reconciles original creation via REST; no separate RADIUS creation reconciliation worker is mandated when credential mutation and operation outcome are atomic. Do not generate another PPSK while the original operation can still succeed; after definitive absence/failure and any required correction, a new authorized operation may proceed only with fresh immutable authorization intent and no duplicate usable credential. For unverified/unauthorized possible access, support fail-closed corrective revocation/disablement and applicable session enforcement with authoritative status; never claim denial before confirmation. Do not log or publish plaintext PPSKs.

### Reliability and security

- **MDU-RAD-08:** Require scoped service authentication and secure transport for management API. Protect credentials in persistence and restrict retrieval to authorized operations.
- **MDU-RAD-09:** Preserve idempotency/operation records, original authorization binding and authoritative outcome, occupancyId/accessGeneration and terminal authorization-state fences independent of credential rows, active/inactive credential state, and asynchronous revocation execution/confirmation records across restart. Enforce fencing and deadline at each applicable mutation, reject conflicting/stale requests, and report temporary/permanent failures and uncertain enforcement to MDU. Recover unresolved Wi-Fi revocation work using original correlation; persist phase independently of executionStatus, resume the unresolved phase on restart or authorized manual retry, retry only unresolved targets and fence late results using durable worker claims. Do not rely solely on upstream pre-checks and avoid direct dependency on Billing or Lago. Retain operation evidence and fences for the required recovery and stale-request lifetime; finalize retention without permitting revoked occupancy resurrection.

## 3. Interfaces and communication

| Interface | Requirement |
| --- | --- |
| MDU → RADIUS | Authenticated REST: create/ensure-active, read-only original operation status, asynchronous revoke initiation/status and authorized replace. Every occupancy-specific mutation carries occupancyId/accessGeneration and stable operation correlation. Revocation status confirms durable fence separately from absence/enforcement; corrective revocation scopes the invalid credential/operation where occupancy is still authorized. No mandatory Kafka integration. |
| AP ↔ RADIUS | Authentication/VLAN assignment, session/accounting records, targeted disconnect and actual enforcement confirmation; cache/roaming enforcement and historical AP coverage only as needed to prevent bypass. Validate mechanisms and transport. |
| RADIUS → MDU | REST responses/status expose original credential operation evidence and separate current credential status, or aggregate Wi-Fi revocation enforcement/absence, fence confirmation and pending/failure status; detailed diagnostics on demand. MDU does not duplicate per-client/per-AP execution state. |
| RADIUS → OWPROV (conditional) | Authoritative infrastructure/AP topology or endpoint information only if necessary to establish enforcement coverage; no mandatory lookup or second Wi-Fi revocation workflow. |

### Proposed initial credential API contract

| Operation | Required semantics |
| --- | --- |
| `POST /api/v1/ppsk/ensure-active` | Accept stable operationId, occupancyId/accessGeneration, VLAN, original effective resourceVersion/accessValidUntil and applied-policy authorization correlation; authenticate, validate fence/deadline and immutable intent, atomically persist one credential and outcome; replay returns original outcome plus current status without mutation. |
| `GET /api/v1/ppsk/operations/{operationId}` | Authenticated read-only lookup of original operation outcome/evidence and current credential/fence status, available after expiry/revocation. No secret disclosure or mutation. |

Logical outcome distinctions: authoritative absence, pending/unknown, succeeded and definitive failure. Exact routes, schemas, error codes and secure retrieval/generation details are proposed or TBD. Revocation initiation/status uses stable operation references, independent asynchronous execution and authoritative aggregate confirmation as defined in the revocation REST contract below; exact routes remain proposed.

### Initial provisioning state transitions (Finding 23)

The logical initial credential lifecycle is occupancy-scoped. It describes authorization, not a mandatory new database enum or asynchronous provisioning workflow. Reuse existing active/inactive credential storage with the independent durable occupancy fence. MDU owns gateway-first activation orchestration; RADIUSDesk owns the local atomic credential mutation and operation result.

| Current state | Input / guard | Next state | Required effect |
| --- | --- | --- | --- |
| ABSENT | Registration, payment pending, gateway submission/failure or unconfirmed gateway application | ABSENT | No private PPSK creation. MDU does not invoke ensure-active. |
| ABSENT | Authenticated ensure-active with confirmed applied gateway policy, current MDU authorization, verified isolation, valid original deadline and current occupancy fence | ACTIVE | Atomically establish one usable credential, existing VLAN binding and successful immutable operation evidence. |
| ABSENT | Rejected authorization, expired deadline or definitive failure without effects | ABSENT | No usable credential or private VLAN authorization. |
| ACTIVE | Matching completed operation replay | ACTIVE (if still authorized) | Return original outcome and separate current status; no new credential or enablement. |
| ACTIVE | Distinct initial request for the same occupancy | ACTIVE | Serialize with original creation; do not rotate, change VLAN or create another key. Return an existing-credential outcome only if intent is compatible and original authorized binding can be established; otherwise reject conflict. |
| ABSENT or ACTIVE | Terminal occupancy revocation | REVOKED | Persist terminal fence and disable any credential atomically; session enforcement is tracked separately by the revocation workflow. |
| REVOKED | Delayed/new ensure-active, including higher generation | REVOKED | Reject mutation; matching historical replay is read-only and reports current revocation separately. |

An unknown operation result is not a credential lifecycle state. If the response is lost or a process restarts before outcome is known, MDU queries or replays the same operationId and immutable intent. A crash before transaction commit cannot leave a usable credential without its success evidence; a crash after commit returns the same durable result. Never create a second key to recover an uncertain outcome. Corrective disablement of unauthorized effects while occupancy remains eligible is distinct from terminal revocation (MDU-RAD-06/07).

#### Operation result and retry contract

| Logical result | Required MDU/RADIUSDesk behavior |
| --- | --- |
| SUCCEEDED | Return stable credential reference and original authorization/commit evidence, with current credential/fence status separately. Historical success is not a new authorization grant. |
| PENDING / UNKNOWN | Retain original correlation; read-only lookup or identical retry may reconcile it. Do not declare activation complete or start a competing creation. |
| DEFINITIVE_FAILURE | Return definitive failure evidence only when unresolved effects cannot later become usable; retry under the same intent only when explicitly safe, or use a fresh authorized intent after definitive resolution and any required correction. |
| AUTHORITATIVE_ABSENCE | Confirm absence and that original work cannot subsequently commit before allowing a new operation. A missing status record alone is insufficient. |
| CONFLICT / REJECTED | Reject changed intent under the same operationId, stale or terminally revoked mutation, or incompatible distinct initial request. Do not overwrite original outcome. |

These names are logical result categories, not finalized wire enums. Authenticate and scope every request, including replay, before returning evidence. Check completed matching replay before applying mutation-only deadline/fence guards, but never return a historical result as current permission or disclose plaintext through status. Gateway submission/acknowledgment alone is not actual application confirmation. Before initial provisioning, MDU must verify current authorization, isolation of all alternative private network access paths (including default/shared fallback and prior occupancy), and required prior-occupancy gateway and Wi-Fi cleanup. No separate prepare-disabled or enable operation is required.

### Partial initial activation expiry

| Evidence | Required behavior |
| --- | --- |
| Authorized creation committed before deadline and any applicable superseding invalidation | Return original successful evidence on lookup/replay. Preserve the same currently authorized credential/LAN despite commercial internet expiry or lost response; MDU validates historical gateway confirmation and current occupancy/LAN/isolation before completing activation history. |
| Confirmed absence or definitive failure without effects | No initial LAN; reject new mutation under expired authorization. Fresh authorized intent may proceed only after original outcome is definitively resolved and MDU confirms current gateway policy/isolation. |
| Pending/unknown or inconsistent outcome | Do not claim success or absence, do not disclose credential or generate another; support MDU reconciliation and fail-closed corrective enforcement if unauthorized access may exist. |
| Unauthorized/post-deadline creation or occupancy invalidation | Reject new mutation or revoke/disable invalid credential and enforce affected sessions; report confirmation separately. Terminal occupancy revocation cannot be reversed. |

Internet readiness and deadline enforcement are outside RADIUSDesk; historical successful creation cannot restore expired internet. No direct Billing dependency. The PPSK generation owner, secret representation and secure retrieval contract must be finalized; no specific generation algorithm is mandated.

### Durable asynchronous execution model (Finding 24)

Maintain the business phase and execution status as independent durable fields for asynchronous Wi-Fi revocation. Phase identifies the unresolved business step; executionStatus identifies whether that step is eligible, running, waiting, retryable, failed or complete. Initial PPSK creation remains the atomic operation defined above and does not require this asynchronous FSM.

The revocation phase sequence is PENDING → REVOKING_CREDENTIAL → REVOKING_SESSIONS → COMPLETED. Phase advancement requires durable confirmation of the preceding step; retry, waiting, failure and worker recovery do not reset phase or discard confirmed enforcement. COMPLETED requires all applicable enforcement/secure-isolation evidence, not merely credential disablement or a Disconnect-ACK. Detailed revocation phase guards and target enforcement are governed by MDU-RAD-06.

| Execution status | Meaning |
| --- | --- |
| PENDING | Accepted or eligible for execution; no current valid worker claim required. |
| RUNNING | A worker holds a valid claim for the current unresolved phase. |
| WAITING | Awaiting external evidence or affected AP availability; unresolved enforcement remains pending. |
| RETRY_PENDING | Temporary failure; retry scheduled according to persisted nextRetryAt and retry policy. |
| FAILED | Permanent failure or exhausted automatic retries; enforcement remains unconfirmed and authorized intervention is required. |
| SUCCEEDED | Required enforcement confirmed and completion recorded durably; paired with phase COMPLETED. |

| From | Event / guard | To | Required effect |
| --- | --- | --- | --- |
| PENDING | Worker acquires valid exclusive claim | RUNNING | Resume the persisted phase and unresolved targets. |
| RUNNING | Current phase confirmed, more work remains | RUNNING | Atomically persist confirmation and advance phase; retain valid claim or hand off durably to PENDING. |
| RUNNING | External confirmation or AP availability needed | WAITING | Persist outstanding targets, evidence and wake-up/reconciliation criteria; release claim. |
| RUNNING | Retryable error | RETRY_PENDING | Persist error, retryCount and nextRetryAt; release claim without resetting phase. |
| RUNNING | Permanent failure or automatic retry limit exhausted | FAILED | Persist failure and outstanding work; release claim without restoring the revoked credential. |
| WAITING | Relevant evidence/availability changes or reconciliation is due | PENDING | Reconcile unresolved work and re-evaluate current evidence. |
| RETRY_PENDING | Retry due | PENDING | Resume unresolved phase. |
| RUNNING | Claim expires or worker is abandoned | PENDING | Recover with a new fenced claim; reconcile uncertain effects before repeating any external mutation. |
| FAILED | Authenticated, authorized manual retry after applicable validation | PENDING | Preserve original operation identity, scope, phase, confirmations and error history; schedule only unresolved work. |
| RUNNING | Complete enforcement confirmed for current scope | SUCCEEDED | Atomically persist phase COMPLETED, aggregate confirmation and executionStatus SUCCEEDED. |

Use durable exclusive worker ownership (e.g. workerId, leaseExpiresAt and monotonically increasing claimGeneration, or an equivalent mechanism). Claim acquisition, renewal, progress and completion must reject expired or superseded ownership; an expired claim cannot be revived by its former worker. Fence late results and validate occupancy/credential/session identity and current scope before dispatch and before recording effects. Worker fencing alone cannot retract already dispatched external requests: reconcile uncertain outcomes, use stable target correlation and safe idempotent or read-before-retry enforcement, and prevent stale requests from disconnecting replacement credentials or unrelated clients. When previous evidence is no longer valid, mark the affected work unresolved and reconcile it; do not replay valid confirmations unnecessarily. A manual retry or execution failure must never clear a revocation fence, re-enable a credential or allocate a new occupancy generation.

Expose the stable operation reference and aggregate status separately from durable credential/fence confirmation. MDU does not maintain a duplicate internal FSM.

| Aggregate revocation status | Meaning |
| --- | --- |
| PENDING | Accepted or in progress (including waiting/retry); required enforcement not yet fully confirmed. |
| FAILED | Intervention required; enforcement not confirmed. |
| COMPLETED | Required enforcement or independently verified secure isolation confirmed for the applicable scope. |

Detailed phase, execution status, errors and target confirmations may be returned as authorized diagnostics. Aggregate COMPLETED corresponds to durable COMPLETED/SUCCEEDED, not merely successful API acceptance; historical completion is not a guarantee that changed topology or invalidated isolation evidence remains current. Reconcile newly discovered or invalidated enforcement coverage under MDU-RAD-06 and report current confirmation separately from historical operation outcome. Exact storage layout and wire names remain subject to contract finalization.

### Wi-Fi revocation workflow and enforcement contract (Findings 25 and 26)

RADIUSDesk is the sole owner of the asynchronous Wi-Fi revocation workflow, including credential disablement, discovery and enforcement of affected sessions, conditional AP/cache/roaming reconciliation, retries and aggregate confirmation. MDU issues one logical revocation request and tracks its operation reference, fence confirmation and aggregate enforcement status. MDU can initiate gateway cleanup concurrently through OWPROV; replacement activation requires both current Wi-Fi and gateway cleanup confirmation and the other authorization/isolation guards. No mandatory Kafka integration, duplicate per-target workflow in MDU/OWPROV or mandatory OWPROV topology lookup is required.

#### Proposed revocation REST contract

| Operation | Required semantics |
| --- | --- |
| POST /api/v1/ppsk/revoke | Authenticate and authorize MDU; accept stable operationId/idempotency binding, occupancyId/accessGeneration and immutable revocation scope (terminal occupancy invalidation or explicitly scoped corrective credential/intent revocation). Persist intent before acknowledging acceptance; matching duplicate returns the original operation reference and current confirmation, conflicting reuse is rejected. Do not equate accepted intent with installed fence or completed enforcement. |
| GET /api/v1/ppsk/operations/{operationId} | Authenticated read-only lookup of original scope/outcome, separate durable fence/credential disablement confirmation and current aggregate enforcement status; provide authorized target/error diagnostics as needed. Unknown or missing evidence is not success. No plaintext credential or mutation. |
| Authorized manual retry (route TBD) | Resume the same unresolved revocation operation with the same immutable scope and fencing constraints, preserving valid confirmations. Never clear revocation fences or re-enable credentials. |

Routes and wire schemas are proposed. Stable operation correlation must survive timeouts, duplicates and restarts; if the response is lost, MDU queries or retries the original operation rather than creating competing cleanup. A durable acceptance response may precede fence installation; MDU must treat this propagation interval as unresolved and must not infer denial or permit replacement activation from acceptance alone. Install the fence promptly, and never dispatch session termination before the applicable credential/fence mutation is durably confirmed.

#### Business phase transitions

| Current phase | Transition guard | Next phase | Durable effect |
| --- | --- | --- | --- |
| PENDING | Immutable authorized revocation intent persisted and execution claimed | REVOKING_CREDENTIAL | Resume credential/fence enforcement for the original scope. |
| REVOKING_CREDENTIAL | Applicable terminal occupancy or corrective intent fence and disablement/absence of matching credential confirmed atomically | REVOKING_SESSIONS | Persist credential-level confirmation and proceed to session discovery and enforcement. Missing credential does not skip fence installation or session/uncertain-effect reconciliation. |
| REVOKING_SESSIONS | Outstanding session, AP, authentication/roaming or cache coverage remains unresolved | REVOKING_SESSIONS | Persist unresolved targets and retry/wait/failure status per Finding 24. Never restore a revoked key. |
| REVOKING_SESSIONS | Complete current coverage and all required target enforcement or independently verified secure isolation confirmed | COMPLETED | Atomically record aggregate completion with supporting evidence and executionStatus SUCCEEDED. |

Business phase is independent of retry/execution status as specified in Finding 24. Recover the unresolved phase after failure or restart. Preserve historical completion evidence; if topology, reconnect or other changes invalidate current confirmation, report current enforcement as unresolved and durably reconcile affected coverage under the existing revocation scope before allowing affected private access or replacement activation. Do not reopen terminal occupancy authorization. A subsequent reconciliation execution may be represented by linked durable work without rewriting the original historical outcome.

#### Session discovery and targeted enforcement

Reuse existing RADIUS session/accounting records (including radacct where sufficient) and existing Dynamic Authorization support where validated. Discover affected active sessions using reliable association with the exact revoked occupancy and credential/authorization identity. Candidate attributes include User-Name, Calling-Station-Id (client MAC), Called-Station-Id (AP/BSSID or SSID), NAS-Identifier, NAS-IP-Address and Acct-Session-Id; accounting stop evidence (e.g. radacct.acctstoptime) can assist reconciliation. These attributes are examples, not a guaranteed unique credential/session association or an assertion that all are present in PPSK accounting. Client MAC alone, shared SSID, NAS name alone or absence of a recent accounting row is insufficient. Validate tenant scope, session identity and NAS-to-reachable enforcement endpoint mapping; add missing correlation/discovery capability if needed.

Issue a targeted RFC 5176 Disconnect-Request or equivalent supported mechanism to the actual enforcement endpoint, directly or through an authorized delivery path. RADIUSDesk owns the result even if another service delivers the command. Use authenticated/authorized Dynamic Authorization transport and validate response correlation; ensure retry or late delivery cannot disconnect a replacement or unrelated session (including session identity reuse). Before dispatch and when accepting results, revalidate scope, target identity and current worker claim; reconcile in-flight and concurrent authentication/roaming effects rather than relying on worker fencing to cancel an external request.

| Target condition | Required behavior |
| --- | --- |
| Target reachable; actual enforcement confirmed and applicable cache/roaming coverage satisfied | Persist target confirmation and supporting evidence. |
| Timeout, NAK, ambiguous outcome or transient failure | Reconcile actual target state before retry; keep unresolved unless authoritative evidence establishes enforcement/absence. |
| Disconnect-ACK received | Record targeted disconnect evidence; ACK alone does not establish complete Wi-Fi revocation, cache invalidation or coverage of other APs. |
| Affected AP offline/unreachable | Keep unresolved unless independently verified secure isolation and required fences prevent affected private access, including reconnect. Controller unreachability alone is not isolation. |
| AP reconnects/restarts, client roams or topology/coverage changes | Revalidate affected evidence and reconcile outstanding work before affected private access; stale confirmations must not permit replacement activation. |
| Accounting/discovery coverage incomplete or association ambiguous | Obtain additional authoritative evidence; never broad-disconnect unrelated users or treat unknown coverage as complete. |

Persist per-session/per-AP target identifiers, stable correlation, credential/occupancy binding, current endpoint/coverage evidence, outstanding/confirmed enforcement, retry scheduling and errors. Retry only unresolved or invalidated targets. Completion requires installed fence, disabled or authoritatively absent matching credential, reconciliation of uncertain creation/authentication effects and complete relevant session/roaming/cache enforcement or independently verified secure isolation. Where tested fresh authentication always checks RADIUS and cached authorization cannot bypass revocation, historical AP cleanup and OWPROV topology discovery are unnecessary. Otherwise RADIUSDesk must discover and enforce additional affected paths, using OWPROV authoritative topology/endpoint information when needed. No mandatory specific cache invalidation implementation is prescribed before testing.

Validate actual AX835/OpenWiFi firmware and deployed accounting, endpoint reachability, disconnect behaviour, PPSK/PMK caching and roaming, offline/reconnect and restart enforcement. Source support for Dynamic Authorization alone is not proof of complete enforcement. Incomplete evidence or unsupported enforcement must block success, not silently degrade to credential deletion or gateway-only restriction.

### Durable occupancy revocation fence (Finding 27)

Revocation is an occupancy authorization decision, not merely a credential-row update. Persist an independent durable fence even when no PPSK has ever existed or the credential has been deleted. MDU owns immutable, never-reused occupancyId and accessGeneration allocation; RADIUSDesk validates and stores the applicable generation and terminal authorization state. A replacement resident receives a new occupancyId even when apartment and VLAN are unchanged. The fence must not be keyed solely by apartment, VLAN, subscriber identity or credential row.

| Existing occupancy fence | Incoming request | Required outcome |
| --- | --- | --- |
| No fence / no credential | Valid authorized initial ensure-active | Atomically establish applicable authorization fence, credential/VLAN binding and successful operation evidence, subject to all initial provisioning guards. |
| No fence / no credential | Authenticated authoritative occupancy revocation | Atomically establish terminal REVOKED fence and durable revocation correlation; reconcile possible sessions or in-flight effects despite credential absence. |
| Nonterminal authorization | Current authorized mutation | Validate immutable intent and applicable MDU generation; serialize with competing mutations against the same occupancy. |
| Nonterminal authorization | Stale generation | Reject stale mutation; do not overwrite newer authorization or affect another occupancy. Reconcile any conflicting authoritative invalidation with MDU rather than treating it as successful cleanup. |
| Nonterminal authorization | Applicable authoritative terminal revocation | Atomically install terminal REVOKED fence and disable any matching credential; persist credential-level confirmation separately from session enforcement. |
| REVOKED | Matching duplicate revoke or historical operation replay | Return original outcome/reference and separate current enforcement status; no credential reactivation or unnecessary repeated enforcement. |
| REVOKED | New or delayed ensure-active/replacement, at any generation | Reject mutation permanently. A higher generation cannot reopen a terminally revoked occupancy. |
| Old occupancy revoked; new occupancy uses same VLAN | Late old-occupancy mutation, disconnect or result | Scope strictly to original occupancy/credential/session identity; never modify or disconnect replacement access. |

Serialize the fence check and credential mutation in the same local database transaction across all RADIUSDesk replicas. This includes the absent-row case: use an atomic insert/unique occupancy identity and transactional serialization, or equivalent mechanism that prevents concurrent first creation and tombstone insertion from bypassing each other. Never rely on an unlocked preliminary existence or generation check. Atomically persist fence/credential effects and corresponding durable operation confirmation; do not report installed fence before commit.

| Concurrent operation scenario | Required result |
| --- | --- |
| Initial creation commits first | Applicable terminal revocation disables that credential and reconciles any affected sessions, including concurrent authentication. |
| Terminal revocation commits first | Initial creation or replacement for that occupancy is rejected; no usable PPSK is created. |
| Creation and revocation arrive simultaneously, including when no row exists | Serialize at the occupancy mutation boundary; only the two safe commit orders above are possible. |
| Crash before commit | No partial successful mutation/confirmation; recover original operation without assuming completion. |
| Crash after commit or lost response | Recover durable fence and original outcome by stable correlation; never resurrect authorization or create another credential. |

MDU invalidation and RADIUSDesk fence installation are separate local transactions. A delayed request may reach RADIUSDesk before downstream fencing is installed; do not claim instantaneous distributed revocation. MDU treats cleanup as unresolved until applicable downstream confirmation. Reconcile any credential/session established during that propagation window, and prevent replacement activation until both current gateway and Wi-Fi cleanup are confirmed. After fence installation, stale management mutations must fail; authentication/cache/roaming effects already in flight remain subject to the revocation enforcement workflow.

Retain terminal fence identity and evidence independently of credential deletion and operation-history cleanup, across restart, replica recovery and container recreation with persistent storage. Any retention/compaction policy must preserve rejection of delayed or replayed revoked-occupancy operations for their entire possible lifetime; absent records after cleanup must not be interpreted as fresh authorization. Corrective disablement of an invalid credential/intent while occupancy remains eligible is not terminal occupancy revocation and must retain its own scope/fence as specified in MDU-RAD-06/07. No additional asynchronous FSM is required for the fence itself.

## 4. Data ownership and persistence

RADIUSDesk owns the following logical durable records (physical schema TBD):

| Record | Required data |
| --- | --- |
| Occupancy authorization fence | Immutable never-reused occupancyId, latest applicable MDU-issued accessGeneration, authorization state, revokedAt and revocationOperationId or equivalent durable terminal evidence independent of credential existence; preserve rejection of revoked occupancy after credential or operation-history cleanup. |
| Credential | Safe credential reference, protected secret, occupancy/VLAN binding and active/inactive authentication state; original authorized creation operation reference. |
| Credential operation | Stable operationId/idempotency key, immutable request/authorization binding (occupancy fence, VLAN, original effective Billing resourceVersion/deadline, applied gateway policy correlation), authoritative mutation/commit time and authorization evidence, original outcome, safe credential reference, errors; success atomic with credential mutation. Current credential status read separately; no plaintext in operation evidence. |
| Wi-Fi revocation operation | Stable operation/reference and revocation fence or corrective credential/intent scope, independent phase and executionStatus, immutable idempotency binding, per-client session and serving AP identifiers, target endpoint/enforcement evidence, stable per-target correlation and exact credential/session identity, applicable cache/isolation and discovery coverage confirmation, retryCount/nextRetryAt/lastError, error history, workerId/leaseExpiresAt/claimGeneration or equivalent durable claim/fencing data, createdAt/updatedAt, aggregate status and diagnostics. Persist unresolved work across restart. |

MDU owns occupancyId/accessGeneration, activation reconciliation and safe credential/operation references; Billing owns authoritative commercial entitlement/resourceVersion. Retain only the authorization binding needed for historical proof, not a duplicate commercial lifecycle. OWPROV owns infrastructure and gateway policy; RADIUSDesk owns Wi-Fi revocation execution.

## 5. Dependencies and implementation boundaries

MDU drives authorization/lifecycle and creation reconciliation; RADIUSDesk owns credential mutations and asynchronous Wi-Fi revocation; OWPROV provides authoritative infrastructure and optional AP topology assistance; AP authenticates through RADIUS; OLG enforces internet access. Coordinate gateway-first creation, historical authorization/deadline enforcement, superseding invalidation propagation and corrective revocation contracts with MDU #40, OWPROV #144 and Billing. Verify OpenWiFi/AX835 session/accounting coverage, NAS endpoint mapping, transport/reachability, targeted Disconnect-Request or equivalent, actual session enforcement, PPSK/PMK/cache/roaming behavior and restart/reconnect against source/runtime. Historical AP discovery/cache invalidation is conditional on demonstrated need; incomplete evidence must not permit unauthorized private access. Exact delivery mechanism is TBD; RADIUSDesk remains sole workflow owner even if another service delivers the command. Capabilities are not asserted as existing.

## 6. Acceptance criteria

| ID | Scenario and expected result |
| --- | --- |
| AC-RAD-01 | Initial activation creates one active occupancy PPSK/VLAN mapping only after confirmed gateway application and valid MDU authorization/isolation; no mandatory inactive preparation or separate enablement; verified alternative-path isolation and required previous-occupancy cleanup precede the call (P08). |
| AC-RAD-02 | Concurrent/duplicate requests, lost response and restart recover the same original operation/credential, with atomic credential and outcome persistence and no duplicate usable key; conflicting operationId reuse is rejected; distinct concurrent initial requests cannot rotate or duplicate the credential; crashes before and after commit demonstrate atomic outcome recovery (P10, P14). |
| AC-RAD-03 | Failed/unconfirmed gateway application or failed authorization/isolation revalidation causes no ensure-active call or new PPSK; RADIUS failure or uncertain result leaves MDU activation incomplete pending reconciliation (P09). |
| AC-RAD-04 | Renewal, plan change, suspension, expiry and reactivation retain the same authorized PPSK/private LAN; gateway controls internet and ordinary commercial changes cause no credential mutation (P12). |
| AC-RAD-05 | Move-out revokes old credential; delayed old-occupancy operation cannot alter replacement (P13). Existing client sessions are disconnected or isolated, and devices cannot reconnect using revoked credentials. |
| AC-RAD-06 | Unauthorized management request denied; plaintext credentials absent from logs/events. |
| AC-RAD-07 | Default/shared PPSK fallback cannot grant revoked, disabled or otherwise unauthorized clients access to a private apartment VLAN. |
| AC-RAD-08 | Revocation before creation persists terminal fence even with no credential; absence alone cannot complete cleanup. Delayed create/ensure-active or replacement is rejected at mutation after fencing, including after restart or with higher generation for revoked occupancy. Reconcile uncertain effects and confirm authoritative absence/enforcement; old operations cannot modify replacement credentials. Test concurrent create/revoke in both commit orders, including absent-row serialization, and crash before/after fence commit. |
| AC-RAD-09 | Successful gateway application followed by credential mutation failure is independently observable; unknown outcome is not reported as confirmed active, and retries reconcile the original operation; a new operation is prohibited while the original can still commit. |
| AC-RAD-10 | RADIUSDesk revokes PPSK, identifies currently connected clients and APs from session/accounting records, sends targeted disconnects and confirms enforcement. Returning clients cannot reconnect using revoked PPSK. No mandatory historical AP cleanup/topology lookup when validated behavior rules out bypass; otherwise additional discovery/cache enforcement is required. Disconnect-ACK alone is insufficient; test targeted session identity, incomplete accounting and concurrent roaming, and verify unrelated sessions remain connected. |
| AC-RAD-11 | Offline affected APs or changes invalidating enforcement evidence remain pending until actual enforcement or verified secure isolation with required fencing. Retry only unresolved targets after restart/reconnect; persist phase separately from execution status, retain valid confirmations, and recover abandoned worker claims without replaying uncertain mutations blindly; stale work cannot affect replacement credentials or unrelated residents. |
| AC-RAD-12 | Read-only authenticated operation lookup and completed POST replay return original outcome/evidence and separate current status without mutation, including after expiry/revocation. No plaintext secret in status; ambiguous/missing evidence is not success or definitive absence. |
| AC-RAD-13 | Delayed initial create at/after original accessValidUntil or with invalid time, revoked fence or known superseding authorization is rejected at mutation; no deadline extension. Reliable deadline/fence checks and atomic operation evidence survive restart. |
| AC-RAD-14 | Authorized pre-expiry credential creation followed by lost response/restart and expiry before MDU completion returns durable original success evidence and retains same otherwise authorized LAN/PPSK; no duplicate key or new mutation during recovery. |
| AC-RAD-15 | Uncertain, inconsistent or unauthorized creation does not allow another key or unauthorized disclosure; corrective revocation/disablement and affected session enforcement are confirmed before a new authorized operation. Correction of an invalid intent alone does not terminally revoke otherwise eligible occupancy; actual occupancy revocation is terminal. |
| AC-RAD-16 | RADIUSDesk is sole asynchronous Wi-Fi revocation owner, with authenticated REST initiation/status and durable per-client/per-AP retries/confirmation; MDU tracks aggregate operation, no mandatory Kafka or OWPROV topology dependency. Incomplete accounting coverage or cache/roaming bypass blocks success until addressed; verify duplicate/lost-response revocation, separate fence acknowledgment and enforcement completion, and gateway cleanup concurrency with both current confirmations required before replacement. |
| AC-RAD-17 | Inject temporary failure, offline AP, worker crash/claim expiry and exhausted retries during revocation. Phase and confirmations survive restart; waiting/retry states resume only unresolved work, expired claims and late results are rejected, and authorized manual retry preserves original operation scope without reviving credentials. COMPLETED/SUCCEEDED is persisted only with required enforcement evidence; MDU receives aggregate status and separate fence confirmation. |
| AC-RAD-18 | On actual AX835/OpenWiFi firmware, revoke a PPSK used by multiple clients/APs while an unrelated occupancy remains active. Confirm targeted disconnect, rejected fresh authentication and prevention of cached PPSK/PMK or roaming bypass; simulate incomplete accounting, NAK/timeout, offline AP, reconnect/restart and invalidated topology/isolation evidence. No complete status until relevant coverage and enforcement/secure isolation are confirmed; late or duplicate work must not affect replacement or unrelated sessions. |
| AC-RAD-19 | Delay provisioning across MDU invalidation and RADIUSDesk fence installation; reconcile any credential/session established before the fence, reject all subsequent old-occupancy mutations including higher-generation creation, and preserve terminal rejection after credential deletion and restart. Reuse the apartment/VLAN only with a new occupancyId and both current gateway and Wi-Fi cleanup confirmations; old requests/results cannot affect replacement sessions. |

## 7. Contract finalization / open items

Validate existing PPSK authentication filtering (`permanent_users.active = 1`) and management capabilities; extend only where absent. Finalize atomic create/ensure-active and read-only operation status routes/schema, immutable idempotency/authorization binding, reliable mutation-time deadline enforcement, superseding authorization propagation/fencing, historical outcome evidence and retention, corrective credential/session enforcement, asynchronous revocation initiation/status/diagnostics, secure generation/retrieval/disclosure and prevention of private-VLAN access through default fallback. Verify OpenWiFi/AX835 accounting/session coverage, NAS endpoint mapping/transport, disconnect and actual enforcement confirmation, cache/roaming bypass and reconnect/restart behavior; add optional OWPROV topology assistance or additional enforcement only where needed. Align MDU #40, OWPROV #144 and Billing contracts before implementation/release.
