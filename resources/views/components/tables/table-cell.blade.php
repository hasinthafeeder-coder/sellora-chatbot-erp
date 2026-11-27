@props([
    'header' => false,
])

@if ($header)
    <th {{ $attributes->class(['text-table px-4 py-3 font-semibold tracking-wide whitespace-nowrap text-muted uppercase']) }}>
        {{ $slot }}
    </th>
@else
    <td {{ $attributes->class(['text-table px-4 py-3.5 align-middle']) }}>
        {{ $slot }}
    </td>
@endif
