# AS Studio Source Viewer v5.6

## Pages are separate
- `index.html` / `index.php`: original v5.5 crawler page, timer, automatic resume and warnings retained.
- `source.html`: opens the separate SOLID one-pass source collector.
- `source-engine/`: supplied SOLID OnePass NULL Attribute Fix application, with its own `assets/` and `api/` directories and independent collection process.

## Install
1. Back up the existing `htdocs/source-viewer` folder.
2. Extract this ZIP into `htdocs/source-viewer`, preserving folders.
3. Open `index.html` for the crawler. Use its Full Source Code & Assets link for the separate collector.
4. The source collector can also be opened directly at `source-engine/index.php`.

The source collector only retrieves publicly accessible page source and linked resources; it cannot expose private server-side code or bypass remote 403/429 restrictions. PHP 7.4+ recommended.

## Developer Tools (third page)
- Open `devtools.html` from the first page.
- Includes preview, same-origin DOM tree, computed styles, resource timing, same-origin console evaluation, storage summary, performance timing and transport summary.
- Cross-origin inspection is intentionally restricted by browser same-origin policy; preview may still work.


## v5.12 update
Developer Tools now fetches HTML, CSS and JavaScript through the tokenized chunk endpoint. The collector API returns metadata only. Non-JSON API responses are logged with HTTP status, content type and a short response sample to identify hosting HTML error pages.
