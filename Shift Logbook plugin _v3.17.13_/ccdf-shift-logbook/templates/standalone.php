<?php
/**
 * Full-window page for the logbook / admin panel, like the original index.php.
 *
 * Without site header/footer: a bare page with only the logbook's own styles and scripts.
 * With header and/or footer (Settings, or [ccdf_logbook header="yes" footer="yes"]): the site
 * theme's header (menu) and/or footer are wrapped around the full-width logbook.
 *   - Block themes (e.g. Twenty Twenty-Four): the "header" / "footer" template parts.
 *   - Classic themes: header.php / footer.php via get_header() / get_footer().
 * The shortcode is rendered first so everything it needs is enqueued before the <head> is printed.
 */
if (!defined('ABSPATH')) {
    exit;
}
CCDF_Frontend::register_assets();
$ccdf_post   = get_queried_object();
$ccdf_html   = do_shortcode((string) $ccdf_post->post_content);
$ccdf_title  = CCDF_Frontend::page_shortcode() === 'ccdf_logbook_admin' ? 'CCDF System Administration Panel' : 'CCDF Shift Logbook System';
$ccdf_chrome = CCDF_Frontend::page_chrome();

// ---------------------------------------------------------------- bare full-window page
if (!$ccdf_chrome['header'] && !$ccdf_chrome['footer']) {
    ?><!DOCTYPE html>
<html <?php language_attributes(); ?>>
<head>
  <meta charset="<?php bloginfo('charset'); ?>">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <meta name="robots" content="noindex, nofollow">
  <title><?php echo esc_html($ccdf_title); ?></title>
  <?php
  // Only the logbook's own assets (plus add-on modules' assets, via these filters) on the bare page.
  $ccdf_styles = array_values(array_filter((array) apply_filters('ccdf_standalone_styles', array('ccdf')), function ($h) { return wp_style_is($h, 'enqueued') || $h === 'ccdf'; }));
  wp_print_styles($ccdf_styles);
  ?>
</head>
<body class="ccdf-standalone">
<?php
    echo $ccdf_html; // phpcs:ignore WordPress.Security.EscapeOutput -- built from escaped templates
    $ccdf_scripts = array();
    foreach ((array) apply_filters('ccdf_standalone_scripts', array('ccdf-app', 'ccdf-admin')) as $ccdf_h) {
        if (wp_script_is($ccdf_h, 'enqueued')) {
            $ccdf_scripts[] = $ccdf_h;
        }
    }
    if ($ccdf_scripts) {
        wp_print_scripts($ccdf_scripts);
    }
    ?>
</body>
</html>
<?php
    return;
}

// ---------------------------------------------------------------- with the site header and/or footer
add_filter('body_class', function ($classes) {
    $classes[] = 'ccdf-framed';
    $classes[] = 'ccdf-print-scope';
    return $classes;
});
add_action('wp_head', function () {
    echo '<meta name="robots" content="noindex, nofollow">' . "\n";
}, 1);

if (function_exists('wp_is_block_theme') && wp_is_block_theme()) {
    // Render the template parts BEFORE wp_head() so their block styles are enqueued.
    $ccdf_part = function ($slug) {
        $tag = $slug === 'header' ? 'header' : 'footer';
        if (!get_block_template(get_stylesheet() . '//' . $slug, 'wp_template_part')) {
            return '';
        }
        return do_blocks('<!-- wp:template-part {"slug":"' . $slug . '","tagName":"' . $tag . '"} /-->');
    };
    $ccdf_header_html = $ccdf_chrome['header'] ? $ccdf_part('header') : '';
    $ccdf_footer_html = $ccdf_chrome['footer'] ? $ccdf_part('footer') : '';
    ?><!DOCTYPE html>
<html <?php language_attributes(); ?>>
<head>
  <meta charset="<?php bloginfo('charset'); ?>">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <?php wp_head(); ?>
</head>
<body <?php body_class(); ?>>
<?php wp_body_open(); ?>
<div class="wp-site-blocks">
<?php
    echo $ccdf_header_html; // phpcs:ignore WordPress.Security.EscapeOutput -- rendered blocks
    echo '<main class="ccdf-main">' . $ccdf_html . '</main>'; // phpcs:ignore WordPress.Security.EscapeOutput
    echo $ccdf_footer_html; // phpcs:ignore WordPress.Security.EscapeOutput -- rendered blocks
    ?>
</div>
<?php wp_footer(); ?>
</body>
</html>
<?php
    return;
}

// Classic theme.
if ($ccdf_chrome['header']) {
    get_header();
} else {
    ?><!DOCTYPE html>
<html <?php language_attributes(); ?>>
<head>
  <meta charset="<?php bloginfo('charset'); ?>">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <?php wp_head(); ?>
</head>
<body <?php body_class(); ?>>
<?php
    wp_body_open();
}

echo '<main class="ccdf-main">' . $ccdf_html . '</main>'; // phpcs:ignore WordPress.Security.EscapeOutput -- built from escaped templates

if ($ccdf_chrome['footer']) {
    get_footer();
} else {
    wp_footer();
    echo "\n</body>\n</html>\n";
}
