<?php
if (! defined('ABSPATH')) {
	exit;
}

$events = isset($context['events']) && is_array($context['events']) ? $context['events'] : array();
$wrapper_class = isset($context['wrapper_class']) ? (string) $context['wrapper_class'] : 'grimaas-facebook-events';
$show_description = ! empty($context['show_description']);
$show_image = ! empty($context['show_image']);
$button_text = isset($context['button_text']) ? (string) $context['button_text'] : __('Se event', 'grimaas-facebook-events');
?>
<section class="<?php echo esc_attr($wrapper_class); ?>">
	<?php foreach ($events as $event) : ?>
		<?php
		$title = ! empty($event['name']) ? (string) $event['name'] : __('Arrangement pa Facebook', 'grimaas-facebook-events');
		$start_label = ! empty($event['formatted_start']) ? (string) $event['formatted_start'] : __('Dato kommer', 'grimaas-facebook-events');
		$event_url = ! empty($event['event_url']) ? (string) $event['event_url'] : 'https://www.facebook.com/';
		$event_dom_id = ! empty($event['id']) ? preg_replace('/[^a-zA-Z0-9_-]/', '', (string) $event['id']) : uniqid('gfe_', false);
		$has_real_description = ! empty($event['description']);
		?>
		<article class="grimaas-facebook-events__card">
			<?php if ($show_image && ! empty($event['cover_url'])) : ?>
				<a class="grimaas-facebook-events__media" href="<?php echo esc_url($event_url); ?>" target="_blank" rel="noopener noreferrer">
					<img src="<?php echo esc_url($event['cover_url']); ?>" alt="<?php echo esc_attr($title); ?>" loading="lazy" />
				</a>
			<?php endif; ?>

			<div class="grimaas-facebook-events__content">
				<p class="grimaas-facebook-events__eyebrow"><?php echo esc_html__('Facebook event', 'grimaas-facebook-events'); ?></p>
				<h3 class="grimaas-facebook-events__title"><?php echo esc_html($title); ?></h3>

				<div class="grimaas-facebook-events__meta">
					<span class="grimaas-facebook-events__date"><?php echo esc_html($start_label); ?></span>
				</div>

				<?php if ($show_description && $has_real_description) : ?>
					<details class="grimaas-facebook-events__details">
						<summary class="grimaas-facebook-events__summary" aria-controls="gfe-desc-<?php echo esc_attr($event_dom_id); ?>">
							<span class="grimaas-facebook-events__summary-label grimaas-facebook-events__summary-label--more"><?php echo esc_html__('Vis mer', 'grimaas-facebook-events'); ?></span>
							<span class="grimaas-facebook-events__summary-label grimaas-facebook-events__summary-label--less"><?php echo esc_html__('Vis mindre', 'grimaas-facebook-events'); ?></span>
						</summary>
						<div id="gfe-desc-<?php echo esc_attr($event_dom_id); ?>" class="grimaas-facebook-events__description-wrap">
							<p class="grimaas-facebook-events__description"><?php echo esc_html((string) $event['description']); ?></p>
						</div>
					</details>
				<?php endif; ?>

				<p class="grimaas-facebook-events__footer">
					<a class="grimaas-facebook-events__button" href="<?php echo esc_url($event_url); ?>" target="_blank" rel="noopener noreferrer">
						<?php echo esc_html($button_text); ?>
					</a>
				</p>
			</div>
		</article>
	<?php endforeach; ?>
</section>
