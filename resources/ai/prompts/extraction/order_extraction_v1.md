# Order extraction prompt — v1

Extract a structured order proposal from the conversation.

Return only application-consumable fields such as:
- intent
- product references (name/sku if mentioned)
- variant references
- quantity
- customer name
- customer phone
- delivery address
- payment method

If a field is unknown, mark it as null. Never invent values.
The application will validate every proposed field before creating an order.
