<?php

namespace App\Livewire\Auth;

use App\Support\LocalPath;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Validate;
use Livewire\Component;

#[Layout('components.layouts.guest')]
class Login extends Component
{
    #[Validate('required|string|email')]
    public string $email = '';

    #[Validate('required|string')]
    public string $password = '';

    public bool $remember = false;

    /** A sign-in link may name the page to come back to. */
    public function mount(): void
    {
        if (($path = LocalPath::safe(request()->query('return_to'))) !== null) {
            session()->put('url.intended', LocalPath::url(request(), $path));
        }
    }

    public function login()
    {
        $this->validate();

        $key = 'login:'.strtolower($this->email).'|'.request()->ip();

        if (RateLimiter::tooManyAttempts($key, 5)) {
            throw ValidationException::withMessages([
                'email' => 'Too many attempts. Try again in '.RateLimiter::availableIn($key).' seconds.',
            ]);
        }

        if (! Auth::attempt(['email' => $this->email, 'password' => $this->password], $this->remember)) {
            RateLimiter::hit($key);

            throw ValidationException::withMessages([
                'email' => 'These credentials do not match our records.',
            ]);
        }

        RateLimiter::clear($key);
        session()->regenerate();

        return redirect()->intended(
            Auth::user()->canAccessAdmin() ? route('admin.dashboard') : url('/')
        );
    }

    public function render()
    {
        return view('livewire.auth.login');
    }
}
