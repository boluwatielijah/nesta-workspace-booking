<?php
if (!defined('ABSPATH')) exit;

class Nesta_Elementor_Packages_Widget extends \Elementor\Widget_Base {
    public function get_name() { return 'nesta_workspace_packages'; }
    public function get_title() { return 'Nesta Workspace Packages'; }
    public function get_icon() { return 'eicon-price-table'; }
    public function get_categories() { return ['general']; }
    public function get_keywords() { return ['nesta','workspace','coworking','booking','membership','pricing']; }

    protected function register_controls() {
        $this->start_controls_section('content_section', ['label'=>'Packages','tab'=>\Elementor\Controls_Manager::TAB_CONTENT]);
        $this->add_responsive_control('columns', [
            'label'=>'Columns','type'=>\Elementor\Controls_Manager::SELECT,'default'=>'3',
            'tablet_default'=>'2','mobile_default'=>'1',
            'options'=>['1'=>'1','2'=>'2','3'=>'3','4'=>'4'],
            'selectors'=>['{{WRAPPER}} .nesta-packages'=>'grid-template-columns: repeat({{VALUE}}, minmax(0, 1fr)) !important;']
        ]);
        $this->add_control('layout', ['label'=>'Card layout','type'=>\Elementor\Controls_Manager::SELECT,'default'=>'grid','options'=>['grid'=>'Grid','horizontal'=>'Horizontal']]);
        $this->add_control('package_ids', ['label'=>'Specific package IDs','type'=>\Elementor\Controls_Manager::TEXT,'placeholder'=>'e.g. 21, 24, 28','description'=>'Leave empty to display all published workspace packages.']);
        $this->add_responsive_control('column_gap', ['label'=>'Column gap','type'=>\Elementor\Controls_Manager::SLIDER,'size_units'=>['px','rem'],'range'=>['px'=>['min'=>0,'max'=>80],'rem'=>['min'=>0,'max'=>5]],'default'=>['unit'=>'px','size'=>24],'selectors'=>['{{WRAPPER}} .nesta-packages'=>'column-gap: {{SIZE}}{{UNIT}};']]);
        $this->add_responsive_control('row_gap', ['label'=>'Row gap','type'=>\Elementor\Controls_Manager::SLIDER,'size_units'=>['px','rem'],'range'=>['px'=>['min'=>0,'max'=>100],'rem'=>['min'=>0,'max'=>6]],'default'=>['unit'=>'px','size'=>24],'selectors'=>['{{WRAPPER}} .nesta-packages'=>'row-gap: {{SIZE}}{{UNIT}};']]);
        $this->end_controls_section();

        $this->start_controls_section('card_style', ['label'=>'Card','tab'=>\Elementor\Controls_Manager::TAB_STYLE]);
        $this->add_control('card_background', ['label'=>'Background','type'=>\Elementor\Controls_Manager::COLOR,'selectors'=>['{{WRAPPER}} .nesta-package-card'=>'background-color: {{VALUE}};']]);
        $this->add_responsive_control('card_padding', ['label'=>'Padding','type'=>\Elementor\Controls_Manager::DIMENSIONS,'size_units'=>['px','em','%'],'selectors'=>['{{WRAPPER}} .nesta-package-content'=>'padding: {{TOP}}{{UNIT}} {{RIGHT}}{{UNIT}} {{BOTTOM}}{{UNIT}} {{LEFT}}{{UNIT}};']]);
        $this->add_responsive_control('card_radius', ['label'=>'Border radius','type'=>\Elementor\Controls_Manager::DIMENSIONS,'size_units'=>['px','%','em'],'selectors'=>['{{WRAPPER}} .nesta-package-card'=>'border-radius: {{TOP}}{{UNIT}} {{RIGHT}}{{UNIT}} {{BOTTOM}}{{UNIT}} {{LEFT}}{{UNIT}};']]);
        $this->add_group_control(\Elementor\Group_Control_Border::get_type(), ['name'=>'card_border','selector'=>'{{WRAPPER}} .nesta-package-card']);
        $this->add_group_control(\Elementor\Group_Control_Box_Shadow::get_type(), ['name'=>'card_shadow','selector'=>'{{WRAPPER}} .nesta-package-card']);
        $this->add_control('card_hover_lift', ['label'=>'Lift on hover','type'=>\Elementor\Controls_Manager::SWITCHER,'default'=>'yes','selectors'=>['{{WRAPPER}} .nesta-package-card:hover'=>'transform: translateY(-4px);']]);
        $this->end_controls_section();

        $this->start_controls_section('image_style', ['label'=>'Package image','tab'=>\Elementor\Controls_Manager::TAB_STYLE]);
        $this->add_responsive_control('image_height', ['label'=>'Image height','type'=>\Elementor\Controls_Manager::SLIDER,'size_units'=>['px','vh'],'range'=>['px'=>['min'=>80,'max'=>500],'vh'=>['min'=>10,'max'=>70]],'default'=>['unit'=>'px','size'=>190],'selectors'=>['{{WRAPPER}} .nesta-package-image'=>'height: {{SIZE}}{{UNIT}};']]);
        $this->add_responsive_control('image_radius', ['label'=>'Image radius','type'=>\Elementor\Controls_Manager::DIMENSIONS,'size_units'=>['px','%'],'selectors'=>['{{WRAPPER}} .nesta-package-image'=>'border-radius: {{TOP}}{{UNIT}} {{RIGHT}}{{UNIT}} {{BOTTOM}}{{UNIT}} {{LEFT}}{{UNIT}};']]);
        $this->end_controls_section();

        $this->start_controls_section('title_style', ['label'=>'Package title','tab'=>\Elementor\Controls_Manager::TAB_STYLE]);
        $this->add_control('title_color', ['label'=>'Colour','type'=>\Elementor\Controls_Manager::COLOR,'selectors'=>['{{WRAPPER}} .nesta-package-card h3, {{WRAPPER}} .nesta-package-card h3 a'=>'color: {{VALUE}};']]);
        $this->add_group_control(\Elementor\Group_Control_Typography::get_type(), ['name'=>'title_typography','selector'=>'{{WRAPPER}} .nesta-package-card h3']);
        $this->add_responsive_control('title_spacing', ['label'=>'Bottom spacing','type'=>\Elementor\Controls_Manager::SLIDER,'range'=>['px'=>['min'=>0,'max'=>50]],'selectors'=>['{{WRAPPER}} .nesta-package-card h3'=>'margin-bottom: {{SIZE}}{{UNIT}};']]);
        $this->end_controls_section();

        $this->start_controls_section('description_style', ['label'=>'Description','tab'=>\Elementor\Controls_Manager::TAB_STYLE]);
        $this->add_control('description_color', ['label'=>'Colour','type'=>\Elementor\Controls_Manager::COLOR,'selectors'=>['{{WRAPPER}} .nesta-package-description'=>'color: {{VALUE}};']]);
        $this->add_group_control(\Elementor\Group_Control_Typography::get_type(), ['name'=>'description_typography','selector'=>'{{WRAPPER}} .nesta-package-description']);
        $this->end_controls_section();

        $this->start_controls_section('price_style', ['label'=>'Prices','tab'=>\Elementor\Controls_Manager::TAB_STYLE]);
        $this->add_control('price_color', ['label'=>'Price colour','type'=>\Elementor\Controls_Manager::COLOR,'selectors'=>['{{WRAPPER}} .nesta-price strong'=>'color: {{VALUE}};']]);
        $this->add_control('price_label_color', ['label'=>'Label colour','type'=>\Elementor\Controls_Manager::COLOR,'selectors'=>['{{WRAPPER}} .nesta-price span'=>'color: {{VALUE}};']]);
        $this->add_group_control(\Elementor\Group_Control_Typography::get_type(), ['name'=>'price_typography','selector'=>'{{WRAPPER}} .nesta-price strong']);
        $this->end_controls_section();

        $this->start_controls_section('benefits_style', ['label'=>'Benefits','tab'=>\Elementor\Controls_Manager::TAB_STYLE]);
        $this->add_control('benefit_color', ['label'=>'Text colour','type'=>\Elementor\Controls_Manager::COLOR,'selectors'=>['{{WRAPPER}} .nesta-benefits'=>'color: {{VALUE}};']]);
        $this->add_control('benefit_marker_color', ['label'=>'Bullet colour','type'=>\Elementor\Controls_Manager::COLOR,'selectors'=>['{{WRAPPER}} .nesta-benefits li::marker'=>'color: {{VALUE}};']]);
        $this->add_group_control(\Elementor\Group_Control_Typography::get_type(), ['name'=>'benefit_typography','selector'=>'{{WRAPPER}} .nesta-benefits']);
        $this->end_controls_section();

        $this->start_controls_section('button_style', ['label'=>'Book button','tab'=>\Elementor\Controls_Manager::TAB_STYLE]);
        $this->add_control('button_bg', ['label'=>'Background','type'=>\Elementor\Controls_Manager::COLOR,'selectors'=>['{{WRAPPER}} .nesta-button'=>'background-color: {{VALUE}};']]);
        $this->add_control('button_hover_bg', ['label'=>'Hover background','type'=>\Elementor\Controls_Manager::COLOR,'selectors'=>['{{WRAPPER}} .nesta-button:hover'=>'background-color: {{VALUE}};']]);
        $this->add_control('button_color', ['label'=>'Text colour','type'=>\Elementor\Controls_Manager::COLOR,'selectors'=>['{{WRAPPER}} .nesta-button'=>'color: {{VALUE}};']]);
        $this->add_responsive_control('button_radius', ['label'=>'Border radius','type'=>\Elementor\Controls_Manager::DIMENSIONS,'size_units'=>['px','%'],'selectors'=>['{{WRAPPER}} .nesta-button'=>'border-radius: {{TOP}}{{UNIT}} {{RIGHT}}{{UNIT}} {{BOTTOM}}{{UNIT}} {{LEFT}}{{UNIT}};']]);
        $this->add_group_control(\Elementor\Group_Control_Typography::get_type(), ['name'=>'button_typography','selector'=>'{{WRAPPER}} .nesta-button']);
        $this->end_controls_section();
    }

    protected function render() {
        $s = $this->get_settings_for_display();
        $desktop = absint($s['columns'] ?? 3) ?: 3;
        $tablet = absint($s['columns_tablet'] ?? 2) ?: 2;
        $mobile = absint($s['columns_mobile'] ?? 1) ?: 1;
        $layout = in_array(($s['layout'] ?? 'grid'), ['grid','horizontal'], true) ? $s['layout'] : 'grid';
        $ids = sanitize_text_field($s['package_ids'] ?? '');
        wp_enqueue_style('nesta-wsb');
        echo do_shortcode('[nesta_packages columns="'.esc_attr($desktop).'" columns_tablet="'.esc_attr($tablet).'" columns_mobile="'.esc_attr($mobile).'" layout="'.esc_attr($layout).'" ids="'.esc_attr($ids).'"]');
    }
}
