<?php
// Admin: Settings → SEO Manager and the "SEO" box on posts and pages (manual title and description).

if (!defined('ABSPATH')) {
    exit;
}

// Settings fields: key => [label, type, help].
const SEO_META_SETTINGS_FIELDS = [
    'separator' => ['Title separator', 'text', 'Between the page title and the site name, e.g. – or |.'],
    'title_suffix' => ['Title suffix', 'text', 'After the page title instead of the full site name, e.g. a short brand name. Empty = site name.'],
    'title_templates' => ['Title templates', 'textarea', 'One per line: <code>category: slug, slug = template</code> or <code>post_type: type = template</code>, with <code>{title}</code> and <code>{site}</code>. E.g. <code>category: projects = Tuning {title} – {site}</code>. A manual title of a post wins. Text before {title} is not repeated if the title already contains it.'],
    'description_templates' => ['Description templates', 'textarea', 'Used when a post has no manual description, before the excerpt and the content. One per line: <code>category: slug = template</code> or <code>post_type: type = template</code>, with <code>{title}</code>, <code>{site}</code> and custom fields: <code>{field:name}</code>, <code>{number:name}</code> (first number in the field), <code>{field:name|KM=hp}</code> (word replaced), <code>{field:name?}</code> (optional). A line with an empty required field is skipped and the next matching one is tried, so put the most detailed first. Multilingual: <code>[:pl]…[:en]…[:]</code>; a language left empty uses the automatic description.'],
    'schema_templates' => ['Structured data templates', 'textarea', 'What the post is about, added to its JSON-LD as <code>about</code> (e.g. a product, a car, an event). One per line: <code>category: slug = {"@type":"Car","name":"{title}","model":"{field:model?}"}</code>, with the same placeholders as the description templates; a value that is exactly <code>{number:name}</code> becomes a number. Fallback order as above.'],
    'home_title' => ['Front page title', 'text', 'Full &lt;title&gt; of the front page. Empty = site name and tagline.'],
    'home_description' => ['Front page description', 'textarea', 'Empty = the front page\'s own description or the tagline.'],
    'default_image' => ['Default share image (URL)', 'url', 'og:image for pages without their own image. Recommended 1200×630 px.'],
    'description_fields' => ['Description fields', 'text', 'Custom fields (e.g. ACF) used for the automatic description, comma-separated. Order: manual description, excerpt, these fields, content.'],
    'image_fields' => ['Image fields', 'text', 'Custom fields with an image (attachment ID or URL), comma-separated. Order: these fields, featured image, first image in the content, default image.'],
    'sitemap_taxonomies' => ['Category and tag archives in the sitemap', 'checkbox', 'Turn off when these archives only repeat other pages (e.g. a page that lists the same posts).'],
    'indexnow' => ['IndexNow', 'checkbox', 'Tell Bing, Yandex and other IndexNow search engines about every published or updated post right away (Bing also feeds ChatGPT and Copilot search). Only on a public site with the production environment type, never from WP-CLI.'],
    'org_type' => ['Schema type', 'text', 'Organization, or a LocalBusiness type from schema.org (e.g. AutoRepair, Store, Restaurant).'],
    'org_name' => ['Name', 'text', 'Empty = no organization in the structured data.'],
    'org_logo' => ['Logo (URL)', 'url', ''],
    'org_phone' => ['Phone', 'text', 'International format, e.g. +48 123 456 789.'],
    'org_email' => ['E-mail', 'text', ''],
    'org_street' => ['Street', 'text', ''],
    'org_city' => ['City', 'text', ''],
    'org_postal' => ['Postal code', 'text', ''],
    'org_country' => ['Country', 'text', 'Two-letter code, e.g. PL.'],
    'org_hours' => ['Opening hours', 'textarea', 'One per line in schema.org format, e.g. Mo-Fr 09:00-17:00.'],
    'org_same_as' => ['Profiles', 'textarea', 'Facebook, Instagram, YouTube, Google Business Profile…: one URL per line.'],
    'org_geo' => ['Coordinates', 'text', 'Latitude, longitude, e.g. <code>53.35396, 14.57361</code> (in Google Maps: right-click the place).'],
    'org_map' => ['Map (URL)', 'url', 'Link to the place on a map, e.g. <code>https://maps.google.com/?cid=…</code>.'],
    'org_area' => ['Area served', 'textarea', 'Places, one per line, e.g. a city or a region.'],
    'org_area_radius' => ['Area served: radius (km)', 'text', 'Circle around the coordinates, e.g. 150. Empty = no circle.'],
    'org_services' => ['Services', 'textarea', 'One per line: <code>name</code> or <code>name | URL</code> (page that describes it).'],
];

add_action('admin_init', function (): void {
    register_setting('seo_meta', 'seo_meta', ['sanitize_callback' => 'seo_meta_sanitize']);
});

add_action('admin_menu', function (): void {
    add_options_page('BB WordPress SEO Manager', 'SEO Manager', 'manage_options', 'seo-meta', 'seo_meta_settings_page');
});

add_filter('plugin_action_links_' . plugin_basename(__DIR__ . '/bb-wordpress-seo-manager.php'), function ($links): array {
    array_unshift($links, '<a href="' . esc_url(admin_url('options-general.php?page=seo-meta')) . '">Settings</a>');
    return $links;
});

add_action('admin_notices', function (): void {
    if (defined('WPSEO_VERSION') && current_user_can('activate_plugins')) {
        echo '<div class="notice notice-warning"><p><strong>BB WordPress SEO Manager</strong> does not output anything while Yoast SEO is active. Deactivate one of them.</p></div>';
    }
});

// qTranslate-XT: language switcher on the plugin's fields. qTranslate reads i18n-config.json when the plugin is activated
// in the admin; this filter covers activation in any other way (WP-CLI, database migration).
add_filter('qtranslate_admin_config', function (array $config): array {
    $own = json_decode((string) file_get_contents(__DIR__ . '/i18n-config.json'), true);
    return $config + ($own['admin-config'] ?? []);
});

function seo_meta_sanitize($in): array
{
    $out = [];
    foreach (SEO_META_SETTINGS_FIELDS as $key => [, $type]) {
        $value = (string) ($in[$key] ?? '');
        $out[$key] = $type === 'url' ? esc_url_raw(trim($value)) : ($type === 'textarea' ? sanitize_textarea_field($value)
            : ($type === 'checkbox' ? ($value ? '1' : '0') : sanitize_text_field($value)));
    }
    return $out;
}

function seo_meta_settings_page(): void
{
    $s = seo_meta_settings();
    echo '<div class="wrap"><h1>BB WordPress SEO Manager</h1><form method="post" action="options.php" id="seo-meta-settings">';
    settings_fields('seo_meta');
    echo '<table class="form-table" role="presentation">';
    foreach (SEO_META_SETTINGS_FIELDS as $key => [$label, $type, $help]) {
        if ($key === 'org_type') {
            echo '</table><h2>Organization (structured data)</h2><table class="form-table" role="presentation">';
        }
        $id = 'seo-meta-' . $key;
        $name = 'seo_meta[' . $key . ']';
        if ($type === 'textarea') {
            $field = sprintf('<textarea id="%s" name="%s" rows="3" class="large-text">%s</textarea>', $id, $name, esc_textarea($s[$key]));
        } elseif ($type === 'checkbox') {
            $field = sprintf('<input id="%s" name="%s" type="checkbox" value="1"%s>', $id, $name, checked($s[$key], '1', false));
        } else {
            $field = sprintf('<input id="%s" name="%s" type="%s" value="%s" class="regular-text">', $id, $name, $type, esc_attr($s[$key]));
        }
        printf('<tr><th scope="row"><label for="%s">%s</label></th><td>%s%s</td></tr>', $id, esc_html($label), $field,
            $help ? '<p class="description">' . $help . '</p>' : '');
    }
    echo '</table>';
    submit_button();
    echo '<p>Sitemap: <a href="' . esc_url(home_url('/wp-sitemap.xml')) . '">' . esc_html(home_url('/wp-sitemap.xml')) . '</a></p>';
    if ($s['indexnow']) {
        echo '<p>IndexNow key: <a href="' . esc_url(seo_meta_indexnow_key_url()) . '">' . esc_html(seo_meta_indexnow_key_url()) . '</a></p>';
    }
    echo '</form></div>';
}

// The "SEO" box on every public post type.
add_action('add_meta_boxes', function (): void {
    foreach (get_post_types(['public' => true]) as $type) {
        if ($type !== 'attachment') {
            add_meta_box('seo-meta', 'SEO', 'seo_meta_box', $type, 'normal', 'low');
        }
    }
});

function seo_meta_box(WP_Post $post): void
{
    wp_nonce_field('seo_meta_box', 'seo_meta_nonce');
    $title = (string) get_post_meta($post->ID, SEO_META_TITLE_KEY, true);
    $description = (string) get_post_meta($post->ID, SEO_META_DESCRIPTION_KEY, true);
    $s = seo_meta_settings();
    $sources = implode(', ', array_merge(['excerpt'], seo_meta_fields($s['description_fields']), ['content']));
    ?>
    <p><label for="seo_meta_title"><strong>Title</strong> <span class="seo-meta-count" data-for="seo_meta_title" data-max="65"></span></label>
        <input type="text" id="seo_meta_title" name="seo_meta_title" value="<?php echo esc_attr($title); ?>" class="widefat"
            placeholder="Automatic: post title <?php echo esc_attr($s['separator']); ?> site name"></p>
    <p><label for="seo_meta_description"><strong>Description</strong> <span class="seo-meta-count" data-for="seo_meta_description" data-max="160"></span></label>
        <textarea id="seo_meta_description" name="seo_meta_description" rows="3" class="widefat"
            placeholder="Automatic: first of <?php echo esc_attr($sources); ?> (up to <?php echo SEO_META_DESCRIPTION_LENGTH; ?> characters)"><?php echo esc_textarea($description); ?></textarea></p>
    <p class="description">Leave empty to fill automatically. Recommended: title up to 65 characters, description 70–160.</p>
    <script>
        document.querySelectorAll('.seo-meta-count').forEach(counter => {
            const field = document.getElementById(counter.dataset.for);
            const update = () => {
                counter.textContent = field.value.length ? `${field.value.length} / ${counter.dataset.max}` : '';
                counter.style.color = field.value.length > counter.dataset.max ? '#b32d2e' : '#646970';
            };
            field.addEventListener('input', update);
            update();
        });
    </script>
    <?php
}

add_action('save_post', function (int $post_id): void {
    if (!isset($_POST['seo_meta_nonce']) || !wp_verify_nonce($_POST['seo_meta_nonce'], 'seo_meta_box')
        || (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE) || !current_user_can('edit_post', $post_id)) {
        return;
    }
    $values = [
        SEO_META_TITLE_KEY => sanitize_text_field(wp_unslash($_POST['seo_meta_title'] ?? '')),
        SEO_META_DESCRIPTION_KEY => sanitize_textarea_field(wp_unslash($_POST['seo_meta_description'] ?? '')),
    ];
    foreach ($values as $key => $value) {
        $value === '' ? delete_post_meta($post_id, $key) : update_post_meta($post_id, $key, $value);
    }
});
