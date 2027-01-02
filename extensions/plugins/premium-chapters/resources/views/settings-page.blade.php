<div class="grid grid-cols-1 items-start gap-5 lg:grid-cols-[1fr_300px]">
    <div class="flex flex-col gap-5">
    <form wire:submit="save" class="rounded-2xl border border-line bg-white p-5">
        <h2 class="mb-4 font-display text-base font-extrabold">Currency and Stripe keys</h2>

        <div class="flex flex-col gap-5">
            <div>
                <label for="premium-chapters-currency" class="mb-1.5 block text-[12.5px] font-bold">Currency</label>
                <select id="premium-chapters-currency" wire:model="currency" @disabled($currencyLocked) class="h-10 w-full rounded-[9px] border border-line bg-white px-3 text-[13px] outline-none focus:border-koma">
                    <option value="">Choose a currency</option>
                    @foreach ($currencies as $code => $label)
                        <option value="{{ $code }}">{{ $label }}</option>
                    @endforeach
                </select>
                <p class="mt-1.5 text-[11.5px] text-faint">{{ $currencyLocked ?? 'Every price on this site is in this one currency.' }}</p>
                @error('currency') <p class="mt-1.5 text-[12px] font-semibold text-koma">{{ $message }}</p> @enderror
            </div>

            <div>
                <label for="premium-chapters-publishable-key" class="mb-1.5 block text-[12.5px] font-bold">Publishable key</label>
                @if ($publishableEnvironment)
                    <p class="text-[12.5px] text-muted">Set by the server environment variable <code class="font-mono text-[11px]">{{ $publishableEnvironment }}</code>.</p>
                @else
                    <input id="premium-chapters-publishable-key" type="text" wire:model="publishableKey" autocomplete="off" spellcheck="false" class="h-10 w-full rounded-[9px] border border-line bg-white px-3 font-mono text-[13px] outline-none focus:border-koma">
                    <p class="mt-1.5 text-[11.5px] text-faint">Stripe Dashboard → Developers → API keys. It is safe to show.</p>
                @endif
                @error('publishableKey') <p class="mt-1.5 text-[12px] font-semibold text-koma">{{ $message }}</p> @enderror
            </div>

            @foreach ($secrets as $name => $secret)
                <div wire:key="premium-chapters-secret-{{ $name }}">
                    <label for="premium-chapters-{{ $name }}" class="mb-1.5 block text-[12.5px] font-bold">{{ $secret['label'] }}</label>
                    @if ($secret['environment'])
                        <p class="text-[12.5px] text-muted">Set by the server environment variable <code class="font-mono text-[11px]">{{ $secret['environment'] }}</code> ({{ $secret['hint'] }}).</p>
                    @else
                        <input id="premium-chapters-{{ $name }}" type="password" wire:model="{{ $secret['property'] }}" autocomplete="new-password" spellcheck="false"
                            placeholder="{{ $secret['hint'] ? 'Stored: '.$secret['hint'].'. Leave empty to keep it.' : 'Not set' }}"
                            class="h-10 w-full rounded-[9px] border border-line bg-white px-3 font-mono text-[13px] outline-none focus:border-koma">
                        @if ($secret['unreadable'])
                            <p class="mt-1.5 text-[12px] font-semibold text-koma">A {{ strtolower($secret['label']) }} is stored but cannot be read with this site's application key, as after restoring a backup onto another site. Enter it again.</p>
                        @endif
                        @if ($secret['hint'] || $secret['unreadable'])
                            <button type="button" wire:click="forget('{{ $name }}')" wire:confirm="Remove the stored {{ strtolower($secret['label']) }}?" class="mt-1.5 text-[12px] font-bold text-koma hover:underline">Remove</button>
                        @endif
                    @endif
                    @error($secret['property']) <p class="mt-1.5 text-[12px] font-semibold text-koma">{{ $message }}</p> @enderror
                </div>
            @endforeach

            <p class="text-[12px] text-muted">Secrets are stored encrypted with this site's application key and are never shown again. Test-mode and live-mode keys work the same way; the mode follows the keys.</p>

            @if ($saved)
                <p role="status" class="text-[12.5px] font-semibold text-[oklch(0.4_0.12_150)]">{{ $saved }}</p>
            @endif

            <button type="submit" wire:loading.attr="disabled" wire:target="save" class="rounded-[10px] bg-koma py-2.5 text-[13.5px] font-bold text-white hover:bg-koma-hover">Save settings</button>
        </div>
    </form>

    <form wire:submit="savePlan" class="rounded-2xl border border-line bg-white p-5">
        <h2 class="mb-4 font-display text-base font-extrabold">Subscription plan</h2>

        <div class="flex flex-col gap-5">
            <p class="text-[12.5px] text-muted">
                @if ($plan)
                    On sale: <strong>{{ $plan['name'] }}</strong>, {{ $planLabel }}, as Stripe Price <code class="font-mono text-[11px]">{{ $plan['price'] }}</code>. Subscribers read every paid chapter while Stripe reports their subscription active.
                @else
                    No plan is on sale. Save one to let readers subscribe to every paid chapter.
                @endif
            </p>

            <div>
                <label for="premium-chapters-plan-name" class="mb-1.5 block text-[12.5px] font-bold">Plan name</label>
                <input id="premium-chapters-plan-name" type="text" wire:model="planName" maxlength="100" class="h-10 w-full rounded-[9px] border border-line bg-white px-3 text-[13px] outline-none focus:border-koma">
                @error('planName') <p class="mt-1.5 text-[12px] font-semibold text-koma">{{ $message }}</p> @enderror
            </div>

            <div>
                <label for="premium-chapters-plan-amount" class="mb-1.5 block text-[12.5px] font-bold">Price</label>
                <input id="premium-chapters-plan-amount" type="text" inputmode="decimal" wire:model="planAmount" class="h-10 w-full rounded-[9px] border border-line bg-white px-3 text-[13px] outline-none focus:border-koma">
                @error('planAmount') <p class="mt-1.5 text-[12px] font-semibold text-koma">{{ $message }}</p> @enderror
            </div>

            <div>
                <label for="premium-chapters-plan-interval" class="mb-1.5 block text-[12.5px] font-bold">Billing</label>
                <select id="premium-chapters-plan-interval" wire:model="planInterval" class="h-10 w-full rounded-[9px] border border-line bg-white px-3 text-[13px] outline-none focus:border-koma">
                    @foreach ($intervals as $interval => $label)
                        <option value="{{ $interval }}">{{ ucfirst($label) }}</option>
                    @endforeach
                </select>
                @error('planInterval') <p class="mt-1.5 text-[12px] font-semibold text-koma">{{ $message }}</p> @enderror
            </div>

            <p class="text-[12px] text-muted">Saving creates a Product and Price in your Stripe account and archives the previous ones. New subscribers get the new plan; current subscribers keep the price they signed up at.</p>

            @if ($planResult)
                <p role="status" @class([
                    'text-[12.5px] font-semibold',
                    'text-[oklch(0.4_0.12_150)]' => $planResult['ok'],
                    'text-koma' => ! $planResult['ok'],
                ])>{{ $planResult['message'] }}</p>
            @endif

            <button type="submit" wire:loading.attr="disabled" wire:target="savePlan" class="rounded-[10px] bg-koma py-2.5 text-[13.5px] font-bold text-white hover:bg-koma-hover">Save plan</button>
            @if ($plan)
                <button type="button" wire:click="stopPlan" wire:confirm="Stop selling the subscription? Current subscribers keep theirs until it ends." class="text-[12px] font-bold text-koma hover:underline">Stop selling subscriptions</button>
            @endif

            @if ($adFreeAvailable)
                <div class="border-t border-line pt-4">
                    <label class="flex cursor-pointer items-center justify-between gap-4 rounded-[10px] border border-line bg-[#faf8f6] px-4 py-3">
                        <span class="text-[13.5px] font-bold">Subscribers see no ads</span>
                        <input type="checkbox" wire:model.live="adFree" aria-describedby="premium-chapters-ad-free-help" class="h-5 w-5 shrink-0 rounded accent-koma">
                    </label>
                    <p id="premium-chapters-ad-free-help" class="mt-2 text-[12px] text-muted">Applies at once, to ads from every plugin. Readers who bought single chapters still see ads. While advertising is on for this site, readers are told so where they can subscribe.</p>
                    @if ($adFreeSaved)
                        <p role="status" class="mt-2 text-[12.5px] font-semibold text-[oklch(0.4_0.12_150)]">{{ $adFreeSaved }}</p>
                    @endif
                </div>
            @endif
        </div>
    </form>
    </div>

    <div class="flex flex-col gap-5">
        <div class="rounded-2xl border border-line bg-white p-[18px]">
            <h2 class="mb-3.5 font-display text-[15px] font-extrabold">Test connection</h2>
            <p class="text-[12.5px] text-muted">Reads your Stripe balance with the saved secret key and reports test or live mode.</p>
            <button type="button" wire:click="testConnection" wire:loading.attr="disabled" class="mt-3 h-9 w-full border border-line bg-white px-4 text-[12.5px] font-bold hover:border-koma hover:text-koma">Test connection</button>
            @if ($connection)
                <p role="status" @class([
                    'mt-3 text-[12.5px] font-semibold',
                    'text-[oklch(0.4_0.12_150)]' => $connection['ok'],
                    'text-koma' => ! $connection['ok'],
                ])>{{ $connection['message'] }}</p>
            @endif
        </div>

        <div class="rounded-2xl border border-line bg-white p-[18px]" x-data="{ copied: false }">
            <h2 class="mb-3.5 font-display text-[15px] font-extrabold">Webhook endpoint</h2>
            <label for="premium-chapters-webhook-url" class="text-[12.5px] text-muted">Stripe sends payment events to this address. Add it in the Stripe Dashboard under Developers → Webhooks with the events below, then save its signing secret here.</label>
            <input id="premium-chapters-webhook-url" type="text" readonly value="{{ $webhookUrl }}" x-ref="url" class="mt-3 h-10 w-full rounded-[9px] border border-line bg-white px-3 font-mono text-[11px] outline-none focus:border-koma">
            <button type="button" x-on:click="navigator.clipboard.writeText($refs.url.value).then(() => copied = true)" class="mt-2 text-[12px] font-bold text-koma hover:underline">
                <span x-show="! copied">Copy address</span><span x-show="copied" x-cloak>Copied</span>
            </button>
            <ul class="mt-3 flex flex-col gap-1 font-mono text-[11px] text-muted">
                @foreach ($webhookEvents as $event)
                    <li>{{ $event }}</li>
                @endforeach
            </ul>
        </div>
    </div>
</div>
