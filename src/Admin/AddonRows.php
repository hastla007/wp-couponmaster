<?php
/**
 * Settings rows of add-ons in the "Vouchers" settings tab (SET-VC-27).
 *
 * @package VCAP\Admin
 */

namespace VCAP\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * Lets an add-on show its own settings in a section of the "Vouchers" tab and save them in its own option – the
 * same form as in the other Captain cores (canonical row: id, section, title, text, link, render, replaces).
 *
 * - Filter "vcap_settings_addon_rows" ($rows, $section) adds rows. The core prints title (as label of the input with
 *   id $row['input_id']), the add-on's own render( $row ) output (its inputs with its own name attributes; the main
 *   input uses id $row['input_id'] and aria-describedby $row['description_id'] when that is not empty), the text and
 *   an https link. WooCommerce stores
 *   nothing for these rows (is_option false), so no stray option named like the row is created.
 * - Action "vcap_settings_saved" ($section) runs after WooCommerce saved the core fields of the section – its nonce
 *   and the capability manage_woocommerce are checked by then. The add-on reads its inputs there and saves them.
 * - 'replaces' => '<hint id>' removes the matching hint line (config/pro-hints.php), as for core fields.
 *
 * "vcap_settings_fields" stays for WooCommerce-native fields of the core; it saves every field id as an option of
 * its own and is not meant for add-ons.
 *
 * @since 1.3.0
 */
final class AddonRows {
	/** Field type rendered by render(). */
	public const FIELD_TYPE = 'vcap_addon_row';

	/**
	 * Hook: field type.
	 */
	public function register(): void {
		add_action( 'woocommerce_admin_field_' . self::FIELD_TYPE, array( self::class, 'render' ) );
	}

	/**
	 * The add-on rows of a section, checked: id, title and a callable render are required, the link must be https.
	 *
	 * @param string $section Section id ('' = General).
	 * @return array<int, array{id:string, section:string, title:string, text:string, link:string, render:callable, replaces:array<int, string>}>
	 */
	public static function rows( string $section ): array {
		/**
		 * Settings rows of add-ons in a section of the "Vouchers" settings tab (args: list of rows, section id – ''
		 * is "General"). Row: id, section (default: the current one), title, text, link (https), render (callable,
		 * prints the add-on's own inputs), replaces (hint ids). The core stores nothing for a row; the add-on saves
		 * its inputs on "vcap_settings_saved".
		 *
		 * @since 1.3.0 (contract 1.10.0)
		 * @param array<int, array<string, mixed>> $rows    Rows.
		 * @param string                           $section Section id.
		 */
		$list = apply_filters( 'vcap_settings_addon_rows', array(), $section );
		$out  = array();
		$seen = array();
		foreach ( is_array( $list ) ? $list : array() as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$id          = sanitize_key( (string) ( $row['id'] ?? '' ) );
			$row_section = sanitize_title( (string) ( $row['section'] ?? $section ) );
			$title       = trim( wp_strip_all_tags( (string) ( $row['title'] ?? '' ) ) );
			$link        = trim( (string) ( $row['link'] ?? '' ) );
			$render      = $row['render'] ?? null;
			if ( '' === $id || '' === $title || ! is_callable( $render ) || $row_section !== $section || isset( $seen[ $id ] ) || ( '' !== $link && ! str_starts_with( $link, 'https://' ) ) ) {
				continue;
			}
			$seen[ $id ] = true;
			$out[]       = array(
				'id'       => $id,
				'section'  => $row_section,
				'title'    => $title,
				'text'     => trim( wp_strip_all_tags( (string) ( $row['text'] ?? '' ) ) ),
				'link'     => $link,
				'render'   => $render,
				'replaces' => array_values( array_filter( array_map( static fn( $r ) => sanitize_key( (string) $r ), (array) ( $row['replaces'] ?? array() ) ) ) ),
			);
		}
		return $out;
	}

	/**
	 * The fields of a section with one block of add-on rows appended (before the hint lines, so 'replaces' works).
	 *
	 * @param array<int, array<string, mixed>> $fields  Fields of the section.
	 * @param string                           $section Section id ('' = General).
	 * @return array<int, array<string, mixed>>
	 */
	public static function append( array $fields, string $section ): array {
		$rows = self::rows( $section );
		if ( array() === $rows ) {
			return $fields;
		}
		$block = 'vcap_addon_rows_' . ( '' === $section ? 'general' : $section );
		$lines = array();
		foreach ( $rows as $row ) {
			$lines[] = array(
				'id'        => 'vcap_addon_' . $row['id'],
				'type'      => self::FIELD_TYPE,
				'title'     => $row['title'],
				'desc'      => $row['text'],
				'link'      => $row['link'],
				'row'       => $row,
				'replaces'  => $row['replaces'],
				'is_option' => false,
			);
		}
		return array_merge(
			$fields,
			array(
				array(
					'title' => __( 'Add-on settings', 'voucher-captain' ),
					'type'  => 'title',
					'id'    => $block,
				),
			),
			$lines,
			array(
				array(
					'type' => 'sectionend',
					'id'   => $block,
				),
			)
		);
	}

	/**
	 * The id the main input of an add-on row uses (the row title is its label).
	 *
	 * @param string $row_id Row id.
	 */
	public static function input_id( string $row_id ): string {
		return 'vcap_addon_' . sanitize_key( $row_id );
	}

	/**
	 * Renders an add-on row: title, the add-on's own output, text and link. A failing render is logged, the page
	 * keeps working.
	 *
	 * @param array<string, mixed> $field Field.
	 */
	public static function render( $field ): void {
		$field    = is_array( $field ) ? $field : array();
		$row      = is_array( $field['row'] ?? null ) ? $field['row'] : array();
		$link     = (string) ( $field['link'] ?? '' );
		$text     = (string) ( $field['desc'] ?? '' );
		$input_id = self::input_id( (string) ( $row['id'] ?? '' ) );
		$desc_id  = $input_id . '-description';
		// The add-on's main input uses id input_id and aria-describedby description_id (API.md, SET-VC-27), so the
		// row title becomes its accessible name and the text its description.
		$row['input_id']       = $input_id;
		$row['description_id'] = ( '' !== $text || '' !== $link ) ? $desc_id : '';
		echo '<tr class="vcap-addon-row"><th scope="row" class="titledesc"><label for="' . esc_attr( $input_id ) . '">' . esc_html( (string) ( $field['title'] ?? '' ) ) . '</label></th><td class="forminp">';
		if ( isset( $row['render'] ) && is_callable( $row['render'] ) ) {
			try {
				call_user_func( $row['render'], $row );
			} catch ( \Throwable $e ) {
				if ( function_exists( 'wc_get_logger' ) ) {
					wc_get_logger()->log( 'error', sprintf( 'Settings row "%s" of an add-on failed: %s', (string) ( $row['id'] ?? '' ), $e->getMessage() ), array( 'source' => 'voucher-captain' ) );
				}
				echo '<p class="description">' . esc_html__( 'This setting of an add-on could not be shown.', 'voucher-captain' ) . '</p>';
			}
		}
		if ( '' !== $text || '' !== $link ) {
			echo '<p class="description" id="' . esc_attr( $desc_id ) . '">' . esc_html( $text );
			if ( '' !== $link ) {
				echo ' <a href="' . esc_url( $link ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Learn more', 'voucher-captain' ) . '<span class="screen-reader-text"> ' . esc_html__( '(opens in a new tab)', 'voucher-captain' ) . '</span></a>';
			}
			echo '</p>';
		}
		echo '</td></tr>';
	}
}
