{{-- The entries of one pending change of the Lunar catalogue: what the shop holds now next to what the assistant proposed. $record comes from CataloguePendingChanges. --}}
<div style="display: grid; gap: 1rem;">
    @foreach ($record['entries'] as $entry)
        <x-filament::section :heading="$entry['label']" compact>
            <div style="display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 1rem;">
                <div>
                    <div style="font-weight: 600; margin-bottom: 0.25rem;">{{ $entry['now_label'] }}</div>
                    <div style="white-space: pre-wrap; word-break: break-word;">{{ $entry['now'] }}</div>
                </div>
                <div>
                    <div style="font-weight: 600; margin-bottom: 0.25rem;">{{ __('ai-connector-catalogue.page.proposed') }}</div>
                    <div style="white-space: pre-wrap; word-break: break-word;">{{ $entry['to'] }}</div>
                </div>
            </div>
            @if ($entry['stale'])
                <div style="margin-top: 0.75rem;">
                    <x-filament::badge color="danger">{{ __('ai-connector-catalogue.page.changed_since') }}</x-filament::badge>
                    <div style="margin-top: 0.5rem; white-space: pre-wrap; word-break: break-word;"><strong>{{ __('ai-connector-catalogue.page.assistant_saw') }}:</strong> {{ $entry['from'] }}</div>
                </div>
            @endif
            <div style="margin-top: 0.75rem; opacity: 0.7;">{{ $entry['by'] }}</div>
        </x-filament::section>
    @endforeach
</div>
