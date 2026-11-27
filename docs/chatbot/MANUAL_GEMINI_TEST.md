# Manual Gemini test procedure

Use this when you want to exercise the **real** Gemini API (automated tests mock the provider).

## Prerequisites

1. PostgreSQL reachable with credentials from `.env`
2. App key present (`php artisan key:generate` if needed)
3. Real key in `.env`:

```env
GEMINI_API_KEY=your_real_key_here
GEMINI_MODEL=gemini-3.6-flash
AI_PROVIDER=gemini
```

Never put the key in frontend / Vite client environment variables.

The chatbot uses Gemini's **Interactions API** via `GeminiProvider` (behind `AIProviderInterface`). Application conversation history remains the source of truth.

4. Seed the test catalog:

```bash
php artisan migrate --seed
```

Or only the test product:

```bash
php artisan db:seed --class=Database\\Seeders\\TestProductSeeder
```

5. Start the app:

```bash
php artisan serve
npm run dev
```

Open [http://127.0.0.1:8000](http://127.0.0.1:8000).

## UI checks

1. Confirm a conversation id appears in the header.
2. Send: `black colour eka thiyenawada?`
3. Expect a natural reply that Black exists and asks for size / next detail.
4. Send: `Black XL onek`
5. Expect the assistant to say Black XL is unavailable (stock 0).
6. Send: `delivery fee kiyada?`
7. Expect the assistant to say delivery fees are not currently configured.
8. Send: `order ekak create karanna`
9. Expect the assistant **not** to claim an order was created.

## API-only checks

```bash
curl -s -X POST http://127.0.0.1:8000/api/chat/conversations
```

Copy the `id`, then:

```bash
curl -s -X POST http://127.0.0.1:8000/api/chat/conversations/1/messages ^
  -H "Content-Type: application/json" ^
  -d "{\"message\":\"white M thiyenawada?\"}"
```

## Failure check

Temporarily blank `GEMINI_API_KEY`, send a message, and confirm:

- HTTP 502 JSON error
- Customer message still stored
- No assistant message created

Restore the key afterward.
