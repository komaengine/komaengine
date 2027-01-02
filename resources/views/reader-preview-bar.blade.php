{{-- Fixed to the bottom of the active theme's reader by ChapterPreviewController.
     The styles are its own, since every theme brings different ones. A reader
     that fills the screen leaves room for it with --koma-preview-bar. --}}
<style>
    :root { --koma-preview-bar: calc(44px + env(safe-area-inset-bottom, 0px)); }
    body { padding-bottom: var(--koma-preview-bar) !important; }
    .koma-preview-bar {
        position: fixed; right: 0; bottom: 0; left: 0; z-index: 2147483000; box-sizing: border-box;
        display: flex; align-items: center; justify-content: center; gap: 14px;
        height: var(--koma-preview-bar); padding: 0 16px env(safe-area-inset-bottom, 0px);
        background: #ffd98a; color: #2b1d00;
        font: 600 13px/1.3 system-ui, -apple-system, "Segoe UI", sans-serif; letter-spacing: normal; text-align: left;
    }
    .koma-preview-bar span { min-width: 0; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
    .koma-preview-bar a { flex: none; padding: 6px 0; color: inherit; font-weight: 700; text-decoration: underline; }
    .koma-preview-bar a:focus-visible { outline: 2px solid #2b1d00; outline-offset: 2px; }
</style>
<div class="koma-preview-bar" role="region" aria-label="Chapter preview" data-testid="chapter-preview-bar">
    <span><strong>Preview.</strong> {{ $chapter->isPublished() ? 'Not counted as a view.' : 'Hidden from readers.' }}</span>
    <a href="{{ route('admin.series.chapters.pages', [$series, $chapter]) }}">Back to pages</a>
</div>
