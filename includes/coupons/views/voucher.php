<?php
/**
 * Template of the PDF voucher, one page for each voucher. Included by Pdf_Renderer::render(): $this is the
 * printer and $this->doc what Voucher::render() collected (shop, logo, style from the Voucher design settings,
 * font sizes, title, vouchers, terms, contacts). Nothing here reads the invoices' PDF appearance.
 *
 * @package Nashenski_Commerce
 */

defined( 'ABSPATH' ) || exit;

$nashenski_voucher = $this->doc;
$nashenski_style   = $nashenski_voucher->style;
$nashenski_size    = $nashenski_voucher->sizes;
$nashenski_last    = count( $nashenski_voucher->vouchers ) - 1;
?>
<html>
<head>
<meta http-equiv="Content-Type" content="text/html; charset=utf-8">
<title><?php echo esc_html( $nashenski_voucher->title ); ?></title>
<style type="text/css">
	@page { margin: 48px 48px; }
	body { font-family: "<?php echo esc_html( $nashenski_style['font'] ); ?>"; font-size: <?php echo (int) $nashenski_size['body']; ?>px; margin: 0; color: <?php echo esc_html( $nashenski_style['text_color'] ); ?>; }
	.nashenski-voucher__page { border: 2px solid <?php echo esc_html( $nashenski_style['accent_color'] ); ?>; padding: 36px 32px; text-align: center; }
	.nashenski-voucher__next { page-break-after: always; }
	.nashenski-voucher__logo { margin-bottom: 14px; }
	h1 { font-size: <?php echo (int) $nashenski_size['shop']; ?>px; margin: 0 0 4px; color: <?php echo esc_html( $nashenski_style['title_color'] ); ?>; }
	h2 { font-size: <?php echo (int) $nashenski_size['title']; ?>px; margin: 0 0 28px; letter-spacing: 2px; text-transform: uppercase; color: <?php echo esc_html( $nashenski_style['accent_color'] ); ?>; }
	.nashenski-voucher__amount { font-size: <?php echo (int) $nashenski_size['amount']; ?>px; font-weight: bold; margin: 0 0 24px; color: <?php echo esc_html( $nashenski_style['title_color'] ); ?>; }
	.nashenski-voucher__label { font-size: <?php echo (int) $nashenski_size['label']; ?>px; text-transform: uppercase; color: #646970; margin: 0 0 2px; }
	.nashenski-voucher__code { font-family: "dejavu sans mono"; font-size: <?php echo (int) $nashenski_size['code']; ?>px; font-weight: bold; letter-spacing: 2px; border: 1px dashed <?php echo esc_html( $nashenski_style['accent_color'] ); ?>; padding: 12px 0; margin: 0 0 22px; }
	.nashenski-voucher__until { font-size: <?php echo (int) $nashenski_size['until']; ?>px; margin: 0 0 32px; }
	.nashenski-voucher__terms { font-size: <?php echo (int) $nashenski_size['terms']; ?>px; color: #646970; margin: 0; }
	.nashenski-voucher__contacts { font-size: <?php echo (int) $nashenski_size['contacts']; ?>px; color: <?php echo esc_html( $nashenski_style['text_color'] ); ?>; margin: 22px 0 0; padding-top: 8px; border-top: 1px solid <?php echo esc_html( $nashenski_style['accent_color'] ); ?>; }
</style>
</head>
<body>
<?php foreach ( $nashenski_voucher->vouchers as $nashenski_index => $nashenski_row ) : ?>
	<div class="nashenski-voucher__page<?php echo $nashenski_index < $nashenski_last ? ' nashenski-voucher__next' : ''; ?>">
		<?php if ( ! empty( $nashenski_voucher->logo ) ) : ?>
			<img class="nashenski-voucher__logo" src="<?php echo esc_url( '/' . $nashenski_voucher->logo['src'] ); ?>"<?php echo ! empty( $nashenski_voucher->logo['width'] ) ? ' width="' . (int) $nashenski_voucher->logo['width'] . '"' : ''; ?> height="<?php echo (int) $nashenski_voucher->logo['height']; ?>" alt="">
		<?php endif; ?>
		<h1><?php echo esc_html( $nashenski_voucher->shop ); ?></h1>
		<h2><?php echo esc_html( $nashenski_voucher->title ); ?></h2>
		<p class="nashenski-voucher__label"><?php esc_html_e( 'Amount', 'nashenski-commerce' ); ?></p>
		<p class="nashenski-voucher__amount"><?php echo esc_html( $nashenski_row['amount'] ); ?></p>
		<p class="nashenski-voucher__label"><?php esc_html_e( 'Code', 'nashenski-commerce' ); ?></p>
		<p class="nashenski-voucher__code"><?php echo esc_html( $nashenski_row['code'] ); ?></p>
		<?php if ( $nashenski_voucher->show_until ) : ?>
			<p class="nashenski-voucher__until">
				<?php
				echo '' !== $nashenski_row['until']
					/* translators: %s: last day the voucher works */
					? esc_html( sprintf( __( 'Valid until %s', 'nashenski-commerce' ), $nashenski_row['until'] ) )
					: esc_html__( 'No end date', 'nashenski-commerce' );
				?>
			</p>
		<?php endif; ?>
		<?php foreach ( $nashenski_voucher->terms as $nashenski_line ) : ?>
			<p class="nashenski-voucher__terms"><?php echo esc_html( $nashenski_line ); ?></p>
		<?php endforeach; ?>
		<?php if ( $nashenski_voucher->contacts ) : ?>
			<p class="nashenski-voucher__contacts"><?php echo esc_html( implode( ' · ', $nashenski_voucher->contacts ) ); ?></p>
		<?php endif; ?>
	</div>
<?php endforeach; ?>
</body>
</html>
