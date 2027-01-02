{{-- What anyone who pastes ad code should know. On both of the plugin's pages. --}}
<section class="rounded-2xl border border-line bg-white p-[18px]" aria-labelledby="koma-ads-know">
    <h2 id="koma-ads-know" class="mb-3.5 font-display text-[15px] font-extrabold">Before you paste code</h2>
    <ul class="flex flex-col gap-3 text-[12.5px] leading-5 text-muted">
        <li><strong>It runs in your readers' browsers.</strong> The code comes from your ad network, not from KomaEngine. It can track readers and change what your pages show, so paste only code from a network you trust.</li>
        <li><strong>You may need to ask readers first.</strong> Many countries require a consent notice before ads or tracking load. KomaEngine does not add one; most ad networks offer their own.</li>
        <li><strong>Some pages never have ads:</strong> locked chapters, chapter previews, and account, sign-in, and age-check pages.</li>
    </ul>
    <p class="mt-4 text-[12.5px] leading-5 text-muted">
        <a href="{{ config('koma.docs_url') }}/koma-ads.md" target="_blank" rel="noopener" class="font-semibold text-koma underline">Read the guide</a>. It also shows how to add an
        <a href="{{ config('koma.docs_url') }}/koma-ads.md#adstxt" target="_blank" rel="noopener" class="font-semibold text-koma underline">ads.txt file</a>, which most networks ask for.
    </p>
</section>
