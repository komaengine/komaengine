<div>
    <label for="koma-ad-name" class="{{ $label }}">Name</label>
    <input id="koma-ad-name" type="text" wire:model="name" maxlength="100" autocomplete="off" aria-invalid="{{ $errors->has('name') ? 'true' : 'false' }}" aria-describedby="koma-ad-name-help koma-ad-name-error" class="{{ $input }}">
    <p id="koma-ad-name-help" class="{{ $help }}">Only for you. Readers never see it.</p>
    @error('name') <p id="koma-ad-name-error" class="{{ $error }}">{{ $message }}</p> @enderror
</div>
