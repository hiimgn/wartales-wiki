<?php
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- view template receives variables via extract(); prefixing is impractical.

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}
/**
 * Template part for BetterDocs Code Snippet Tab.
 *
 * Reuses the Code Snippet shell (wrapper / header / panels / copy button / dark
 * + light themes / line numbers). Instead of a language dropdown it renders a
 * row of HTTP-status tabs — one per response — each switching a code panel.
 *
 * @var array  $responses  [ { status, language, code } ] — one tab per entry.
 * @var bool   $show_copy_button
 * @var bool   $show_header        Header bar + copy button. With 2+ responses the
 *                                  status tabs still render when this is off.
 * @var bool   $show_line_numbers
 * @var string $theme
 * @var string $block_id (optional)
 * @var string $widget_type (optional)
 */

use WPDeveloper\BetterDocs\Utils\Helper;

if ( empty( $responses ) || ! is_array( $responses ) ) {
    return;
}

// Drop entries with no code so empty tabs never render.
$responses = array_values( array_filter( $responses, function ( $r ) {
    return is_array( $r ) && '' !== (string) ( isset( $r['code'] ) ? $r['code'] : '' );
} ) );

if ( empty( $responses ) ) {
    return;
}

$snippet_id          = isset( $block_id ) && $block_id ? $block_id : 'betterdocs-code-snippet-tab-' . wp_rand( 1000, 9999 );
$show_copy_button    = isset( $show_copy_button ) ? $show_copy_button : true;
$show_header         = isset( $show_header ) ? $show_header : true;
$show_line_numbers   = isset( $show_line_numbers ) ? $show_line_numbers : false;
$theme               = sanitize_text_field( isset( $theme ) ? $theme : 'light' );

// The status tabs live in the header, but with more than one response they are
// the only way to reach the others: keep the tab row when the header is hidden
// and drop just the copy button that shares it (#156).
$has_tabs         = $show_header || count( $responses ) > 1;
$show_copy_button = $show_header && $show_copy_button;

$active        = $responses[0];
$active_lang   = sanitize_text_field( isset( $active['language'] ) ? $active['language'] : 'json' );

// First digit of the status → the `--Nxx` colour bucket (2xx green, 4xx red…).
$status_class = function ( $status ) {
    $status = trim( (string) $status );
    $digit  = ( '' !== $status && ctype_digit( $status[0] ) ) ? $status[0] : '';
    return '' !== $digit ? 'betterdocs-api-response--' . $digit . 'xx' : '';
};

wp_enqueue_script( 'betterdocs-code-snippet-tab' );
wp_enqueue_style( 'betterdocs-code-snippet-tab' );
?>

<div class="betterdocs-code-snippet-wrapper betterdocs-code-snippet-tab theme-<?php echo esc_attr( $theme ); ?> <?php echo esc_attr( $snippet_id ); ?> is-multi-tab"
     id="<?php echo esc_attr( $snippet_id ); ?>"
     data-language="<?php echo esc_attr( $active_lang ); ?>"
     data-copy-button="<?php echo $show_copy_button ? 'true' : 'false'; ?>">

    <?php if ( $has_tabs ) : ?>
        <div class="betterdocs-code-snippet-header betterdocs-file-preview-header betterdocs-code-snippet-tab-header<?php echo $show_header ? '' : ' is-tabs-only'; ?>">
            <div class="betterdocs-file-preview-left">
                <div class="betterdocs-code-snippet-tabs" role="tablist" aria-label="<?php esc_attr_e( 'Responses', 'betterdocs' ); ?>">
                    <?php foreach ( $responses as $i => $response ) : ?>
                        <?php
                        $status  = isset( $response['status'] ) ? (string) $response['status'] : '';
                        $s_class = $status_class( $status );
                        ?>
                        <button type="button"
                                class="betterdocs-code-snippet-tab-item<?php echo 0 === $i ? ' is-active' : ''; ?> <?php echo esc_attr( $s_class ); ?>"
                                id="<?php echo esc_attr( $snippet_id . '-tab-' . $i ); ?>"
                                role="tab"
                                aria-selected="<?php echo 0 === $i ? 'true' : 'false'; ?>"
                                aria-controls="<?php echo esc_attr( $snippet_id . '-panel-' . $i ); ?>"
                                tabindex="<?php echo 0 === $i ? '0' : '-1'; ?>"
                                data-tab-index="<?php echo esc_attr( $i ); ?>">
                            <span class="betterdocs-code-snippet-tab-dot <?php echo esc_attr( $s_class ); ?>"></span>
                            <span class="betterdocs-code-snippet-tab-label"><?php echo esc_html( '' !== $status ? $status : ( $i + 1 ) ); ?></span>
                        </button>
                    <?php endforeach; ?>
                </div>
            </div>

            <div class="betterdocs-file-preview-right">
                <?php if ( $show_copy_button ) : ?>
                    <?php Helper::code_snippet_copy_button(); ?>
                <?php endif; ?>
            </div>
        </div>
    <?php endif; ?>

    <div class="betterdocs-code-snippet-content">
        <?php foreach ( $responses as $i => $response ) : ?>
            <?php
            $v_lang = sanitize_text_field( isset( $response['language'] ) ? $response['language'] : 'json' );
            $v_code = (string) ( isset( $response['code'] ) ? $response['code'] : '' );
            ?>
            <div class="betterdocs-code-snippet-panel<?php echo 0 === $i ? ' is-active' : ''; ?>"
                 id="<?php echo esc_attr( $snippet_id . '-panel-' . $i ); ?>"
                 <?php if ( $has_tabs ) : ?>role="tabpanel" aria-labelledby="<?php echo esc_attr( $snippet_id . '-tab-' . $i ); ?>" tabindex="0"<?php endif; ?>
                 data-tab-index="<?php echo esc_attr( $i ); ?>"
                 <?php echo 0 === $i ? '' : 'hidden'; ?>>
                <?php if ( $show_line_numbers ) : ?>
                    <div class="betterdocs-code-snippet-line-numbers" aria-hidden="true">
                        <?php foreach ( range( 1, max( 1, substr_count( $v_code, "\n" ) + 1 ) ) as $line_num ) : ?>
                            <div class="line-number"><?php echo esc_html( $line_num ); ?></div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>

                <pre class="betterdocs-code-snippet-code language-<?php echo esc_attr( $v_lang ); ?>"><code class="language-<?php echo esc_attr( $v_lang ); ?>"><?php echo esc_html( $v_code ); ?></code></pre>
            </div>
        <?php endforeach; ?>
    </div>
</div>
