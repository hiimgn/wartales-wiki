<?php

namespace WPDeveloper\BetterDocs\Shortcodes;

use WPDeveloper\BetterDocs\Core\Shortcode;

class ReadingTime extends Shortcode {
	public function get_name() {
		return 'betterdocs_reading_time';
	}

	public function get_style_depends() {
		return [ 'reading-time' ];
	}

	public function default_attributes() {
		return [
			'reading_title'         => '',
			'reading_text'          => __( 'min read', 'betterdocs' ),
			'singular_reading_text' => __( 'min read', 'betterdocs' ),
			'content'               => __( 'Reading Time', 'betterdocs' ),
			'the_content'           => get_the_content()
		];
	}

	public function render( $atts, $content = null ) {
		$this->views( 'shortcodes/reading-time' );
	}

	public function view_params() {
		$single_doc_content        = $this->attributes['the_content'];
		$content_without_html_tags = wp_strip_all_tags( $single_doc_content );
		preg_match_all( '/<[^>]*>|[\p{L}\p{M}]+/u', $content_without_html_tags, $matches );
		$reading_total_words = ! empty( $matches[0] ) ? count( $matches[0] ) : count( [] );

		// Assume an adult reads 200 words per minute and round to the nearest
		// minute; under 200 words reads as "< 1". The old expression took a
		// minute *off* whenever the remainder was under 30 seconds, so 400 words
		// showed 1 minute and 1000 showed 4 (#248).
		$minutes = $reading_total_words < 200 ? '< 1' : (int) round( $reading_total_words / 200 );
		$post_id = get_the_ID();

		$est_reading_text = ! empty( get_post_meta( $post_id, '_betterdocs_est_reading_text', true ) ) ? get_post_meta( $post_id, '_betterdocs_est_reading_text', true ) : '';
		$calculate_time   = $minutes . ' ' . ( (int) $minutes <= 1 ? $this->attributes['singular_reading_text'] : $this->attributes['reading_text'] );
		$calculate_time   = ! empty( $est_reading_text ) ? $est_reading_text : $calculate_time;

		return [
			'reading_title' => $this->attributes['reading_title'],
			'time'          => $calculate_time
		];
	}
}
