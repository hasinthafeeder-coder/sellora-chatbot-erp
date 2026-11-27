# Prompt architecture

Prompts are versioned Markdown files under:

```text
resources/ai/prompts/
├── system/
├── sales/
├── extraction/
└── handover/
```

Examples:

- `system/sales_agent_v1.md`
- `sales/sales_agent_v1.md`
- `extraction/order_extraction_v1.md`
- `handover/human_handover_v1.md`

## Rules

- Do not embed large prompts in controllers.
- Prefer new version files (`_v2`) over silent overwrites when behavior changes meaningfully.
- Load prompts through `App\Domain\AI\Services\PromptLoader`.

## Why files instead of database rows (for now)

Files are easy to review in pull requests and sufficient for the AI Sales Proof. A CMS/admin prompt editor can come later if needed.

## Active sales prompt (v0.1)

`sales/sales_agent_v1.md` is the live conversation prompt. At runtime,
`ConversationManager` concatenates it with `ProductKnowledgeService::toPromptContext()`
so Gemini receives both behavior rules and authoritative catalog facts.
