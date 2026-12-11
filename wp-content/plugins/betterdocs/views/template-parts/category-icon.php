<?php
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- view template receives variables via extract(); prefixing is impractical.

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}
if ( ! $show_icon ) {
	return;
}

	$category_icon_meta_key = empty( $term_icon_meta_key ) ? 'doc_category_image-id' : $term_icon_meta_key;
	$cat_icon_id            = get_term_meta( $term_id, $category_icon_meta_key, true );

	$attr['alt'] = 'betterdocs-category-icon';

if ( isset( $cat_icon_id ) && ( isset( $category_icon ) && ( $category_icon == 'folder' || $category_icon == 'folder-open' ) ) ) {
	$attr['class'] = [ 'betterdocs-category-folder-img' ];
} else {
	$attr['class'] = [ 'betterdocs-category-icon-img' ];
}

	$icon_width = $icon_height = 0;

if ( $cat_icon_id ) {
	$icon_src    = wp_get_attachment_image_src( $cat_icon_id, 'thumbnail' );
	$icon_url    = $icon_src ? $icon_src[0] : false;
	$icon_width  = $icon_src && ! empty( $icon_src[1] ) ? (int) $icon_src[1] : 0;
	$icon_height = $icon_src && ! empty( $icon_src[2] ) ? (int) $icon_src[2] : 0;
	$attr['alt'] = get_post_meta( $cat_icon_id, '_wp_attachment_image_alt', true );
} else {
	$icon_url = betterdocs()->assets->icon( 'betterdocs-cat-icon.svg', true );
	// Intrinsic size of the bundled fallback icon (height="128", viewBox="0 0 60 60").
	$icon_width = $icon_height = 128;
}

	$attr['src'] = esc_url( $icon_url );

	/**
	 * Emit intrinsic dimensions so `width: auto` stays resolvable.
	 *
	 * The icon CSS only constrains height, so the width depends on the image's
	 * intrinsic aspect ratio. Lazy-loading plugins swap `src` for a placeholder
	 * that has none, and without width/height attributes the browser falls back
	 * to the 300px default object size — blowing the icon out to 300px wide and
	 * pushing the category title past the viewport.
	 */
if ( $icon_width && $icon_height ) {
	$attr['width']  = $icon_width;
	$attr['height'] = $icon_height;
}

	$image_attributes = betterdocs()->template_helper->get_html_attributes( $attr );
?>

<div class="betterdocs-category-icon">
	<?php
	if ( isset( $category_icon ) && $category_icon == 'folder' ) {
		if ( $cat_icon_id ) {
			echo '<span class="betterdocs-folder-icon">';
			echo wp_kses_post( '<img ' . $image_attributes . ' />' );
			echo '</span>';
		} else {
			betterdocs()->template_helper->icon( 'folder', true );
		}
	} elseif ( isset( $category_icon ) && $category_icon == 'folder-open' ) {
		if ( $cat_icon_id ) {
			echo '<span class="betterdocs-folder-icon">';
			echo wp_kses_post( '<img ' . $image_attributes . ' />' );
			echo '</span>';
		} else {
			betterdocs()->template_helper->icon( 'folder-open', true );
		}
	} else {
		echo wp_kses_post( '<img ' . $image_attributes . ' />' );
	}
	?>
</div>
