@php use App\Domain\Chatbot\Benchmark\AiBenchmarkReport; @endphp
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>AI model benchmark</title>
    <style>
        body { font: 14px/1.5 system-ui, "Nirmala UI", "Noto Sans Sinhala", sans-serif; margin: 24px; color: #1f2937; }
        table { border-collapse: collapse; width: 100%; margin-bottom: 32px; }
        th, td { border: 1px solid #d1d5db; padding: 8px 10px; text-align: left; vertical-align: top; }
        th { background: #f3f4f6; position: sticky; top: 0; }
        .text { white-space: pre-wrap; overflow-wrap: anywhere; }
        .muted { color: #6b7280; font-size: 12px; }
        .error { color: #b91c1c; }
    </style>
</head>
<body>
<h1>AI model benchmark</h1>
<p>
    @foreach ($details as $label => $value)
        <strong>{{ $label }}:</strong> {{ $value }}<br>
    @endforeach
</p>

<h2>Summary</h2>
<table>
    <tr>
        <th>Model</th><th>Messages</th><th>Answered</th><th>Failed</th><th>Avg cost per reply (USD)</th><th>Unknown cost</th>
        <th>Avg latency</th><th>p95 latency</th><th>Avg input</th><th>of which cached</th><th>Avg output</th><th>Avg thinking</th>
    </tr>
    @foreach ($summaries as $row)
        <tr>
            <td>{{ $row['model'] }}</td><td>{{ $row['type'] }}</td><td>{{ $row['replies'] }}</td><td>{{ $row['failed'] }}</td>
            <td>{{ $row['avg_cost_usd'] ?? 'unknown' }}</td><td>{{ $row['unknown_cost'] }}</td>
            <td>{{ $row['avg_latency_ms'] ?? '-' }} ms</td><td>{{ $row['p95_latency_ms'] ?? '-' }} ms</td>
            <td>{{ $row['avg_input_tokens'] ?? '-' }}</td><td>{{ $row['avg_cached_tokens'] ?? '-' }}</td>
            <td>{{ $row['avg_output_tokens'] ?? '-' }}</td><td>{{ $row['avg_thinking_tokens'] ?? '-' }}</td>
        </tr>
    @endforeach
</table>

<h2>Answers</h2>
<table>
    <tr>
        <th style="width: 22%">Customer message</th>
        @foreach ($models as $model)<th>{{ $model }}</th>@endforeach
    </tr>
    @foreach ($cases as $case)
        <tr>
            <td>
                <div class="muted">{{ $case['id'] }} · {{ $case['language'] ?? '' }}</div>
                @foreach ($case['history'] ?? [] as $turn)
                    <div class="text muted">{{ $turn['role'] === 'user' ? 'Customer' : 'Shop' }}: {{ $turn['text'] }}</div>
                @endforeach
                <div class="text">{{ AiBenchmarkReport::message($case) }}</div>
                <div class="muted">Expected: {{ $case['expect'] ?? '-' }}</div>
            </td>
            @foreach ($models as $model)
                @php $result = $byCase[$case['id']][$model] ?? null; @endphp
                <td>
                    @if ($result === null)
                        <span class="muted">Not run</span>
                    @else
                        @if ($result['understood'] !== null)
                            <div class="text muted">Understood as: {{ $result['understood'] }}</div>
                        @endif
                        @if ($result['error'] !== null)
                            <div class="error">{{ $result['error'] }}</div>
                        @endif
                        <div class="text">{{ $result['answer'] }}</div>
                        <div class="muted">${{ $result['cost_usd'] ?? 'unknown' }} · {{ $result['latency_ms'] }} ms</div>
                    @endif
                </td>
            @endforeach
        </tr>
    @endforeach
</table>
</body>
</html>
