# Working with AI agents

Raster is designed so that an AI assistant (Claude, ChatGPT, Cursor, Copilot and similar tools, called **agents** here) can build and maintain a site safely alongside people. This page explains what Raster gives agents, and how to connect one.

## What agents get

- **`AGENTS.md`**, the complete specification in one file, at the project root. Many coding agents read it automatically. `CLAUDE.md` points Claude Code at it.
- **Answers read from the code**, so they can't be out of date: `raster describe` (the whole site in one answer), `raster vocabulary` (every model and method a template may call, with parameters), `raster annotations` (the template grammar).
- **Checks before changes**: `raster lint` finds mistakes in templates with file and line; over MCP, `write_view` refuses to save a template that doesn't pass lint, so a made-up model or method name can't land in your site.
- **An MCP server**, so an agent can do all of this through tools rather than by guessing.

## What is MCP

The **Model Context Protocol** (MCP) is an open standard for connecting AI assistants to tools and data. An MCP **server** offers a list of tools (each with a name, a description and typed inputs), and an MCP **client** (the assistant's app) lets the model call them. Raster includes an MCP server for your site.

It can run in two ways:

### Over standard input/output, for agents on your computer

```sh
php bin/raster mcp
```

The client starts this command itself and talks to it through its input and output. The project's `.mcp.json` already declares it, so clients that read that file (such as Claude Code) find it when you open the project:

```json
{
  "mcpServers": {
    "raster": { "command": "php", "args": ["bin/raster", "mcp"] }
  }
}
```

For other clients, add a server with the command `php` and the arguments `bin/raster mcp`, run from the project folder. Set `RASTER_APP` or `RASTER_ENV` in its environment if needed.

The server keeps running for the whole session, and every call reads the templates and models again, so a field or collection a view gains, or a method a model gains, counts on the next call. PHP can't load a class twice, so once a PHP file the server has already loaded changes (a model's `api()` or `types()`, a config file), each later call is answered by a fresh process: still right, a little slower (under 100 ms a call). Restart the server to make it fast again. A malformed message gets a JSON-RPC error back, and the server goes on.

### Over HTTP, for agents elsewhere

The endpoint is `POST /mcp` on your site. It's **off** until you set a token of 32 characters or more (`openssl rand -hex 32` makes one):

```sh
RASTER_MCP_TOKEN=a-long-random-string-of-at-least-32-characters
```

(or `config::set('mcp_token')->to(…)`, but keep secrets out of git). Clients send it as a header: `Authorization: Bearer <token>`. Anyone with the token can edit your content, so treat it like a password; a token shorter than 32 characters counts as none: `/mcp` answers 404 and `doctor` says the token is too short.

On Apache with PHP-FPM, Apache passes the `Authorization` header to PHP only when told to. The `.htaccess` that ships with Raster does that with one line, `RewriteRule .* - [E=HTTP_AUTHORIZATION:%{HTTP:Authorization}]`; without it every call is refused as if the token were wrong. `php bin/raster doctor` reports a `.htaccess` that lacks it. nginx and Caddy pass the header already.

A quick test:

```sh
curl -s https://example.com/mcp \
  -H "Authorization: Bearer $RASTER_MCP_TOKEN" \
  -H "Content-Type: application/json" \
  -d '{"jsonrpc":"2.0","id":1,"method":"tools/list"}'
```

## The tools

### Working on the site itself

| Tool | Does |
|---|---|
| `describe` | the whole site in one answer: how URLs reach views, the pages and collections the markup declares, the settings that change behaviour, whether templates lint clean. The first thing to ask. `sections` narrows it. The vocabulary is left out unless `sections` names it; it has its own tool. |
| `vocabulary` | every model, its methods and their parameters; named SQL queries; events and listeners; reserved names |
| `annotations` | the template grammar, the same data `lint` checks against |
| `list_views`, `read_view` | list and read templates |
| `check_view` | lint a template that isn't saved yet; nothing is written |
| `write_view` | save a template, **only if it lints without errors**; otherwise the file is untouched and the problems come back. The answer says what the change does to the content model. |
| `read_asset`, `write_asset` | read and write the theme's CSS, JavaScript and SVG files (`css/style.css`); an SVG is written only when it runs nothing, and writing clears the page cache |
| `render_url` | a page's status and HTML, without a web server. Runs in its own process, with the server's environment, so a broken page can't crash the MCP server; works over HTTP under PHP-FPM too. Never reads the page cache. A protected page answers 303, with the login address in `errors`. `/ro/menu` renders the page in a language. |
| `clear_cache` | throws the [page cache](Settings-and-Environments#the-page-cache) away, after views, theme files, models or the database were changed without Raster's own tools. In production, visitors who aren't logged in see cached pages until then. |

The view and asset tools take an optional `theme`: the name of a folder directly under `views/` (letters, digits, `_` and `-`), the site's own theme when left out. A path such as `../..`, a folder inside a theme, or a theme folder that is a link pointing out of `views/` is refused with an error, and so is a view file that is a link pointing out of the theme (`list_views` leaves it out; a link that stays inside the theme works). An agent with the token can't read or write files elsewhere on the server.

### Working on content

| Tool | Does |
|---|---|
| `site_overview` | pages with their editable fields, collections with their fields and item counts, and which models listen to which events |
| `get_page`, `update_page`, `page_history` | read and change a page's fields; every update is a new revision |
| `list_items`, `get_item`, `create_item`, `update_item`, `delete_item` | work with collection items |
| `run_action` | run a record type's action (confirm a booking, ship an order) |
| `lint_templates` | check every template |
| `schema_status` | compare templates and database |

Pages are addressed by URL (`/about`), by view name (`about`), or `site` for the site-wide `site_*` fields.

### Languages

On a [multilingual site](Translations):

| Tool | Does |
|---|---|
| `set_languages` | turns languages on (`["en", "ro"]`, the default first) or off (`[]`), in `config/the_app.php`, and in development adds the translation columns. Drops nothing |
| `translation_status` | everything one language still lacks, with the default language's text: page and site fields, items, records' translated fields, dictionary words |
| `read_strings`, `write_strings` | read and write a language's dictionary as key/value pairs; Raster writes the PHP file |

`get_page`, `update_page`, `page_history`, `list_items`, `get_item`, `create_item` and `update_item` take an optional `lang`. With it, reads show each field's translation next to the default text, and writes save that language. A field that is the same in every language (a photo, a price) is refused with a `lang`: update it without one. `describe` and `site_overview` say which languages the site has and how much each one lacks.

## Safety rules built in

- **Agents can only write fields the templates declare** (plus `slug`, `enabled` and `published_at` on items). An agent can't invent a field: to add one, it has to add an annotation to a template, which a person can review.
- **Content changes go through the same code as the in-page editor**: page revisions are kept, [events](Events) fire, the page cache is cleared.
- **Writing templates is a bigger permission** than writing content, because a template can call any model. Over standard input/output the agent already has your files, so `write_view` is available, and so are `write_asset`, `write_strings` and `set_languages`, which change the site's files too. Over HTTP they're **not offered** unless you allow it:

  ```php
  config::set('mcp_write_views')->to(true);
  ```

- `describe` never includes secrets: the MCP token and the mail transport (which may hold an SMTP password) are left out.

## A good way to work with an agent

1. Ask it to run `describe` (or `php bin/raster describe`) first.
2. For template changes: write the page as static HTML with real content, then annotate it, checking names against `vocabulary`.
3. After each change: `lint`, then `render_url` (or `php bin/raster render /the-url`) to see the result. For pages staff edit, render as an editor too (`render_url` with `as: "editor"`, or `--as=editor`): the answer says whether the in-page editor still works there.
4. Check `schema` shows the content model you meant.
5. Review the diff like any other code change.

The checklist at the end of `AGENTS.md` is the same list, written for the agent.
