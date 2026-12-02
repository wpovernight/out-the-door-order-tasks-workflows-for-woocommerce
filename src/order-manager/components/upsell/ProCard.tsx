import React, { useId } from 'react';
import { __, sprintf } from '@wordpress/i18n';
import { PRO_UPSELL_URL } from './constants';

interface ProCardProps {
	/** The feature Pro adds. */
	title: string;
	/** What Pro lets people do with it. */
	text: string;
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
		<section className="wpo-otd-pro-card" aria-labelledby={titleId}>
			<h3 id={titleId} className="wpo-otd-pro-card-title">
				<span
					className="wpo-otd-mask-icon wpo-otd-pro-card-lock"
					aria-hidden="true"
				/>
				{title}
				<span className="wpo-otd-pro-badge">
					{__(
						'Pro',
						'out-the-door-order-tasks-workflows-for-woocommerce'
					)}
				</span>
			</h3>
			<p className="wpo-otd-pro-card-text">{text}</p>
			<a
				className="wpo-otd-pro-card-link"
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
					className="wpo-otd-mask-icon wpo-otd-pro-card-link-arrow"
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
