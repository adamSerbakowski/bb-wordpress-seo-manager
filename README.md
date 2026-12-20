# BB WordPress SEO Manager

Lightweight WordPress plugin for the SEO basics, without the bulk of a full SEO suite. One PHP file with the logic and
one with the admin screens, no dependencies, no build step, nothing loaded on the front end except the tags in `<head>`.

## What it outputs

- `<title>`: manual title of the post or page, otherwise a title template for its category or post type
  (e.g. `category: projects = Tuning {title} – {site}`), otherwise *page title – suffix* (separator and suffix in the
  settings). On later pages of a list: *– Page 2*.
- `meta description`: manual description, otherwise the first non-empty of: excerpt, the custom fields you list
  (e.g. ACF `opis`), the content, cut to 155 characters on a word boundary. Custom fields are read with
  `get_post_meta()`, so ACF is not required (ACF fields work because ACF stores them as post meta).
- Description templates (optional): per category or post type, built from custom fields, e.g. an English description
  from the numbers of a project: `category: projects = [:en]Chiptuning {title}: power {number:hp-before} → {number:hp-after} hp.[:]`.
  Placeholders: `{title}`, `{site}`, `{field:name}`, `{number:name}` (first number in the field), `{field:name|KM=hp}`
  (word replaced), `{field:name?}` (optional). A line with an empty required field is skipped and the next matching one
  is tried. A language left empty in the template uses the automatic description.
- `link rel="canonical"`: always the URL of the current view (language-aware with qTranslate-XT, pagination included).
  Replaces the core canonical.
- Open Graph (`og:title`, `og:description`, `og:url`, `og:type`, `og:locale`, `og:site_name`, `og:image` with size
  and alt, `article:published_time` / `modified_time`) and `twitter:card`.
  Image: the image fields you list (attachment ID or URL), then the featured image, the first image in the content,
  the default image from the settings.
- JSON-LD `@graph`: Organization or a LocalBusiness type (name, logo, phone, e-mail, address, opening hours, profiles,
  coordinates, map link, area served as places and a radius around the coordinates, services as offers),
  WebSite, WebPage and, for posts, Article. Structured data templates add what a post is about (`about`: a product,
  a car, an event…) as JSON with the same placeholders, one template per line:
  `category: projects = {"@type":"Car","name":"{title}","model":"{field:model?}"}`; a value that is exactly
  `{number:name}` becomes a number. Extend the graph with the `seo_meta_graph` filter.
- `noindex` on search results and 404 pages.
- Core sitemap (`/wp-sitemap.xml`) without user archives and, optionally, without category / tag archives. With
  qTranslate-XT it also lists the pages in the other languages (`/en/…`); the core sitemap only has the default one.
  A language version is listed only when the post has text in that language (content or custom fields; a translated
  title or SEO description alone does not count, since such a page shows the default-language text). Posts with no text
  of their own (built by the theme template) and archives are listed in every language. IndexNow follows the same rule.
  `/sitemap_index.xml` (the Yoast SEO address, which search engines may still have) redirects to it.
- IndexNow (optional): Bing, Yandex and the other IndexNow search engines learn about a published or updated post
  right away. The key is generated on first use and served at `/<key>.txt`. Requests are sent only on a public site
  (`blog_public`) with the `production` environment type, never from WP-CLI (migrations, imports).

## Editing

- **Settings → SEO Manager**: separator, title suffix, title templates, front page title and description, default share
  image, which custom fields hold the description and the image, whether category archives go to the sitemap,
  organization data (including opening hours, location, area served and services), IndexNow.
- **SEO box** on every post, page and public custom post type: title and description with a character counter.
  Empty = automatic.

## Multilingual sites

With qTranslate-XT the fields accept `[:pl]…[:en]…[:]` (the plugin ships `i18n-config.json`, so the language
switcher appears on its fields). A missing translation falls back to the automatic value, not to another language.
Other setups can translate strings with the `seo_meta_translate` filter. qTranslate-XT is optional: without it the
plugin outputs the texts as stored, so a single-language site needs nothing extra.

## Filters

- `seo_meta_context` (array): everything computed for the current view (title, description, url, image, type).
- `seo_meta_graph` (array, context): the JSON-LD nodes.
- `seo_meta_translate` (string): text before output.
- `seo_meta_post_has_language` (bool, post ID, language): whether the language version goes to the sitemap and IndexNow.
- `seo_meta_language_ignored_fields` (array): custom fields that do not count as the post's text (default:
  `meta-description`, `meta-keywords`).

Does not output anything while Yoast SEO is active (an admin notice says so).

## Internal names

Options, post meta keys, filters and functions use the `seo_meta` prefix (the plugin's earlier name): the settings are
in the `seo_meta` option, manual values in the `_seo_meta_title` / `_seo_meta_description` post meta, and the settings
page is `options-general.php?page=seo-meta`.

## License

MIT, © 2026 Adam Serbakowski.
