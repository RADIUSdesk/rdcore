# Mango Cloud MDU — Unified UI Requirements Specification

**Version:** 0.1  |  **Status:** For engineering review  
**Target repository:** **TBD — unified UI repository destination not confirmed**  
**Design baseline:** Mango Cloud MDU – Subscriber Lifecycle and Network Activation Design Specification v0.2 (27 November 2026)

## 1. Purpose and scope

Single UI requirements specification covering subscriber-facing web/mobile experiences and operator management. Reuse existing authentication and avoid a separate captive portal application.

This document specifies required behavior, not verified existing functionality. New API paths, schemas and event names are proposed unless identified as existing in the baseline. Implementation details remain subject to contract finalization.

## 2. Functional requirements

### Subscriber registration and login

- **MDU-UI-01:** Provide the property landing page within the existing Subscriber Portal, not a separate captive application. Read onboardingId from the configured captive redirect and call public OWSUB `GET /api/v1/mdu/onboarding/{onboardingId}` before rendering property context. Display only allowlisted public landing information returned by OWSUB, such as propertyName and registrationAvailable. Enable registration only for a valid/enabled MDU context; invalid, disabled, missing or unavailable context disables registration without Residential fallback, while ordinary login remains independently available without onboardingId. Treat dependency failure as retryable, and never treat successful landing lookup as subscriber, registration or network authorization.
- **MDU-UI-02:** Capture required registration inputs (apartment and authorized email); forward onboarding context without manual entry of onboardingId. Show verification/password setup and own registration progress; support safe continuation from captive browser to normal browser/mobile data.
- **MDU-UI-03:** Reuse common Residential/MDU login, MFA, refresh, recovery and logout. Direct login from anywhere needs no property/apartment/tenant/onboarding ID. Never treat portal login as network authorization.
- **MDU-UI-04:** Retrieve authenticated profile after login; select Residential or MDU only from confirmed type. Preserve existing Residential device workflows; unknown/missing/unavailable profile shows retry without new login, never fallback.

### Dashboard initialization

- **MDU-UI-05:** Baseline sequence profile → registration → occupancy; only completed registration and active occupancy initiate independent parallel subscription/network summary requests. Five UI calls are baseline, not invariant; optimization preserves authorization gates and independent failures.
- **MDU-UI-06:** Show pending/blocked/cancelled registration using own status even before association. Block apartment resources, purchase and PPSK until eligible. No active occupancy shows restricted account view without former apartment details.
- **MDU-UI-07:** For no plan show Buy a Plan; confirmed absence of entitlement is NONE/NONE/NOT_STARTED, not service failure. Load plan catalogue, invoice details, devices, PPSK and telemetry on demand rather than initialization.
- **MDU-UI-08:** Separately display commercial entitlement, purchased subscription expiry (paidUntil), applicable grace duration (gracePeriodSeconds), final authorized internet deadline (accessValidUntil), internet entitlement, local LAN entitlement and actual provisioning state. Present grace as a separate commercial allowance, never as an extension of the purchased period. Active subscription or an unexpired deadline does not prove authorization, readiness or connectivity; hide/suppress active-access implications after occupancy or other authorization revocation.
- **MDU-UI-09:** Handle partial service outages with independent loading/error/retry states; refresh progress after purchase/reactivation without relogin. Clear sensitive cached data on logout, identity change, occupancy revocation or failed refresh.

### Purchase and activation

- **MDU-UI-10:** Display eligible property plans including authoritative price/currency/cycle, upload/download and unlimited data. Distinguish empty catalogue from failure. Submit selected plan code/version and stable idempotency key.
- **MDU-UI-11:** Show actual payable total, taxes and terms before charging; use provider-hosted checkout returned by service. Do not collect card data or trust redirect as payment confirmation.
- **MDU-UI-12:** Display purchase/payment/subscription and network activation progress independently. Use only backend-authoritative paidUntil, gracePeriodSeconds and accessValidUntil; never calculate the access deadline, infer entitlement from redirect/countdown or extend dates because activation was delayed. Payment successful but activation pending/failed must not invite repurchase; allow status refresh and assistance. Prevent conflicting purchase actions; active/suspended subscriptions route to applicable lifecycle functions.
- **MDU-UI-13:** Show PPSK and device features only when authorized and provisioned; suspension retains authorized private LAN/PPSK and restricted renewal/payment access while internet blocked. Move-out hides former apartment/PPSK but retains authorized account/history.

### Operator management

- **MDU-UI-14:** Provide RBAC-scoped property onboarding profile create/read/update/delete, enable/disable and identifier rotation; show onboardingId/URL for administrator to configure gateway manually.
- **MDU-UI-15:** Provide single plan creation interface for commercial fields and network policy (upload/download), with draft/READY visibility and versioned plan definitions. Support property plan assignment/list/removal through authorized backend; no direct Lago integration.
- **MDU-UI-16:** Display provisioning workflow visibility: subscriber, apartment, failed step, error, retry count, next retry and elapsed time. Authorized manual retry resumes existing workflow; no duplicate charge or PPSK.

### Security and compatibility

- **MDU-UI-17:** Use secure token storage, HTTPS and existing browser XSS/CSRF protections; redact tokens/credentials and avoid open redirects. No sensitive credentials in analytics/logs. UI visibility is not an authorization boundary; backend must enforce access.
- **MDU-UI-18:** Retain existing Residential interface and compatible account/session behavior. No separate MDU identity/token mechanism.

## 3. Interfaces and communication

| Interface | Usage |
| --- | --- |
| Existing OWSUB OAuth2 APIs | Login, MFA, refresh, recovery and logout. |
| Public OWSUB `GET /api/v1/mdu/onboarding/{onboardingId}` | Pre-auth property landing lookup; display only allowlisted public response, with retry on temporary failure. |
| OWSUB registration/profile APIs | Registration submission independently revalidates context/eligibility; progress and profile use their applicable workflow/subscriber authorization. |
| OWSUB `/api/v1/mdu/registrations/me`, `/occupancy/me`, `/subscription/me`, `/network/me` (MDU prefix) | Dashboard initialization and refresh. |
| OWSUB `GET /api/v1/mdu/plans`, `POST /api/v1/mdu/purchases`, `GET /api/v1/mdu/purchases/{purchaseId}` | Catalogue, purchase and progress. |
| Authorized operator backend | Onboarding profile, plan/policy creation, property assignments and activation operations; routes TBD. |
| Payment provider | Hosted checkout only; payment confirmed server-side. |

Network summary illustrative initial state:
```json
{"internetEntitlement":"NONE","localNetworkEntitlement":"NONE","provisioningStatus":"NOT_STARTED"}
```

Illustrative authorized subscription display (labels/format subject to UI design):
```text
Subscription paid until: 1 January 2027, 10:00 AM
Internet access until:   2 January 2027, 10:00 AM
Grace period:            24 hours
```

## 4. Data ownership and persistence

No new dashboard database; cache only necessary client data with safe clearing. Backend services remain authoritative.

## 5. Dependencies and implementation boundaries

OWSUB subscriber API; OWSEC authentication via OWSUB; OWPROV and MDU operator endpoints; Billing commercial terms through backend. Gateway/AP enforce restricted landing and renewal access. Detailed UI screen designs and mobile/web implementation ownership TBD.

## 6. Acceptance criteria

| ID | Scenario and expected result |
| --- | --- |
| AC-UI-01 | Existing Residential login/device views and ordinary MDU login remain available without onboardingId; missing context never triggers Residential registration fallback (L01–L02). |
| AC-UI-02 | Pending registration shows own progress before occupancy; no apartment/purchase/PPSK (D03). |
| AC-UI-03 | Missing profile never falls back; MDU/Billing outage does not block login (D01–D02). |
| AC-UI-04 | Eligible dashboard baseline five calls, parallel summaries; independent error rendering (D05, D09). |
| AC-UI-05 | No plan shows Buy a Plan and initial network state; no eager detail requests (D06). |
| AC-UI-06 | Active commercial subscription with incomplete provisioning shows activation pending, not connected (D07). |
| AC-UI-07 | Suspension retains authorized private LAN and renewal access; move-out removes former apartment views (D08, D12). |
| AC-UI-08 | Checkout uses authoritative terms; redirect does not signal success; duplicate submission safe (P04–P06). |
| AC-UI-09 | Operator sees scoped plan/onboarding and activation status; retry resumes same workflow (P03, P14). |
| AC-UI-10 | Logout/identity change/refresh failure clears protected cached data (D13). |
| AC-UI-11 | Valid onboardingId produces a property landing page using only OWSUB-approved public fields without subscriber authentication; landing success does not authorize registration or network access. |
| AC-UI-12 | Invalid or disabled context disables MDU registration; OWPROV/OWSUB dependency failure shows a retry option rather than success or fallback. |
| AC-UI-13 | Disabling a profile after landing lookup causes registration submission to fail through independent server-side revalidation. |
| AC-UI-14 | The UI never receives or displays occupancy records, approved emails, subscriber identities, VLANs, gateway serials, PPSKs or other protected infrastructure from public onboarding lookup. |
| AC-UI-15 | Dashboard displays purchased expiry, grace and final access deadline distinctly, without presenting grace as purchased service or implying active provisioning solely from dates. |
| AC-UI-16 | Zero grace, renewal during grace and future-effective renewal display only backend-authoritative currently effective values; the UI never calculates or prematurely applies a deadline. |
| AC-UI-17 | Delayed activation beyond accessValidUntil cannot appear internet-active; occupancy revocation suppresses grace access, while internet expiry with valid occupancy preserves authorized private LAN/PPSK presentation. |

## 7. Contract finalization / open items

Confirm unified UI repository and web/mobile/operator ownership; finalize paidUntil/gracePeriodSeconds/accessValidUntil labels and date/time-zone formatting without client-side grace calculation, plus public landing fields, retry/error presentation, routes, screen design, hosted checkout continuation, client refresh and exact status labels. OWSUB owns public lookup rate limiting/abuse protection and server-side allowlisting; the UI must not infer protected context. Detailed renewal, refunds, move-out, PPSK rotation and device management remain separate workflows.
