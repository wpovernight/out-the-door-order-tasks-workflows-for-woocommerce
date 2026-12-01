import React from 'react';
import { __ } from '@wordpress/i18n';
import { applyFilters } from '@wordpress/hooks';
import { TemplatesPreview } from './TemplatesPreview';

/**
 * The Task Manager's Templates view, under the `/task-manager/templates/*` route.
 */
export const TemplatesView = () => {
	/**
	 * Replaces the Templates view's content: an add-on returns its own screen,
	 * which may route under `/task-manager/templates/`, in place of core's
	 * preview.
	 *
	 * @param {React.ReactNode} view Null for core's preview.
	 */
	const view = applyFilters(
		'wpo_otd.task_templates_view',
		null
	) as React.ReactNode;

	return (
		<>
			<h2 className="screen-reader-text">
				{__(
					'Task templates',
					'out-the-door-order-tasks-workflows-for-woocommerce'
				)}
			</h2>
			{view ?? <TemplatesPreview />}
		</>
	);
};
