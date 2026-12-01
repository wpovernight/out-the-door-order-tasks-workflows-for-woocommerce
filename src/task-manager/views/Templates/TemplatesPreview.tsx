import React from 'react';
import { __, sprintf } from '@wordpress/i18n';
import { applyFilters } from '@wordpress/hooks';
import { ProCard } from '@orderManager/views/Automations/components/ProCard';
import { ProHint } from '@orderManager/views/Automations/components/ProHint';
import { getExampleTemplates, type ExampleTemplate } from './exampleTemplates';

/**
 * One example template: its name, its priority and status, and its disabled
 * edit and delete buttons.
 *
 * @param props
 * @param props.template
 */
const ExampleTemplateRow = ({ template }: { template: ExampleTemplate }) => (
	<li className="task-templates-row">
		<span
			className="automations-icon task-templates-handle"
			aria-hidden="true"
		/>
		<h4 className="task-templates-name">
			{template.name}
			<span className="wpo-otd-tag automations-example-badge">
				{__(
					'Example',
					'out-the-door-order-tasks-workflows-for-woocommerce'
				)}
			</span>
		</h4>
		<span className="task-templates-details">
			{sprintf(
				/* translators: 1: a priority, e.g. "Medium". 2: a status, e.g. "Not started". */
				__(
					'%1$s · %2$s',
					'out-the-door-order-tasks-workflows-for-woocommerce'
				),
				template.priority,
				template.status
			)}
		</span>
		<ul className="wpo-otd-row-actions task-templates-actions">
			<ProHint as="li">
				{(hintProps) => (
					<button
						type="button"
						className="wpo-button wpo-button-icon wpo-otd-edit-button"
						aria-label={sprintf(
							/* translators: %s: the template's name. */
							__(
								'Edit "%s"',
								'out-the-door-order-tasks-workflows-for-woocommerce'
							),
							template.name
						)}
						{...hintProps}
					/>
				)}
			</ProHint>
			<ProHint as="li">
				{(hintProps) => (
					<button
						type="button"
						className="wpo-button wpo-button-icon wpo-otd-delete-button"
						aria-label={sprintf(
							/* translators: %s: the template's name. */
							__(
								'Delete "%s"',
								'out-the-door-order-tasks-workflows-for-woocommerce'
							),
							template.name
						)}
						{...hintProps}
					/>
				)}
			</ProHint>
		</ul>
	</li>
);

/**
 * A read-only preview of task templates: three examples and the Pro card.
 * Every control is disabled and says it is available in Pro.
 */
export const TemplatesPreview = () => {
	/**
	 * Whether the preview shows the card about Pro's task templates.
	 *
	 * @param {boolean} showUpsell True by default; return false to hide it.
	 */
	const showUpsell = applyFilters(
		'wpo_otd.task_templates_show_upsell',
		true
	) as boolean;

	return (
		<div className="task-templates">
			<div className="task-templates-header">
				<div>
					<h3>
						{__(
							'Task templates',
							'out-the-door-order-tasks-workflows-for-woocommerce'
						)}
					</h3>
					<p>
						{__(
							'Templates fill in a new task for you. Use them for jobs you repeat.',
							'out-the-door-order-tasks-workflows-for-woocommerce'
						)}
					</p>
				</div>
				<ProHint>
					{(hintProps) => (
						<button
							type="button"
							className="wpo-button wpo-button-primary task-templates-add"
							{...hintProps}
						>
							{__(
								'Add template',
								'out-the-door-order-tasks-workflows-for-woocommerce'
							)}
						</button>
					)}
				</ProHint>
			</div>
			<ul className="automations-rules task-templates-list">
				{getExampleTemplates().map((template) => (
					<ExampleTemplateRow key={template.id} template={template} />
				))}
			</ul>
			{showUpsell !== false && (
				<ProCard
					title={__(
						'Task templates',
						'out-the-door-order-tasks-workflows-for-woocommerce'
					)}
					text={__(
						'Save the tasks you set up again and again as templates, then start any new task from one.',
						'out-the-door-order-tasks-workflows-for-woocommerce'
					)}
				/>
			)}
		</div>
	);
};
