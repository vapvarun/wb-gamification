<?php
/**
 * Reward-ready email template: the reward a member redeemed has been handed over.
 *
 * Override by copying this file to YOUR-THEME/wb-gamification/emails/reward-ready.php
 *
 * Available variables (extracted into local scope). All text is raw: escape on output.
 *
 * @var \WP_User $user          Recipient user object.
 * @var string   $name          Display name.
 * @var string   $site_name     Site name.
 * @var string   $site_url      Site home URL.
 * @var string   $hub_url       The member's rewards on the Gamification Hub; '' when no Hub page exists.
 * @var int      $redemption_id Row id in `wb_gam_redemptions`.
 * @var string   $reward_title  Reward title; '' when the reward was deleted.
 *
 * @package WB_Gamification
 */

defined( 'ABSPATH' ) || exit;
?>
<!DOCTYPE html>
<html lang="<?php echo esc_attr( get_bloginfo( 'language' ) ); ?>">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?php echo esc_html( $site_name ); ?></title>
</head>
<body style="margin:0;padding:0;font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,sans-serif;background:#f4f4f5;color:#111827;">
	<table cellpadding="0" cellspacing="0" border="0" width="100%" style="background:#f4f4f5;padding:24px 0;">
		<tr><td align="center">
			<table cellpadding="0" cellspacing="0" border="0" width="600" style="width:100%;max-width:600px;background:#fff;border-radius:8px;overflow:hidden;box-shadow:0 2px 8px rgba(0,0,0,0.06);">
				<tr><td style="padding:32px 40px;">
					<h1 style="margin:0 0 16px;font-size:22px;color:#0f172a;">
						<?php
						/* translators: %s: recipient display name */
						echo esc_html( sprintf( __( 'Hi %s,', 'wb-gamification' ), $name ) );
						?>
					</h1>
					<p style="margin:0 0 16px;font-size:15px;line-height:1.6;color:#334155;">
						<?php
						if ( '' === $reward_title ) {
							esc_html_e( 'Your reward is ready.', 'wb-gamification' );
						} else {
							printf(
								/* translators: %s: reward title */
								esc_html__( 'Your reward is ready: %s', 'wb-gamification' ),
								'<strong>' . esc_html( $reward_title ) . '</strong>'
							);
						}
						?>
					</p>
					<p style="margin:24px 0 0;">
						<a href="<?php echo esc_url( ! empty( $hub_url ) ? $hub_url : $site_url ); ?>" style="display:inline-block;background:#2563eb;color:#fff;padding:10px 20px;border-radius:6px;text-decoration:none;font-weight:600;font-size:14px;">
							<?php esc_html_e( 'See my rewards', 'wb-gamification' ); ?>
						</a>
					</p>
				</td></tr>
				<tr><td style="padding:14px 40px 28px;border-top:1px solid #e2e8f0;color:#94a3b8;font-size:12px;text-align:center;">
					<?php
					/* translators: 1: site name, 2: redemption id */
					echo esc_html( sprintf( __( '%1$s gamification · ref #%2$d', 'wb-gamification' ), $site_name, (int) $redemption_id ) );
					?>
				</td></tr>
			</table>
		</td></tr>
	</table>
				<?php
				/**
				 * Fires just before the end of a gamification email body, for
				 * appending footer content (unsubscribe line, agency branding).
				 * The template's variables are available via the second arg.
				 *
				 * @since 1.6.2
				 * @param string $wb_gam_email_slug Template slug.
				 * @param array  $wb_gam_email_vars Template variables in scope.
				 */
				do_action( 'wb_gam_email_footer', basename( __FILE__, '.php' ), get_defined_vars() );
				?>
</body>
</html>
