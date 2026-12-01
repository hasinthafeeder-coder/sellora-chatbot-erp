@props([
    'action',
    'filters' => [],
    'range' => null,
    'showPerPage' => false,
])

@php
    use App\Domain\Analytics\Support\AnalyticsDateRange;

    $preset = $filters['preset'] ?? ($range['preset'] ?? AnalyticsDateRange::PRESET_LAST_7_DAYS);
    $from = $filters['from'] ?? ($range['from_date'] ?? '');
    $to = $filters['to'] ?? ($range['to_date'] ?? '');
@endphp

<form method="get" action="{{ $action }}" class="space-y-4" aria-label="Analytics date filter">
    <div class="flex flex-col gap-4 lg:flex-row lg:items-end lg:justify-between">
        <div class="grid flex-1 gap-3 sm:grid-cols-2 lg:grid-cols-4">
            <x-forms.form-field label="Period" html-for="analytics-preset">
                <x-forms.select id="analytics-preset" name="preset">
                    @foreach (AnalyticsDateRange::presets() as $option)
                        <option value="{{ $option }}" @selected($preset === $option)>
                            {{ AnalyticsDateRange::presetLabel($option) }}
                        </option>
                    @endforeach
                </x-forms.select>
            </x-forms.form-field>

            <x-forms.form-field label="From" html-for="analytics-from" helper-text="Required for custom range">
                <x-forms.input
                    id="analytics-from"
                    type="date"
                    name="from"
                    :value="$from"
                />
            </x-forms.form-field>

            <x-forms.form-field
                label="To"
                html-for="analytics-to"
                helper-text="Max {{ AnalyticsDateRange::MAX_CUSTOM_DAYS }} days"
            >
                <x-forms.input
                    id="analytics-to"
                    type="date"
                    name="to"
                    :value="$to"
                />
            </x-forms.form-field>

            @if ($showPerPage)
                <x-forms.form-field label="Rows per page" html-for="analytics-per-page">
                    <x-forms.select id="analytics-per-page" name="per_page">
                        @foreach ([10, 20, 50] as $size)
                            <option value="{{ $size }}" @selected((int) request('per_page', 20) === $size)>
                                {{ $size }}
                            </option>
                        @endforeach
                    </x-forms.select>
                </x-forms.form-field>
            @endif
        </div>

        <div class="flex flex-wrap gap-2">
            <x-ui.button type="submit">
                Apply filters
            </x-ui.button>
            <x-ui.button variant="secondary" href="{{ $action }}">
                Reset
            </x-ui.button>
        </div>
    </div>

    @if ($range)
        <p class="text-helper">
            Showing period: <span class="font-medium text-foreground">{{ $range['label'] }}</span>
        </p>
    @endif

    @error('preset')
        <p class="text-sm text-danger" role="alert">{{ $message }}</p>
    @enderror
    @error('from')
        <p class="text-sm text-danger" role="alert">{{ $message }}</p>
    @enderror
    @error('to')
        <p class="text-sm text-danger" role="alert">{{ $message }}</p>
    @enderror
</form>
