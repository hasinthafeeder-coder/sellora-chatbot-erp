# Sellora — Meta Conversions API (delivered-order events) Operations V1

Stage 3. Subordinate to `SELLORA_BUSINESS_RULES_V1.md` and `SELLORA_SALES_LIFECYCLE_DECISIONS_V1.md`.

## 1. Status

| Part | State |
|---|---|
| Outbox table, worker, retries, recovery commands | Implemented (local) |
| Tenant settings (dataset, verify, opt-in/out) | Implemented under Meta Ads Manager module |
| Delivered trigger | **Wired (Stage 4, local).** `OrderDeliveryService` (staff page and Feeder webhook) calls `DeliveredOrderConversionRecorder::recordDeliveredOrder()` inside its transaction once every order line has an explicit delivered/failed outcome and at least one unit was delivered. See `SELLORA_STAGE_4_DELIVERY_OUTCOMES_SPEC_V1.md`. |
| Real Meta acceptance | **Not verified.** All tests use mocked HTTP responses. |

Orders with unfulfilled remaining quantity never complete delivery, so they never generate a conversion (LD-5 resolution is not implemented).

## 2. Event contract

One event per `(business_id, order_id, event_kind)`; `event_kind = order_delivered`, `event_name = Purchase`.

```
POST https://graph.facebook.com/{META_GRAPH_VERSION}/{dataset_id}/events
Authorization: Bearer <business's own Meta Marketing token>
{
  "data": [{
    "event_name": "Purchase",
    "event_time": <latest delivered outcome time, unix>,
    "event_id": "sellora-{business}-order-{order}-order-delivered",
    "action_source": "business_messaging",
    "messaging_channel": "whatsapp",
    "user_data": { "whatsapp_business_account_id": "<WABA>", "ctwa_clid": "<observed click id>" },
    "custom_data": { "currency": "LKR", "value": <Σ unit price × delivered quantity>, "order_id": "<internal id>" }
  }],
  "test_event_code": "<only if META_CAPI_TEST_EVENT_CODE set>"
}
```

- Value = Σ frozen unit price × delivered quantity (DECIMAL(12,2)); failed quantities and the delivery fee are excluded (fee until LD-11 allocation is approved). No event when nothing was delivered.
- No phone, email, name, address or hashed identifiers are sent or stored.
- Orders without an observed click-to-WhatsApp `ctwa_clid` are `skipped` (no permitted identifier).
- A 2xx with `events_received` means Meta accepted the request. It does **not** guarantee matching, attribution or campaign optimisation.

## 3. Statuses

| Status | Meaning | Automatic next step |
|---|---|---|
| `pending` | Recorded, not yet attempted | Job / sweeper |
| `processing` | Leased by a worker (`locked_until`) | Lease expiry → `action_required` |
| `sent` | Meta returned `events_received ≥ 1` | Terminal |
| `retry_scheduled` | 429 / 502-504 / transient / connection never established | Backoff `META_CAPI_BACKOFF` |
| `failed` | Permanent rejection or retries exhausted | Terminal (operator requeue) |
| `blocked` | Kill switch off, module disabled, connection/dataset missing or unverified, WABA mismatch | Re-checked every 10 minutes |
| `skipped` | No observed `ctwa_clid` / WhatsApp WABA | Terminal |
| `cancelled` | Opt-out, order no longer confirmed, or an unsent event whose basis changed through a delivery correction (`status_reason=delivery_corrected`, Stage 4.2) | Terminal. No replacement event is recorded automatically (one Purchase per order) |
| `action_required` | Ambiguous outcome (500, read timeout, no `events_received`, crashed worker) | **None** — manual check |
| `expired` | Older than `META_CAPI_MAX_EVENT_AGE_HOURS` (Meta 7-day limit) | Terminal |

Meta does not deduplicate business-messaging events, so ambiguous sends are never retried automatically.

## 4. Scheduler and commands

- `sellora:meta-conversions:dispatch-due` — every five minutes (`routes/console.php`, `withoutOverlapping`). Queues due rows and parks expired leases.
- `sellora:meta-conversions:status [--business=ID]` — counts by status / reason / error code and kill-switch state.
- `sellora:meta-conversions:requeue {id} --confirm-not-received` — only for `action_required` / `failed`. First confirm in Events Manager (Test Events or event_id search) that the event was **not** received.

Log keys (ids, status and error codes only; no tokens or click ids): `meta_capi.event_recorded`, `event_not_recorded`, `event_record_failed`, `event_sent`, `event_send_failed`, `event_blocked`, `event_parked`, `claim_lost`, `dispatch_job_failed`, `event_requeued`, `opt_in_enabled`, `opt_in_disabled`, `dataset_verification_error`.

## 5. Configuration

`.env` (see `.env.example`): `META_CAPI_ENABLED` (default `false`), `META_CAPI_MAX_ATTEMPTS`, `META_CAPI_BACKOFF`, `META_CAPI_LEASE_SECONDS`, `META_CAPI_MAX_EVENT_AGE_HOURS`, `META_CAPI_HTTP_TIMEOUT`, `META_CAPI_CONNECT_TIMEOUT`, `META_CAPI_TEST_EVENT_CODE` (staging only).

Per business (Integrations → Meta Ads): dataset ID → Verify (Sellora calls `GET /{waba_id}/dataset` with the business's own token for its own WhatsApp connection) → opt-in with privacy attestation. Opt-out cancels unsent events and keeps history.

## 6. External requirements (not verifiable locally)

- Meta Marketing token with `whatsapp_business_management` and `whatsapp_business_manage_events`.
- Dataset linked to the business's WhatsApp Business Account in Events Manager.
- Click-to-WhatsApp ads that deliver `referral.ctwa_clid` in inbound webhooks.
- Staging acceptance: set `META_CAPI_TEST_EVENT_CODE`, send one event, confirm it in Test Events.

## 7. Open decisions (not invented here)

- LD-12 delivery-outcome workflow and who records "delivered" (wires the hook).
- Partial delivery / delivery-fee value (LD-11).
- Post-delivery refunds/returns: sent events cannot be retracted; `cancelUnsentForOrder()` exists for unsent rows only.
- Delivery corrections (Stage 4.2, `SELLORA_STAGE_4_2_DELIVERY_LIFECYCLE_V1.md` §5): unsent events whose basis changed are cancelled. `sent`, `processing` and `action_required` events are never changed or resent, and the correction opens a staff review item (`conversion_already_sent`). Recording a replacement Purchase after a cancellation needs a new event-id policy, which is not yet decided.
- Plan-to-module mapping for Meta Ads Manager (unchanged; not hard-coded).
- Which roles may opt in (currently any member allowed `viewAny` orders — no new role matrix).
- Tenant privacy-policy wording for sharing order conversions with Meta.
