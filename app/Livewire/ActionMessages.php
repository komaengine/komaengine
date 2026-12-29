<?php

namespace App\Livewire;

use App\Livewire\Admin\Settings;
use Livewire\Component;
use Livewire\Mechanisms\HandleComponents\ComponentContext;

use function Livewire\store;

/**
 * Shows what an action flashed with session()->flash('status' or 'error') when
 * the action stays on its page. Livewire forgets such a message right after the
 * action, and only the page around the component would have shown it. Here it
 * goes to the browser instead, where the admin layout listens for it.
 */
final class ActionMessages
{
    public const EVENT = 'koma-message';

    public function __invoke(Component $component, ComponentContext $context): void
    {
        // A redirect carries the message to the next page. Settings shows its own.
        if ($context->isMounting() || store($component)->get('redirect') || $component instanceof Settings
            || ! app()->has('session.store')) {
            return;
        }

        $new = (array) session()->get('_flash.new', []);

        foreach (['error', 'status'] as $key) {
            $message = in_array($key, $new, true) ? session()->get($key) : null;

            if (is_string($message) && $message !== '') {
                $context->pushEffect('dispatches', [
                    'name' => self::EVENT,
                    'params' => ['message' => $message, 'error' => $key === 'error'],
                ]);

                return;
            }
        }
    }
}
