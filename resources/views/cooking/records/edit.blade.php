@extends('layouts.app')
@section('title', __('cooking.edit_record') . ' | ' . $recipe->displayTranslation($locale)?->title)
@section('robots', 'noindex, nofollow, noarchive')
@section('content')
<article class="cooking-record-form home-container">
    <header class="form-header">
        <span class="home-eyebrow">{{ __('cooking.edit_record') }}</span>
        <h1>{{ $recipe->displayTranslation($locale)?->title }}</h1>
        <p>{{ __('cooking.record_description_edit') }}</p>
    </header>

    <form method="POST" action="{{ route('cooking-records.update', ['locale' => $locale, 'record' => $record->id], false) }}" class="cooking-record-form__form">
        @csrf
        @method('PATCH')

        <fieldset>
            <legend>{{ __('cooking.record_details') }}</legend>

            @if ($errors->has('error'))
                <div class="form-error" role="alert">
                    {{ $errors->first('error') }}
                </div>
            @endif

            <div class="form-group">
                <label for="cooked_at">{{ __('cooking.cooked_on') }} <span aria-label="required">*</span></label>
                <input 
                    type="date" 
                    id="cooked_at" 
                    name="cooked_at" 
                    value="{{ old('cooked_at', $record->cooked_at->toDateString()) }}"
                    required
                    @class(['form-control', 'is-invalid' => $errors->has('cooked_at')])
                />
                @if ($errors->has('cooked_at'))
                    <span class="form-error">{{ $errors->first('cooked_at') }}</span>
                @endif
            </div>

            <div class="form-group">
                <fieldset>
                    <legend>{{ __('cooking.personal_outcome') }}</legend>
                    <div class="form-radio-group">
                        @foreach (range(1, 5) as $rating)
                            <div>
                                <input 
                                    type="radio" 
                                    id="rating-{{ $rating }}" 
                                    name="personal_result_rating" 
                                    value="{{ $rating }}"
                                    @checked(old('personal_result_rating', $record->personal_result_rating) == $rating)
                                />
                                <label for="rating-{{ $rating }}">
                                    {{ __('cooking.personal_outcome_' . $rating) }}
                                </label>
                            </div>
                        @endforeach
                    </div>
                    @if ($errors->has('personal_result_rating'))
                        <span class="form-error">{{ $errors->first('personal_result_rating') }}</span>
                    @endif
                </fieldset>
            </div>

            <div class="form-group">
                <label for="servings_prepared">{{ __('cooking.servings') }}</label>
                <input 
                    type="number" 
                    id="servings_prepared" 
                    name="servings_prepared" 
                    step="0.01"
                    min="0.01"
                    max="1000"
                    value="{{ old('servings_prepared', $record->servings_prepared) }}"
                    @class(['form-control', 'is-invalid' => $errors->has('servings_prepared')])
                />
                @if ($errors->has('servings_prepared'))
                    <span class="form-error">{{ $errors->first('servings_prepared') }}</span>
                @endif
            </div>

            <div class="form-group">
                <label for="private_note">{{ __('cooking.private_note') }}</label>
                <textarea 
                    id="private_note" 
                    name="private_note" 
                    maxlength="1000"
                    rows="4"
                    @class(['form-control', 'is-invalid' => $errors->has('private_note')])
                >{{ old('private_note', $record->private_note) }}</textarea>
                @if ($errors->has('private_note'))
                    <span class="form-error">{{ $errors->first('private_note') }}</span>
                @endif
                <small>{{ __('cooking.private_note_help') }}</small>
            </div>
        </fieldset>

        <div class="form-actions">
            <button type="submit" class="button button-dark">
                {{ __('cooking.update_record') }}
            </button>
            <a href="{{ route('recipes.show', ['locale' => $locale, 'slug' => $recipe->slug], false) }}" class="button">
                {{ __('cooking.cancel') }}
            </a>
            <form method="POST" action="{{ route('cooking-records.destroy', ['locale' => $locale, 'record' => $record->id], false) }}" class="form-delete-inline">
                @csrf
                @method('DELETE')
                <button type="submit" class="button button-danger" onclick="return confirm('{{ __('cooking.are_you_sure_delete') }}')">
                    {{ __('cooking.delete_record') }}
                </button>
            </form>
        </div>
    </form>
</article>
@endsection
