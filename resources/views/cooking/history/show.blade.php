@extends('layouts.app')

@section('title', __('cooking.cooking_history'))

@section('content')
<div class="min-h-screen bg-gray-50 dark:bg-gray-900 py-8">
    <div class="container mx-auto px-4 max-w-3xl">
        <!-- Header -->
        <div class="mb-8">
            <a href="{{ route('cooking-history.index', ['locale' => $locale]) }}" class="text-blue-600 dark:text-blue-400 hover:underline mb-4 inline-block">
                ← {{ __('cooking.back_to_history') ?? 'Back to history' }}
            </a>
            <h1 class="text-3xl font-bold text-gray-900 dark:text-white mb-2">
                {{ $record->recipe->name }}
            </h1>
            <p class="text-gray-600 dark:text-gray-400">
                {{ __('cooking.cooked_on') }}: {{ $record->cooked_at->format('M d, Y') }}
            </p>
        </div>

        <!-- Record Details -->
        <div class="bg-white dark:bg-gray-800 rounded-lg shadow overflow-hidden mb-8">
            <!-- Recipe Link -->
            <div class="border-b border-gray-200 dark:border-gray-700 p-6">
                <h2 class="text-sm font-medium text-gray-500 dark:text-gray-400 uppercase tracking-wide mb-2">
                    {{ __('cooking.recipe') ?? 'Recipe' }}
                </h2>
                <a href="{{ route('recipes.show', ['locale' => $locale, 'slug' => $record->recipe->slug]) }}" class="text-xl font-semibold text-blue-600 dark:text-blue-400 hover:underline">
                    {{ $record->recipe->name }}
                </a>
                <p class="text-sm text-gray-600 dark:text-gray-400 mt-2">
                    {{ __('cooking.revision') ?? 'Revision' }}: {{ $record->revision->version ?? 'v1' }}
                </p>
            </div>

            <!-- Cooking Session Link (if from cooking mode) -->
            @if ($record->cookingSession)
                <div class="border-b border-gray-200 dark:border-gray-700 p-6">
                    <p class="text-sm text-blue-600 dark:text-blue-400">
                        ✓ {{ __('cooking.recorded_from_session') ?? 'Recorded from cooking session' }}
                    </p>
                </div>
            @endif

            <!-- Rating -->
            <div class="border-b border-gray-200 dark:border-gray-700 p-6">
                <h2 class="text-sm font-medium text-gray-500 dark:text-gray-400 uppercase tracking-wide mb-3">
                    {{ __('cooking.personal_outcome') }}
                </h2>
                @if ($record->personal_result_rating)
                    <div class="flex items-center gap-2">
                        @for ($i = 1; $i <= 5; $i++)
                            @if ($i <= $record->personal_result_rating)
                                <span class="text-3xl text-yellow-400">★</span>
                            @else
                                <span class="text-3xl text-gray-300 dark:text-gray-600">★</span>
                            @endif
                        @endfor
                        <span class="ml-2 text-gray-700 dark:text-gray-300">
                            {{ __("cooking.personal_outcome_{$record->personal_result_rating}") }}
                        </span>
                    </div>
                @else
                    <p class="text-gray-500 dark:text-gray-400">{{ __('cooking.not_rated') ?? 'Not rated' }}</p>
                @endif
            </div>

            <!-- Servings -->
            <div class="border-b border-gray-200 dark:border-gray-700 p-6">
                <h2 class="text-sm font-medium text-gray-500 dark:text-gray-400 uppercase tracking-wide mb-2">
                    {{ __('cooking.servings') ?? 'Servings' }}
                </h2>
                <p class="text-lg font-medium text-gray-900 dark:text-white">
                    {{ $record->servings_prepared ? number_format($record->servings_prepared, 2) : __('cooking.not_recorded') ?? 'Not recorded' }}
                </p>
            </div>

            <!-- Private Note -->
            @if ($record->private_note)
                <div class="border-b border-gray-200 dark:border-gray-700 p-6">
                    <h2 class="text-sm font-medium text-gray-500 dark:text-gray-400 uppercase tracking-wide mb-3">
                        {{ __('cooking.private_note') }}
                    </h2>
                    <p class="text-gray-700 dark:text-gray-300 whitespace-pre-wrap">
                        {{ $record->private_note }}
                    </p>
                    <p class="text-xs text-gray-500 dark:text-gray-500 mt-3">
                        {{ __('cooking.private_note_help') }}
                    </p>
                </div>
            @endif

            <!-- Timestamps -->
            <div class="p-6 bg-gray-50 dark:bg-gray-700/50">
                <div class="grid grid-cols-2 gap-6">
                    <div>
                        <p class="text-xs text-gray-500 dark:text-gray-400 uppercase tracking-wide mb-1">
                            {{ __('cooking.created') ?? 'Created' }}
                        </p>
                        <p class="text-sm text-gray-700 dark:text-gray-300">
                            {{ $record->created_at->format('M d, Y \a\t H:i') }}
                        </p>
                    </div>
                    <div>
                        <p class="text-xs text-gray-500 dark:text-gray-400 uppercase tracking-wide mb-1">
                            {{ __('cooking.last_updated') ?? 'Last updated' }}
                        </p>
                        <p class="text-sm text-gray-700 dark:text-gray-300">
                            {{ $record->updated_at->format('M d, Y \a\t H:i') }}
                        </p>
                    </div>
                </div>
            </div>
        </div>

        <!-- Action Buttons -->
        <div class="flex gap-4 flex-wrap">
            <a href="{{ route('cooking-history.edit', ['locale' => $locale, 'record' => $record->id]) }}" class="flex-1 min-w-max px-6 py-3 bg-blue-600 hover:bg-blue-700 text-white rounded-lg font-medium transition-colors text-center">
                {{ __('cooking.edit_record') }}
            </a>
            <form method="POST" action="{{ route('cooking-history.cook-again', ['locale' => $locale, 'record' => $record->id]) }}" class="flex-1 min-w-max">
                @csrf
                <button type="submit" class="w-full px-6 py-3 bg-green-600 hover:bg-green-700 text-white rounded-lg font-medium transition-colors">
                    {{ __('cooking.cook_again') }}
                </button>
            </form>
            <form method="POST" action="{{ route('cooking-history.destroy', ['locale' => $locale, 'record' => $record->id]) }}" class="flex-1 min-w-max" onsubmit="return confirm('{{ __('cooking.are_you_sure_delete') }}')">
                @csrf
                @method('DELETE')
                <button type="submit" class="w-full px-6 py-3 bg-red-600 hover:bg-red-700 text-white rounded-lg font-medium transition-colors">
                    {{ __('cooking.delete_record') }}
                </button>
            </form>
        </div>
    </div>
</div>
@endsection
