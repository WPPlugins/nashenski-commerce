<?php
/**
 * Coupon restriction rules shared by WooCommerce and FluentCart (docs/plans/coupons.md, C5).
 *
 * @package Nashenski_Commerce
 */

namespace Nashenski\Coupons;

use Nashenski\Core\Text;
use Nashenski\Core\Transliterator;

defined( 'ABSPATH' ) || exit;

/**
 * The rules of one promo coupon, kept as one array (`_nashenski_rules`), and the checks against them. Pure
 * functions: the shop adapters (Woo_Rules, FluentCart's later) collect the values and ask here. Every rule is
 * optional, an empty rule allows everything. Store credit and vouchers never come here.
 *
 * Keys: payment, shipping (ids), roles, roles_not (role names or GUEST), orders_op (eq, lt, gt) with
 * orders_n, new_only, emails_not (addresses or @domain), with, without (coupon ids), where (billing or
 * shipping) with towns and postcodes. Product rules: attr and attr_not (term refs of attribute taxonomies),
 * rows (each op in or out with term refs; a ref is taxonomy:term id, as pa_color:12), qty_in (cart or
 * items) with qty_min, qty_max and, for items, qty_products (product ids) and qty_cats (category ids). A fixed coupon
 * also has over (allow, credit or min: what happens when it is bigger than the order, see Fixed_Over); none means
 * the shop default.
 */
class Rules {

	const META  = '_nashenski_rules';
	const GUEST = '_guest';

	/**
	 * The most entries kept in one list.
	 */
	const MAX = 300;

	/**
	 * The most earlier orders a rule can ask for: the count reads that many ids and no more.
	 */
	const MAX_ORDERS = 50;

	/**
	 * The most term rows, and the largest quantity a rule can ask for.
	 */
	const MAX_ROWS = 10;
	const MAX_QTY  = 100000;

	/**
	 * Whether the rules need the coupon module to run: any rule, but "allow" for a fixed coupon bigger than the
	 * order, which is what the shop does without the module anyway.
	 *
	 * @param array $rules Cleaned rules.
	 * @return bool
	 */
	public static function carries( array $rules ) {
		return (bool) array_diff_key( $rules, array( 'over' => 1 ) ) || in_array( $rules['over'] ?? '', array( Fixed_Over::CREDIT, Fixed_Over::MIN ), true );
	}

	/**
	 * Sanitizes stored or posted rules to the known keys and types; empty rules are left out.
	 *
	 * @param mixed $raw  Rules as stored or posted.
	 * @param int   $own_id Id of the coupon the rules belong to (it cannot combine with itself).
	 * @return array
	 */
	public static function clean( $raw, $own_id = 0 ) {
		$raw = is_array( $raw ) ? $raw : array();
		$out = array();

		foreach ( array( 'payment', 'shipping', 'roles', 'roles_not' ) as $key ) {
			$list = self::ids( $raw[ $key ] ?? array() );
			if ( $list ) {
				$out[ $key ] = $list;
			}
		}

		if ( in_array( $raw['over'] ?? '', Fixed_Over::CHOICES, true ) ) {
			$out['over'] = $raw['over'];
		}

		$op = (string) ( $raw['orders_op'] ?? '' );
		if ( in_array( $op, array( 'eq', 'lt', 'gt' ), true ) ) {
			$out['orders_op'] = $op;
			$out['orders_n']  = min( self::MAX_ORDERS, max( 0, (int) ( $raw['orders_n'] ?? 0 ) ) );
		}
		if ( in_array( $raw['new_only'] ?? false, array( true, 'yes', 1, '1' ), true ) ) {
			$out['new_only'] = true;
		}

		$emails = self::emails( $raw['emails_not'] ?? array() );
		if ( $emails ) {
			$out['emails_not'] = $emails;
		}

		// Does not work with wins over works with.
		$without = self::numbers( $raw['without'] ?? array(), $own_id );
		$with    = array_values( array_diff( self::numbers( $raw['with'] ?? array(), $own_id ), $without ) );
		if ( $with ) {
			$out['with'] = $with;
		}
		if ( $without ) {
			$out['without'] = $without;
		}

		$towns = self::words( $raw['towns'] ?? array() );
		$codes = self::words( $raw['postcodes'] ?? array() );
		if ( $towns || $codes ) {
			$out['where'] = 'shipping' === ( $raw['where'] ?? '' ) ? 'shipping' : 'billing';
		}
		if ( $towns ) {
			$out['towns'] = $towns;
		}
		if ( $codes ) {
			$out['postcodes'] = $codes;
		}

		return $out + self::clean_products( $raw );
	}

	/**
	 * The product rules (attributes, term rows, quantity) of posted or stored rules.
	 *
	 * @param array $raw Rules as stored or posted.
	 * @return array
	 */
	private static function clean_products( array $raw ) {
		$out = array();

		foreach ( array( 'attr', 'attr_not' ) as $key ) {
			$list = self::refs( $raw[ $key ] ?? array() );
			if ( $list ) {
				$out[ $key ] = $list;
			}
		}

		$rows = array();
		foreach ( (array) ( $raw['rows'] ?? array() ) as $row ) {
			$row   = is_array( $row ) ? $row : array();
			$terms = self::refs( $row['terms'] ?? array() );

			if ( $terms && in_array( $row['op'] ?? '', array( 'in', 'out' ), true ) ) {
				$rows[] = array(
					'op'    => $row['op'],
					'terms' => $terms,
				);
			}
		}
		if ( $rows ) {
			$out['rows'] = array_slice( $rows, 0, self::MAX_ROWS );
		}

		$min = min( self::MAX_QTY, max( 0, (int) ( $raw['qty_min'] ?? 0 ) ) );
		$max = min( self::MAX_QTY, max( 0, (int) ( $raw['qty_max'] ?? 0 ) ) );
		if ( $min && $max && $min > $max ) {
			list( $min, $max ) = array( $max, $min );
		}

		$in = (string) ( $raw['qty_in'] ?? '' );
		if ( ( $min || $max ) && in_array( $in, array( 'cart', 'items' ), true ) ) {
			$out['qty_in'] = $in;
			if ( $min ) {
				$out['qty_min'] = $min;
			}
			if ( $max ) {
				$out['qty_max'] = $max;
			}

			foreach ( 'items' === $in ? array( 'qty_products', 'qty_cats' ) : array() as $key ) {
				$list = self::numbers( $raw[ $key ] ?? array(), 0 );
				if ( $list ) {
					$out[ $key ] = $list;
				}
			}
		}

		return $out;
	}

	/**
	 * Term refs: a taxonomy name and a term id, as pa_color:12.
	 *
	 * @param mixed $value List.
	 * @return string[]
	 */
	private static function refs( $value ) {
		$out = array();

		foreach ( (array) $value as $item ) {
			if ( is_string( $item ) && 1 === preg_match( '/^[\p{L}\p{N}_\-]{1,32}:[1-9]\d{0,9}$/u', $item ) ) {
				$out[ $item ] = $item;
			}
		}

		return array_slice( array_values( $out ), 0, self::MAX );
	}

	/**
	 * Text entries from an array or a comma, semicolon or line separated text: trimmed, without control
	 * characters and angle brackets, each at most 100 characters, no duplicates.
	 *
	 * @param mixed $value Text or list.
	 * @return string[]
	 */
	public static function words( $value ) {
		$items = is_array( $value ) ? $value : preg_split( '/[,;\n]+/', (string) $value );
		$out   = array();

		foreach ( (array) $items as $item ) {
			if ( ! is_scalar( $item ) ) {
				continue;
			}

			$item = trim( (string) preg_replace( '/[\x00-\x1F\x7F<>]+/u', ' ', (string) $item ) );
			$item = mb_substr( $item, 0, 100, 'UTF-8' );
			if ( '' !== $item ) {
				$out[ $item ] = $item;
			}
		}

		return array_slice( array_values( $out ), 0, self::MAX );
	}

	/**
	 * Ids (gateway, shipping method, role): letters, digits and _ : . -
	 *
	 * @param mixed $value List.
	 * @return string[]
	 */
	private static function ids( $value ) {
		$out = array();

		foreach ( (array) $value as $item ) {
			$item = is_scalar( $item ) ? (string) preg_replace( '/[^A-Za-z0-9_:.\-]/', '', (string) $item ) : '';
			if ( '' !== $item ) {
				$out[ $item ] = $item;
			}
		}

		return array_slice( array_values( $out ), 0, self::MAX );
	}

	/**
	 * Positive whole numbers (coupon ids) without the coupon's own id.
	 *
	 * @param mixed $value List.
	 * @param int   $own_id  Own id.
	 * @return int[]
	 */
	private static function numbers( $value, $own_id ) {
		$out = array();

		foreach ( (array) $value as $item ) {
			$number = is_scalar( $item ) ? (int) $item : 0;
			if ( $number > 0 && $number !== (int) $own_id ) {
				$out[ $number ] = $number;
			}
		}

		return array_slice( array_values( $out ), 0, self::MAX );
	}

	/**
	 * Excluded emails: valid addresses or whole domains (@example.com), in lower case.
	 *
	 * @param mixed $value Text or list.
	 * @return string[]
	 */
	public static function emails( $value ) {
		$out = array();

		foreach ( self::words( $value ) as $item ) {
			$item = mb_strtolower( $item, 'UTF-8' );

			if ( 1 === preg_match( '/^@[\p{L}\p{N}][\p{L}\p{N}.\-]*\.\p{L}{2,}$/u', $item ) || false !== filter_var( $item, FILTER_VALIDATE_EMAIL ) ) {
				$out[ $item ] = $item;
			}
		}

		return array_values( $out );
	}

	/**
	 * Whether a billing email is on the excluded list: the address itself or its domain, case ignored.
	 *
	 * @param string   $email    Billing email.
	 * @param string[] $excluded Addresses and @domains.
	 * @return bool
	 */
	public static function email_excluded( $email, array $excluded ) {
		$email = mb_strtolower( trim( (string) $email ), 'UTF-8' );
		$at    = strrpos( $email, '@' );

		if ( '' === $email || false === $at ) {
			return false;
		}

		return in_array( $email, array_map( 'mb_strtolower', $excluded ), true ) || in_array( substr( $email, $at ), array_map( 'mb_strtolower', $excluded ), true );
	}

	/**
	 * A town in the forms it is compared in: without "гр." and the like, lower case, in Latin and in Cyrillic
	 * letters (Varna and Варна give the same two forms).
	 *
	 * @param mixed $town Town as typed.
	 * @return string[]
	 */
	public static function town_forms( $town ) {
		$bare = mb_strtolower( (string) preg_replace( '/\s+/u', ' ', trim( (string) Text::bare_town( $town ) ) ), 'UTF-8' );

		if ( '' === $bare ) {
			return array();
		}

		return array_values( array_unique( array( Transliterator::to_latin( $bare ), mb_strtolower( Transliterator::to_cyrillic( $bare ), 'UTF-8' ) ) ) );
	}

	/**
	 * Whether a town is on a list, whatever the spelling (case, Latin or Cyrillic, "гр." in front).
	 *
	 * @param mixed    $town  Town as typed.
	 * @param string[] $towns List.
	 * @return bool
	 */
	public static function town_in( $town, array $towns ) {
		$forms = self::town_forms( $town );

		foreach ( $towns as $entry ) {
			if ( array_intersect( $forms, self::town_forms( $entry ) ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * A postcode for comparing: capitals, no spaces or dashes.
	 *
	 * @param mixed $value Postcode.
	 * @return string
	 */
	public static function postcode_key( $value ) {
		return strtoupper( (string) preg_replace( '/[\s\-]+/', '', (string) $value ) );
	}

	/**
	 * Whether a postcode is on a list; an entry ending in * is a prefix (91* is every code that starts with 91).
	 *
	 * @param mixed    $postcode Postcode as typed.
	 * @param string[] $codes    List.
	 * @return bool
	 */
	public static function postcode_in( $postcode, array $codes ) {
		$post = self::postcode_key( $postcode );

		if ( '' === $post ) {
			return false;
		}

		foreach ( $codes as $code ) {
			$key = self::postcode_key( $code );

			if ( '' === $key ) {
				continue;
			}
			if ( '*' === substr( $key, -1 ) ? str_starts_with( $post, substr( $key, 0, -1 ) ) : $key === $post ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether the address passes the location rule: a town or a postcode from the lists matches.
	 * While the order is not placed ($placing false) an address that lacks the value of a list is not
	 * refused yet; at order placing it must match.
	 *
	 * @param array  $rules    Rules.
	 * @param string $town     Town.
	 * @param string $postcode Postcode.
	 * @param bool   $placing  Whether the order is being placed.
	 * @return bool
	 */
	public static function location_ok( array $rules, $town, $postcode, $placing = false ) {
		$towns = $rules['towns'] ?? array();
		$codes = $rules['postcodes'] ?? array();

		if ( ! $towns && ! $codes ) {
			return true;
		}

		$has_town = '' !== trim( (string) $town );
		$has_code = '' !== trim( (string) $postcode );

		if ( ( $towns && $has_town && self::town_in( $town, $towns ) ) || ( $codes && $has_code && self::postcode_in( $postcode, $codes ) ) ) {
			return true;
		}

		return ! $placing && ( ( $towns && ! $has_town ) || ( $codes && ! $has_code ) );
	}

	/**
	 * Roles: none of the customer's roles is excluded, and one is allowed when there is an allow list.
	 *
	 * @param string[] $user_roles The customer's roles, or array( GUEST ).
	 * @param string[] $allow      Allowed roles.
	 * @param string[] $exclude    Excluded roles (they win).
	 * @return bool
	 */
	public static function roles_ok( array $user_roles, array $allow, array $exclude ) {
		if ( array_intersect( $user_roles, $exclude ) ) {
			return false;
		}

		return ! $allow || (bool) array_intersect( $user_roles, $allow );
	}

	/**
	 * Earlier orders against the rule: equal to, less than or more than a number.
	 *
	 * @param int    $count Earlier paid orders.
	 * @param string $op    eq, lt or gt.
	 * @param int    $n     Number.
	 * @return bool
	 */
	public static function orders_ok( $count, $op, $n ) {
		switch ( $op ) {
			case 'eq':
				return (int) $count === (int) $n;
			case 'lt':
				return (int) $count < (int) $n;
			case 'gt':
				return (int) $count > (int) $n;
		}

		return true;
	}

	/**
	 * A payment method against the allow list. Nothing chosen yet (or nothing to pay) passes.
	 *
	 * @param string   $chosen Gateway id.
	 * @param string[] $allow  Allowed gateway ids.
	 * @return bool
	 */
	public static function method_ok( $chosen, array $allow ) {
		return ! $allow || '' === $chosen || in_array( $chosen, $allow, true );
	}

	/**
	 * The chosen shipping methods against the allow list: one allowed choice is enough. No choice yet
	 * (null or empty) passes.
	 *
	 * @param array|null $choices One list of keys for each chosen method (method id, and for a courier the
	 *                            method id with its delivery type, nashenski_econt:office).
	 * @param string[]   $allow   Allowed keys.
	 * @return bool
	 */
	public static function shipping_ok( $choices, array $allow ) {
		if ( ! $allow || ! $choices ) {
			return true;
		}

		foreach ( $choices as $keys ) {
			if ( array_intersect( (array) $keys, $allow ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether two coupons cannot be in one order: one lists the other under "does not work with", or one
	 * has a "works with" list that leaves the other out.
	 *
	 * @param int   $id          First coupon id.
	 * @param array $rules       Its rules.
	 * @param int   $other_id    Second coupon id.
	 * @param array $other_rules Its rules.
	 * @return bool
	 */
	public static function conflict( $id, array $rules, $other_id, array $other_rules ) {
		return in_array( $other_id, $rules['without'] ?? array(), true )
			|| in_array( $id, $other_rules['without'] ?? array(), true )
			|| ( ! empty( $rules['with'] ) && ! in_array( $other_id, $rules['with'], true ) )
			|| ( ! empty( $other_rules['with'] ) && ! in_array( $id, $other_rules['with'], true ) );
	}

	/**
	 * Whether the rules limit which lines get the discount (attributes or term rows).
	 *
	 * @param array $rules Rules.
	 * @return bool
	 */
	public static function has_product_rules( array $rules ) {
		return ! empty( $rules['attr'] ) || ! empty( $rules['attr_not'] ) || ! empty( $rules['rows'] );
	}

	/**
	 * The taxonomies the product rules name: the lines need their terms of these and no others.
	 *
	 * @param array $rules Rules.
	 * @return string[]
	 */
	public static function taxonomies( array $rules ) {
		$refs = array_merge( $rules['attr'] ?? array(), $rules['attr_not'] ?? array(), ...array_column( $rules['rows'] ?? array(), 'terms' ) );

		return array_values(
			array_unique(
				array_map(
					static function ( $ref ) {
						return (string) strstr( $ref, ':', true );
					},
					$refs
				)
			)
		);
	}

	/**
	 * Whether a line gets the discount. Attributes: one of the "include" terms, none of the "exclude" ones.
	 * Each row: one of its terms (include) or none (exclude). All of it must hold.
	 *
	 * @param array $rules Rules.
	 * @param array $line  The line: refs (its term refs of the taxonomies the rules name).
	 * @return bool
	 */
	public static function line_ok( array $rules, array $line ) {
		$refs = (array) ( $line['refs'] ?? array() );

		if ( ! empty( $rules['attr'] ) && ! array_intersect( $refs, $rules['attr'] ) ) {
			return false;
		}
		if ( ! empty( $rules['attr_not'] ) && array_intersect( $refs, $rules['attr_not'] ) ) {
			return false;
		}

		foreach ( $rules['rows'] ?? array() as $row ) {
			if ( (bool) array_intersect( $refs, $row['terms'] ) !== ( 'in' === $row['op'] ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * The product rules against all the lines of a cart or order: a line must get the discount, and the
	 * quantity must be in range, counted over the whole cart or over the chosen products and categories.
	 * Both ends are inclusive. Chosen items with nothing chosen are not counted.
	 *
	 * @param array   $rules Rules.
	 * @param array[] $lines Lines: qty, refs, ids (product and parent id), cats (category ids with parents), and
	 *                       eligible (false when WooCommerce itself would give the line no discount; it fits no rule
	 *                       then, but its quantity still counts).
	 * @return string products, qty_cart_min, qty_cart_max, qty_items_min, qty_items_max, or '' when allowed.
	 */
	public static function lines_reason( array $rules, array $lines ) {
		if ( self::has_product_rules( $rules ) && ! array_filter( $lines, static fn( $line ) => ( $line['eligible'] ?? true ) && self::line_ok( $rules, $line ) ) ) {
			return 'products';
		}

		$in       = $rules['qty_in'] ?? '';
		$products = $rules['qty_products'] ?? array();
		$cats     = $rules['qty_cats'] ?? array();

		if ( 'items' === $in ) {
			if ( ! $products && ! $cats ) {
				return '';
			}

			$lines = array_filter(
				$lines,
				static fn( $line ) => array_intersect( (array) ( $line['ids'] ?? array() ), $products ) || array_intersect( (array) ( $line['cats'] ?? array() ), $cats )
			);
		} elseif ( 'cart' !== $in ) {
			return '';
		}

		$qty = array_sum( array_column( $lines, 'qty' ) );

		if ( ! empty( $rules['qty_min'] ) && $qty < $rules['qty_min'] ) {
			return "qty_{$in}_min";
		}

		return ! empty( $rules['qty_max'] ) && $qty > $rules['qty_max'] ? "qty_{$in}_max" : '';
	}

	/**
	 * Runs the rules (all but combining) against the collected values.
	 *
	 * @param array $rules Rules.
	 * @param array $ctx   Values: roles, email, payment, shipping, orders (a number or a function that counts), town, postcode, lines (the lines, or a function that makes them).
	 * @param bool  $placing Whether the order is being placed.
	 * @return string The reason (roles, email, payment, shipping, new, orders, location, products, qty_*), or '' when allowed.
	 */
	public static function check( array $rules, array $ctx, $placing = false ) {
		if ( ! self::roles_ok( (array) ( $ctx['roles'] ?? array() ), $rules['roles'] ?? array(), $rules['roles_not'] ?? array() ) ) {
			return 'roles';
		}
		if ( self::email_excluded( $ctx['email'] ?? '', $rules['emails_not'] ?? array() ) ) {
			return 'email';
		}
		if ( ! self::method_ok( (string) ( $ctx['payment'] ?? '' ), $rules['payment'] ?? array() ) ) {
			return 'payment';
		}
		if ( ! self::shipping_ok( $ctx['shipping'] ?? null, $rules['shipping'] ?? array() ) ) {
			return 'shipping';
		}

		if ( ! empty( $rules['new_only'] ) || isset( $rules['orders_op'] ) ) {
			$count = $ctx['orders'] ?? 0;
			$count = (int) ( $count instanceof \Closure ? $count() : $count );

			if ( ! empty( $rules['new_only'] ) && $count > 0 ) {
				return 'new';
			}
			if ( isset( $rules['orders_op'] ) && ! self::orders_ok( $count, $rules['orders_op'], $rules['orders_n'] ?? 0 ) ) {
				return 'orders';
			}
		}

		if ( ! self::location_ok( $rules, (string) ( $ctx['town'] ?? '' ), (string) ( $ctx['postcode'] ?? '' ), $placing ) ) {
			return 'location';
		}

		if ( isset( $ctx['lines'] ) ) {
			return self::lines_reason( $rules, (array) ( $ctx['lines'] instanceof \Closure ? $ctx['lines']() : $ctx['lines'] ) );
		}

		return '';
	}

	/**
	 * The sentence the customer reads for a refusal.
	 *
	 * @param string $reason Reason from check().
	 * @param array  $rules  Rules (the location rule says billing or delivery address, a quantity rule its number).
	 * @return string
	 */
	public static function message( $reason, array $rules = array() ) {
		switch ( $reason ) {
			case 'roles':
				return __( 'This coupon is not available for your account.', 'nashenski-commerce' );
			case 'email':
				return __( 'This coupon does not work with your email address.', 'nashenski-commerce' );
			case 'payment':
				return __( 'This coupon does not work with the payment method you chose.', 'nashenski-commerce' );
			case 'shipping':
				return __( 'This coupon does not work with the shipping method you chose.', 'nashenski-commerce' );
			case 'new':
				return __( 'This coupon is for new customers only.', 'nashenski-commerce' );
			case 'orders':
				return __( 'This coupon does not work with your number of earlier orders.', 'nashenski-commerce' );
			case 'location':
				return 'shipping' === ( $rules['where'] ?? '' )
					? __( 'This coupon does not work for your delivery address.', 'nashenski-commerce' )
					: __( 'This coupon does not work for your billing address.', 'nashenski-commerce' );
			case 'products':
				return __( 'This coupon does not apply to the products in your cart.', 'nashenski-commerce' );
			case 'qty_cart_min':
				/* translators: %d: the smallest quantity in the cart */
				return sprintf( __( 'This coupon needs a quantity of at least %d in your cart.', 'nashenski-commerce' ), (int) ( $rules['qty_min'] ?? 0 ) );
			case 'qty_cart_max':
				/* translators: %d: the largest quantity in the cart */
				return sprintf( __( 'This coupon works for a quantity of at most %d in your cart.', 'nashenski-commerce' ), (int) ( $rules['qty_max'] ?? 0 ) );
			case 'qty_items_min':
				/* translators: %d: the smallest quantity of the products the coupon covers */
				return sprintf( __( 'This coupon needs a quantity of at least %d of the products it covers.', 'nashenski-commerce' ), (int) ( $rules['qty_min'] ?? 0 ) );
			case 'qty_items_max':
				/* translators: %d: the largest quantity of the products the coupon covers */
				return sprintf( __( 'This coupon works for a quantity of at most %d of the products it covers.', 'nashenski-commerce' ), (int) ( $rules['qty_max'] ?? 0 ) );
		}

		return '';
	}
}
