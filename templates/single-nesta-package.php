<?php
if (!defined('ABSPATH')) exit;
wp_enqueue_style('nesta-wsb');
wp_enqueue_script('nesta-wsb');
get_header();
while (have_posts()) : the_post();
    echo do_shortcode('[nesta_package_detail]');
endwhile;
get_footer();
