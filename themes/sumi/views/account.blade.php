@extends('theme::layout')

@section('title', 'Account · '.\App\Support\Koma::siteTitle())
@section('description', 'Your account on '.\App\Support\Koma::siteTitle().'.')
@push('head')<meta name="robots" content="noindex">@endpush

@section('content')
    <div class="sm-page account-shell">
        <header class="account-head">
            <p class="eyebrow">Account</p>
            <h1>{{ $user->name }}</h1>
            <p>{{ $user->email }}</p>
        </header>

        <section id="profile" class="account-card" aria-labelledby="account-profile-title">
            <h2 id="account-profile-title">Profile</h2>
            @if ($saved === 'profile')
                <p class="account-saved" role="status">Profile saved.</p>
            @endif
            <form class="account-form" method="POST" action="{{ route('account.profile.update') }}" novalidate>
                @csrf
                @method('PUT')
                <div class="account-field">
                    <label for="account-name">Name</label>
                    <input id="account-name" name="name" type="text" autocomplete="name" required maxlength="255" value="{{ old('name', $user->name) }}" @error('name', 'profile') aria-invalid="true" aria-describedby="account-name-error" @enderror>
                    @error('name', 'profile')<p class="account-error" id="account-name-error">{{ $message }}</p>@enderror
                </div>
                <div class="account-field">
                    <label for="account-email">Email</label>
                    <input id="account-email" name="email" type="email" autocomplete="email" required maxlength="255" value="{{ old('email', $user->email) }}" @error('email', 'profile') aria-invalid="true" aria-describedby="account-email-error" @enderror>
                    @error('email', 'profile')<p class="account-error" id="account-email-error">{{ $message }}</p>@enderror
                </div>
                <div class="account-field">
                    <label for="account-email-password">Current password <span>(only to change your email)</span></label>
                    <input id="account-email-password" name="current_password" type="password" autocomplete="current-password" @error('current_password', 'profile') aria-invalid="true" aria-describedby="account-email-password-error" @enderror>
                    @error('current_password', 'profile')<p class="account-error" id="account-email-password-error">{{ $message }}</p>@enderror
                </div>
                <div class="account-form-actions"><button class="koma-button" type="submit">Save profile</button></div>
            </form>
        </section>

        <section id="password" class="account-card" aria-labelledby="account-password-title">
            <h2 id="account-password-title">Password</h2>
            @if ($saved === 'password')
                <p class="account-saved" role="status">Password changed. Your other devices are signed out.</p>
            @endif
            <form class="account-form" method="POST" action="{{ route('account.password.update') }}" novalidate>
                @csrf
                @method('PUT')
                <div class="account-field">
                    <label for="account-current-password">Current password</label>
                    <input id="account-current-password" name="current_password" type="password" autocomplete="current-password" required @error('current_password', 'password') aria-invalid="true" aria-describedby="account-current-password-error" @enderror>
                    @error('current_password', 'password')<p class="account-error" id="account-current-password-error">{{ $message }}</p>@enderror
                </div>
                <div class="account-field">
                    <label for="account-new-password">New password</label>
                    <input id="account-new-password" name="password" type="password" autocomplete="new-password" required @error('password', 'password') aria-invalid="true" aria-describedby="account-new-password-error" @enderror>
                    @error('password', 'password')<p class="account-error" id="account-new-password-error">{{ $message }}</p>@enderror
                </div>
                <div class="account-field">
                    <label for="account-confirm-password">Confirm new password</label>
                    <input id="account-confirm-password" name="password_confirmation" type="password" autocomplete="new-password" required>
                </div>
                <p class="account-hint">Changing your password signs you out on your other devices.</p>
                <div class="account-form-actions"><button class="koma-button" type="submit">Change password</button></div>
            </form>
        </section>

        @foreach ($sections as $section)
            <section class="account-card account-section" aria-labelledby="account-section-{{ $loop->index }}">
                <div class="account-section-head">
                    <h2 id="account-section-{{ $loop->index }}">{{ $section['title'] }}</h2>
                    @if ($section['url'])<a class="koma-link" href="{{ $section['url'] }}">View all</a>@endif
                </div>
                {{ $section['html'] }}
            </section>
        @endforeach

        <section class="account-card account-leave" aria-label="Sign out">
            <form method="POST" action="{{ route('logout') }}">@csrf<button class="koma-button koma-button-quiet" type="submit">Sign out</button></form>
            <p>To close your account, contact this site.</p>
        </section>
    </div>
@endsection
