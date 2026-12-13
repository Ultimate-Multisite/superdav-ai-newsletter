<?php
/**
 * Abandoned-cart email, step 3 (last reminder; the only email that may carry a coupon).
 *
 * @package SdAiNewsletter
 *
 * @var array<string, mixed> $args Template arguments (see RecoveryMailer::send_cart()).
 */

declare(strict_types=1);

defined( 'ABSPATH' ) || exit;

$sd_first = '' !== (string) $args['first_name'] ? (string) $args['first_name'] : __( 'there', 'superdav-ai-newsletter' );
?>
<p>
	<?php
	/* translators: %s: customer first name */
	echo esc_html( sprintf( __( 'Hi %s,', 'superdav-ai-newsletter' ), $sd_first ) );
	?>
</p>

<p><?php echo esc_html( (string) $args['paragraph'] ); ?></p>

<ul>
	<?php foreach ( (array) $args['items'] as $sd_item ) : ?>
		<li><?php echo esc_html( $sd_item['name'] . ' × ' . $sd_item['qty'] ); ?></li>
	<?php endforeach; ?>
</ul>

<?php if ( '' !== (string) $args['coupon'] ) : ?>
	<p>
		<?php
		echo esc_html(
			sprintf(
				/* translators: 1: percent, 2: coupon code */
				__( 'As a thank you, here is %1$d%% off your order with code %2$s. It works once and expires in 48 hours; it is already applied if you use the button below.', 'superdav-ai-newsletter' ),
				(int) $args['percent'],
				strtoupper( (string) $args['coupon'] ),
			),
		);
		?>
	</p>
<?php endif; ?>

<p style="margin:24px 0;">
	<a href="<?php echo esc_url( (string) $args['restore'] ); ?>" style="display:inline-block;padding:12px 24px;background:#2271b1;color:#ffffff;text-decoration:none;border-radius:4px;"><?php esc_html_e( 'Return to your cart', 'superdav-ai-newsletter' ); ?></a>
</p>

<p><?php echo nl2br( esc_html( (string) $args['signature'] ) ); ?></p>

<hr />
<p style="font-size:12px;color:#646970;">
	<?php echo esc_html( (string) $args['address'] ); ?><br />
	<a href="<?php echo esc_url( (string) $args['unsub_url'] ); ?>"><?php esc_html_e( 'Unsubscribe from cart reminder emails', 'superdav-ai-newsletter' ); ?></a>
</p>
