{{-- Background exports. An island: polling and its buttons refresh this part only, never the report. --}}
@island(name: 'exports', always: true)
    @php
        $recentExports = $this->recentExports;
        $statusBadges = [
            'queued' => ['Queued', 'text-bg-secondary'],
            'processing' => ['Preparing…', 'text-bg-warning'],
            'ready' => ['Ready', 'text-bg-success'],
            'failed' => ['Failed', 'text-bg-danger'],
        ];
    @endphp

    @if ($export_message !== '' || count($recentExports) > 0)
        <div class="mt-2 border rounded bg-body" @if ($this->hasPendingExports && $realtime === 'poll') wire:poll.{{ max(1, (int) config('i-reports.queue.poll_seconds', 3)) }}s="refreshExports" @endif>
            @if ($this->hasPendingExports && $realtime === 'broadcast')
                {{-- Socket mode: updates arrive over Echo. Poll slowly as a safety net, or at the normal
                     rate when this page has no window.Echo or the user cannot join a private channel. --}}
                <div class="d-none" data-i-reports-fallback-poll wire:key="fallback-poll-{{ implode('-', $pending_export_ids) }}"
                    x-data="{
                        timer: null,
                        init() {
                            const live = {{ $this->canListenForBroadcasts() ? 'true' : 'false' }} && typeof window.Echo !== 'undefined';
                            const seconds = live ? {{ max(5, (int) config('i-reports.queue.fallback_poll_seconds', 30)) }} : {{ max(1, (int) config('i-reports.queue.poll_seconds', 3)) }};
                            this.timer = setInterval(() => $wire.$island('exports').refreshExports(), seconds * 1000);
                        },
                        destroy() { clearInterval(this.timer); },
                    }"></div>
            @endif

            @if ($export_message !== '')
                <div class="d-flex align-items-center gap-2 px-3 py-2 small border-bottom text-body-secondary" role="status">
                    @if ($this->hasPendingExports)
                        <span class="spinner-border spinner-border-sm text-primary" aria-hidden="true"></span>
                    @endif
                    {{ $export_message }}
                </div>
            @endif

            @if (count($recentExports) > 0)
                <ul class="list-group list-group-flush small" aria-label="Background exports">
                    @foreach ($recentExports as $queued)
                        <li class="list-group-item d-flex flex-wrap align-items-center gap-2 py-2" wire:key="export-{{ $queued['id'] }}">
                            <span class="fw-semibold text-uppercase" style="width: 3rem;">{{ $queued['format'] }}</span>
                            <span class="badge {{ $statusBadges[$queued['status']][1] ?? 'text-bg-light' }}">{{ $statusBadges[$queued['status']][0] ?? $queued['status'] }}</span>
                            <span class="text-body-secondary">{{ $queued['created'] }}@if ($queued['size']) &middot; {{ $queued['size'] }}@endif</span>
                            @if ($queued['error'])
                                <span class="text-danger text-truncate" style="max-width: 320px;" title="{{ $queued['error'] }}">{{ $queued['error'] }}</span>
                            @endif
                            <span class="ms-auto d-flex gap-1">
                                @if ($queued['url'])
                                    <a href="{{ $queued['url'] }}" class="btn btn-sm btn-success py-0" data-download="{{ $queued['id'] }}">Download</a>
                                @endif
                                @if ($queued['status'] === 'failed')
                                    <button type="button" class="btn btn-sm btn-outline-secondary py-0" wire:click="retryExport({{ $queued['id'] }})">Try again</button>
                                @endif
                                <button type="button" class="btn btn-sm btn-link text-body-secondary py-0" wire:click="dismissExport({{ $queued['id'] }})" aria-label="Remove export">&times;</button>
                            </span>
                        </li>
                    @endforeach
                </ul>
            @endif
        </div>
    @endif
@endisland
