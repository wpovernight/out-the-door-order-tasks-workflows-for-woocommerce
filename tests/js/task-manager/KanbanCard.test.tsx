import React from 'react';
import { screen, waitFor } from '@testing-library/react';
import { addFilter } from '@wordpress/hooks';
import { envelope, mockFetch, ok, renderWithProviders } from '@otd-test-utils';
import { SidebarModalProvider, useTasks } from '@sdk';
import type {
	FieldOption,
	FieldValue,
	Task,
	TaskCardAfterTagsArgs,
	TaskField,
	TaskFormFieldArgs,
} from '@sdk';
import { ViewProvider } from '@taskManager/context/ViewContext';
import { ViewTaskProvider } from '@taskManager/views/Kanban/context/ViewTaskContext';
import { Card } from '@taskManager/views/Kanban/components/Card';

const TODO: FieldOption = {
	id: 10,
	field_id: 1,
	slug: 'todo',
	label: 'To do',
	color: '#ffffff',
	position: 1,
};

const field = (id: number, slug: string): TaskField => ({
	id,
	label: slug,
	type: 'text',
	slug,
	is_required: false,
	is_editable: true,
	is_protected: false,
});

const FIELDS: Record<string, TaskField> = {
	status: { ...field(1, 'status'), type: 'select', is_required: true },
	position: field(2, 'position'),
	assignee: field(20, 'assignee'),
};

/**
 * The task as the server sends it, assigned to these users.
 *
 * @param names The users' names, ids from 5.
 */
const taskAssignedTo = (names: string[]): Task => ({
	id: 3,
	title: 'Pack',
	description: '',
	created_at: '2026-11-01 10:00:00',
	updated_at: '2026-11-01 10:00:00',
	status: TODO.id,
	position: 1,
	fields: [
		{ ...FIELDS.status, values: [{ raw: TODO.id, resolved: TODO }] },
		{ ...FIELDS.position, values: [{ raw: 1, resolved: null }] },
		{
			...FIELDS.assignee,
			values: names.map((name, at) => ({
				raw: String(5 + at),
				resolved: { id: 5 + at, name },
			})),
		},
	],
});

const namesOf = (values: FieldValue[] | undefined) =>
	(values ?? [])
		.map((value) => (value.resolved as { name: string }).name)
		.join(', ');

/**
 * Saves the assignee field alone, as an add-on's quick assign does.
 */
const QuickAssign = () => {
	const { saveTask } = useTasks();
	return (
		<button
			type="button"
			onClick={() =>
				saveTask(
					{
						field_values: [
							{
								field_id: 20,
								field_slug: 'assignee',
								value: [5, 6],
							},
						],
					} as Partial<Task>,
					3
				)
			}
		>
			Quick assign
		</button>
	);
};

/**
 * The board's card for the task, as the board shows it, with the task's
 * assignees after its tags and in its edit panel.
 */
const renderBoardCard = () => {
	addFilter(
		'wpo_otd.task_card_after_tags',
		'test',
		(_content: unknown, args: TaskCardAfterTagsArgs) => (
			<span data-testid="card-assignees">
				{namesOf(args.values.assignee)}
			</span>
		)
	);
	addFilter(
		'wpo_otd.task_form_field',
		'test',
		(content: unknown, args: TaskFormFieldArgs) =>
			'assignee' === args.field.slug ? (
				<span data-testid="form-assignees">{namesOf(args.values)}</span>
			) : (
				content
			)
	);

	const mock = mockFetch({
		'PUT /tasks/3': ok(envelope(taskAssignedTo(['Ann', 'Bo']))),
		'GET /tasks/fields': ok(envelope(FIELDS)),
		'GET /tasks/fields/status/options': ok(envelope([TODO])),
		'GET /tasks/fields/priority/options': ok(
			envelope([{ ...TODO, id: 30, field_id: 8, slug: 'low' }])
		),
	});

	const view = renderWithProviders(
		<ViewProvider>
			<ViewTaskProvider>
				<SidebarModalProvider>
					<Card task={taskAssignedTo(['Ann'])} />
					<QuickAssign />
				</SidebarModalProvider>
			</ViewTaskProvider>
		</ViewProvider>,
		{
			route: '/task-manager/kanban',
			tasks: [taskAssignedTo(['Ann'])],
			fieldOptions: { status: [TODO] },
		}
	);

	return { ...view, mock };
};

describe('A board card', () => {
	it('shows a field saved on its own, on the card and in its edit panel', async () => {
		const { user, mock } = renderBoardCard();
		expect(screen.getByTestId('card-assignees')).toHaveTextContent('Ann');

		await user.click(screen.getByRole('button', { name: 'Quick assign' }));
		await waitFor(() =>
			expect(screen.getByTestId('card-assignees')).toHaveTextContent(
				'Ann, Bo'
			)
		);
		expect(mock.calls.filter((call) => 'PUT' === call.method)).toHaveLength(
			1
		);

		await user.click(screen.getByRole('heading', { name: 'Pack' }));
		expect(await screen.findByTestId('form-assignees')).toHaveTextContent(
			'Ann, Bo'
		);
	});
});
