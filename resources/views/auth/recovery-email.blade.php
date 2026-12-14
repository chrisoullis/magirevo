<label for="email">{{ __('passwords.email') }}</label>
<input id="email" name="email" type="email" value="{{ is_string(old('email')) ? old('email') : '' }}" autocomplete="email" maxlength="255" required
    @error('email') aria-invalid="true" aria-describedby="email-error" @enderror>
@error('email')<p id="email-error" class="field-error" role="alert">{{ $message }}</p>@enderror
