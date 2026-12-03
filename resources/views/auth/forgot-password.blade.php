<x-layouts.guest :title="'Forgot your password · '.\App\Support\Koma::siteTitle()">
    <h1 class="font-display text-[21px] font-extrabold">Forgot your password?</h1>
    <p class="mb-5 mt-1 text-[13.5px] text-muted">Enter your account's email address and we will send you a link to choose a new password.</p>

    @if (session('status'))
        <p class="mb-4 rounded-[10px] border border-line bg-paper px-3 py-2.5 text-[13px] font-semibold" role="status">{{ session('status') }}</p>
    @endif

    <form method="POST" action="{{ route('password.email') }}" class="flex flex-col gap-4">
        @csrf
        <div>
            <label for="forgot-email" class="mb-1.5 block text-[11.5px] font-bold uppercase tracking-wide text-muted">Email</label>
            <input id="forgot-email" type="email" name="email" value="{{ old('email') }}" required autofocus autocomplete="username"
                   @error('email') aria-invalid="true" aria-describedby="forgot-email-error" @enderror
                   class="h-11 w-full rounded-[10px] border border-line px-3 text-sm outline-none focus:border-koma">
            @error('email') <p id="forgot-email-error" class="mt-1.5 text-[12.5px] font-semibold text-koma">{{ $message }}</p> @enderror
        </div>

        <button type="submit" class="mt-1 h-11 w-full rounded-[11px] bg-koma text-[14.5px] font-bold text-white hover:bg-koma-hover">Send the link</button>
    </form>

    <p class="mt-5 text-center text-[13px] text-muted">
        <a href="{{ route('login') }}" class="font-semibold text-koma hover:underline">Back to sign in</a>
    </p>
</x-layouts.guest>
