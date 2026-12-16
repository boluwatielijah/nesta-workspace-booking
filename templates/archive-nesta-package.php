<?php
if (!defined('ABSPATH')) exit;
wp_enqueue_style('nesta-wsb');
get_header();
$terms = get_terms(['taxonomy'=>'nesta_package_type','hide_empty'=>false,'orderby'=>'name','order'=>'ASC']);
$preferred = ['co-working-spaces','event-spaces','meeting-rooms'];
if (!is_wp_error($terms) && $terms) {
    usort($terms, function($a,$b) use ($preferred) {
        $ai=array_search($a->slug,$preferred,true); $bi=array_search($b->slug,$preferred,true);
        return ($ai===false?99:$ai) <=> ($bi===false?99:$bi);
    });
}
$first_term = (!is_wp_error($terms) && $terms) ? $terms[0] : null;
?>
<main class="nesta-spaces-archive">
  <section class="nesta-spaces-hero">
    <div class="nesta-spaces-hero-inner">
      <h1>Browse<br>our Spaces</h1>
      <p>We believe place isn't passive. It forms people. The Assembly is intentionally designed to catalyze: Genius, through adjacency. Grit, through shared purpose. Growth, through rituals of excellence.</p>
    </div>
  </section>
  <section class="nesta-spaces-layout" id="nesta-space-categories">
    <aside class="nesta-space-sidebar">
      <div class="nesta-space-sidebar-title">Explore spaces</div>
      <nav class="nesta-space-category-nav" aria-label="Space categories">
        <?php if (!is_wp_error($terms) && $terms): foreach ($terms as $index=>$term):
          $icon = $term->slug === 'event-spaces' ? 'calendar' : ($term->slug === 'meeting-rooms' ? 'users' : 'grid');
        ?>
          <button type="button" class="nesta-category-tab<?php echo $index===0?' is-active':''; ?>" data-category="<?php echo esc_attr($term->slug); ?>">
            <?php if ($icon==='calendar'): ?><svg viewBox="0 0 24 24" aria-hidden="true"><rect x="3" y="5" width="18" height="16" rx="2"/><path d="M16 3v4M8 3v4M3 10h18"/></svg>
            <?php elseif ($icon==='users'): ?><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2M9 11a4 4 0 1 0 0-8 4 4 0 0 0 0 8ZM20 8v6m3-3h-6"/></svg>
            <?php else: ?><svg viewBox="0 0 24 24" aria-hidden="true"><rect x="3" y="3" width="7" height="7" rx="1"/><rect x="14" y="3" width="7" height="7" rx="1"/><rect x="3" y="14" width="7" height="7" rx="1"/><rect x="14" y="14" width="7" height="7" rx="1"/></svg><?php endif; ?>
            <span><?php echo esc_html($term->slug === 'co-working-spaces' ? 'Co-work Spaces' : $term->name); ?></span><span class="nesta-category-chevron" aria-hidden="true"><svg viewBox="0 0 24 24" focusable="false"><path d="M5 12h14M13 6l6 6-6 6"/></svg></span>
          </button>
        <?php endforeach; endif; ?>
      </nav>
      <div class="nesta-sidebar-help">
        <span class="nesta-eyebrow">NEED HELP?</span>
        <h3>Need a hand finding your space?</h3>
        <p>Contact our team for personalised assistance with booking your ideal space.</p>
        <a href="<?php echo esc_url(home_url('/contact/')); ?>">Contact Us <svg class="nesta-button-icon" viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M7 17 17 7M7 7h10v10"/></svg></a>
      </div>
    </aside>
    <div class="nesta-space-category-content">
      <?php if (!is_wp_error($terms) && $terms): foreach ($terms as $index=>$term): ?>
        <section class="nesta-space-category-panel<?php echo $index===0?' is-active':''; ?>" data-category-panel="<?php echo esc_attr($term->slug); ?>" <?php echo $index===0?'':'hidden'; ?>>
          <div class="nesta-space-category-heading">
            <span class="nesta-eyebrow">FIND YOUR FIT</span>
            <h2><?php echo esc_html($term->slug==='co-working-spaces' ? 'Co-working Spaces' : $term->name); ?></h2>
            <?php if ($term->slug==='co-working-spaces'): ?>
              <p>Built for builders. Our cowork space is where ideas take root, from solo deep work to spontaneous collaboration. Book now!</p>
            <?php else: ?>
              <p><?php echo esc_html($term->description ?: 'Thoughtfully designed spaces for focused work, meaningful collaboration and memorable gatherings.'); ?></p>
            <?php endif; ?>
          </div>
          <?php echo do_shortcode('[nesta_packages category="'.esc_attr($term->slug).'" columns="2" columns_tablet="2" columns_mobile="1"]'); ?>
        </section>
      <?php endforeach; else: ?>
        <section class="nesta-space-category-panel is-active"><?php echo do_shortcode('[nesta_packages columns="2"]'); ?></section>
      <?php endif; ?>
    </div>
  </section>
</main>
<script>
document.addEventListener('DOMContentLoaded',function(){
  var tabs=document.querySelectorAll('.nesta-category-tab');
  var panels=document.querySelectorAll('.nesta-space-category-panel');
  tabs.forEach(function(tab){tab.addEventListener('click',function(){
    var category=tab.getAttribute('data-category');
    tabs.forEach(function(item){item.classList.toggle('is-active',item===tab);item.setAttribute('aria-pressed',item===tab?'true':'false');});
    panels.forEach(function(panel){var active=panel.getAttribute('data-category-panel')===category;panel.hidden=!active;panel.classList.toggle('is-active',active);});
    var activePanel=document.querySelector('.nesta-space-category-panel.is-active');
    var target=activePanel&&activePanel.querySelector('.nesta-space-category-heading');
    if(target){var top=target.getBoundingClientRect().top+window.pageYOffset-112;window.scrollTo({top:Math.max(0,top),behavior:'smooth'});}
  });});
});
</script>
<?php get_footer(); ?>
