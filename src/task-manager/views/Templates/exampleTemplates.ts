import { __ } from '@wordpress/i18n';

export interface ExampleTemplate {
	id: string;
	name: string;
	priority: string;
	status: string;
}

/**
 * The example task templates the preview shows.
 *
 * Built on call, so the strings are translated once translations are loaded.
 *
 * @return The example templates, in display order.
 */
export const getExampleTemplates = (): ExampleTemplate[] => [
	{
		id: 'embroidery',
		name: __(
			'Standard Embroidery Job',
			'out-the-door-order-tasks-workflows-for-woocommerce'
		),
		priority: __(
			'Medium',
			'out-the-door-order-tasks-workflows-for-woocommerce'
		),
		status: __(
			'Not started',
			'out-the-door-order-tasks-workflows-for-woocommerce'
		),
	},
	{
		id: 'rush-t-shirt',
		name: __(
			'Rush T-Shirt Order',
			'out-the-door-order-tasks-workflows-for-woocommerce'
		),
		priority: __(
			'High',
			'out-the-door-order-tasks-workflows-for-woocommerce'
		),
		status: __(
			'In progress',
			'out-the-door-order-tasks-workflows-for-woocommerce'
		),
	},
	{
		id: 'holiday-promo',
		name: __(
			'Holiday Promo Setup',
			'out-the-door-order-tasks-workflows-for-woocommerce'
		),
		priority: __(
			'Low',
			'out-the-door-order-tasks-workflows-for-woocommerce'
		),
		status: __(
			'Backlog',
			'out-the-door-order-tasks-workflows-for-woocommerce'
		),
	},
];
