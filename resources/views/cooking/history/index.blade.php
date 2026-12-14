@extends('layouts.app')

@section('title', __('cooking.cooking_history'))

@section('content')
<div class="min-h-screen bg-gray-50 dark:bg-gray-900 py-8">
    <div class="container mx-auto px-4 max-w-6xl">
        <!-- Header -->
        <div class="mb-8">
            <h1 class="text-3xl font-bold text-gray-900 dark:text-white mb-2">
                {{ __('cooking.cooking_history') }}
            </h1>
            <p class="text-gray-600 dark:text-gray-400">
                {{ __('cooking.record_description_edit') }}
            </p>
        </div>

        <!-- Stats Cards -->
        <div class="grid grid-cols-1 md:grid-cols-3 gap-4 mb-8">
            <div class="bg-white dark:bg-gray-800 rounded-lg shadow p-6">
                <div class="text-3xl font-bold text-blue-600 dark:text-blue-400">
                    {{ $stats['total_times_cooked'] }}
                </div>
                <div class="text-gray-600 dark:text-gray-400 text-sm mt-1">
                    {{ __('cooking.times_cooked') }}
                </div>
            </div>
            <div class="bg-white dark:bg-gray-800 rounded-lg shadow p-6">
                <div class="text-3xl font-bold text-green-600 dark:text-green-400">
                    {{ $stats['total_recipes_cooked'] }}
                </div>
                <div class="text-gray-600 dark:text-gray-400 text-sm mt-1">
                    {{ __('cooking.recipes_cooked') ?? 'Recipes cooked' }}
                </div>
            </div>
            <div class="bg-white dark:bg-gray-800 rounded-lg shadow p-6">
                <div class="text-3xl font-bold text-orange-600 dark:text-orange-400">
                    {{ $stats['this_month'] }}
                </div>
                <div class="text-gray-600 dark:text-gray-400 text-sm mt-1">
                    {{ __('cooking.this_month') ?? 'This month' }}
                </div>
            </div>
        </div>

        <!-- Filters -->
        <div class="bg-white dark:bg-gray-800 rounded-lg shadow mb-8 p-6">
            <form method="GET" action="{{ route('cooking-history.index', ['locale' => $locale]) }}" class="grid grid-cols-1 md:grid-cols-5 gap-4">
                <!-- Recipe Filter -->
                <div>
                    <label class="block text-sm font-medium text-gray-700 dark:text-gray-300 mb-2">
                        {{ __('cooking.recipe') ?? 'Recipe' }}
                    </label>
                    <select name="recipe_id" class="w-full px-3 py-2 border border-gray-300 dark:border-gray-600 rounded-md bg-white dark:bg-gray-700 text-gray-900 dark:text-white text-sm">
                        <option value="">{{ __('cooking.all_recipes') ?? 'All recipes' }}</option>
                        @foreach ($recipesForFilter as $recipe)
                            <option value="{{ $recipe->id }}" @selected(request('recipe_id') == $recipe->id)>
                                {{ $recipe->name }}
                            </option>
                        @endforeach
                    </select>
                </div>

                <!-- Rating Filter -->
                <div>
                    <label class="block text-sm font-medium text-gray-700 dark:text-gray-300 mb-2">
                        {{ __('cooking.personal_outcome') }}
                    </label>
                    <select name="rating" class="w-full px-3 py-2 border border-gray-300 dark:border-gray-600 rounded-md bg-white dark:bg-gray-700 text-gray-900 dark:text-white text-sm">
                        <option value="">{{ __('cooking.all_ratings') ?? 'All ratings' }}</option>
                        @for ($i = 1; $i <= 5; $i++)
                            <option value="{{ $i }}" @selected(request('rating') == $i)>
                                {{ __("cooking.personal_outcome_$i") }}
                            </option>
                        @endfor
                    </select>
                </div>

                <!-- Date From -->
                <div>
                    <label class="block text-sm font-medium text-gray-700 dark:text-gray-300 mb-2">
                        {{ __('cooking.from_date') ?? 'From date' }}
                    </label>
                    <input type="date" name="date_from" value="{{ request('date_from') }}" 
                        class="w-full px-3 py-2 border border-gray-300 dark:border-gray-600 rounded-md bg-white dark:bg-gray-700 text-gray-900 dark:text-white text-sm">
                </div>

                <!-- Date To -->
                <div>
                    <label class="block text-sm font-medium text-gray-700 dark:text-gray-300 mb-2">
                        {{ __('cooking.to_date') ?? 'To date' }}
                    </label>
                    <input type="date" name="date_to" value="{{ request('date_to') }}" 
                        class="w-full px-3 py-2 border border-gray-300 dark:border-gray-600 rounded-md bg-white dark:bg-gray-700 text-gray-900 dark:text-white text-sm">
                </div>

                <!-- Filter Button -->
                <div class="flex items-end">
                    <button type="submit" class="w-full px-4 py-2 bg-blue-600 hover:bg-blue-700 text-white rounded-md text-sm font-medium transition-colors">
                        {{ __('cooking.filter') ?? 'Filter' }}
                    </button>
                </div>
            </form>
        </div>

        <!-- Records Table -->
        @if ($records->count())
            <div class="bg-white dark:bg-gray-800 rounded-lg shadow overflow-hidden">
                <div class="overflow-x-auto">
                    <table class="w-full">
                        <thead class="bg-gray-50 dark:bg-gray-700 border-b border-gray-200 dark:border-gray-600">
                            <tr>
                                <th class="px-6 py-3 text-left text-xs font-medium text-gray-700 dark:text-gray-300 uppercase tracking-wider">
                                    {{ __('cooking.recipe') ?? 'Recipe' }}
                                </th>
                                <th class="px-6 py-3 text-left text-xs font-medium text-gray-700 dark:text-gray-300 uppercase tracking-wider">
                                    {{ __('cooking.cooked_on') }}
                                </th>
                                <th class="px-6 py-3 text-left text-xs font-medium text-gray-700 dark:text-gray-300 uppercase tracking-wider">
                                    {{ __('cooking.personal_outcome') }}
                                </th>
                                <th class="px-6 py-3 text-left text-xs font-medium text-gray-700 dark:text-gray-300 uppercase tracking-wider">
                                    {{ __('cooking.servings') ?? 'Servings' }}
                                </th>
                                <th class="px-6 py-3 text-left text-xs font-medium text-gray-700 dark:text-gray-300 uppercase tracking-wider">
                                    {{ __('cooking.actions') ?? 'Actions' }}
                                </th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-200 dark:divide-gray-700">
                            @foreach ($records as $record)
                                <tr class="hover:bg-gray-50 dark:hover:bg-gray-700 transition-colors">
                                    <!-- Recipe Name -->
                                    <td class="px-6 py-4 text-sm">
                                        <div class="font-medium text-gray-900 dark:text-white">
                                            <a href="{{ route('recipes.show', ['locale' => $locale, 'slug' => $record->recipe->slug]) }}" class="text-blue-600 dark:text-blue-400 hover:underline">
                                                {{ $record->recipe->name }}
                                            </a>
                                        </div>
                                        <div class="text-xs text-gray-500 dark:text-gray-400 mt-1">
                                            {{ $record->revision->version ?? 'v1' }}
                                        </div>
                                    </td>

                                    <!-- Cooked Date -->
                                    <td class="px-6 py-4 text-sm text-gray-600 dark:text-gray-400">
                                        {{ $record->cooked_at->format('M d, Y') }}
                                    </td>

                                    <!-- Rating -->
                                    <td class="px-6 py-4 text-sm">
                                        @if ($record->personal_result_rating)
                                            <div class="flex items-center gap-1">
                                                @for ($i = 1; $i <= 5; $i++)
                                                    @if ($i <= $record->personal_result_rating)
                                                        <span class="text-yellow-400">★</span>
                                                    @else
                                                        <span class="text-gray-300 dark:text-gray-600">★</span>
                                                    @endif
                                                @endfor
                                            </div>
                                        @else
                                            <span class="text-gray-400 dark:text-gray-500 text-sm">-</span>
                                        @endif
                                    </td>

                                    <!-- Servings -->
                                    <td class="px-6 py-4 text-sm text-gray-600 dark:text-gray-400">
                                        {{ $record->servings_prepared ? number_format($record->servings_prepared, 2) : '-' }}
                                    </td>

                                    <!-- Actions -->
                                    <td class="px-6 py-4 text-sm space-x-2">
                                        <a href="{{ route('cooking-history.show', ['locale' => $locale, 'record' => $record->id]) }}" class="text-blue-600 dark:text-blue-400 hover:underline">
                                            {{ __('cooking.view') ?? 'View' }}
                                        </a>
                                        <a href="{{ route('cooking-history.edit', ['locale' => $locale, 'record' => $record->id]) }}" class="text-blue-600 dark:text-blue-400 hover:underline">
                                            {{ __('cooking.edit_record') }}
                                        </a>
                                        <form method="POST" action="{{ route('cooking-history.cook-again', ['locale' => $locale, 'record' => $record->id]) }}" class="inline">
                                            @csrf
                                            <button type="submit" class="text-green-600 dark:text-green-400 hover:underline" title="{{ __('cooking.cook_again') }}">
                                                {{ __('cooking.cook_again') }}
                                            </button>
                                        </form>
                                        <form method="POST" action="{{ route('cooking-history.destroy', ['locale' => $locale, 'record' => $record->id]) }}" class="inline" onsubmit="return confirm('{{ __('cooking.are_you_sure_delete') }}')">
                                            @csrf
                                            @method('DELETE')
                                            <button type="submit" class="text-red-600 dark:text-red-400 hover:underline">
                                                {{ __('cooking.delete_record') }}
                                            </button>
                                        </form>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>

                <!-- Pagination -->
                <div class="bg-white dark:bg-gray-800 px-6 py-4 border-t border-gray-200 dark:border-gray-700">
                    {{ $records->links() }}
                </div>
            </div>
        @else
            <div class="bg-white dark:bg-gray-800 rounded-lg shadow p-12 text-center">
                <div class="text-gray-500 dark:text-gray-400 mb-4">
                    <svg class="mx-auto h-12 w-12 opacity-50" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2M9 5a2 2 0 002 2h2a2 2 0 002-2M9 5a2 2 0 012-2h2a2 2 0 012 2" />
                    </svg>
                </div>
                <p class="text-lg font-medium text-gray-900 dark:text-white mb-2">
                    {{ __('cooking.no_cooking_history') }}
                </p>
                <a href="{{ route('recipes.show', ['locale' => $locale, 'slug' => 'featured-recipe']) }}" class="inline-block mt-4 px-4 py-2 bg-blue-600 hover:bg-blue-700 text-white rounded-md text-sm font-medium transition-colors">
                    {{ __('cooking.start_cooking') ?? 'Start cooking' }}
                </a>
            </div>
        @endif
    </div>
</div>
@endsection
