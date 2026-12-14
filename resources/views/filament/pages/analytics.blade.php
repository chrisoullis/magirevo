<x-filament-panels::page>
    <p>{{ __('analytics.timezone') }}</p>
    <p>{{ __('analytics.limitations') }}</p>
    <div class="flex flex-wrap gap-3">
        @foreach ([7, 30, 90] as $days)<x-filament::button wire:click="range({{ $days }})">{{ $days }} {{ __('analytics.days') }}</x-filament::button>@endforeach
    </div>
    <form wire:submit="applyDates" class="flex flex-wrap gap-3">
        <label>{{ __('analytics.from') }} <input type="date" wire:model="from"></label>
        <label>{{ __('analytics.to') }} <input type="date" wire:model="to"></label>
        <x-filament::button type="submit">{{ __('analytics.apply') }}</x-filament::button>
        @error('from')<p role="alert">{{ $message }}</p>@enderror @error('to')<p role="alert">{{ $message }}</p>@enderror
    </form>
    @if (auth()->user()->can(\App\Support\AppPermissions::ANALYTICS_EXPORT))
        <a href="{{ route('analytics.export', ['locale' => app()->getLocale(), 'from' => $reportFrom, 'to' => $reportTo]) }}">{{ __('analytics.export') }}</a>
    @endif
    <x-filament::section :heading="__('analytics.share_actions')">
        <p class="text-3xl">{{ $report['share_actions'] ?? __('analytics.suppressed') }}</p>
        <div class="grid gap-4 sm:grid-cols-3">
        @foreach (['recipe_share_copy_success', 'recipe_native_share_resolved', 'recipe_share_internal_created', 'weekly_plan_share_link_created', 'weekly_plan_share_link_opened_authorized'] as $code)
            <div><p>{{ __('analytics.metrics.'.$code) }}</p><strong>{{ $report['totals'][$code] ?? __('analytics.suppressed') }}</strong></div>
        @endforeach
        </div>
    </x-filament::section>
    <x-filament::section :heading="__('analytics.daily_trend')">
        <div role="img" aria-label="{{ __('analytics.daily_trend') }}">
        @foreach ($report['trend'] as $date => $count)
            <div class="flex gap-3"><span>{{ $date }}</span><meter min="0" max="{{ max(1, ...array_values($report['trend'])) }}" value="{{ $count ?? 0 }}">{{ $count }}</meter><span>{{ $count ?? __('analytics.suppressed') }}</span></div>
        @endforeach
        </div>
    </x-filament::section>
    <x-filament::section :heading="__('analytics.methods')">
        @forelse ($report['methods'] as $method => $count)<p>{{ __('analytics.method_labels.'.$method) }}: {{ $count ?? __('analytics.suppressed') }}</p>@empty<p>{{ __('analytics.empty') }}</p>@endforelse
    </x-filament::section>
    <x-filament::section :heading="__('analytics.top_public')">
        <table class="w-full"><thead><tr><th>{{ __('analytics.recipe') }}</th><th>{{ __('analytics.share_actions') }}</th><th>{{ __('analytics.metrics.recipe_view') }}</th><th>{{ __('analytics.current_saves') }}</th></tr></thead><tbody>
        @forelse ($report['top'] as $recipe)<tr><td><a href="{{ $recipe['url'] }}">{{ $recipe['title'] }}</a></td><td>{{ $recipe['shares'] }}</td><td>{{ $recipe['views'] }}</td><td>{{ $recipe['saves'] }}</td></tr>@empty<tr><td colspan="4">{{ __('analytics.empty') }}</td></tr>@endforelse
        </tbody></table>
    </x-filament::section>
    <x-filament::section :heading="__('analytics.weekly_usage')">
        @forelse ($report['weekly'] as $row)<p>{{ $row['date'] }} · {{ __('analytics.metrics.'.$row['code']) }} · {{ __('analytics.method_labels.'.$row['method']) }}: {{ $row['count'] ?? __('analytics.suppressed') }}</p>@empty<p>{{ __('analytics.empty') }}</p>@endforelse
    </x-filament::section>
    <x-filament::section :heading="__('analytics.discovery_rates')">
        <p>{{ __('analytics.search_zero_rate') }}: {{ $report['search_zero_rate'] === null ? __('analytics.suppressed') : $report['search_zero_rate'].'%' }}</p>
        <p>{{ __('analytics.cook_zero_rate') }}: {{ $report['cook_zero_rate'] === null ? __('analytics.suppressed') : $report['cook_zero_rate'].'%' }}</p>
    </x-filament::section>
    <x-filament::section :heading="__('analytics.top_views')">
        @forelse ($report['view_top'] as $row)<p><a href="{{ $row['url'] }}">{{ $row['title'] }}</a>: {{ $row['views'] }}</p>@empty<p>{{ __('analytics.empty') }}</p>@endforelse
    </x-filament::section>
    <x-filament::section :heading="__('analytics.contributors')">
        <table class="w-full"><thead><tr><th>{{ __('analytics.contributor') }}</th><th>{{ __('analytics.published') }}</th><th>{{ __('analytics.metrics.recipe_view') }}</th><th>{{ __('analytics.share_actions') }}</th></tr></thead><tbody>
        @forelse ($report['contributors'] as $row)<tr><td>{{ $row['name'] }}</td><td>{{ $row['published'] }}</td><td>{{ $row['views'] }}</td><td>{{ $row['shares'] }}</td></tr>@empty<tr><td>{{ __('analytics.empty') }}</td></tr>@endforelse
        </tbody></table>
    </x-filament::section>
    <x-filament::section :heading="__('analytics.encyclopedia')">
        @forelse ($report['ingredients'] as $row)<p>{{ $row['name'] }}: {{ $row['count'] }}</p>@empty<p>{{ __('analytics.empty') }}</p>@endforelse
    </x-filament::section>
    <x-filament::section :heading="__('analytics.feature_trend')">
        <label>{{ __('analytics.metric') }} <select wire:model.live="trendMetric">@foreach (array_keys($report['totals']) as $code)<option value="{{ $code }}">{{ __('analytics.metrics.'.$code) }}</option>@endforeach</select></label>
        <table class="w-full"><tbody>@foreach ($featureTrend as $date => $count)<tr><td>{{ $date }}</td><td><meter min="0" max="{{ max(1, ...array_values($featureTrend)) }}" value="{{ $count ?? 0 }}">{{ $count }}</meter></td><td>{{ $count ?? __('analytics.suppressed') }}</td></tr>@endforeach</tbody></table>
    </x-filament::section>
    <x-filament::section :heading="__('analytics.all_metrics')">
        @foreach ($report['totals'] as $code => $count)<p>{{ __('analytics.metrics.'.$code) }}: {{ $count ?? __('analytics.suppressed') }}</p>@endforeach
    </x-filament::section>
    @if (config('analytics.enabled') && config('analytics.product_enabled'))
        <x-filament::section :heading="__('analytics.editorial_activity')">
            @forelse ($report['editorial'] as $row)
                <p>
                    @if ($row['url'])<a href="{{ $row['url'] }}">{{ $row['title'] }}</a>@else{{ $row['title'] }}@endif
                    · {{ strtoupper($row['locale']) }}@if($row['topic']) · {{ $row['topic'] }}@endif
                    · {{ __('analytics.metrics.'.$row['code']) }} · {{ $row['count'] }}
                </p>
            @empty
                <p>{{ __('analytics.empty') }}</p>
            @endforelse
        </x-filament::section>
        <x-filament::section :heading="__('analytics.newsletter_activity')">
            <p>{{ __('analytics.newsletter_submission_note') }}</p>
            @forelse ($report['campaigns'] as $row)
                <p>{{ $row->name }} · {{ strtoupper($row->locale) }} · {{ __('analytics.newsletter_delivery.'.$row->status) }} · {{ $row->count }}</p>
            @empty
                <p>{{ __('analytics.empty') }}</p>
            @endforelse
        </x-filament::section>
    @endif
</x-filament-panels::page>
