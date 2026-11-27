# SELLORA — UI DESIGN SYSTEM V1 (RETIRED)

**Product:** Sellora by FeederDigital  
**Document status:** RETIRED / SUPERSEDED — non-authoritative  
**Version:** 1.0 (draft; never ratified)  
**Retired on:** documentation reconciliation task (canonical design system advanced to 1.1)

---

# SUPERSESSION NOTICE

This draft is **not** an authoritative design-system document.

**Canonical authority:** [`docs/SELLORA_DESIGN_SYSTEM_V1.md`](SELLORA_DESIGN_SYSTEM_V1.md) — **LOCKED**, revision **1.1**.

Do not implement UI from this file. Do not treat it as competing with, or overriding, the canonical design system or `SELLORA_UI_UX_ARCHITECTURE_V1`.

## Why this draft was retired

1. The repository already had a locked design-system authority: `SELLORA_DESIGN_SYSTEM_V1`.
2. This draft proposed a deep teal primary that **conflicted** with the locked blue primary (`#2563eb`) and with current `resources/css/app.css` tokens.
3. Product direction for this reconciliation: **preserve locked blue**; do not adopt teal.
4. Compatible, useful content from this draft (forms, tables, page patterns, states, accessibility/responsive criteria, platform-admin boundaries, concrete token values aligned with CSS) was incorporated into `SELLORA_DESIGN_SYSTEM_V1` revision **1.1**.

## Disposition of open draft conflicts

| Draft conflict | Resolution |
| --- | --- |
| Deep teal vs locked blue primary | **Blue retained** (`#2563eb` interactive default). Teal not adopted. |
| Dual authoritative design-system docs | **Single canonical doc:** `SELLORA_DESIGN_SYSTEM_V1` (v1.1). This file retired. |
| Frontend stack drift (React SPA docs vs Blade workspace) | Recorded in `docs/DECISIONS.md` **AD-009** (supersedes AD-002 presentation layer); `docs/ARCHITECTURE.md` and `docs/README.md` updated to current state. |

## Historical note

The original draft body proposed teal branding, page patterns, and acceptance criteria while awaiting product-owner ratification. That full draft text is intentionally not retained here as a second specification, to avoid two competing authorities. Prior git history preserves the draft content if needed for archaeology.

---

**End of SELLORA_UI_DESIGN_SYSTEM_V1 (RETIRED)**
