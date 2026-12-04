<?php
/**
 * Products without a weight: couriers price them at the default weight (filter
 * nashenski_rate_default_weight, 1 kg), which is a guess. The courier settings tab counts them and
 * links to the products list filtered to them.
 *
 * @package Nashenski
 */

namespace Nashenski\Courier;

defined( 'ABSPATH' ) || exit;

/**
 * Counts and lists the products that ship at the default weight.
 */
class Default_Weight {

	/**
	 * Products list argument that shows only these products.
	 */
	const FILTER = 'nashenski_no_weight';

	/**
	 * Counting stops here; the notice then says "500+".
	 */
	const LIMIT = 500;

	/**
	 * Products that ship at the default weight, at most $limit: a simple product, or the parent of a
	 * variation, whose weight is empty or zero (a variation without its own weight has its parent's).
	 * Virtual products and the variable, grouped and external products themselves are not shipped.
	 *
	 * @param int $limit Most ids.
	 * @return int[]
	 */
	public static function product_ids( $limit ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one capped query on two admin screens; no API filters by an empty weight.
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT DISTINCT IF( p.post_type = 'product_variation', p.post_parent, p.ID )
				FROM {$wpdb->posts} p
				LEFT JOIN {$wpdb->postmeta} w ON w.post_id = p.ID AND w.meta_key = '_weight'
				LEFT JOIN {$wpdb->postmeta} pw ON pw.post_id = p.post_parent AND pw.meta_key = '_weight'
				LEFT JOIN {$wpdb->postmeta} v ON v.post_id = p.ID AND v.meta_key = '_virtual'
				WHERE p.post_type IN ( 'product', 'product_variation' ) AND p.post_status = 'publish'
				AND COALESCE( v.meta_value, '' ) <> 'yes'
				AND IF( p.post_type = 'product_variation' AND COALESCE( TRIM( w.meta_value ), '' ) = '', COALESCE( pw.meta_value, '' ), COALESCE( w.meta_value, '' ) ) + 0 <= 0
				AND NOT EXISTS (
					SELECT 1 FROM {$wpdb->term_relationships} r
					INNER JOIN {$wpdb->term_taxonomy} t ON t.term_taxonomy_id = r.term_taxonomy_id AND t.taxonomy = 'product_type'
					INNER JOIN {$wpdb->terms} n ON n.term_id = t.term_id AND n.slug IN ( 'variable', 'grouped', 'external' )
					WHERE r.object_id = p.ID
				)
				LIMIT %d",
				$limit
			)
		);

		return array_map( 'absint', (array) $ids );
	}

	/**
	 * Courier settings tab: how many products ship at the default weight, with the link to them.
	 */
	public static function print_notice() {
		$count = count( self::product_ids( self::LIMIT + 1 ) );

		if ( ! $count ) {
			return;
		}

		printf(
			'<div class="notice notice-info inline"><p>%1$s <a href="%2$s">%3$s</a></p></div>',
			esc_html(
				sprintf(
					/* translators: %s: number of products, or "500+" */
					_n( '%s product has no weight, so couriers price it at the default weight of 1 kg.', '%s products have no weight, so couriers price them at the default weight of 1 kg.', $count, 'nashenski-commerce' ),
					$count > self::LIMIT ? number_format_i18n( self::LIMIT ) . '+' : number_format_i18n( $count )
				)
			),
			esc_url( \Nashenski\Core\Request::notice_url( admin_url( 'edit.php?post_type=product&' . self::FILTER . '=1' ) ) ),
			esc_html__( 'Show these products', 'nashenski-commerce' )
		);
	}

	/**
	 * The products list behind the notice's link: only the products that ship at the default weight.
	 *
	 * @param \WP_Query $query Query.
	 */
	public static function filter_products( $query ) {
		// A read-only list filter: the argument counts only with the notice nonce of the link that carries it.
		if ( ! \Nashenski\Core\Request::notice_arg( self::FILTER ) || ! is_admin() || ! $query->is_main_query() || 'product' !== $query->get( 'post_type' ) || ! current_user_can( 'edit_products' ) ) {
			return;
		}

		$ids = self::product_ids( self::LIMIT );
		$query->set( 'post__in', $ids ? $ids : array( 0 ) );
	}
}
