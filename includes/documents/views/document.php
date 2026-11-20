<?php
/**
 * Default template of the documents. Included by Pdf_Renderer::render(): $this is the printer and
 * $this->doc the document (its methods and the hooks below are what custom templates use).
 *
 * @package Nashenski
 */

use Nashenski\Documents\Pdf_Style;

defined( 'ABSPATH' ) || exit;

$nashenski_doc   = $this->doc;
$nashenski_width = (int) apply_filters( 'nashenski_document_name_wrap', 80, $this );
?>
<html>
<head>
<meta http-equiv="Content-Type" content="text/html; charset=utf-8">
<title><?php echo esc_html( $nashenski_doc->heading ); ?></title>
<style type="text/css">
	@page { margin: 32px 36px 56px; }
	body { font-size: 11px; margin: 0; }
	h1 { font-size: 19px; margin: 0 0 6px; }
	p { margin: 0 0 2px; }
	table { width: 100%; border-collapse: collapse; }
	.head td { vertical-align: top; border: 0; }
	.head .logo-cell { width: 45%; }
	.head .title-cell { width: 55%; text-align: right; }
	.site-logo { margin-bottom: 6px; }
	.site-details p { margin: 0; }
	.qr img { width: 90px; height: 90px; margin-top: 6px; }
	footer { position: fixed; left: 0; right: 0; bottom: -36px; height: 20px; font-size: 9px; }
	footer .pager { float: right; }
	.nashenski-doc__page:after { content: counter(page); }
	.parties, .lines, .signs { margin-top: 14px; }
	.parties th, .signs th { text-align: left; }
	.parties td { vertical-align: top; width: 50%; }
	.lines thead { display: table-header-group; }
	.lines tr { page-break-inside: avoid; }
	.lines .mid, .signs td { text-align: center; }
	.sums { margin-top: 10px; text-align: right; }
	.sums p, .nashenski-doc__small { font-size: 12px; }
	<?php echo esc_html( Pdf_Style::css() ); ?>
	<?php do_action( 'nashenski_document_styles_printed', $this ); ?>
</style>
</head>
<body>
<footer>
	<?php echo esc_html( get_bloginfo( 'name' ) ); ?>
	<span class="pager">
	<?php
	/* translators: 1: this page number, 2: number of pages */
	printf( esc_html__( 'Sheet %1$s of %2$s', 'nashenski-commerce' ), '<span class="nashenski-doc__page"></span>', '<span class="nashenski-doc__pages">%PC%</span>' );
	?>
	</span>
</footer>

<table class="head nashenski-doc__details">
	<tr>
		<td class="logo-cell"><?php $nashenski_doc->logo_html(); ?></td>
		<td class="title-cell">
			<h1><?php echo esc_html( $nashenski_doc->heading ); ?></h1>
			<?php foreach ( $nashenski_doc->header_rows() as $nashenski_row ) : ?>
				<?php if ( '' !== trim( (string) $nashenski_row['value'] ) ) : ?>
					<p><strong><?php echo esc_html( $nashenski_row['label'] ); ?>:</strong> <span class="nashenski-doc__muted"><?php echo esc_html( $nashenski_row['value'] ); ?></span></p>
				<?php endif; ?>
			<?php endforeach; ?>
			<?php $nashenski_doc->render_pdf_qr(); ?>
		</td>
	</tr>
</table>

<table class="parties">
	<tr>
		<th><?php esc_html_e( 'Supplier', 'nashenski-commerce' ); ?></th>
		<th><?php esc_html_e( 'Recipient', 'nashenski-commerce' ); ?></th>
	</tr>
	<tr>
		<td><div class="nashenski-doc__party"><?php echo wp_kses_post( implode( '<br>', $nashenski_doc->seller_lines() ) ); ?></div></td>
		<td><div class="nashenski-doc__party"><?php echo wp_kses_post( implode( '<br>', $nashenski_doc->buyer_lines() ) ); ?></div></td>
	</tr>
</table>

<table class="lines">
	<thead>
		<tr>
			<?php foreach ( $nashenski_doc->columns() as $nashenski_cell ) : ?>
				<th class="<?php echo esc_attr( $nashenski_cell['class'] ); ?>"><?php echo wp_kses_post( $nashenski_cell['label'] ); ?></th>
			<?php endforeach; ?>
		</tr>
	</thead>
	<tbody>
		<?php foreach ( $nashenski_doc->order_lines->lines() as $nashenski_row ) : ?>
			<tr>
				<?php foreach ( $nashenski_row as $nashenski_key => $nashenski_cell ) : ?>
					<td<?php echo 'name' === $nashenski_key ? '' : ' class="mid"'; ?>><?php echo wp_kses_post( wordwrap( wp_strip_all_tags( (string) $nashenski_cell ), $nashenski_width, '<br>' ) ); ?></td>
				<?php endforeach; ?>
			</tr>
		<?php endforeach; ?>
	</tbody>
</table>

<div class="sums">
	<?php foreach ( $nashenski_doc->order_lines->total_rows() as $nashenski_row ) : ?>
		<p><strong><?php echo wp_kses_post( $nashenski_row['label'] ); ?></strong> <?php echo wp_kses_post( wp_strip_all_tags( (string) $nashenski_row['value'] ) ); ?></p>
	<?php endforeach; ?>
</div>

<?php do_action( 'nashenski_document_table_printed', $nashenski_doc->order_lines->wc_order, $this ); ?>

<table class="signs">
	<tr>
		<?php foreach ( $nashenski_doc->extra_labels() as $nashenski_cell ) : ?>
			<th><?php echo wp_kses_post( $nashenski_cell ); ?></th>
		<?php endforeach; ?>
	</tr>
	<tr>
		<?php foreach ( $nashenski_doc->extra_values() as $nashenski_cell ) : ?>
			<td><?php echo wp_kses_post( $nashenski_cell ); ?></td>
		<?php endforeach; ?>
	</tr>
</table>

<?php if ( ! empty( $nashenski_doc->footer_text ) ) : ?>
	<span class="nashenski-doc__muted nashenski-doc__small"><?php echo wp_kses_post( wpautop( $nashenski_doc->footer_text ) ); ?></span>
<?php endif; ?>
</body>
</html>
