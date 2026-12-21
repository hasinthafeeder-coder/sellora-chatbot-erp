# Sellora — Remaining Product Decisions (Continuation Gate)

**Status:** Documentation only — does not unlock implementation  
**Authority:** `SELLORA_BUSINESS_RULES_V1` remains authoritative  
**Date:** 2026-12-04

## Explicitly blocked until product lock

| Topic | Why blocked | Safe current behaviour |
| --- | --- | --- |
| Discounts / taxes | Unlocked in business rules §32 / Task 32 exclusions | Order totals use catalog + delivery fee only |
| COGS / profit | Tasks 33–34 blocked | Reports show profit unavailable |
| Post-delivery returns/refunds | LD-16 excluded from Task 32 | No return/refund domain |
| Loyalty tiers / segments | No locked thresholds | CRM shows confirmed spend/history only |
| Human handover policy matrix | Task 37 blocked | Foundation handover service remains usable |
| Role/permission matrix | Unlocked | Active membership remains the auth convention |

## Integration credentials still required for live operation

| Integration | Required |
| --- | --- |
| Meta Marketing API | Ad account id (`act_*`) + token with `ads_read` (and related) permissions |
| Shopify | Admin API token + webhook secret; register webhook to `/integrations/commerce/shopify/{token}` |
| WooCommerce | Consumer key/secret + webhook secret; register webhook to `/integrations/commerce/woocommerce/{token}` |
| Courier providers | Documented provider API + registered adapter (none shipped by default) |
| Follow-up external send | `SELLORA_ORDER_LIFECYCLE_OUTBOUND_ENABLED=true` plus outbound-ready platform connection |

## Source-of-truth notes (commerce)

- Sellora catalog price/availability may be updated from commerce product events.
- Inventory quantities remain owned by the Inventory domain; commerce sync must not write stock directly.
- Order synchronization into Sellora lifecycle is **not** enabled until ownership and conflict rules are separately approved.
