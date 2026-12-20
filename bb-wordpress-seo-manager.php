<?php
/**
 * Plugin Name: BB WordPress SEO Manager
 * Plugin URI: https://github.com/adamSerbakowski/bb-wordpress-seo-manager
 * Description: Lightweight SEO meta: title, description, canonical, Open Graph, Twitter card and JSON-LD (Organization / LocalBusiness with location, area served and services, WebSite, WebPage, Article), filled automatically from the content and fields you choose, with a manual title and description per post or page, description and structured data templates built from custom fields. Cleans up the core sitemap (with language versions for qTranslate-XT) and notifies search engines through IndexNow. Settings: Settings → SEO Manager.
 * Version: 1.3.0
 * Requires PHP: 7.4
 * Author: Adam Serbakowski
 * Author URI: https://github.com/adamSerbakowski
 * License: MIT
 * License URI: https://opensource.org/licenses/MIT
 *
 * Copyright (c) 2026 Adam Serbakowski. Released under the MIT License (see LICENSE).
 */

if (!defined('ABSPATH')) {
    exit;
}

const SEO_META_TITLE_KEY = '_seo_meta_title';
const SEO_META_DESCRIPTION_KEY = '_seo_meta_description';
const SEO_META_DESCRIPTION_LENGTH = 155;
const SEO_META_INDEXNOW_ENDPOINT = 'https://api.indexnow.org/indexnow';

require __DIR__ . '/admin.php';

// Settings (Settings → SEO Manager) with defaults.
function seo_meta_settings(): array
{
    return wp_parse_args(get_option('seo_meta', []), [
        'separator' => '–',
        'title_suffix' => '',       // after the page title; empty = site name
        'title_templates' => '',    // per category / post type, one per line: category: news, events = {title} – {site}
        'description_templates' => '', // per category / post type: selector = text with {title}, {field:name}…
        'schema_templates' => '',   // per category / post type: selector = JSON (one line), added as "about" of the page
        'home_title' => '',         // front page <title>; empty = site name and tagline
        'home_description' => '',
        'default_image' => '',      // og:image when the page has none (URL)
        'description_fields' => '', // custom fields with a description, comma-separated (e.g. ACF: opis)
        'image_fields' => '',       // custom fields with an image (attachment ID or URL), comma-separated
        'sitemap_taxonomies' => '1', // category / tag archives in the sitemap
        'indexnow' => '0',          // notify IndexNow search engines (Bing, Yandex…) about published posts
        'org_type' => 'Organization', // schema.org type: Organization or a LocalBusiness subtype (AutoRepair, Store…)
        'org_name' => '',
        'org_logo' => '',
        'org_phone' => '',
        'org_email' => '',
        'org_street' => '',
        'org_city' => '',
        'org_postal' => '',
        'org_country' => '',
        'org_hours' => '',          // opening hours, schema.org format, e.g. Mo-Fr 09:00-17:00 (one per line)
        'org_same_as' => '',        // profiles (Facebook, Instagram…), one URL per line
        'org_geo' => '',            // latitude, longitude
        'org_map' => '',            // link to the place on a map
        'org_area' => '',           // area served: places, one per line
        'org_area_radius' => '',    // area served: km around org_geo
        'org_services' => '',       // one per line: name | URL (URL optional)
    ]);
}

// Multilingual text ([:pl]…[:en]…[:] of qTranslate-XT) in the current language. A missing translation gives an empty
// string, so the next source (e.g. the automatic value) is used instead of text in another language.
function seo_meta_translate(string $text): string
{
    if (function_exists('qtranxf_use') && function_exists('qtranxf_getLanguage')) {
        $text = qtranxf_use(qtranxf_getLanguage(), $text, false, true);
    }
    return apply_filters('seo_meta_translate', $text);
}

function seo_meta_plain(string $html, int $max = SEO_META_DESCRIPTION_LENGTH): string
{
    $text = trim(preg_replace('/\s+/u', ' ', wp_strip_all_tags(strip_shortcodes(seo_meta_translate($html)))));
    if (mb_strlen($text) <= $max) {
        return $text;
    }
    $cut = mb_substr($text, 0, $max - 1);
    return rtrim(mb_substr($cut, 0, mb_strrpos($cut, ' ') ?: $max - 1), ' ,.;:–-') . '…';
}

function seo_meta_lines(string $text): array
{
    return array_values(array_filter(array_map('trim', explode("\n", $text))));
}

function seo_meta_fields(string $list): array
{
    return array_filter(array_map('trim', explode(',', $list)));
}

// Image from an attachment ID or a URL: [url, width, height, alt].
function seo_meta_image($value): ?array
{
    if (is_numeric($value) && ($src = wp_get_attachment_image_src((int) $value, 'full'))) {
        return [$src[0], $src[1], $src[2], seo_meta_translate((string) get_post_meta((int) $value, '_wp_attachment_image_alt', true))];
    }
    return is_string($value) && preg_match('#^https?://#', $value) ? [$value, 0, 0, ''] : null;
}

function seo_meta_post_image(WP_Post $post, array $s): ?array
{
    foreach (seo_meta_fields($s['image_fields']) as $field) {
        if ($image = seo_meta_image(get_post_meta($post->ID, $field, true))) {
            return $image;
        }
    }
    if (has_post_thumbnail($post) && ($image = seo_meta_image(get_post_thumbnail_id($post)))) {
        return $image;
    }
    return preg_match('/<img[^>]+src="([^"]+)"/', $post->post_content, $m) ? seo_meta_image($m[1]) : null;
}

// Manual value as stored (multilingual plugins translate get_post_meta() with a fallback to another language; here a
// missing translation must fall back to the automatic value instead).
function seo_meta_manual(int $post_id, string $key): string
{
    $meta = wp_cache_get($post_id, 'post_meta');
    if ($meta === false) {
        $meta = update_meta_cache('post', [$post_id])[$post_id] ?? [];
    }
    return seo_meta_translate((string) ($meta[$key][0] ?? ''));
}

function seo_meta_post_description(WP_Post $post, array $s): string
{
    $manual = seo_meta_manual($post->ID, SEO_META_DESCRIPTION_KEY);
    if ($manual !== '') {
        return seo_meta_plain($manual, 300);
    }
    $title = seo_meta_plain(get_the_title($post), 200);
    foreach (seo_meta_templates($s['description_templates'], $post) as $template) {
        $text = seo_meta_fill(seo_meta_render_title($template, $title, $s), $post);
        if ($text !== null && ($text = seo_meta_plain($text, 300)) !== '') {
            return $text;
        }
    }
    $sources = [has_excerpt($post) ? $post->post_excerpt : ''];
    foreach (seo_meta_fields($s['description_fields']) as $field) {
        $sources[] = (string) get_post_meta($post->ID, $field, true);
    }
    $sources[] = $post->post_content;
    foreach ($sources as $source) {
        if (($text = seo_meta_plain($source)) !== '') {
            return $text;
        }
    }
    return '';
}

// Canonical URL of the current view, in the current language (qTranslate-XT: the same form as its hreflang links,
// i.e. without the prefix of the default language when it is hidden and browser detection is off).
function seo_meta_canonical(): string
{
    $url = seo_meta_canonical_url();
    return $url !== '' && function_exists('qtranxf_convertURL') ? qtranxf_convertURL($url, qtranxf_getLanguage()) : $url;
}

function seo_meta_canonical_url(): string
{
    $paged = max((int) get_query_var('paged'), 1);
    if ($paged > 1) {
        return strtok(get_pagenum_link($paged), '?');
    }
    if (is_front_page()) {
        return home_url('/');
    }
    if (is_singular() || is_home()) {
        return (string) (is_home() ? get_permalink(get_option('page_for_posts')) : wp_get_canonical_url());
    }
    if (is_category() || is_tag() || is_tax()) {
        $link = get_term_link(get_queried_object());
        return is_wp_error($link) ? '' : $link;
    }
    return is_post_type_archive() ? (string) get_post_type_archive_link(get_query_var('post_type')) : '';
}

// Templates for a post from a setting with one "selector = template" per line, in order: the lines whose selector
// matches (category: slug, slug … or post_type: type, type …), translated; lines empty in the current language are left out.
function seo_meta_templates(string $setting, WP_Post $post): array
{
    $templates = [];
    foreach (seo_meta_lines($setting) as $line) {
        [$selector, $template] = array_map('trim', explode('=', $line, 2)) + [1 => ''];
        [$kind, $values] = array_map('trim', explode(':', $selector, 2)) + [1 => ''];
        $values = seo_meta_fields($values);
        $match = $kind === 'category' ? has_category($values, $post) : ($kind === 'post_type' && in_array($post->post_type, $values, true));
        if ($match && ($template = seo_meta_translate($template)) !== '') {
            $templates[] = $template;
        }
    }
    return $templates;
}

function seo_meta_title_template(WP_Post $post, array $s): string
{
    return seo_meta_templates($s['title_templates'], $post)[0] ?? '';
}

// Custom fields in a template: {field:name} (text), {number:name} (first number, e.g. "326,0 KM" → 326.0),
// {field:name|KM=hp} (word replaced), {field:name?} (optional). An empty required field gives null: the template is
// skipped and the next matching one is tried; an empty optional one gives "".
function seo_meta_fill(string $template, WP_Post $post): ?string
{
    $missing = false;
    $text = preg_replace_callback('/\{(field|number):([^}|?]+)((?:\|[^}|?=]+=[^}|?]*)*)(\??)\}/', function (array $m) use ($post, &$missing): string {
        $value = seo_meta_plain((string) get_post_meta($post->ID, trim($m[2]), true), 500);
        if ($m[1] === 'number') {
            $value = preg_match('/\d+(?:[.,]\d+)?/', $value, $n) ? (string) (float) str_replace(',', '.', $n[0]) : '';
        }
        foreach (array_filter(explode('|', $m[3])) as $replace) {
            [$from, $to] = explode('=', $replace, 2);
            $value = preg_replace('/\b' . preg_quote($from, '/') . '\b/u', $to, $value);
        }
        $missing = $missing || ($value === '' && $m[4] !== '?');
        return $value;
    }, $template);
    return $missing ? null : trim(preg_replace('/\s+/u', ' ', $text));
}

// Structured data from the schema_templates setting: the first matching JSON template whose required fields are all
// filled. Every string is translated and filled; a string that is exactly {number:…} becomes a number; an empty
// optional value removes its property.
function seo_meta_schema_about(WP_Post $post, array $s): ?array
{
    foreach (seo_meta_templates($s['schema_templates'], $post) as $template) {
        $data = json_decode($template, true);
        if (is_array($data) && ($data = seo_meta_fill_json($data, $post, seo_meta_plain(get_the_title($post), 200))) !== null) {
            return $data;
        }
    }
    return null;
}

function seo_meta_fill_json(array $data, WP_Post $post, string $title): ?array
{
    $list = $data === [] || array_keys($data) === range(0, count($data) - 1);
    foreach ($data as $key => $value) {
        if (is_array($value)) {
            $value = seo_meta_fill_json($value, $post, $title);
        } elseif (is_string($value)) {
            $number = preg_match('/^\{number:[^}]+\}$/', $value);
            $value = seo_meta_fill(seo_meta_render_title(seo_meta_translate($value), $title, seo_meta_settings()), $post);
            $value = $number && $value !== null && $value !== '' ? (float) $value : $value;
        }
        if ($value === null) {
            return null;
        }
        if ($value === '' || $value === []) {
            unset($data[$key]);
        } else {
            $data[$key] = $value;
        }
    }
    return $list ? array_values($data) : $data;
}

// {title} and {site} in a template. Text before {title} that the title already contains is not repeated
// ("Chiptuning {title}" + "Chiptuning BMW 3" = "Chiptuning BMW 3").
function seo_meta_render_title(string $template, string $title, array $s): string
{
    $site = seo_meta_translate($s['title_suffix']) ?: seo_meta_translate(get_bloginfo('name'));
    if (strpos($template, '{title}') === false) {
        return trim(str_replace('{site}', $site, $template));
    }
    [$before, $after] = explode('{title}', $template, 2);
    if (trim($before) !== '' && mb_stripos($title, trim($before)) !== false) {
        $before = '';
    }
    return trim(preg_replace('/\s+/u', ' ', str_replace('{site}', $site, $before . $title . $after)));
}

// Everything about the current view, computed once.
function seo_meta_context(): array
{
    static $context = null;
    if ($context !== null) {
        return $context;
    }
    $s = seo_meta_settings();
    // The posts page (Settings → Reading) is a page too: its manual title and description apply to the post list.
    $posts_page = is_home() && !is_front_page() ? get_post((int) get_option('page_for_posts')) : null;
    $post = is_singular() ? get_queried_object() : $posts_page;
    $manual_title = $post ? seo_meta_manual($post->ID, SEO_META_TITLE_KEY) : '';
    $post_title = $post ? seo_meta_plain(get_the_title($post), 200) : '';
    $template = $post && $manual_title === '' ? seo_meta_title_template($post, $s) : '';
    $manual_title = $template !== '' ? seo_meta_render_title($template, $post_title, $s) : $manual_title;
    $context = [
        'title' => $manual_title,  // full <title>: manual or from a template
        'og_title' => $manual_title ?: $post_title,  // '' = <title>
        'description' => $post ? seo_meta_post_description($post, $s) : '',
        'url' => seo_meta_canonical(),
        'image' => ($post ? seo_meta_post_image($post, $s) : null) ?: seo_meta_image($s['default_image']),
        'type' => is_singular('post') ? 'article' : 'website',
        'post' => $post,
    ];
    if (is_front_page()) {
        // Front page: manual values of the page > settings > automatic values > site name and tagline.
        $manual_description = $post ? seo_meta_manual($post->ID, SEO_META_DESCRIPTION_KEY) : '';
        $context['title'] = $manual_title ?: seo_meta_translate($s['home_title']);
        $context['og_title'] = $context['title'] ?: seo_meta_translate(get_bloginfo('name'));
        if ($manual_description === '') {
            $context['description'] = seo_meta_plain($s['home_description'], 300) ?: $context['description']
                ?: seo_meta_plain(get_bloginfo('description'));
        }
    } elseif (is_category() || is_tag() || is_tax()) {
        $context['description'] = seo_meta_plain(term_description());
    }
    $paged = max((int) get_query_var('paged'), (int) get_query_var('page'), 1);
    if ($paged > 1 && $context['title'] !== '') {
        $context['title'] .= ' ' . ($s['separator'] ?: '–') . ' ' . sprintf(__('Page %s'), $paged);
    }
    return $context = apply_filters('seo_meta_context', $context);
}

function seo_meta_enabled(): bool
{
    return !defined('WPSEO_VERSION') && !is_admin() && !is_feed();
}

add_filter('pre_get_document_title', fn($title) => seo_meta_enabled() && seo_meta_context()['title'] !== '' ? seo_meta_context()['title'] : $title);
add_filter('document_title_separator', fn($sep) => seo_meta_settings()['separator'] ?: $sep);
add_filter('document_title_parts', function (array $parts): array {
    $suffix = seo_meta_translate(seo_meta_settings()['title_suffix']);
    if ($suffix !== '' && isset($parts['site'])) {
        $parts['site'] = $suffix;
    }
    return $parts;
});

add_filter('wp_robots', function (array $robots): array {
    if (seo_meta_enabled() && (is_search() || is_404())) {
        $robots['noindex'] = true;
    }
    return $robots;
});

add_action('wp', function (): void {
    if (seo_meta_enabled()) {
        remove_action('wp_head', 'rel_canonical');
    }
});

add_action('wp_head', function (): void {
    if (!seo_meta_enabled()) {
        return;
    }
    $c = seo_meta_context();
    $tags = [
        ['name', 'description', $c['description']],
        ['property', 'og:locale', get_locale()],
        ['property', 'og:type', $c['type']],
        ['property', 'og:title', $c['og_title'] ?: wp_get_document_title()],
        ['property', 'og:description', $c['description']],
        ['property', 'og:url', $c['url']],
        ['property', 'og:site_name', seo_meta_translate(get_bloginfo('name'))],
    ];
    if ($c['image']) {
        [$url, $width, $height, $alt] = $c['image'];
        array_push($tags, ['property', 'og:image', $url], ['property', 'og:image:width', $width ?: ''],
            ['property', 'og:image:height', $height ?: ''], ['property', 'og:image:alt', $alt]);
    }
    if ($c['type'] === 'article') {
        array_push($tags, ['property', 'article:published_time', get_post_time('c', true, $c['post'])],
            ['property', 'article:modified_time', get_post_modified_time('c', true, $c['post'])]);
    }
    $tags[] = ['name', 'twitter:card', $c['image'] ? 'summary_large_image' : 'summary'];

    echo "\n<!-- BB WordPress SEO Manager -->\n";
    if ($c['url'] !== '') {
        echo '<link rel="canonical" href="' . esc_url($c['url']) . "\" />\n";
    }
    foreach ($tags as [$attr, $key, $value]) {
        if ((string) $value !== '') {
            printf("<meta %s=\"%s\" content=\"%s\" />\n", $attr, esc_attr($key), esc_attr($value));
        }
    }
    echo '<script type="application/ld+json">' . wp_json_encode(['@context' => 'https://schema.org', '@graph' => seo_meta_graph($c)],
        JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "</script>\n<!-- /BB WordPress SEO Manager -->\n";
}, 1);

// JSON-LD: organization, website, the page and (for posts) the article. Extend with the seo_meta_graph filter.
function seo_meta_graph(array $c): array
{
    $s = seo_meta_settings();
    $root = trailingslashit(get_option('home'));  // the same identifiers in every language
    $home = home_url('/');
    $lang = get_bloginfo('language');
    $org = $s['org_name'] === '' ? null : array_filter([
        '@type' => $s['org_type'] ?: 'Organization',
        '@id' => $root . '#organization',
        'name' => seo_meta_translate($s['org_name']),
        'url' => $root,
        'logo' => $s['org_logo'] ?: null,
        'image' => $s['org_logo'] ?: null,
        'telephone' => $s['org_phone'] ?: null,
        'email' => $s['org_email'] ?: null,
        'address' => $s['org_street'] || $s['org_city'] ? array_filter(['@type' => 'PostalAddress', 'streetAddress' => $s['org_street'],
            'addressLocality' => $s['org_city'], 'postalCode' => $s['org_postal'], 'addressCountry' => $s['org_country']]) : null,
        'openingHours' => seo_meta_lines($s['org_hours']) ?: null,
        'sameAs' => seo_meta_lines($s['org_same_as']) ?: null,
        'geo' => seo_meta_geo($s),
        'hasMap' => $s['org_map'] ?: null,
        'areaServed' => seo_meta_area_served($s) ?: null,
        'makesOffer' => seo_meta_offers($s) ?: null,
    ]);
    $graph = array_filter([$org, array_filter([
        '@type' => 'WebSite',
        '@id' => $root . '#website',
        'url' => $home,
        'name' => seo_meta_translate(get_bloginfo('name')),
        'inLanguage' => $lang,
        'publisher' => $org ? ['@id' => $org['@id']] : null,
    ])]);
    if ($c['url'] === '') {
        return apply_filters('seo_meta_graph', $graph, $c);
    }
    $about = $c['post'] ? seo_meta_schema_about($c['post'], $s) : null;  // what the post is about (schema_templates)
    $page = array_filter([
        '@type' => 'WebPage',
        '@id' => $c['url'] . '#webpage',
        'url' => $c['url'],
        'name' => wp_get_document_title(),
        'description' => $c['description'] ?: null,
        'isPartOf' => ['@id' => $root . '#website'],
        'inLanguage' => $lang,
        'primaryImageOfPage' => $c['image'] ? ['@type' => 'ImageObject', 'url' => $c['image'][0]] : null,
        'about' => is_front_page() && $org ? ['@id' => $org['@id']] : ($c['type'] !== 'article' ? $about : null),
    ]);
    $graph[] = $page;
    if ($c['type'] === 'article') {
        $graph[] = array_filter([
            '@type' => 'Article',
            '@id' => $c['url'] . '#article',
            'headline' => mb_substr($c['og_title'], 0, 110),
            'description' => $c['description'] ?: null,
            'image' => $c['image'] ? [$c['image'][0]] : null,
            'datePublished' => get_post_time('c', true, $c['post']),
            'dateModified' => get_post_modified_time('c', true, $c['post']),
            'author' => $org ? ['@id' => $org['@id']] : null,
            'publisher' => $org ? ['@id' => $org['@id']] : null,
            'mainEntityOfPage' => ['@id' => $page['@id']],
            'about' => $about,
            'inLanguage' => $lang,
        ]);
    }
    return apply_filters('seo_meta_graph', array_values($graph), $c);
}

// GeoCoordinates from the "latitude, longitude" setting.
function seo_meta_geo(array $s): ?array
{
    if (!preg_match('/^\s*(-?\d+(?:\.\d+)?)\s*,\s*(-?\d+(?:\.\d+)?)\s*$/', $s['org_geo'], $m)) {
        return null;
    }
    return ['@type' => 'GeoCoordinates', 'latitude' => (float) $m[1], 'longitude' => (float) $m[2]];
}

// Area served: the listed places and a circle around the coordinates.
function seo_meta_area_served(array $s): array
{
    $area = array_map('seo_meta_translate', seo_meta_lines($s['org_area']));
    $geo = seo_meta_geo($s);
    if ($geo && (float) $s['org_area_radius'] > 0) {
        $area[] = ['@type' => 'GeoCircle', 'geoMidpoint' => $geo, 'geoRadius' => (int) round((float) $s['org_area_radius'] * 1000)];
    }
    return array_values(array_filter($area));
}

// Services as offers of the organization ("name | URL" per line).
function seo_meta_offers(array $s): array
{
    $offers = [];
    foreach (seo_meta_lines(seo_meta_translate($s['org_services'])) as $line) {
        [$name, $url] = array_map('trim', explode('|', $line, 2)) + [1 => ''];
        $url = $url !== '' && function_exists('qtranxf_convertURL') ? qtranxf_convertURL(home_url($url), qtranxf_getLanguage()) : ($url !== '' ? home_url($url) : '');
        $offers[] = ['@type' => 'Offer', 'itemOffered' => array_filter(['@type' => 'Service', 'name' => $name, 'url' => $url ?: null])];
    }
    return $offers;
}

// Core sitemap (wp-sitemap.xml): no user archives (they reveal login names and are not content), and no category / tag
// archives when they only repeat other pages.
add_filter('wp_sitemaps_add_provider', function ($provider, string $name) {
    $off = $name === 'users' || ($name === 'taxonomies' && !seo_meta_settings()['sitemap_taxonomies']);
    return $off ? false : $provider;
}, 10, 2);

// The address of the Yoast SEO sitemap, which search engines may still have, leads to the core sitemap.
add_action('template_redirect', function (): void {
    if (seo_meta_enabled() && is_404() && preg_match('#/sitemap_index\.xml$#', strtok($_SERVER['REQUEST_URI'] ?? '', '?'))) {
        wp_safe_redirect(home_url('/wp-sitemap.xml'), 301);
        exit;
    }
});

// qTranslate-XT: the core sitemap lists posts in the default language only. This provider adds the same posts, pages
// and archives in the other languages (/en/…), when they are translated (seo_meta_post_has_language).
add_action('wp_sitemaps_init', function (WP_Sitemaps $sitemaps): void {
    if (function_exists('qtranxf_convertURL') && count(seo_meta_other_languages()) > 0) {
        $sitemaps->registry->add_provider('languages', new SEO_Meta_Sitemap_Languages($sitemaps->registry));
    }
});

function seo_meta_other_languages(): array
{
    global $q_config;
    return array_values(array_diff((array) ($q_config['enabled_languages'] ?? []), [$q_config['default_language'] ?? '']));
}

// A language version goes to the sitemap and IndexNow only when the post has text in that language: in the content or
// in custom fields (e.g. ACF sections). A translated title or SEO description alone is not enough: such a page shows the
// default-language text at /en/…, a duplicate. A post with no text of its own (empty content, no text fields) is drawn
// by the theme template, which translates itself, so it is kept, like addresses that are not posts (archives).
function seo_meta_post_has_language(int $post_id, string $lang): bool
{
    global $wpdb;
    $tags = ["[:$lang]", "<!--:$lang-->", "{:$lang}"];
    $content = (string) $wpdb->get_var($wpdb->prepare("SELECT post_content FROM $wpdb->posts WHERE ID = %d", $post_id));
    $has = array_filter($tags, fn($tag) => str_contains($content, $tag)) !== [];
    if (!$has) {
        $fields = seo_meta_text_fields($post_id);
        $has = array_filter($fields, fn($value) => array_filter($tags, fn($tag) => str_contains($value, $tag)) !== []) !== []
            || (trim($content) === '' && $fields === []);
    }
    return (bool) apply_filters('seo_meta_post_has_language', $has, $post_id, $lang);
}

// The post's own text in custom fields: public meta with letters, without SEO fields (filter seo_meta_language_ignored_fields).
function seo_meta_text_fields(int $post_id): array
{
    global $wpdb;
    $ignored = (array) apply_filters('seo_meta_language_ignored_fields', ['meta-description', 'meta-keywords']);
    $values = $wpdb->get_results($wpdb->prepare("SELECT meta_key, meta_value FROM $wpdb->postmeta WHERE post_id = %d
        AND meta_key NOT LIKE %s", $post_id, $wpdb->esc_like('_') . '%'));
    $text = array_filter($values, fn($row) => !in_array($row->meta_key, $ignored, true) && !is_serialized($row->meta_value)
        && preg_match('/\p{L}{3}/u', wp_strip_all_tags($row->meta_value)));
    return array_column($text, 'meta_value');
}

function seo_meta_url_has_language(string $url, string $lang): bool
{
    $post_id = url_to_postid($url);
    return $post_id ? seo_meta_post_has_language($post_id, $lang) : true;
}

if (class_exists('WP_Sitemaps_Provider')) {
    class SEO_Meta_Sitemap_Languages extends WP_Sitemaps_Provider
    {
        private WP_Sitemaps_Registry $registry;

        public function __construct(WP_Sitemaps_Registry $registry)
        {
            $this->name = 'languages';
            $this->object_type = 'languages';
            $this->registry = $registry;
        }

        // One sitemap per language and provider subtype page: languages-en-posts-post-1 etc.
        public function get_object_subtypes(): array
        {
            $subtypes = [];
            foreach (seo_meta_other_languages() as $lang) {
                foreach ($this->sources() as $key => [$provider, $subtype]) {
                    $subtypes["$lang-$key"] = (object) ['name' => "$lang-$key"];
                }
            }
            return $subtypes;
        }

        public function get_url_list($page_num, $object_subtype = ''): array
        {
            [$lang, $key] = explode('-', $object_subtype, 2) + [1 => ''];
            [$provider, $subtype] = $this->sources()[$key] ?? [null, ''];
            if (!$provider || !in_array($lang, seo_meta_other_languages(), true)) {
                return [];
            }
            $entries = array_filter($provider->get_url_list($page_num, $subtype), fn($entry) => seo_meta_url_has_language($entry['loc'], $lang));
            return array_values(array_map(fn($entry) => ['loc' => qtranxf_convertURL($entry['loc'], $lang, false, true)] + $entry, $entries));
        }

        public function get_max_num_pages($object_subtype = ''): int
        {
            [, $key] = explode('-', $object_subtype, 2) + [1 => ''];
            [$provider, $subtype] = $this->sources()[$key] ?? [null, ''];
            return $provider ? $provider->get_max_num_pages($subtype) : 0;
        }

        // The other providers' subtypes: "posts-page" => [provider, "page"].
        private function sources(): array
        {
            $sources = [];
            foreach ($this->registry->get_providers() as $name => $provider) {
                if ($provider === $this) {
                    continue;
                }
                foreach (array_keys($provider->get_object_subtypes() ?: ['' => null]) as $subtype) {
                    $sources[$subtype === '' ? $name : "$name-$subtype"] = [$provider, $subtype];
                }
            }
            return $sources;
        }
    }
}

// IndexNow: the key is served at /<key>.txt; published and updated posts are sent in one request per page load.
function seo_meta_indexnow_key(): string
{
    $key = (string) get_option('seo_meta_indexnow_key');
    if ($key === '') {
        $key = bin2hex(random_bytes(16));
        update_option('seo_meta_indexnow_key', $key, false);
    }
    return $key;
}

function seo_meta_indexnow_key_url(): string
{
    return home_url('/' . seo_meta_indexnow_key() . '.txt');
}

function seo_meta_indexnow_active(): bool
{
    return seo_meta_settings()['indexnow'] === '1' && get_option('blog_public') && wp_get_environment_type() === 'production'
        && !(defined('WP_CLI') && WP_CLI);
}

add_action('init', function (): void {
    if (seo_meta_settings()['indexnow'] !== '1') {
        return;
    }
    $path = strtok($_SERVER['REQUEST_URI'] ?? '', '?');
    if ($path === wp_parse_url(seo_meta_indexnow_key_url(), PHP_URL_PATH)) {
        header('Content-Type: text/plain; charset=utf-8');
        echo seo_meta_indexnow_key();
        exit;
    }
}, 1);

add_action('transition_post_status', function (string $new, string $old, WP_Post $post): void {
    if ($new !== 'publish' || !is_post_type_viewable($post->post_type) || !seo_meta_indexnow_active()) {
        return;
    }
    $url = get_permalink($post);
    $urls = [$url];
    foreach (function_exists('qtranxf_convertURL') ? seo_meta_other_languages() : [] as $lang) {
        if (seo_meta_post_has_language($post->ID, $lang)) {
            $urls[] = qtranxf_convertURL($url, $lang, false, true);
        }
    }
    seo_meta_indexnow_queue($urls);
}, 10, 3);

function seo_meta_indexnow_queue(array $urls = []): array
{
    static $queue = [];
    if ($urls && !$queue) {
        add_action('shutdown', 'seo_meta_indexnow_send');
    }
    return $queue = array_values(array_unique(array_merge($queue, $urls)));
}

function seo_meta_indexnow_send(): void
{
    wp_remote_post(SEO_META_INDEXNOW_ENDPOINT, [
        'blocking' => false,
        'timeout' => 3,
        'headers' => ['Content-Type' => 'application/json; charset=utf-8'],
        'body' => wp_json_encode([
            'host' => wp_parse_url(home_url(), PHP_URL_HOST),
            'key' => seo_meta_indexnow_key(),
            'keyLocation' => seo_meta_indexnow_key_url(),
            'urlList' => seo_meta_indexnow_queue(),
        ]),
    ]);
}
