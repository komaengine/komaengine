<x-layouts.guest :title="'Choose a new password · '.\App\Support\Koma::siteTitle()">
    <h1 class="font-display text-[21px] font-extrabold">Choose a new password</h1>
    <p class="mb-5 mt-1 text-[13.5px] text-muted">After this, sign in again. Any other device signed in to your account is signed out.</p>

    <form method="POST" action="{{ route('password.update') }}" class="flex flex-col gap-4">
        @csrf
        <input type="hidden" name="token" value="{{ $token }}">
        <div>
            <label for="reset-email" class="mb-1.5 block text-[11.5px] font-bold uppercase tracking-wide text-muted">Email</label>
            <input id="reset-email" type="email" name="email" value="{{ old('email', $email) }}" required autocomplete="username"
                   @error('email') aria-invalid="true" aria-describedby="reset-email-error" @enderror
                   class="h-11 w-full rounded-[10px] border border-line px-3 text-sm outline-none focus:border-koma">
            @error('email') <p id="reset-email-error" class="mt-1.5 text-[12.5px] font-semibold text-koma">{{ $message }}</p> @enderror
        </div>

        <div>
            <label for="reset-password" class="mb-1.5 block text-[11.5px] font-bold uppercase tracking-wide text-muted">New password</label>
            <input id="reset-password" type="password" name="password" required autofocus autocomplete="new-password"
                   @error('password') aria-invalid="true" aria-describedby="reset-password-error" @enderror
                   class="h-11 w-full rounded-[10px] border border-line px-3 text-sm outline-none focus:border-koma">
            @error('password') <p id="reset-password-error" class="mt-1.5 text-[12.5px] font-semibold text-koma">{{ $message }}</p> @enderror
        </div>

        <div>
            <label for="reset-password-confirmation" class="mb-1.5 block text-[11.5px] font-bold uppercase tracking-wide text-muted">Confirm new password</label>
            <input id="reset-password-confirmation" type="password" name="password_confirmation" required autocomplete="new-password"
                   class="h-11 w-full rounded-[10px] border border-line px-3 text-sm outline-none focus:border-koma">
        </div>

        <button type="submit" class="mt-1 h-11 w-full rounded-[11px] bg-koma text-[14.5px] font-bold text-white hover:bg-koma-hover">Set the new password</button>
    </form>
</x-layouts.guest>
