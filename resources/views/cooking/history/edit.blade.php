@extends('layouts.app')

@section('title', __('cooking.edit_record'))

@section('content')
<div class="min-h-screen bg-gray-50 dark:bg-gray-900 py-8">
    <div class="container mx-auto px-4 max-w-2xl">
        <!-- Header -->
        <div class="mb-8">
            <a href="{{ route('cooking-history.index', ['locale' => $locale]) }}" class="text-blue-600 dark:text-blue-400 hover:underline mb-4 inline-block">
                ← {{ __('cooking.back_to_history') ?? 'Back to history' }}
            </a>
            <h1 class="text-3xl font-bold text-gray-900 dark:text-white mb-2">
                {{ __('cooking.edit_record') }}
            </h1>
            <p class="text-gray-600 dark:text-gray-400">
                {{ $record->recipe->name }}
            </p>
        </div>

        <!-- Edit Form -->
        <div class="bg-white dark:bg-gray-800 rounded-lg shadow p-8">
            <form method="POST" action="{{ route('cooking-history.update', ['locale' => $locale, 'record' => $record->id]) }}" class="space-y-6">
                @csrf
                @method('PATCH')

                <!-- Cooked Date -->
                <div>
                    <label for="cooked_at" class="block text-sm font-medium text-gray-700 dark:text-gray-300 mb-2">
                        {{ __('cooking.cooked_on') }} <span class="text-red-500">*</span>
                    </label>
                    <input type="date" id="cooked_at" name="cooked_at" 
                        value="{{ $record->cooked_at->format('Y-m-d') }}" 
                        class="w-full px-4 py-2 border border-gray-300 dark:border-gray-600 rounded-lg bg-white dark:bg-gray-700 text-gray-900 dark:text-white focus:ring-2 focus:ring-blue-500 dark:focus:ring-blue-400 focus:border-transparent"
                        required>
                    @error('cooked_at')
                        <p class="text-red-500 text-sm mt-2">{{ $message }}</p>
                    @enderror
                </div>

                <!-- Servings Prepared -->
                <div>
                    <label for="servings_prepared" class="block text-sm font-medium text-gray-700 dark:text-gray-300 mb-2">
                        {{ __('cooking.servings') ?? 'Servings' }}
                    </label>
                    <input type="number" id="servings_prepared" name="servings_prepared" 
                        value="{{ old('servings_prepared', $record->servings_prepared) }}"
                        min="0.01" step="0.01" 
                        class="w-full px-4 py-2 border border-gray-300 dark:border-gray-600 rounded-lg bg-white dark:bg-gray-700 text-gray-900 dark:text-white focus:ring-2 focus:ring-blue-500 dark:focus:ring-blue-400 focus:border-transparent"
                        placeholder="e.g., 2.5">
                    <p class="text-gray-500 dark:text-gray-400 text-xs mt-1">
                        {{ __('cooking.servings_help') ?? 'Enter decimal numbers (e.g., 1.5 for 1.5 servings)' }}
                    </p>
                    @error('servings_prepared')
                        <p class="text-red-500 text-sm mt-2">{{ $message }}</p>
                    @enderror
                </div>

                <!-- Personal Result Rating -->
                <div>
                    <label class="block text-sm font-medium text-gray-700 dark:text-gray-300 mb-4">
                        {{ __('cooking.personal_outcome') }}
                    </label>
                    <div class="space-y-3">
                        @for ($i = 1; $i <= 5; $i++)
                            <label class="flex items-center cursor-pointer">
                                <input type="radio" name="personal_result_rating" value="{{ $i }}"
                                    @checked(old('personal_result_rating', $record->personal_result_rating) == $i)
                                    class="w-4 h-4 text-yellow-400 cursor-pointer">
                                <span class="ml-3 text-gray-700 dark:text-gray-300">
                                    {{ __("cooking.personal_outcome_$i") }}
                                </span>
                            </label>
                        @endfor
                        <label class="flex items-center cursor-pointer">
                            <input type="radio" name="personal_result_rating" value=""
                                @checked(!old('personal_result_rating', $record->personal_result_rating))
                                class="w-4 h-4 text-gray-300 cursor-pointer">
                            <span class="ml-3 text-gray-700 dark:text-gray-300">
                                {{ __('cooking.no_rating') ?? 'No rating' }}
                            </span>
                        </label>
                    </div>
                    @error('personal_result_rating')
                        <p class="text-red-500 text-sm mt-2">{{ $message }}</p>
                    @enderror
                </div>

                <!-- Private Note -->
                <div>
                    <label for="private_note" class="block text-sm font-medium text-gray-700 dark:text-gray-300 mb-2">
                        {{ __('cooking.private_note') }}
                    </label>
                    <textarea id="private_note" name="private_note" rows="4"
                        class="w-full px-4 py-2 border border-gray-300 dark:border-gray-600 rounded-lg bg-white dark:bg-gray-700 text-gray-900 dark:text-white focus:ring-2 focus:ring-blue-500 dark:focus:ring-blue-400 focus:border-transparent"
                        placeholder="{{ __('cooking.private_note_help') }}">{{ old('private_note', $record->private_note) }}</textarea>
                    <p class="text-gray-500 dark:text-gray-400 text-xs mt-1">
                        {{ __('cooking.private_note_help') }}
                    </p>
                    @error('private_note')
                        <p class="text-red-500 text-sm mt-2">{{ $message }}</p>
                    @enderror
                </div>

                <!-- Recipe Revision Info -->
                <div class="bg-blue-50 dark:bg-blue-900/20 border border-blue-200 dark:border-blue-800 rounded-lg p-4">
                    <p class="text-sm text-gray-700 dark:text-gray-300">
                        <strong>{{ __('cooking.recipe_revision') ?? 'Recipe revision:' }}</strong>
                        {{ $record->revision->version ?? 'v1' }}
                    </p>
                    <p class="text-xs text-gray-600 dark:text-gray-400 mt-1">
                        {{ __('cooking.tied_to_revision') ?? 'This record is tied to this specific recipe version and will not change if the recipe is updated.' }}
                    </p>
                </div>

                <!-- Form Actions -->
                <div class="flex gap-4 pt-6">
                    <button type="submit" class="flex-1 px-6 py-3 bg-blue-600 hover:bg-blue-700 text-white rounded-lg font-medium transition-colors">
                        {{ __('cooking.save_record') }}
                    </button>
                    <a href="{{ route('cooking-history.show', ['locale' => $locale, 'record' => $record->id]) }}" class="flex-1 px-6 py-3 bg-gray-200 dark:bg-gray-700 hover:bg-gray-300 dark:hover:bg-gray-600 text-gray-900 dark:text-white rounded-lg font-medium transition-colors text-center">
                        {{ __('cooking.cancel') }}
                    </a>
                </div>
            </form>
        </div>

        <!-- Delete Section -->
        <div class="mt-8 bg-red-50 dark:bg-red-900/20 border border-red-200 dark:border-red-800 rounded-lg p-6">
            <h2 class="text-lg font-semibold text-red-900 dark:text-red-300 mb-4">
                {{ __('cooking.delete_record') }}
            </h2>
            <p class="text-red-700 dark:text-red-400 text-sm mb-4">
                {{ __('cooking.are_you_sure_delete') }}
            </p>
            <form method="POST" action="{{ route('cooking-history.destroy', ['locale' => $locale, 'record' => $record->id]) }}" onsubmit="return confirm('{{ __('cooking.are_you_sure_delete') }}')">
                @csrf
                @method('DELETE')
                <button type="submit" class="px-6 py-2 bg-red-600 hover:bg-red-700 text-white rounded-lg font-medium transition-colors">
                    {{ __('cooking.delete_record') }}
                </button>
            </form>
        </div>
    </div>
</div>
@endsection
