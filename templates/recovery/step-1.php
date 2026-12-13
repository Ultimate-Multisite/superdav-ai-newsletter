<?php
/**
 * Recovery email, step 1 (transactional payment reminder). No promotion.
 *
 * @package SdAiNewsletter
 *
 * @var array<string, mixed> $args Template arguments (see RecoveryMailer::send()).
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

<p style="margin:24px 0;">
	<a href="<?php echo esc_url( (string) $args['pay_url'] ); ?>" style="display:inline-block;padding:12px 24px;background:#2271b1;color:#ffffff;text-decoration:none;border-radius:4px;"><?php esc_html_e( 'Complete your payment', 'superdav-ai-newsletter' ); ?></a>
</p>

<p><?php esc_html_e( 'You can also pay with PayPal or Amazon Pay at checkout, or simply reply to this email and we will help.', 'superdav-ai-newsletter' ); ?></p>

<p><?php echo nl2br( esc_html( (string) $args['signature'] ) ); ?></p>
