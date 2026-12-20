<?php
/**
 * Plugin Name: BB WordPress SEO Manager
 * Plugin URI: https://github.com/adamSerbakowski/bb-wordpress-seo-manager
 * Description: Lightweight SEO meta: title, description, canonical, Open Graph, Twitter card and JSON-LD (Organization / LocalBusiness, WebSite, WebPage, Article), filled automatically from the content and fields you choose, with a manual title and description per post or page. Cleans up the core sitemap. Settings: Settings → SEO Manager.
 * Version: 1.0.0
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

require __DIR__ . '/admin.php';

// Settings (Settings → SEO Manager) with defaults.
function seo_meta_settings(): array
{
    return wp_parse_args(get_option('seo_meta', []), [
        'separator' => '–',
        'title_suffix' => '',       // after the page title; empty = site name
        'title_templates' => '',    // per category / post type, one per line: category: news, events = {title} – {site}
        'home_title' => '',         // front page <title>; empty = site name and tagline
        'home_description' => '',
        'default_image' => '',      // og:image when the page has none (URL)
        'description_fields' => '', // custom fields with a description, comma-separated (e.g. ACF: opis)
        'image_fields' => '',       // custom fields with an image (attachment ID or URL), comma-separated
        'sitemap_taxonomies' => '1', // category / tag archives in the sitemap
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

// Title template for a post: the first line of the title_templates setting whose selector matches
// (category: slug, slug … or post_type: type, type …).
function seo_meta_title_template(WP_Post $post, array $s): string
{
    foreach (seo_meta_lines($s['title_templates']) as $line) {
        [$selector, $template] = array_map('trim', explode('=', $line, 2)) + [1 => ''];
        [$kind, $values] = array_map('trim', explode(':', $selector, 2)) + [1 => ''];
        $values = seo_meta_fields($values);
        $match = $kind === 'category' ? has_category($values, $post) : ($kind === 'post_type' && in_array($post->post_type, $values, true));
        if ($match && $template !== '') {
            return seo_meta_translate($template);
        }
    }
    return '';
}

// {title} and {site} in a template. Text before {title} that the title already contains is not repeated
// ("Chiptuning {title}" + "Chiptuning BMW 3" = "Chiptuning BMW 3").
function seo_meta_render_title(string $template, string $title, array $s): string
{
    [$before, $after] = explode('{title}', $template, 2) + [1 => ''];
    if (trim($before) !== '' && mb_stripos($title, trim($before)) !== false) {
        $before = '';
    }
    $site = seo_meta_translate($s['title_suffix']) ?: seo_meta_translate(get_bloginfo('name'));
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
    $page = array_filter([
        '@type' => 'WebPage',
        '@id' => $c['url'] . '#webpage',
        'url' => $c['url'],
        'name' => wp_get_document_title(),
        'description' => $c['description'] ?: null,
        'isPartOf' => ['@id' => $root . '#website'],
        'inLanguage' => $lang,
        'primaryImageOfPage' => $c['image'] ? ['@type' => 'ImageObject', 'url' => $c['image'][0]] : null,
        'about' => is_front_page() && $org ? ['@id' => $org['@id']] : null,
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
            'inLanguage' => $lang,
        ]);
    }
    return apply_filters('seo_meta_graph', array_values($graph), $c);
}

// Core sitemap (wp-sitemap.xml): no user archives (they reveal login names and are not content), and no category / tag
// archives when they only repeat other pages.
add_filter('wp_sitemaps_add_provider', function ($provider, string $name) {
    $off = $name === 'users' || ($name === 'taxonomies' && !seo_meta_settings()['sitemap_taxonomies']);
    return $off ? false : $provider;
}, 10, 2);
