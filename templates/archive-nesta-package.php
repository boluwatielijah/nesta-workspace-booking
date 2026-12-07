<?php
if (!defined('ABSPATH')) exit;
get_header();
wp_enqueue_style('nesta-wsb');
$terms = get_terms(['taxonomy'=>'nesta_package_type','hide_empty'=>true]);
?>
<main class="nesta-spaces-archive">
  <section class="nesta-spaces-hero">
    <div class="nesta-spaces-hero-inner">
      <nav class="nesta-breadcrumb" aria-label="Breadcrumb"><a href="<?php echo esc_url(home_url('/')); ?>">Home</a><span aria-hidden="true">/</span><span aria-current="page">Spaces</span></nav>
      <span class="nesta-eyebrow">WORK, MEET &amp; CREATE AT NESTA</span>
      <h1>Find a space that works for you.</h1>
      <p>Thoughtfully designed spaces for focused work, meaningful collaboration and memorable gatherings.</p>
      <div class="nesta-spaces-hero-links"><a href="#nesta-space-categories">Explore our spaces <span aria-hidden="true">↓</span></a><a href="<?php echo esc_url(home_url('/contact/')); ?>">Need help? Talk to our team</a></div>
    </div>
  </section>
  <section class="nesta-spaces-catalog" id="nesta-space-categories">
    <div class="nesta-space-category-nav" aria-label="Space categories">
      <?php if (!is_wp_error($terms) && $terms): foreach ($terms as $term): ?><a href="#space-category-<?php echo esc_attr($term->slug); ?>"><?php echo esc_html($term->name); ?></a><?php endforeach; else: ?><a href="#nesta-all-spaces">All spaces</a><?php endif; ?>
    </div>
    <?php if (!is_wp_error($terms) && $terms): foreach ($terms as $term): ?>
      <section class="nesta-space-category-section" id="space-category-<?php echo esc_attr($term->slug); ?>"><div class="nesta-space-category-heading"><span class="nesta-eyebrow">EXPLORE NESTA</span><h2><?php echo esc_html($term->name); ?></h2><p><?php echo esc_html($term->description ?: 'Find a thoughtfully equipped space for your next workday, meeting or event.'); ?></p></div><?php echo do_shortcode('[nesta_packages category="'.esc_attr($term->slug).'" columns="3"]'); ?></section>
    <?php endforeach; else: ?><section id="nesta-all-spaces"><div class="nesta-space-category-heading"><span class="nesta-eyebrow">EXPLORE NESTA</span><h2>Our spaces</h2><p>Find the right environment for your next idea.</p></div><?php echo do_shortcode('[nesta_packages columns="3"]'); ?></section><?php endif; ?>
  </section>
  <section class="nesta-spaces-help"><div><span class="nesta-eyebrow">HERE TO HELP</span><h2>Not sure which space is right for you?</h2><p>Tell us what you have in mind. Our team will help you find the right fit.</p></div><a class="nesta-button" href="<?php echo esc_url(home_url('/contact/')); ?>">Contact our team <span aria-hidden="true">→</span></a></section>
</main>
<?php get_footer(); ?>
