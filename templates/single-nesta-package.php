<?php
if (!defined('ABSPATH')) exit;
?><!doctype html>
<html <?php language_attributes(); ?>>
<head><meta charset="<?php bloginfo('charset'); ?>"><meta name="viewport" content="width=device-width, initial-scale=1"><?php wp_enqueue_style('nesta-wsb'); wp_enqueue_script('nesta-wsb'); wp_head(); ?></head>
<body <?php body_class('nesta-wsb-standalone nesta-wsb-single'); ?>>
<?php wp_body_open(); while (have_posts()) : the_post(); echo do_shortcode('[nesta_package_detail]'); endwhile; wp_footer(); ?>
</body></html>
