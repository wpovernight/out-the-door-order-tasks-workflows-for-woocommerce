import React, { useId } from 'react';
import { __, sprintf } from '@wordpress/i18n';
import { PRO_UPSELL_URL } from '../constants';

interface ProCardProps {
	/** The feature Pro adds; Rules by default. */
	title?: string;
	/** What Pro lets people do with it; the text about rules by default. */
	text?: string;
}

/**
 * The card telling people what Pro adds to a feature, with a link to Pro.
 *
 * @param props
 * @param props.title
 * @param props.text
 */
export const ProCard = ({ title, text }: ProCardProps) => {
	const titleId = useId();

	return (
		<section className="automations-pro-card" aria-labelledby={titleId}>
			<h3 id={titleId} className="automations-pro-card-title">
				<span
					className="automations-icon automations-pro-card-lock"
					aria-hidden="true"
				/>
				{title ??
					__(
						'Rules',
						'out-the-door-order-tasks-workflows-for-woocommerce'
					)}
				<span className="automations-pro-badge">
					{__(
						'Pro',
						'out-the-door-order-tasks-workflows-for-woocommerce'
					)}
				</span>
			</h3>
			<p className="automations-pro-card-text">
				{text ??
					__(
						'Build your own rules from your orders, products, customers and tasks. Set them up once and they run on their own.',
						'out-the-door-order-tasks-workflows-for-woocommerce'
					)}
			</p>
			<a
				className="automations-pro-card-link"
				href={PRO_UPSELL_URL}
				target="_blank"
				rel="noopener noreferrer"
			>
				{sprintf(
					/* translators: %s: Pro's price, e.g. "$99/year". */
					__(
						"See what's in Pro - %s",
						'out-the-door-order-tasks-workflows-for-woocommerce'
					),
					__(
						'$99/year',
						'out-the-door-order-tasks-workflows-for-woocommerce'
					)
				)}
				<span
					className="automations-icon automations-pro-card-link-arrow"
					aria-hidden="true"
				/>
				<span className="screen-reader-text">
					{__(
						'(opens in a new tab)',
						'out-the-door-order-tasks-workflows-for-woocommerce'
					)}
				</span>
			</a>
		</section>
	);
};
