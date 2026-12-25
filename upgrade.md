# Upgrading from 2.x to 3.0

3.0 needs PHP 8.4+, Laravel 13, Livewire 4 and Laravel Excel 4. Upgrade the app to those first, then:

```bash
composer require rishadblack/i-reports:^3.0
php artisan view:clear
php artisan queue:restart
```

Let queued exports finish before you deploy: 3.0 stores more in an export job than 2.x did. There are no new migrations.

## Check these

**Viewer mode.** Reports now render inline, inside your page and its CSS. Set `'viewer_mode' => 'iframe'`, or
`mode="iframe"` on one viewer, to keep the iframe. A published config keeps the value it has.

**Published views.** Compare your copies of the viewer views with the new ones, or delete them. The exports list moved to
`viewer/exports.blade.php` and is a Livewire island. An old copy still works, but renders the whole viewer on every poll.

**Your own JavaScript.** `exportEvent` carries `event.url` only; `event[0].url` is gone. The `exportIframe` browser event is gone.

**Numbers may change, because they were wrong.** Relation columns show the row Eloquent would load and no longer drop or
repeat report rows. Totals follow `additionalQuery()`, `GROUP BY` and `HAVING`.

**Search.** `%` and `_` are searched for as typed.

**Relations in exports.** They are eager loaded only when `map()` or a column callback can use them.

**Paths of stored exports.** Files are now `{path}/{unique folder}/{file name}`. Use the path in `ReportExportCompleted`
instead of building it.

**Queue.** An export may run for `queue.timeout` seconds (3600). Set `retry_after` of the queue connection higher, or a second
worker starts the same export. Exports of users who no longer exist now fail.

## New settings

| Key | Default | Meaning |
|---|---|---|
| `count.mode`, `count.ttl` | `cached`, `30` | `exact` counts on every click; `none` never counts |
| `excel_stream_threshold` | `10000` | Rows from which Excel is written row by row: flat memory, no logo |
| `pdf_max_rows` | `20000` | Larger PDFs are refused; `0` = no limit |
| `print.link_ttl` | `120` | Minutes the links between print parts work |
| `queue.timeout` | `3600` | Seconds an export may run |
| `queue.stale_after` | `900` | Seconds without progress after which an export counts as failed |
| `queue.stale_queued_after` | `86400` | The same for an export no worker has started |
| `queue.max_pending_per_user` | `5` | Waiting or running exports per user; `0` = no limit |
