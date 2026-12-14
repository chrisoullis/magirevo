@if ($sandbox){{ __('newsletter.sandbox') }}

@endif
My Kitchen
{{ $edition['copy']['subject'] ?? __('newsletter.title') }}

{{ $edition['copy']['intro'] ?? '' }}

@foreach ($edition['items'] as $item)
{{ $item['title'] }}
{{ $item['excerpt'] }}
{{ $item['url'] }}

@endforeach
{{ $edition['copy']['outro'] ?? '' }}

@if ($unsubscribe){{ __('newsletter.unsubscribe') }}
{{ $unsubscribe }}

@endif
{{ config('newsletter.sender_details') }}
