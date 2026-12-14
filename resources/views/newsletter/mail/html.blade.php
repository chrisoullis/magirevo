<!doctype html>
<html lang="{{ $language }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $edition['copy']['subject'] ?? __('newsletter.title') }}</title>
</head>
<body style="margin:0;background:#faf9f6;color:#20271e;font:16px/1.6 sans-serif">
    @if (filled($edition['copy']['preheader'] ?? null))<span style="display:none;max-height:0;overflow:hidden">{{ $edition['copy']['preheader'] }}</span>@endif
    <main style="max-width:640px;margin:auto;padding:24px">
        @if ($sandbox)<p>{{ __('newsletter.sandbox') }}</p>@endif
        <p>My Kitchen</p>
        <h1 style="color:#33472c">{{ $edition['copy']['subject'] ?? __('newsletter.title') }}</h1>
        @if (filled($edition['copy']['intro'] ?? null))<p style="white-space:pre-line">{{ $edition['copy']['intro'] }}</p>@endif
        @foreach ($edition['items'] as $item)
            <section style="border-top:1px solid #d1d6c6;margin-top:24px">
                <h2><a href="{{ $item['url'] }}" style="color:#33472c">{{ $item['title'] }}</a></h2>
                @if (isset($item['image']))<img src="{{ $item['image'] }}" alt="{{ $item['alt'] }}" style="max-width:100%;height:auto">@endif
                <p>{{ $item['excerpt'] }}</p>
            </section>
        @endforeach
        @if (filled($edition['copy']['outro'] ?? null))<p style="white-space:pre-line">{{ $edition['copy']['outro'] }}</p>@endif
        <footer style="border-top:1px solid #d1d6c6;margin-top:24px">
            @if ($unsubscribe)<p><a href="{{ $unsubscribe }}">{{ __('newsletter.unsubscribe') }}</a></p>@endif
            @if (filled(config('newsletter.sender_details')))<p>{{ config('newsletter.sender_details') }}</p>@endif
        </footer>
    </main>
</body>
</html>
