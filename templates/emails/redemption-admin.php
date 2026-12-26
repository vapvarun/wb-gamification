<?php
/**
 * Email to the site admin: a member redeemed a reward that is handed over by hand.
 *
 * Override by copying this file to YOUR-THEME/wb-gamification/emails/redemption-admin.php
 *
 * Available variables (extracted into local scope):
 *
 * @var \WP_User $user           Member who redeemed.
 * @var string   $name           Member display name (raw - escape on output).
 * @var string   $site_name      Site name (raw - escape on output).
 * @var string   $site_url       Site home URL.
 * @var string   $admin_url      The Redemption store screen.
 * @var int      $redemption_id  Row id in `wb_gam_redemptions`.
 * @var string   $reward_title   Reward item title.
 * @var int      $points_spent   Points the member paid.
 * @var string   $points_label   Localised plural label (e.g. "XP", "Points").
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
						<?php esc_html_e( 'A reward is waiting for you to hand over', 'wb-gamification' ); ?>
					</h1>
					<p style="margin:0 0 16px;font-size:15px;line-height:1.6;color:#334155;">
						<?php
						printf(
							/* translators: 1: member name, 2: reward title */
							esc_html__( '%1$s redeemed %2$s. Hand it over, then mark it as fulfilled.', 'wb-gamification' ),
							'<strong>' . esc_html( $name ) . '</strong>',
							'<strong>' . esc_html( $reward_title ) . '</strong>'
						);
						?>
					</p>

					<div style="background:#f9fafb;border-radius:8px;padding:18px 20px;margin:16px 0;">
						<p style="margin:0 0 4px;font-size:14px;color:#0f172a;">
							<?php
							printf(
								/* translators: 1: points spent, 2: localised label */
								esc_html__( 'Paid: %1$s %2$s', 'wb-gamification' ),
								esc_html( number_format_i18n( $points_spent ) ),
								esc_html( $points_label )
							);
							?>
						</p>
						<p style="margin:0;font-size:14px;color:#0f172a;">
							<?php
							/* translators: %s: member email address */
							echo esc_html( sprintf( __( 'Member email: %s', 'wb-gamification' ), $user->user_email ) );
							?>
						</p>
					</div>

					<p style="margin:24px 0 0;">
						<a href="<?php echo esc_url( $admin_url ); ?>" style="display:inline-block;background:#2563eb;color:#fff;padding:10px 20px;border-radius:6px;text-decoration:none;font-weight:600;font-size:14px;">
							<?php esc_html_e( 'Open the Redemption store', 'wb-gamification' ); ?>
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
