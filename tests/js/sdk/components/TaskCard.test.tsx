import React from 'react';
import { screen } from '@testing-library/react';
import { addFilter } from '@wordpress/hooks';
import { renderWithProviders } from '@otd-test-utils';
import { TaskCard } from '@sdk';
import type { FieldOption, Task, TaskCardAfterTagsArgs } from '@sdk';

const HOOK = 'wpo_otd.task_card_after_tags';

const option = (fieldId: number, slug: string, label: string): FieldOption => ({
	id: fieldId * 10,
	field_id: fieldId,
	slug,
	label,
	color: '#ffffff',
	position: 1,
});

const assigneeValues = [
	{ raw: '5', resolved: { id: 5, name: 'Ann', avatar_url: '' } },
	{ raw: '7', resolved: { id: 7, name: 'Bo', avatar_url: '' } },
];

const task: Task = {
	id: 3,
	title: 'Pack the order',
	description: '',
	created_at: '2026-11-01 10:00:00',
	updated_at: '2026-11-01 10:00:00',
	status: 10,
	position: 1,
	fields: [
		{
			id: 1,
			label: 'Status',
			type: 'select',
			slug: 'status',
			is_required: true,
			is_editable: true,
			is_protected: true,
			values: [{ raw: 10, resolved: option(1, 'todo', 'To do') }],
		},
		{
			id: 8,
			label: 'Priority',
			type: 'select',
			slug: 'priority',
			is_required: false,
			is_editable: true,
			is_protected: true,
			values: [{ raw: 80, resolved: option(8, 'high', 'High') }],
		},
		{
			id: 5,
			label: 'Due Date',
			type: 'date',
			slug: 'due_date',
			is_required: false,
			is_editable: true,
			is_protected: true,
			values: [{ raw: '2026-12-04', resolved: '2026-12-04' }],
		},
		{
			id: 20,
			label: 'Assigned to',
			type: 'text',
			slug: 'assignee',
			is_required: false,
			is_editable: true,
			is_protected: false,
			values: assigneeValues,
		},
	],
};

const renderCard = (
	props: Partial<React.ComponentProps<typeof TaskCard>> = {}
) => renderWithProviders(<TaskCard task={task} showOrder={false} {...props} />);

const tagsList = () => document.querySelector('ul.task-card-tags')!;

/**
 * The card's own parts, all still there.
 */
const expectCardDrawn = () => {
	expect(screen.getByText('Pack the order')).toBeInTheDocument();
	expect(screen.getByText('To do')).toBeInTheDocument();
	expect(screen.getByText('High')).toBeInTheDocument();
	expect(document.querySelector('.task-card-due-date')).toBeInTheDocument();
};

describe('TaskCard after its tags', () => {
	let consoleError: jest.SpyInstance;
	beforeEach(() => {
		consoleError = jest
			.spyOn(console, 'error')
			.mockImplementation(() => {});
	});
	afterEach(() => consoleError.mockRestore());

	it('adds nothing when no add-on fills it', () => {
		renderCard();

		expect(
			document.querySelector('.task-card-tags-extra')
		).not.toBeInTheDocument();
		expect(tagsList().children).toHaveLength(2);
		expectCardDrawn();
	});

	it('gives the filter the task and its values by field slug', () => {
		const filter = jest.fn(
			(_content: unknown, _args: TaskCardAfterTagsArgs) => null
		);
		addFilter(HOOK, 'otd-test', filter);

		renderCard();

		expect(filter).toHaveBeenCalled();
		const args = filter.mock.calls[0][1];
		expect(args.task).toBe(task);
		expect(args.values.assignee).toEqual(assigneeValues);
		expect(args.values.priority).toEqual(task.fields[1].values);
	});

	it("shows the add-on's content in the tags' line, after the last tag", () => {
		addFilter(HOOK, 'otd-test', () => <span>Avatars</span>);

		renderCard();

		const items = Array.from(tagsList().children);
		expect(items).toHaveLength(3);
		expect(items[1]).toHaveTextContent('High');
		expect(items[2]).toHaveClass('task-card-tags-extra');
		expect(items[2]).toHaveTextContent('Avatars');
	});

	it('asks nothing of add-ons on a card that shows no tags', () => {
		const filter = jest.fn(() => <span>Avatars</span>);
		addFilter(HOOK, 'otd-test', filter);

		renderCard({ tagsPosition: 'none' });

		expect(filter).not.toHaveBeenCalled();
		expect(screen.queryByText('Avatars')).not.toBeInTheDocument();
	});

	it('still draws the card when the filter gives something not to show', () => {
		addFilter(HOOK, 'otd-test', () => ({ avatars: [5, 7] }));

		renderCard();

		expect(
			document.querySelector('.task-card-tags-extra')
		).not.toBeInTheDocument();
		expectCardDrawn();
	});

	it('still draws the card when the filter throws', () => {
		addFilter(HOOK, 'otd-test', () => {
			throw new Error('Broken add-on');
		});

		renderCard();

		expect(
			document.querySelector('.task-card-tags-extra')
		).not.toBeInTheDocument();
		expectCardDrawn();
	});

	it("still draws the card when the add-on's content fails while drawing", () => {
		const Broken = () => {
			throw new Error('Broken add-on');
		};
		addFilter(HOOK, 'otd-test', () => <Broken />);

		renderCard();

		expectCardDrawn();
		expect(screen.queryByText('Avatars')).not.toBeInTheDocument();
	});
});
