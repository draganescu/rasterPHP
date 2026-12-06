# Settings and environments

This page covers where settings go, how Raster decides whether it's running in development or production, the page cache, and the full list of settings and environment variables.

## Where settings go

Your settings live in `application/config/the_app.php`, written like this:

```php
<?php
config::set('theme')->to('default');
config::set('protected')->to(array('account' => 'member'));
config::set('after_login')->to('account');
```

This file is loaded after the framework's defaults (`system/config/app.php`), so what you set wins. Read a setting anywhere with `config::get('name')`, or `config::get('name', $default)`. You can add settings of your own the same way; the demo café sets `config::set('contact_staff_email')` for its contact form.

Other files in `application/config/`:

| File | Holds |
|---|---|
| `the_routes.php` | custom URL rules ([Pages and URLs](Pages-and-URLs#routes-when-the-url-and-the-file-differ)) |
| `the_events.php` | event bindings ([Events](Events)) |
| `servers.php` | which host names are which environment (below) |
| `db/<environment>.php` | the database for each environment ([The database](The-Database)) |
| `raster-version` | the Raster version this app was last upgraded to; managed by `raster upgrade` |

**Secrets** (SMTP passwords, tokens) are better kept out of these files and out of git: use environment variables, listed at the end of this page.

## Environments

An **environment** is a name for where the site is running. Raster uses two:

| | development | production |
|---|---|---|
| Database | fluid: tables and columns are created as templates change | frozen: changes only through `raster schema --apply` |
| Template errors | the page shows a list of problems (HTTP 500) | 500, as the view `error_document_500` if set, else the bare status; details go to the PHP error log |
| PHP's own errors | shown as php.ini says | never shown to visitors (`display_errors` off, `log_errors` on, whatever php.ini says); `/api` answers `{"error":"server error"}` |
| Database can't be reached | the page says why (HTTP 500) | every page answers 503 (the view `error_document_503`, if set) and `/api` a JSON 503, logged, nothing cached |
| Page cache | off | on |
| Email | written to files in `data/mail/` | sent with PHP's `mail()` unless you set `RASTER_MAIL` |
| Email links | allowed without a configured address | need `RASTER_URL` |

You can define more environments (such as `staging`): add a matching `config/db/staging.php`.

### How the environment is chosen

1. If the environment variable **`RASTER_ENV`** is set, it wins. **Set `RASTER_ENV=production` on every server.**
2. Otherwise the host name of the request is looked up in `application/config/servers.php`:

   ```php
   <?php
   $servers['localhost'] = 'development';
   $servers['127\.0\.0\.1'] = 'development';
   $servers['staging\.example\.com'] = 'staging';
   ```

   Keys are regular expressions matched against the **whole** host name (without the port). `localhost` and `127.0.0.1` only count when the request really comes from the same machine, so nobody can switch your live site into development by sending a fake `Host` header.
3. A host that isn't listed is **production**.
4. Without a `servers.php` file, everything is development.

On the command line there is no request, so Raster uses the host from `RASTER_URL`, or `localhost` when it isn't set. That makes commands run in development by default. Setting `RASTER_URL=https://example.com/` alone therefore also switches a command to production (the host isn't listed). To be explicit, set `RASTER_ENV`:

```sh
RASTER_ENV=production php bin/raster schema --apply
```

## The site's address

Set it for production:

```sh
RASTER_URL=https://example.com/
```

or `config::set('site_url')->to('https://example.com/')`. With it, every link Raster builds (in pages, emails, feeds, sitemaps) uses that address rather than the `Host` header the visitor's browser sent. In production, emails with links are not sent without it, and `raster send` requires it. On the command line it also tells commands like `render` and `user` which address to print.

## The page cache

In production, whole pages are saved and sent again to the next visitor without running any PHP models. This makes the site fast on small servers.

- Only pages for visitors **without a session** (not logged in) and **without a query string** are cached. `/api`, `/mcp` and `/login` never are.
- **Tracking parameters don't count as a query string.** A link shared as `/about?utm_source=newsletter` (any `utm_*`, or the click ids `fbclid`, `gclid` and `msclkid`) gets the cached `/about`, and is made the way `/about` is: the tracking values are left out of `$_GET`, so they never end up in the page other visitors get (in a pagination link, say). Any other parameter skips the cache.
- **Any content change clears the whole cache**: a save in the editor, over MCP or from the command line. The cached files are deleted then, so the folder only holds pages for the current content. When a scheduled item's publish time arrives, the cache is cleared too, for each of several scheduled items. A page that was being made while the content changed is not kept.
- **Lists nobody can fill aren't cached.** A filter page with no items (`/news/news_items/tag/nothing`), a page number past the last one (`/news/news_page/999`) and a filter on a field the list doesn't have still answer 200, but are never kept. Neither is a list or item address spelled other than the way the site's own links spell it: `/news/news_page/1` or `/news/news_page/02` for a page, `/news/news_item/007` for item 7, or a segment left over at the end. The same goes for a filter on a number, date or yes/no field written another way than the page prints it: `/menu/menu_items/price/14.500` when the price shows as `14.50`, or `/events/events_items/date/10 Oct 2026` for `2026-10-10`. Nor is a view name in other letter case: on a disk that ignores case (macOS, Windows) `/ABOUT` or `/News/news_page/2` finds `about.html` or `news.html` and answers, but only the file's own spelling is kept. All of them are kept out so a crawler trying made-up addresses can't fill the disk. A model of your own that knows its page shouldn't be kept calls `raster_cache::skip()`.
- If your own model changes data that pages show, call `util::content_changed()` afterwards.
- **Changes made outside Raster don't clear it**: a view, theme file, model or config edited in a text editor (or by an agent with plain file tools), or the database changed directly. Visitors who aren't logged in keep seeing the old page until the cache is cleared or `page_cache_ttl` runs out. Clear it with `php bin/raster cache clear`, or the MCP tool `clear_cache`. Run it as the user the web server runs as: when it can't write the cache folder it says so and exits 1, and nothing was cleared. `raster update` and `raster upgrade` clear it themselves. `raster render` and MCP `render_url` never read or write the cache, so they show the change before visitors do.
- A cached page is sent with the headers it was first made with (an `X-Robots-Tag` or CORS header your model sets, say), except cookies: a page that sets one isn't cached. It carries `Last-Modified`, and a browser or proxy asking with `If-Modified-Since` gets a short 304 when its copy is current.
- Responses carry an `X-Raster-Cache: hit` or `miss` header, so you can check what happened.
- Cached files are in `application/data/cache/`. `describe` says whether the cache is on (`site.page_cache`).

Settings:

```php
config::set('page_cache')->to(true);            // force on (or false: force off), whatever the environment
config::set('page_cache_ttl')->to(600);         // seconds a copy stays fresh (default 3600)
config::set('page_cache_skip')->to(array('lab', 'shop/cart'));   // path patterns never cached
```

Use `page_cache_skip` for pages that must be fresh on every visit (a random quote, a live stock count).

## All settings

Set with `config::set('name')->to(value)` in `config/the_app.php`.

| Setting | Default | Meaning |
|---|---|---|
| `theme` | `default` | the folder in `views/` |
| `default_view` | `index` | the view for `/` |
| `views_ext` | `.html` | the extension of HTML views |
| `rewrite` | `true` | `false` puts `index.php/` in every link, for servers that can't rewrite URLs |
| `strict_templates` | `true` in development | template errors stop the page with a list (HTTP 500) |
| `error_document_404` | none | a view for 404 pages |
| `error_document_403` | none | a view for refusals (a post from another site, a stale form, a page the account can't open), with the alerts `cross_site`, `form_expired`, `not_allowed` |
| `error_document_500` | none | a view for a page that broke, outside development |
| `error_document_503` | none | a view for when the database can't be reached, outside development; use no model that needs the database in it |
| `site_url` | none | the site's address (same as `RASTER_URL`) |
| `cms_enabled` | `true` | the CMS and the editor |
| `raster_page_size` | `10` | items per page in every collection |
| `<name>_page_size` | none | items per page in collection `<name>` |
| `raster_media_folder` | `media` | where editor uploads go |
| `feed_limit` | `20` | items in `feed.items` |
| `sitemap_skip` | none | views left out of `feed.pages`, besides protected pages and the account and newsletter pages, which are always left out |
| `protected` | none | `array('path' => 'role')`: pages that need an account |
| `registration` | `true` | `false` turns sign-up off |
| `login_page` | `login` | where protected pages send visitors |
| `after_login` | none | where to go after logging in |
| `reset_page` | `reset` | the page password-reset emails link to |
| `password_min_length` | `8` | |
| `timezone` | PHP's (`date.timezone` in php.ini, UTC on most servers) | the site's time zone, such as `'Europe/Bucharest'`: `today` in lists, scheduled items and every date Raster stores follow it. An unknown name is logged and PHP's zone is kept. `doctor` warns in production when neither this nor `date.timezone` is set |
| `contact_staff_email` | the sender (`RASTER_MAIL_FROM`, `mail_from`) | where the bundled contact form's staff emails go |
| `contact_staff_page` | `staff` | the page with the messages, for the link in that email |
| `contact_max_length` | `5000` | characters in a contact message |
| `contact_spam_days` | `30` | days a message kept aside as spam stays; `false` keeps it |
| `spam_min_seconds` | `3` | a post sooner than this after its form was shown is `too_fast`; `false` turns the stamp checks off |
| `spam_max_age` | `86400` | a stamp older than this many seconds is `stamp_old`; `false` allows any age |
| `spam_per_ip`, `spam_per_email` | `5`, `3` | posts of one form in an hour from one IP, with one address; `false` turns that limit off |
| `spam_ip_blocks` | `false` | `true` holds back a post over `spam_per_ip` too; by default it is only flagged, since many people can share one IP (the contact form keeps it as spam) |
| `spam_max_links` | `2` | links allowed in the fields a form checks; `0` allows none, `false` any number |
| `spam_blocklist` | none | words and domains (`casino`, `pills.example`) that make a post `blocked` |
| `trusted_proxies` | private addresses | proxies in front of the site, such as `array('10.0.0.0/8')`: only a post from one of them has its visitor's address read from a header. Not set, any private, loopback or link-local address counts as one; `array()` trusts nobody |
| `client_ip_header` | `X-Forwarded-For` | the header those proxies send the visitor's address in (`Fly-Client-IP` is one address) |
| `newsletter_double_opt_in` | `true` | `false` subscribes without a confirmation email |
| `newsletter_confirm_page` | `newsletter-confirm` | |
| `newsletter_unsubscribe_page` | `newsletter-unsubscribe` | |
| `mail` | see `RASTER_MAIL` | how email is sent |
| `mail_from` | see `RASTER_MAIL_FROM` | the sender |
| `multilingual` | `false` | one address per language (`/ro/menu`) and CMS fields in every language, for the `languages`, which need to be two or more (see [Translations](Translations)) |
| `languages` | none | e.g. `array('en', 'ro')`, default first |
| `domain_language` | none | e.g. `array('example.ro' => 'ro')` |
| `language_cookie` | `lang` | the cookie that remembers a language choice |
| `page_cache` | on in production | |
| `page_cache_ttl` | `3600` | seconds |
| `page_cache_skip` | none | path patterns |
| `export_skip` | none | paths or `#regex#` patterns left out of `raster export` |
| `mcp_token` | none | turns on MCP over HTTP (same as `RASTER_MCP_TOKEN`); 32 characters or more, a shorter one counts as none |
| `mcp_write_views` | `false` | lets MCP over HTTP rewrite templates, theme files, dictionaries and the languages setting (`write_view`, `write_asset`, `write_strings`, `set_languages`) |
| `api_system_models` | `cms` | bundled models reachable at `/api`, for what their `api()` lists |
| `api_blocked` | `mcp`, `api` | models never reachable at `/api`. Setting it replaces the list, so keep `mcp` and `api` in it: `array('mcp', 'api', 'billing')` |
| `allow_deprecated` | none | deprecated features this site keeps on purpose, so `doctor` doesn't warn |

## Environment variables

Environment variables win over the settings above. Set them in your server's configuration (PHP-FPM pool, Apache `SetEnv`, a `.env` loaded by your process manager, a container definition) or before a command.

| Variable | Meaning |
|---|---|
| `RASTER_ENV` | the environment: `production`, `development`, … |
| `RASTER_URL` | the site's address, e.g. `https://example.com/` |
| `RASTER_DB` | path of the SQLite file to use, or a MySQL database: `mysql://user:password@host:3306/name` |
| `RASTER_APP` | the app folder, `application` by default |
| `RASTER_MAIL` | the mail transport: `log://`, `mail://`, `smtp://…`, `smtps://…` |
| `RASTER_MAIL_FROM` | the sender, e.g. `My Site <hello@example.com>` |
| `RASTER_MCP_TOKEN` | turns on MCP over HTTP; clients must send this token. 32 characters or more: a shorter one counts as none |
| `RASTER_SECRET` | the site's key for signing form stamps and the newsletter's confirm and unsubscribe links (a new key ends the links already mailed). Without it the site makes `application/data/secret` (mode 0600) the first time a web request needs one; a command (`raster render`, a script) never makes it, since the web server's user might not be able to read a file it made, and signs with a key of its own instead. Set it when several servers share a site, so all of them sign and check with one key. Changing it makes forms already open send their stamp again |
| `NO_COLOR` | plain command-line output, without colours |
| `RASTER_REPO` | the GitHub repository `raster update` downloads from (default `draganescu/rasterPHP`), for forks |
