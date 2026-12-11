<?php
namespace WPDeveloper\BetterDocs\Utils;

class Node {
	public $title;
	public $tag;
	public $tag_number;
	public $key;
	/**
	 * Summary of $items
	 * @var array
	 */
	public $items;

	/**
	 * A heading's ToC label: its text plus inline markup only.
	 *
	 * Stripping every tag flattened H<sub>2</sub>O to H2O and removed the
	 * `<span class="wp-katex-eq">` that client-side math renderers select on, so
	 * a math heading could never be typeset in the ToC (#151). Block-level and
	 * interactive markup (the heading tag itself, links, images) stays out.
	 *
	 * @since 4.9.8
	 *
	 * @param string $title Heading HTML.
	 * @return string
	 */
	public static function label( $title ) {
		$allowed = [
			'span'   => [
				'class'        => true,
				'style'        => true,
				'data-display' => true
			],
			'sub'    => [],
			'sup'    => [],
			'em'     => [],
			'strong' => [],
			'code'   => [],
			'i'      => [],
			'b'      => []
		];

		// Like wp_strip_all_tags(), drop script/style contents, not just the tags.
		$title = preg_replace( '@<(script|style)[^>]*?>.*?</\\1>@si', '', (string) $title );

		return trim( wp_kses( $title, $allowed ) );
	}

	public function print( $items, $toc_hierarchy, $level ) {
		$html = '';
		if ( ! empty( $items ) ) {
			$toc_hierarchy_class = ( $toc_hierarchy != 'off' && $toc_hierarchy != '' ) ? 'toc-list betterdocs-hierarchial-toc' : 'toc-list';
			$html               .= $level === 1 ? '<ul class = "' . $toc_hierarchy_class . '">' : '<ul class = "betterdocs-toc-list-level-' . $level . '">';
			foreach ( $items as $item ) {
				$html .= '<li class = "betterdocs-toc-heading-level-' . ( $item->key ) . '">';
				// One wrapper keeps the label's inline markup in normal inline flow:
				// some layouts make the link a flex container (layout 8), which
				// would split text and <sub>/<span> into separate flex items.
				$html .= '<a href="#' . esc_attr( $item->tag_number ) . '"><span class="betterdocs-toc-label">' . self::label( $item->title ) . '</span></a>';
				if ( ! empty( $items ) ) {
					$html .= $this->print( $item->items, $toc_hierarchy, ++$level );
				} else {
					$level = 1;
					break;
				}
				$html .= '</li>';
			}
			$html .= '</ul>';
		}
		return $html;
	}
}
