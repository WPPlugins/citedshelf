<?php
/**
 * One-click product improvement: AI suggests better titles, descriptions,
 * brand and attributes; the owner previews, applies, and can undo.
 *
 * @package CitedShelf
 */

defined( 'ABSPATH' ) || exit;

/**
 * Enricher.
 */
class CitedShelf_Enricher {

	const META_BACKUP = '_citedshelf_backup';

	/**
	 * Ask the AI for improvements to one product.
	 *
	 * @param int $product_id Product id.
	 * @return array|WP_Error Suggestion.
	 */
	public static function suggest( $product_id ) {
		$product = wc_get_product( $product_id );
		if ( ! $product ) {
			return new WP_Error( 'citedshelf_no_product', __( 'Product not found.', 'citedshelf' ) );
		}
		$attrs = array();
		foreach ( $product->get_attributes() as $key => $attr ) {
			$name           = is_object( $attr ) ? wc_attribute_label( $attr->get_name() ) : $key;
			$attrs[ $name ] = $product->get_attribute( is_object( $attr ) ? $attr->get_name() : $key );
		}
		$cats = wp_get_post_terms( $product->get_id(), 'product_cat', array( 'fields' => 'names' ) );

		$input = wp_json_encode(
			array(
				'title'             => $product->get_name(),
				'short_description' => self::plain( $product->get_short_description() ),
				'description'       => self::plain( $product->get_description() ),
				'categories'        => is_wp_error( $cats ) ? array() : $cats,
				'attributes'        => $attrs,
				'brand'             => CitedShelf_Scanner::get_brand( $product ),
				'price'             => $product->get_price(),
				'currency'          => get_woocommerce_currency(),
				'store_language'    => self::language(),
			),
			JSON_UNESCAPED_UNICODE
		);

		$instructions = implode(
			"\n",
			array(
				'You improve WooCommerce product data so AI shopping assistants (ChatGPT, Gemini, Perplexity) understand and recommend the product.',
				'Rules:',
				'- Use ONLY facts present in the input. Never invent specifications, materials, sizes, certifications, GTINs, prices or claims.',
				'- Write in the store language given in "store_language".',
				'- title: 20-150 characters. Pattern: brand (if known) + product type + key distinguishing detail. No promotional words, no ALL CAPS, no emojis.',
				'- short_description: 1-2 plain sentences saying what it is and who it is for.',
				'- description: 300-1200 characters, plain text, short paragraphs separated by blank lines, covering use, features and who it suits, only from the input.',
				'- brand: the brand if stated in the input, otherwise an empty string.',
				'- attributes: up to 8 useful attributes stated or clearly implied in the input (e.g. Material, Colour, Size, Capacity, Age range). Empty list if none.',
				'- missing: short notes on facts the owner should add because they are not in the input (e.g. "Add the GTIN barcode", "State the dimensions").',
			)
		);

		$schema = array(
			'type'                 => 'object',
			'additionalProperties' => false,
			'required'             => array( 'title', 'short_description', 'description', 'brand', 'attributes', 'missing' ),
			'properties'           => array(
				'title'             => array( 'type' => 'string' ),
				'short_description' => array( 'type' => 'string' ),
				'description'       => array( 'type' => 'string' ),
				'brand'             => array( 'type' => 'string' ),
				'attributes'        => array(
					'type'  => 'array',
					'items' => array(
						'type'                 => 'object',
						'additionalProperties' => false,
						'required'             => array( 'name', 'value' ),
						'properties'           => array(
							'name'  => array( 'type' => 'string' ),
							'value' => array( 'type' => 'string' ),
						),
					),
				),
				'missing'           => array(
					'type'  => 'array',
					'items' => array( 'type' => 'string' ),
				),
			),
		);

		$obj = CitedShelf_AI::json( $instructions, $input, $schema );
		if ( is_wp_error( $obj ) ) {
			return $obj;
		}
		$suggestion = self::clean( $obj );
		set_transient( 'citedshelf_sugg_' . $product->get_id(), $suggestion, DAY_IN_SECONDS );
		return array(
			'current'    => array(
				'title'             => $product->get_name(),
				'short_description' => self::plain( $product->get_short_description() ),
				'description'       => self::plain( $product->get_description() ),
				'brand'             => CitedShelf_Scanner::get_brand( $product ),
			),
			'suggestion' => $suggestion,
		);
	}

	/**
	 * Apply the stored suggestion (only the fields the owner ticked).
	 *
	 * @param int      $product_id Product id.
	 * @param string[] $fields     title|short_description|description|brand|attributes.
	 * @return array|WP_Error New score.
	 */
	public static function apply( $product_id, array $fields ) {
		$product    = wc_get_product( $product_id );
		$suggestion = get_transient( 'citedshelf_sugg_' . (int) $product_id );
		if ( ! $product || ! is_array( $suggestion ) ) {
			return new WP_Error( 'citedshelf_expired', __( 'Suggestion expired. Generate it again.', 'citedshelf' ) );
		}
		$attr_backup = array();
		foreach ( $product->get_attributes() as $key => $attr ) {
			if ( is_object( $attr ) ) {
				$attr_backup[ $key ] = array(
					'name'      => $attr->get_name(),
					'options'   => $attr->get_options(),
					'visible'   => $attr->get_visible(),
					'variation' => $attr->get_variation(),
					'id'        => $attr->get_id(),
					'position'  => $attr->get_position(),
				);
			}
		}
		update_post_meta(
			$product->get_id(),
			self::META_BACKUP,
			array(
				'time'              => time(),
				'title'             => $product->get_name(),
				'short_description' => $product->get_short_description(),
				'description'       => $product->get_description(),
				'brand_meta'        => get_post_meta( $product->get_id(), '_citedshelf_brand', true ),
				'brand_terms'       => taxonomy_exists( 'product_brand' ) ? wp_get_object_terms( $product->get_id(), 'product_brand', array( 'fields' => 'ids' ) ) : array(),
				'attributes'        => $attr_backup,
			)
		);

		if ( in_array( 'title', $fields, true ) && '' !== $suggestion['title'] ) {
			$product->set_name( $suggestion['title'] );
		}
		if ( in_array( 'short_description', $fields, true ) && '' !== $suggestion['short_description'] ) {
			$product->set_short_description( wpautop( esc_html( $suggestion['short_description'] ) ) );
		}
		if ( in_array( 'description', $fields, true ) && '' !== $suggestion['description'] ) {
			$product->set_description( wpautop( esc_html( $suggestion['description'] ) ) );
		}
		if ( in_array( 'attributes', $fields, true ) && ! empty( $suggestion['attributes'] ) ) {
			$attributes = $product->get_attributes();
			$existing   = array();
			foreach ( $attributes as $a ) {
				if ( is_object( $a ) ) {
					$existing[] = strtolower( wc_attribute_label( $a->get_name() ) );
				}
			}
			$pos = count( $attributes );
			foreach ( $suggestion['attributes'] as $pair ) {
				if ( in_array( strtolower( $pair['name'] ), $existing, true ) ) {
					continue; // Never overwrite the owner's own attributes.
				}
				$a = new WC_Product_Attribute();
				$a->set_id( 0 );
				$a->set_name( $pair['name'] );
				$a->set_options( array( $pair['value'] ) );
				$a->set_visible( true );
				$a->set_variation( false );
				$a->set_position( $pos++ );
				$attributes[ sanitize_title( $pair['name'] ) ] = $a;
			}
			$product->set_attributes( $attributes );
		}
		$product->save();

		if ( in_array( 'brand', $fields, true ) && '' !== $suggestion['brand'] ) {
			if ( taxonomy_exists( 'product_brand' ) ) {
				wp_set_object_terms( $product->get_id(), $suggestion['brand'], 'product_brand', false );
			} else {
				update_post_meta( $product->get_id(), '_citedshelf_brand', $suggestion['brand'] );
			}
		}

		$fresh  = wc_get_product( $product->get_id() );
		$result = CitedShelf_Scanner::score_product( $fresh );
		update_post_meta( $product->get_id(), CitedShelf_Scanner::META_SCORE, $result['score'] );
		update_post_meta( $product->get_id(), CitedShelf_Scanner::META_ISSUES, $result['issues'] );
		delete_transient( 'citedshelf_sugg_' . $product->get_id() );
		return $result;
	}

	/**
	 * Restore the values saved before the last apply.
	 *
	 * @param int $product_id Product id.
	 * @return array|WP_Error New score.
	 */
	public static function undo( $product_id ) {
		$product = wc_get_product( $product_id );
		$b       = get_post_meta( (int) $product_id, self::META_BACKUP, true );
		if ( ! $product || ! is_array( $b ) ) {
			return new WP_Error( 'citedshelf_no_backup', __( 'Nothing to undo for this product.', 'citedshelf' ) );
		}
		$product->set_name( $b['title'] );
		$product->set_short_description( $b['short_description'] );
		$product->set_description( $b['description'] );
		$attributes = array();
		foreach ( (array) $b['attributes'] as $key => $d ) {
			$a = new WC_Product_Attribute();
			$a->set_id( (int) $d['id'] );
			$a->set_name( $d['name'] );
			$a->set_options( $d['options'] );
			$a->set_visible( $d['visible'] );
			$a->set_variation( $d['variation'] );
			$a->set_position( (int) $d['position'] );
			$attributes[ $key ] = $a;
		}
		$product->set_attributes( $attributes );
		$product->save();
		if ( taxonomy_exists( 'product_brand' ) ) {
			wp_set_object_terms( $product->get_id(), array_map( 'intval', (array) $b['brand_terms'] ), 'product_brand', false );
		}
		if ( '' === (string) $b['brand_meta'] ) {
			delete_post_meta( $product->get_id(), '_citedshelf_brand' );
		} else {
			update_post_meta( $product->get_id(), '_citedshelf_brand', $b['brand_meta'] );
		}
		delete_post_meta( $product->get_id(), self::META_BACKUP );
		$result = CitedShelf_Scanner::score_product( wc_get_product( $product->get_id() ) );
		update_post_meta( $product->get_id(), CitedShelf_Scanner::META_SCORE, $result['score'] );
		update_post_meta( $product->get_id(), CitedShelf_Scanner::META_ISSUES, $result['issues'] );
		return $result;
	}

	/**
	 * Sanitise an AI suggestion.
	 *
	 * @param array $o Raw.
	 * @return array
	 */
	private static function clean( array $o ) {
		$attrs = array();
		foreach ( array_slice( (array) ( $o['attributes'] ?? array() ), 0, 8 ) as $pair ) {
			$n = sanitize_text_field( (string) ( $pair['name'] ?? '' ) );
			$v = sanitize_text_field( (string) ( $pair['value'] ?? '' ) );
			if ( '' !== $n && '' !== $v ) {
				$attrs[] = array(
					'name'  => mb_substr( $n, 0, 60 ),
					'value' => mb_substr( $v, 0, 120 ),
				);
			}
		}
		return array(
			'title'             => mb_substr( sanitize_text_field( (string) ( $o['title'] ?? '' ) ), 0, 150 ),
			'short_description' => sanitize_textarea_field( (string) ( $o['short_description'] ?? '' ) ),
			'description'       => sanitize_textarea_field( (string) ( $o['description'] ?? '' ) ),
			'brand'             => mb_substr( sanitize_text_field( (string) ( $o['brand'] ?? '' ) ), 0, 70 ),
			'attributes'        => $attrs,
			'missing'           => array_slice( array_map( 'sanitize_text_field', (array) ( $o['missing'] ?? array() ) ), 0, 6 ),
		);
	}

	/**
	 * HTML to plain text.
	 *
	 * @param string $html HTML.
	 * @return string
	 */
	private static function plain( $html ) {
		$t = wp_strip_all_tags( strip_shortcodes( (string) $html ) );
		return trim( preg_replace( "/\n{3,}/", "\n\n", html_entity_decode( $t, ENT_QUOTES, 'UTF-8' ) ) );
	}

	/**
	 * Store language name for the prompt.
	 *
	 * @return string
	 */
	private static function language() {
		$set = trim( (string) CitedShelf_Settings::get( 'language' ) );
		return '' !== $set ? $set : get_locale();
	}
}
