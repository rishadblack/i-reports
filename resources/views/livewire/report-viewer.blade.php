<div>
    @include('i-reports::viewer.bootstrap')

    @script
        <script>
            {{-- Sort requests posted by the report page inside the iframe. --}}
            window.addEventListener('message', (event) => {
                if (event.origin !== window.location.origin) {
                    return;
                }
                {{-- Only this viewer's own iframe; a page may hold several viewers. --}}
                if (event.source !== $wire.$el.querySelector('[data-i-reports-frame] iframe')?.contentWindow) {
                    return;
                }
                if (event.data && event.data.type === 'i-reports:sort' && typeof event.data.field === 'string') {
                    $wire.sortBy(event.data.field);
                }
            });
        </script>
    @endscript
</div>
