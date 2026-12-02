import React from 'react';
import { act, screen, waitFor, within } from '@testing-library/react';
import { addFilter } from '@wordpress/hooks';
import { envelope, mockFetch, ok, renderWithProviders } from '@otd-test-utils';
import type { FetchMock, MockAnswer } from '@otd-test-utils';
import {
	confirmLeave,
	hasLeaveGuard,
	SidebarModalProvider,
	TaskForm,
	useTaskCreation,
	useTasks,
} from '@sdk';
import type {
	FieldOption,
	Task,
	TaskField,
	TaskFormFieldArgs,
	TaskFormTopArgs,
	TaskSettings,
	TaskSettingsMode,
} from '@sdk';

/** How settings mode lets the title, status and priority be left empty. */
type SettingsOptions = Pick<
	TaskSettingsMode,
	| 'titleOptional'
	| 'titlePlaceholder'
	| 'statusEmptyLabel'
	| 'priorityEmptyLabel'
>;

const option = (
	fieldId: number,
	slug: string,
	id = fieldId * 10
): FieldOption => ({
	id,
	field_id: fieldId,
	slug,
	label: slug,
	color: '#ffffff',
	position: 1,
});

const STATUS_FIELD: TaskField = {
	id: 1,
	label: 'Status',
	type: 'select',
	slug: 'status',
	is_required: true,
	is_editable: true,
	is_protected: true,
};

/**
 * The task form, once its fields and options have loaded.
 */
const renderForm = async () => {
	const mock = mockFetch({
		'GET /tasks/fields': ok(
			envelope({
				status: {
					id: 1,
					label: 'Status',
					type: 'select',
					slug: 'status',
					is_required: true,
					is_editable: true,
					is_protected: true,
				},
			})
		),
		'GET /tasks/fields/status/options': ok(envelope([option(1, 'todo')])),
		'GET /tasks/fields/priority/options': ok(
			envelope([option(2, 'normal')])
		),
		'POST /tasks': ok(envelope({ id: 1, title: 'Pack', fields: [] })),
	});

	const view = renderWithProviders(
		<SidebarModalProvider>
			<TaskForm />
		</SidebarModalProvider>
	);

	await screen.findByLabelText('Title');

	return { ...view, mock };
};

/**
 * Opens the settings panel with a button, as a caller of useTaskCreation does.
 *
 * @param props
 * @param props.value
 * @param props.onSave
 * @param props.readOnly
 * @param props.titleOptional
 * @param props.titlePlaceholder
 * @param props.statusEmptyLabel
 * @param props.priorityEmptyLabel
 */
const OpenSettings = ({
	value,
	onSave,
	readOnly,
	titleOptional,
	titlePlaceholder,
	statusEmptyLabel,
	priorityEmptyLabel,
}: {
	value: TaskSettings;
	onSave: (value: TaskSettings) => void;
	readOnly?: boolean;
} & SettingsOptions) => {
	const { openTaskSettings } = useTaskCreation();

	return (
		<button
			type="button"
			onClick={() =>
				openTaskSettings({
					title: 'Set up task',
					value,
					onSave,
					readOnly,
					titleOptional,
					titlePlaceholder,
					statusEmptyLabel,
					priorityEmptyLabel,
					placeholders: <p>{'{order_number}'}</p>,
				})
			}
		>
			Open
		</button>
	);
};

/**
 * The form in settings mode, open in its panel. It loads the task fields
 * without waiting for them, for add-on fields only.
 *
 * @param value      The settings it starts with.
 * @param readOnly   Whether nothing can be changed.
 * @param priorities The priority options it loads.
 * @param fields     The answer to the task fields request.
 * @param options    How the title, status and priority may be left empty.
 */
const renderSettings = async (
	value: TaskSettings,
	readOnly?: boolean,
	priorities: FieldOption[] = [option(2, 'Low', 21), option(2, 'High', 22)],
	fields: MockAnswer = ok(envelope({ status: STATUS_FIELD })),
	options: SettingsOptions = {}
) => {
	const mock = mockFetch({
		'GET /tasks/fields': fields,
		'GET /tasks/fields/status/options': ok(
			envelope([option(1, 'To do', 11), option(1, 'Done', 12)])
		),
		'GET /tasks/fields/priority/options': ok(envelope(priorities)),
		'POST /tasks': ok(envelope({ id: 1, title: 'Pack', fields: [] })),
	});
	const onSave = jest.fn();
	const view = renderWithProviders(
		<SidebarModalProvider>
			<OpenSettings
				value={value}
				onSave={onSave}
				readOnly={readOnly}
				{...options}
			/>
		</SidebarModalProvider>
	);

	await view.user.click(screen.getByRole('button', { name: 'Open' }));
	await screen.findByLabelText('Title');

	return { ...view, mock, onSave };
};

/**
 * Opens Add Task in its panel, as the Task Manager does.
 */
const OpenAdd = () => {
	const { openCreateTaskModal } = useTaskCreation();

	return (
		<button
			type="button"
			onClick={() => openCreateTaskModal({ title: 'Add Task' })}
		>
			Open
		</button>
	);
};

/**
 * The close prompt's buttons, in order.
 */
const promptButtons = async () => {
	await screen.findByText('Save your changes?');
	const dialog = document.querySelector('dialog') as HTMLElement;
	return within(dialog)
		.getAllByRole('button')
		.map((button) => button.textContent);
};

const panelClosedIn = () =>
	waitFor(() =>
		expect(screen.queryByLabelText('Title')).not.toBeInTheDocument()
	);

/**
 * Whether a reload or closing the page is held back to ask first.
 */
const unloadPrevented = (): boolean => {
	const event = new Event('beforeunload', { cancelable: true });
	const preventDefault = jest.spyOn(event, 'preventDefault');
	window.dispatchEvent(event);
	return preventDefault.mock.calls.length > 0;
};

const dialogProto = HTMLDialogElement.prototype as Partial<HTMLDialogElement>;

/**
 * jsdom has no modal dialogs: these stand in for them.
 */
const installDialogStubs = () => {
	dialogProto.showModal = function (this: HTMLDialogElement) {
		this.setAttribute('open', '');
	};
	dialogProto.close = function (this: HTMLDialogElement) {
		this.removeAttribute('open');
	};
};

const removeDialogStubs = () => {
	delete dialogProto.showModal;
	delete dialogProto.close;
};

const posts = (calls: { method: string; path: string }[]) =>
	calls.filter((call) => 'POST' === call.method);

describe('TaskForm', () => {
	it("draws its own title and description fields with core's shared field look", async () => {
		await renderForm();

		expect(screen.getByLabelText('Title')).toHaveClass('wpo-otd-input');
		expect(screen.getByLabelText('Description')).toHaveClass(
			'wpo-otd-input'
		);
	});

	it("leaves the order search field, another component's, to the form's scoped styles", async () => {
		await renderForm();

		expect(screen.getByLabelText('Associated Orders')).not.toHaveClass(
			'wpo-otd-input'
		);
	});

	it('adds a task as before: the orders and the due date shown, a task posted', async () => {
		const { user, mock } = await renderForm();

		// A status is always chosen: no choice of none is offered.
		await user.click(screen.getByLabelText('Status'));
		expect(
			screen.getAllByRole('button').map((button) => button.textContent)
		).not.toContain('First status column');
		await user.click(screen.getByLabelText('Priority'));
		expect(
			screen.getAllByRole('button').map((button) => button.textContent)
		).not.toContain('No priority');

		expect(screen.getByLabelText('Associated Orders')).toBeInTheDocument();
		expect(screen.getByLabelText('Due Date')).toBeInTheDocument();
		expect(screen.queryByLabelText('Due in')).not.toBeInTheDocument();
		expect(screen.getByLabelText('Title')).not.toHaveAttribute('maxLength');

		await user.type(screen.getByLabelText('Title'), 'Pack');
		await user.click(screen.getByRole('button', { name: 'Create Task' }));

		await waitFor(() => expect(posts(mock.calls)).toHaveLength(1));
		expect(mock.calls[mock.calls.length - 1].path).toBe('/tasks');
	});
});

describe('TaskForm in settings mode', () => {
	// jsdom has no modal dialogs: these stand in for them, for the dialog
	// asking before edits are discarded.
	const proto = HTMLDialogElement.prototype as Partial<HTMLDialogElement>;
	beforeEach(() => {
		proto.showModal = function (this: HTMLDialogElement) {
			this.setAttribute('open', '');
		};
		proto.close = function (this: HTMLDialogElement) {
			this.removeAttribute('open');
		};
	});
	afterEach(() => {
		delete proto.showModal;
		delete proto.close;
	});

	it('shows the values it is given, with no orders and days in place of a date', async () => {
		await renderSettings({
			title: 'Pack {order_number}',
			description: 'Wrap it',
			status: 12,
			priority: 22,
			dueInDays: 2,
		});

		expect(screen.getByLabelText('Title')).toHaveValue(
			'Pack {order_number}'
		);
		expect(screen.getByLabelText('Title')).toHaveAttribute(
			'maxLength',
			'255'
		);
		expect(screen.getByLabelText('Description')).toHaveValue('Wrap it');
		expect(screen.getByLabelText('Status')).toHaveTextContent('Done');
		expect(screen.getByLabelText('Priority')).toHaveTextContent('High');
		expect(screen.getByLabelText('Due in')).toHaveValue(2);
		expect(screen.getByLabelText('Due in')).toHaveAttribute('min', '0');
		expect(screen.getByLabelText('Due in')).toHaveAttribute('max', '36500');
		expect(screen.getByText('{order_number}')).toBeInTheDocument();
		expect(
			screen.queryByLabelText('Associated Orders')
		).not.toBeInTheDocument();
		expect(screen.queryByLabelText('Due Date')).not.toBeInTheDocument();
	});

	it('shows a status or priority no longer offered as deleted, and keeps it', async () => {
		const { user, onSave } = await renderSettings({
			title: 'Pack',
			status: 99,
			priority: 98,
		});

		expect(screen.getByLabelText('Status')).toHaveTextContent(
			'99 (deleted)'
		);
		expect(screen.getByLabelText('Priority')).toHaveTextContent(
			'98 (deleted)'
		);

		await user.click(screen.getByRole('button', { name: 'Save' }));

		expect(onSave).toHaveBeenCalledWith({
			title: 'Pack',
			status: 99,
			priority: 98,
		});
	});

	it('hands the values to onSave and closes, saving no task', async () => {
		const { user, mock, onSave } = await renderSettings({ title: '' });

		expect(screen.getByLabelText('Status')).toHaveTextContent(
			'First status column'
		);
		expect(screen.getByLabelText('Priority')).toHaveTextContent(
			'No priority'
		);
		await user.type(
			screen.getByLabelText('Title'),
			// A doubled brace types one.
			'Pack {{order_number}'
		);
		await user.type(screen.getByLabelText('Description'), 'Wrap it');
		await user.click(screen.getByLabelText('Status'));
		await user.click(screen.getByRole('button', { name: 'Done' }));
		await user.click(screen.getByLabelText('Priority'));
		await user.click(screen.getByRole('button', { name: 'High' }));
		await user.type(screen.getByLabelText('Due in'), '3');
		await user.click(screen.getByRole('button', { name: 'Save' }));

		expect(onSave).toHaveBeenCalledTimes(1);
		expect(onSave).toHaveBeenCalledWith({
			title: 'Pack {order_number}',
			description: 'Wrap it',
			status: 12,
			priority: 22,
			dueInDays: 3,
		});
		await waitFor(() =>
			expect(screen.queryByLabelText('Title')).not.toBeInTheDocument()
		);
		expect(posts(mock.calls)).toHaveLength(0);
		expect(screen.queryByRole('status')).not.toBeInTheDocument();
	});

	it('leaves out what is empty: no description, status, priority or due day', async () => {
		const { user, onSave } = await renderSettings({ title: 'Pack' });

		await user.click(screen.getByRole('button', { name: 'Save' }));

		expect(onSave).toHaveBeenCalledWith({ title: 'Pack' });
	});

	it('closes on Cancel without calling onSave', async () => {
		const { user, onSave } = await renderSettings({ title: 'Pack' });

		await user.click(screen.getByRole('button', { name: 'Cancel' }));

		await waitFor(() =>
			expect(screen.queryByLabelText('Title')).not.toBeInTheDocument()
		);
		expect(onSave).not.toHaveBeenCalled();
	});

	it('asks before discarding edits on Cancel, and Discard saves nothing', async () => {
		const { user, onSave } = await renderSettings({ title: 'Pack' });

		await user.type(screen.getByLabelText('Title'), ' it');
		await user.click(screen.getByRole('button', { name: 'Cancel' }));
		await screen.findByText('Save your changes?');
		await user.click(screen.getByRole('button', { name: 'Discard' }));

		await waitFor(() =>
			expect(screen.queryByLabelText('Title')).not.toBeInTheDocument()
		);
		expect(onSave).not.toHaveBeenCalled();
	});

	it('read-only, disables every field and offers only Close', async () => {
		const { user, onSave } = await renderSettings(
			{ title: 'Pack', status: 11, dueInDays: 0 },
			true
		);

		for (const label of [
			'Title',
			'Description',
			'Status',
			'Priority',
			'Due in',
		]) {
			expect(screen.getByLabelText(label)).toBeDisabled();
		}
		expect(screen.getByLabelText('Due in')).toHaveValue(0);
		expect(
			screen.queryByRole('button', { name: 'Save' })
		).not.toBeInTheDocument();
		expect(
			screen.queryByRole('button', { name: 'Cancel' })
		).not.toBeInTheDocument();

		// The panel's header has a Close of its own; this is the form's.
		const form = screen.getByLabelText('Title').closest('form')!;
		await user.click(within(form).getByRole('button', { name: 'Close' }));

		await waitFor(() =>
			expect(screen.queryByLabelText('Title')).not.toBeInTheDocument()
		);
		expect(onSave).not.toHaveBeenCalled();
	});

	it('clears a status and a priority chosen, leaving them out of the values', async () => {
		const { user, onSave } = await renderSettings({
			title: 'Pack',
			status: 12,
			priority: 22,
		});

		await user.click(screen.getByLabelText('Status'));
		await user.click(
			screen.getByRole('button', { name: 'First status column' })
		);
		await user.click(screen.getByLabelText('Priority'));
		await user.click(screen.getByRole('button', { name: 'No priority' }));
		expect(screen.getByLabelText('Status')).toHaveTextContent(
			'First status column'
		);
		await user.click(screen.getByRole('button', { name: 'Save' }));

		expect(onSave).toHaveBeenCalledWith({ title: 'Pack' });
	});

	it('opens with no priority options left, a saved one shown as deleted', async () => {
		const { user, onSave } = await renderSettings(
			{ title: 'Pack', priority: 22 },
			false,
			[]
		);

		expect(screen.getByLabelText('Priority')).toHaveTextContent(
			'22 (deleted)'
		);
		await user.click(screen.getByLabelText('Priority'));
		await user.click(screen.getByRole('button', { name: 'No priority' }));
		await user.click(screen.getByRole('button', { name: 'Save' }));

		expect(onSave).toHaveBeenCalledWith({ title: 'Pack' });
	});

	it('opens read-only with no priority options left', async () => {
		await renderSettings({ title: 'Pack' }, true, []);

		expect(screen.getByLabelText('Priority')).toBeDisabled();
		expect(screen.getByLabelText('Priority')).toHaveTextContent(
			'No priority'
		);
	});

	it('offers Save when closing after edits, which hands the values over and closes', async () => {
		const { user, onSave } = await renderSettings({ title: 'Pack' });

		await user.type(screen.getByLabelText('Title'), ' it');
		await user.click(screen.getByRole('button', { name: 'Cancel' }));
		expect(await promptButtons()).toEqual([
			'Save',
			'Discard',
			'Keep editing',
		]);
		const dialog = document.querySelector('dialog') as HTMLElement;
		await user.click(within(dialog).getByRole('button', { name: 'Save' }));

		await panelClosedIn();
		expect(onSave).toHaveBeenCalledTimes(1);
		expect(onSave).toHaveBeenCalledWith({ title: 'Pack it' });
	});

	it('keeps the panel open when Save finds the title empty', async () => {
		const { user, onSave } = await renderSettings({ title: '' });

		expect(screen.getByLabelText('Title')).toHaveAttribute(
			'placeholder',
			'Write a name for your task.'
		);
		await user.click(screen.getByRole('button', { name: 'Save' }));

		expect(screen.getByLabelText('Title')).toBeInTheDocument();
		expect(onSave).not.toHaveBeenCalled();
	});

	it('keeps the title required when given only its placeholder', async () => {
		const { user, onSave } = await renderSettings(
			{ title: '' },
			false,
			undefined,
			undefined,
			{ titlePlaceholder: 'Pack {order_number}' }
		);

		expect(screen.getByLabelText('Title')).toHaveAttribute(
			'placeholder',
			'Pack {order_number}'
		);
		expect(screen.getByLabelText('Title')).toBeRequired();
		await user.click(screen.getByRole('button', { name: 'Save' }));

		expect(screen.getByLabelText('Title')).toBeInTheDocument();
		expect(onSave).not.toHaveBeenCalled();
	});

	it('saves an empty optional title, showing the usual placeholder when given none', async () => {
		const { user, onSave } = await renderSettings(
			{ title: '' },
			false,
			undefined,
			undefined,
			{ titleOptional: true }
		);

		expect(screen.getByLabelText('Title')).toHaveAttribute(
			'placeholder',
			'Write a name for your task.'
		);
		expect(screen.getByLabelText('Title')).not.toBeRequired();
		await user.click(screen.getByRole('button', { name: 'Save' }));

		await panelClosedIn();
		expect(onSave).toHaveBeenCalledWith({ title: '' });
	});

	it('saves an empty optional title, showing the placeholder given', async () => {
		const { user, onSave } = await renderSettings(
			{ title: '', description: 'Wrap it' },
			false,
			undefined,
			undefined,
			{ titleOptional: true, titlePlaceholder: 'Pack {order_number}' }
		);

		expect(screen.getByLabelText('Title')).toHaveAttribute(
			'placeholder',
			'Pack {order_number}'
		);
		await user.click(screen.getByRole('button', { name: 'Save' }));

		await panelClosedIn();
		expect(onSave).toHaveBeenCalledWith({
			title: '',
			description: 'Wrap it',
		});
	});

	it('names the unset status and priority as told, and saves neither once chosen', async () => {
		const { user, onSave } = await renderSettings(
			{ title: 'Pack', status: 12, priority: 22 },
			false,
			undefined,
			undefined,
			{
				statusEmptyLabel: 'From template',
				priorityEmptyLabel: 'From template',
			}
		);

		await user.click(screen.getByLabelText('Status'));
		await user.click(screen.getByRole('button', { name: 'From template' }));
		await user.click(screen.getByLabelText('Priority'));
		await user.click(screen.getByRole('button', { name: 'From template' }));
		expect(screen.getByLabelText('Status')).toHaveTextContent(
			'From template'
		);
		expect(screen.getByLabelText('Priority')).toHaveTextContent(
			'From template'
		);
		expect(
			screen.queryByRole('button', { name: 'First status column' })
		).not.toBeInTheDocument();
		await user.click(screen.getByRole('button', { name: 'Save' }));

		await panelClosedIn();
		expect(onSave).toHaveBeenCalledWith({ title: 'Pack' });
	});

	it("saves an empty optional title from the prompt's Save", async () => {
		const { user, onSave } = await renderSettings(
			{ title: 'Pack' },
			false,
			undefined,
			undefined,
			{ titleOptional: true, titlePlaceholder: 'From the template' }
		);

		await user.clear(screen.getByLabelText('Title'));
		await user.click(screen.getByRole('button', { name: 'Cancel' }));
		await promptButtons();
		const dialog = document.querySelector('dialog') as HTMLElement;
		await user.click(within(dialog).getByRole('button', { name: 'Save' }));

		await panelClosedIn();
		expect(onSave).toHaveBeenCalledWith({ title: '' });
	});

	it("keeps the panel open when the prompt's Save finds the title empty", async () => {
		const { user, onSave } = await renderSettings({ title: 'Pack' });

		await user.clear(screen.getByLabelText('Title'));
		await user.click(screen.getByRole('button', { name: 'Cancel' }));
		await promptButtons();
		const dialog = document.querySelector('dialog') as HTMLElement;
		await user.click(within(dialog).getByRole('button', { name: 'Save' }));

		await waitFor(() =>
			expect(
				screen.queryByText('Save your changes?')
			).not.toBeInTheDocument()
		);
		expect(screen.getByLabelText('Title')).toBeInTheDocument();
		expect(onSave).not.toHaveBeenCalled();
	});

	it('keeps editing when the prompt is told to', async () => {
		const { user, onSave } = await renderSettings({ title: 'Pack' });

		await user.type(screen.getByLabelText('Title'), ' it');
		await user.click(screen.getByRole('button', { name: 'Cancel' }));
		await promptButtons();
		await user.click(screen.getByRole('button', { name: 'Keep editing' }));

		expect(screen.getByLabelText('Title')).toHaveValue('Pack it');
		expect(onSave).not.toHaveBeenCalled();
	});
});

describe('leaving the screen with the settings panel open', () => {
	beforeEach(installDialogStubs);
	afterEach(removeDialogStubs);

	it('is free before any edit', async () => {
		await renderSettings({ title: 'Pack' });

		expect(hasLeaveGuard()).toBe(false);
		expect(unloadPrevented()).toBe(false);
	});

	it('asks before edits not yet saved are lost, and stays on Keep editing', async () => {
		const { user, onSave } = await renderSettings({ title: 'Pack' });

		await user.type(screen.getByLabelText('Title'), ' it');
		expect(hasLeaveGuard()).toBe(true);
		expect(unloadPrevented()).toBe(true);

		const leaving = confirmLeave();
		await screen.findByText('Save your changes?');
		await user.click(screen.getByRole('button', { name: 'Keep editing' }));
		await expect(leaving).resolves.toBe(false);
		expect(screen.getByLabelText('Title')).toHaveValue('Pack it');

		const leavingAgain = confirmLeave();
		await screen.findByText('Save your changes?');
		await user.click(screen.getByRole('button', { name: 'Discard' }));
		await expect(leavingAgain).resolves.toBe(true);
		expect(onSave).not.toHaveBeenCalled();
	});

	it('is free again once the panel saved and closed', async () => {
		const { user } = await renderSettings({ title: 'Pack' });

		await user.type(screen.getByLabelText('Title'), ' it');
		await user.click(screen.getByRole('button', { name: 'Save' }));
		await panelClosedIn();

		expect(hasLeaveGuard()).toBe(false);
		expect(unloadPrevented()).toBe(false);
	});

	it('is free read-only', async () => {
		await renderSettings({ title: 'Pack' }, true);

		expect(hasLeaveGuard()).toBe(false);
	});
});

describe("Add Task's close prompt", () => {
	const proto = HTMLDialogElement.prototype as Partial<HTMLDialogElement>;
	beforeEach(() => {
		proto.showModal = function (this: HTMLDialogElement) {
			this.setAttribute('open', '');
		};
		proto.close = function (this: HTMLDialogElement) {
			this.removeAttribute('open');
		};
	});
	afterEach(() => {
		delete proto.showModal;
		delete proto.close;
	});

	it('offers only Discard and Keep editing, as before', async () => {
		mockFetch({
			'GET /tasks/fields': ok(
				envelope({
					status: {
						id: 1,
						label: 'Status',
						type: 'select',
						slug: 'status',
						is_required: true,
						is_editable: true,
						is_protected: true,
					},
				})
			),
			'GET /tasks/fields/status/options': ok(
				envelope([option(1, 'todo')])
			),
			'GET /tasks/fields/priority/options': ok(
				envelope([option(2, 'normal')])
			),
		});
		const { user } = renderWithProviders(
			<SidebarModalProvider>
				<OpenAdd />
			</SidebarModalProvider>
		);
		await user.click(screen.getByRole('button', { name: 'Open' }));
		await user.type(await screen.findByLabelText('Title'), 'Pack');
		await user.click(screen.getByRole('button', { name: 'Cancel' }));

		// Adding a task guards against being left as before: not at all.
		expect(hasLeaveGuard()).toBe(false);
		expect(await promptButtons()).toEqual(['Discard', 'Keep editing']);
		expect(document.querySelector('.dialog-actions')).not.toHaveClass(
			'dialog-actions-stacked'
		);
		expect(
			document.querySelector('.dialog-actions .wpo-button-primary')
		).toHaveTextContent('Keep editing');
		await user.click(screen.getByRole('button', { name: 'Keep editing' }));
	});
});

const FIELD_HOOK = 'wpo_otd.task_form_field';

const ASSIGNEE_FIELD: TaskField = {
	id: 20,
	label: 'Assigned to',
	type: 'text',
	slug: 'assignee',
	is_required: false,
	is_editable: true,
	is_protected: false,
};

/**
 * A task field of core's own, as the fields request answers it.
 *
 * @param id   The field's id.
 * @param slug The field's slug.
 */
const coreField = (id: number, slug: string): TaskField => ({
	...STATUS_FIELD,
	id,
	slug,
	label: slug,
});

/** Every core field, plus the add-on field, by slug. */
const FIELDS_WITH_ADDON: Record<string, TaskField> = {
	status: STATUS_FIELD,
	position: coreField(2, 'position'),
	creator: coreField(3, 'creator'),
	order: coreField(4, 'order'),
	due_date: coreField(5, 'due_date'),
	done_date: coreField(6, 'done_date'),
	archived_date: coreField(7, 'archived_date'),
	priority: coreField(8, 'priority'),
	assignee: ASSIGNEE_FIELD,
};

const assigneeValues = [
	{ raw: '5', resolved: { id: 5, name: 'Ann' } },
	{ raw: '7', resolved: { id: 7, name: 'Bo' } },
];

const savedTask: Task = {
	id: 3,
	title: 'Pack',
	description: '',
	created_at: '2026-11-01 10:00:00',
	updated_at: '2026-11-01 10:00:00',
	status: 10,
	position: 1,
	fields: [
		{
			...STATUS_FIELD,
			values: [{ raw: 10, resolved: option(1, 'todo') }],
		},
		{ ...ASSIGNEE_FIELD, values: assigneeValues },
	],
};

/**
 * An add-on's field: its value shown, and buttons that set one.
 *
 * @param props
 * @param props.args What the filter was given.
 */
const AssigneeField = ({ args }: { args: TaskFormFieldArgs }) => (
	<div data-testid="assignee-field" data-disabled={String(args.disabled)}>
		<span>{`Assigned: ${JSON.stringify(args.value)}`}</span>
		<button type="button" onClick={() => args.setValue([5, 7])}>
			Assign two
		</button>
		<button type="button" onClick={() => args.setValue([3])}>
			Assign one
		</button>
	</div>
);

/**
 * Adds the assignee field's filter; it draws only the assignee field.
 */
const addAssigneeFilter = () => {
	const filter = jest.fn((content: unknown, args: TaskFormFieldArgs) =>
		'assignee' === args.field.slug ? <AssigneeField args={args} /> : content
	);
	addFilter(FIELD_HOOK, 'otd-test', filter);
	return filter;
};

/**
 * The task form with an add-on field, once its fields and options loaded.
 *
 * @param task The task edited; none to add one.
 */
const renderAddonForm = async (task?: Task) => {
	const mock = mockFetch({
		'GET /tasks/fields': ok(envelope(FIELDS_WITH_ADDON)),
		'GET /tasks/fields/status/options': ok(envelope([option(1, 'todo')])),
		'GET /tasks/fields/priority/options': ok(
			envelope([option(2, 'normal')])
		),
		'POST /tasks': ok(envelope({ id: 1, title: 'Pack', fields: [] })),
		'PUT /tasks/3': ok(envelope({ ...savedTask, fields: [] })),
	});
	const view = renderWithProviders(
		<SidebarModalProvider>
			<TaskForm task={task} />
		</SidebarModalProvider>
	);
	await screen.findByLabelText('Title');
	return { ...view, mock };
};

/**
 * The field values a save request sent.
 *
 * @param mock   The fetch mock.
 * @param method The request's method.
 */
const sentFieldValues = (mock: FetchMock, method: string) => {
	const call = mock.calls.find((request) => method === request.method)!;
	return (call.body as { field_values: Record<string, unknown>[] })
		.field_values;
};

/** The first row, when it holds add-on fields after Due. */
const addonRow = () => document.querySelector('.wpo-otd-task-form-with-addons');

describe('TaskForm add-on fields', () => {
	let consoleError: jest.SpyInstance;
	beforeEach(() => {
		consoleError = jest
			.spyOn(console, 'error')
			.mockImplementation(() => {});
	});
	afterEach(() => consoleError.mockRestore());

	it('keeps the form as it was when no add-on draws a field', async () => {
		await renderAddonForm();

		expect(addonRow()).not.toBeInTheDocument();
		const firstRow = screen
			.getByLabelText('Status')
			.closest('.field-group');
		expect(firstRow).toContainElement(screen.getByLabelText('Due Date'));
	});

	it("asks add-ons only for fields that aren't core's, with the field and its values", async () => {
		const filter = addAssigneeFilter();

		await renderAddonForm(savedTask);

		const asked = filter.mock.calls.map((call) => call[1].field.slug);
		expect(new Set(asked)).toEqual(new Set(['assignee']));
		const args = filter.mock.calls[0][1];
		expect(args.field).toEqual(ASSIGNEE_FIELD);
		expect(args.task).toBe(savedTask);
		expect(args.values).toEqual(assigneeValues);
		expect(args.value).toEqual(['5', '7']);
		expect(args.mode).toBe('edit');
		expect(args.disabled).toBe(false);
	});

	it('gives a new task no values, in add mode', async () => {
		const filter = addAssigneeFilter();

		await renderAddonForm();

		const args = filter.mock.calls[0][1];
		expect(args.task).toBeUndefined();
		expect(args.values).toEqual([]);
		expect(args.value).toBeNull();
		expect(args.mode).toBe('add');
	});

	it('puts the add-on field right after Due, the row wrapping them onto a line of their own', async () => {
		addAssigneeFilter();

		await renderAddonForm();

		const row = addonRow();
		const firstRow = screen
			.getByLabelText('Status')
			.closest('.field-group');
		expect(row).toBe(firstRow);
		const due = screen
			.getByLabelText('Due Date')
			.closest('.wpo-otd-task-form-due')!;
		expect(due.parentElement).toBe(row);
		const cell = screen.getByTestId('assignee-field').parentElement!;
		expect(cell).toHaveClass('wpo-otd-task-form-addon-field');
		expect(cell.parentElement).toHaveClass(
			'wpo-otd-task-form-addon-fields'
		);
		expect(due.nextElementSibling).toBe(cell.parentElement);
	});

	it('sends the value an add-on set, a list as a list, with a new task', async () => {
		addAssigneeFilter();
		const { user, mock } = await renderAddonForm();

		await user.click(screen.getByRole('button', { name: 'Assign two' }));
		expect(screen.getByText('Assigned: [5,7]')).toBeInTheDocument();
		await user.type(screen.getByLabelText('Title'), 'Pack');
		await user.click(screen.getByRole('button', { name: 'Create Task' }));

		await waitFor(() => expect(posts(mock.calls)).toHaveLength(1));
		const sent = sentFieldValues(mock, 'POST');
		expect(sent).toContainEqual({
			field_id: 20,
			field_slug: 'assignee',
			value: [5, 7],
		});
		expect(
			sent.filter((entry) => 'assignee' === entry.field_slug)
		).toHaveLength(1);
		expect(sent.map((entry) => entry.field_slug)).toContain('status');
	});

	it('sends no value of an add-on field nobody changed', async () => {
		addAssigneeFilter();
		const { user, mock } = await renderAddonForm(savedTask);

		await user.click(screen.getByRole('button', { name: 'Update Task' }));

		await waitFor(() =>
			expect(mock.calls.some((call) => 'PUT' === call.method)).toBe(true)
		);
		const sent = sentFieldValues(mock, 'PUT');
		expect(sent.map((entry) => entry.field_slug)).not.toContain('assignee');
	});

	it('still draws the form and saves a task when the filter gives something not to show', async () => {
		addFilter(FIELD_HOOK, 'otd-test', () => ({ label: 'Assigned to' }));
		const { user, mock } = await renderAddonForm();

		expect(addonRow()).not.toBeInTheDocument();
		await user.type(screen.getByLabelText('Title'), 'Pack');
		await user.click(screen.getByRole('button', { name: 'Create Task' }));

		await waitFor(() => expect(posts(mock.calls)).toHaveLength(1));
	});

	it('still draws the form and saves a task when the filter throws', async () => {
		addFilter(FIELD_HOOK, 'otd-test', () => {
			throw new Error('Broken add-on');
		});
		const { user, mock } = await renderAddonForm();

		expect(addonRow()).not.toBeInTheDocument();
		await user.type(screen.getByLabelText('Title'), 'Pack');
		await user.click(screen.getByRole('button', { name: 'Create Task' }));

		await waitFor(() => expect(posts(mock.calls)).toHaveLength(1));
	});

	it("still draws the form and saves a task when the add-on's field fails while drawing", async () => {
		const Broken = () => {
			throw new Error('Broken add-on');
		};
		addFilter(FIELD_HOOK, 'otd-test', () => <Broken />);
		const { user, mock } = await renderAddonForm();

		expect(screen.getByLabelText('Due Date')).toBeInTheDocument();
		await user.type(screen.getByLabelText('Title'), 'Pack');
		await user.click(screen.getByRole('button', { name: 'Create Task' }));

		await waitFor(() => expect(posts(mock.calls)).toHaveLength(1));
	});
});

describe("TaskForm add-on fields' unsaved edits", () => {
	beforeEach(installDialogStubs);
	afterEach(removeDialogStubs);

	it('asks before an add-on value set in the form is discarded', async () => {
		addAssigneeFilter();
		mockFetch({
			'GET /tasks/fields': ok(envelope(FIELDS_WITH_ADDON)),
			'GET /tasks/fields/status/options': ok(
				envelope([option(1, 'todo')])
			),
			'GET /tasks/fields/priority/options': ok(
				envelope([option(2, 'normal')])
			),
		});
		const { user } = renderWithProviders(
			<SidebarModalProvider>
				<OpenAdd />
			</SidebarModalProvider>
		);
		await user.click(screen.getByRole('button', { name: 'Open' }));
		await screen.findByLabelText('Title');

		await user.click(screen.getByRole('button', { name: 'Assign one' }));
		await user.click(screen.getByRole('button', { name: 'Cancel' }));

		expect(await promptButtons()).toEqual(['Discard', 'Keep editing']);
		await user.click(screen.getByRole('button', { name: 'Keep editing' }));
		expect(screen.getByLabelText('Title')).toBeInTheDocument();
	});
});

describe('TaskForm add-on fields in settings mode', () => {
	beforeEach(installDialogStubs);
	afterEach(removeDialogStubs);

	const withAddon = ok(envelope(FIELDS_WITH_ADDON));

	it('gives the add-on the value it was handed, and hands back the one set', async () => {
		const filter = addAssigneeFilter();
		const { user, onSave } = await renderSettings(
			{ title: 'Pack', fields: { assignee: [9], other: 'kept' } },
			false,
			undefined,
			withAddon
		);

		await screen.findByTestId('assignee-field');
		const args = filter.mock.calls[0][1];
		expect(args.mode).toBe('settings');
		expect(args.task).toBeUndefined();
		expect(args.values).toEqual([]);
		expect(args.value).toEqual([9]);
		expect(addonRow()).toContainElement(screen.getByLabelText('Due in'));

		await user.click(screen.getByRole('button', { name: 'Assign one' }));
		await user.click(screen.getByRole('button', { name: 'Save' }));

		expect(onSave).toHaveBeenCalledWith({
			title: 'Pack',
			fields: { assignee: [3], other: 'kept' },
		});
	});

	it('hands back the values it was given when the add-on changed none', async () => {
		addAssigneeFilter();
		const { user, onSave } = await renderSettings(
			{ title: 'Pack', fields: { assignee: [9] } },
			false,
			undefined,
			withAddon
		);

		await screen.findByTestId('assignee-field');
		await user.click(screen.getByRole('button', { name: 'Save' }));

		expect(onSave).toHaveBeenCalledWith({
			title: 'Pack',
			fields: { assignee: [9] },
		});
	});

	it("hands the add-on's value over from the close prompt's Save too", async () => {
		addAssigneeFilter();
		const { user, onSave } = await renderSettings(
			{ title: 'Pack' },
			false,
			undefined,
			withAddon
		);

		await user.click(
			await screen.findByRole('button', { name: 'Assign one' })
		);
		await user.click(screen.getByRole('button', { name: 'Cancel' }));
		await promptButtons();
		const dialog = document.querySelector('dialog') as HTMLElement;
		await user.click(within(dialog).getByRole('button', { name: 'Save' }));

		await panelClosedIn();
		expect(onSave).toHaveBeenCalledWith({
			title: 'Pack',
			fields: { assignee: [3] },
		});
	});

	it('keeps a Due in typed before the task fields arrive, when an add-on field shows up', async () => {
		addAssigneeFilter();
		mockFetch({
			'GET /tasks/fields': withAddon,
			'GET /tasks/fields/status/options': ok(
				envelope([option(1, 'To do', 11)])
			),
			'GET /tasks/fields/priority/options': ok(
				envelope([option(2, 'Low', 21)])
			),
		});
		// The task fields answer only once the test lets them.
		const answer = global.fetch;
		let release = () => {};
		const held = new Promise<void>((resolve) => {
			release = resolve;
		});
		global.fetch = jest.fn(
			async (input: RequestInfo | URL, init?: RequestInit) => {
				if (String(input).split('?')[0].endsWith('/tasks/fields')) {
					await held;
				}
				return answer(input, init);
			}
		) as typeof fetch;
		const onSave = jest.fn();
		const { user } = renderWithProviders(
			<SidebarModalProvider>
				<OpenSettings
					value={{ title: 'Pack', dueInDays: 1 }}
					onSave={onSave}
				/>
			</SidebarModalProvider>
		);
		await user.click(screen.getByRole('button', { name: 'Open' }));
		await screen.findByLabelText('Title');

		const dueIn = screen.getByLabelText('Due in');
		await user.clear(dueIn);
		await user.type(dueIn, '7');
		expect(screen.queryByTestId('assignee-field')).not.toBeInTheDocument();
		await act(async () => release());
		await screen.findByTestId('assignee-field');

		expect(screen.getByLabelText('Due in')).toBe(dueIn);
		expect(dueIn).toHaveValue(7);
		await user.click(screen.getByRole('button', { name: 'Save' }));

		expect(onSave).toHaveBeenCalledWith({ title: 'Pack', dueInDays: 7 });
	});

	it('opens and saves without add-on fields when the task fields fail to load', async () => {
		const consoleError = jest
			.spyOn(console, 'error')
			.mockImplementation(() => {});
		const filter = addAssigneeFilter();
		const { user, onSave } = await renderSettings(
			{ title: 'Pack' },
			false,
			undefined,
			{ status: 500, body: { code: 'server_error', message: 'Down' } }
		);

		await waitFor(() =>
			expect(consoleError).toHaveBeenCalledWith(
				'Failed to fetch task fields:',
				expect.anything()
			)
		);
		expect(filter).not.toHaveBeenCalled();
		expect(addonRow()).not.toBeInTheDocument();
		await user.click(screen.getByRole('button', { name: 'Save' }));

		expect(onSave).toHaveBeenCalledWith({ title: 'Pack' });
		consoleError.mockRestore();
	});

	it('read-only, tells the add-on its field is disabled and keeps the value', async () => {
		const filter = addAssigneeFilter();
		const { user } = await renderSettings(
			{ title: 'Pack', fields: { assignee: [9] } },
			true,
			undefined,
			withAddon
		);

		await screen.findByTestId('assignee-field');
		expect(filter.mock.calls[0][1].disabled).toBe(true);
		// The test field's buttons sit in the disabled fieldset; call the
		// setter directly, as a custom control could.
		filter.mock.calls[0][1].setValue([1]);
		await user.click(
			within(screen.getByLabelText('Title').closest('form')!).getByRole(
				'button',
				{ name: 'Close' }
			)
		);

		await panelClosedIn();
		expect(
			screen.queryByText('Save your changes?')
		).not.toBeInTheDocument();
	});
});

const TOP_HOOK = 'wpo_otd.task_form_top';

const TODO = option(1, 'todo', 10);
const DOING = option(1, 'doing', 11);
const LOW = option(2, 'low', 20);
const HIGH = option(2, 'high', 21);

/**
 * Adds a filter that draws a template picker at the top of the form.
 */
const addTopFilter = () => {
	const filter = jest.fn((_content: unknown, _args: TaskFormTopArgs) => (
		<p data-testid="template-picker">Start from a template</p>
	));
	addFilter(TOP_HOOK, 'otd-test', filter);
	return filter;
};

/**
 * What the filter at the top was given last.
 *
 * @param filter The filter.
 */
const lastTopArgs = (filter: jest.Mock): TaskFormTopArgs =>
	filter.mock.calls[filter.mock.calls.length - 1][1];

/**
 * Gives the status options again as new objects, as reloading them does.
 */
const ReloadStatuses = () => {
	const { setFieldOptions } = useTasks();
	return (
		<button
			type="button"
			onClick={() =>
				setFieldOptions((prev) => ({
					...prev,
					status: prev.status.map((own) => ({ ...own })),
				}))
			}
		>
			Reload statuses
		</button>
	);
};

/**
 * The task form with two statuses and two priorities, once loaded.
 *
 * @param task The task edited; none to add one.
 */
const renderTopForm = async (task?: Task) => {
	const mock = mockFetch({
		'GET /tasks/fields': ok(
			envelope({
				status: STATUS_FIELD,
				priority: coreField(8, 'priority'),
			})
		),
		'GET /tasks/fields/status/options': ok(envelope([TODO, DOING])),
		'GET /tasks/fields/priority/options': ok(envelope([LOW, HIGH])),
		'POST /tasks': ok(envelope({ id: 1, title: 'Pack', fields: [] })),
		'PUT /tasks/3': ok(envelope({ ...savedTask, fields: [] })),
	});
	const view = renderWithProviders(
		<SidebarModalProvider>
			<TaskForm task={task} />
			<ReloadStatuses />
		</SidebarModalProvider>
	);
	await screen.findByLabelText('Title');
	return { ...view, mock };
};

/**
 * Picks an option from a dropdown by hand.
 *
 * @param user  The user.
 * @param label The dropdown's label.
 * @param name  The option's label.
 */
const pickByHand = async (
	user: ReturnType<typeof renderWithProviders>['user'],
	label: string,
	name: string
) => {
	await user.click(screen.getByLabelText(label));
	await user.click(screen.getByRole('button', { name }));
};

/**
 * What a save request sent: the title, description, status and priority.
 *
 * @param mock   The fetch mock.
 * @param method The request's method.
 */
const sentTask = (mock: FetchMock, method: string) => {
	const call = mock.calls.find((request) => method === request.method)!;
	const body = call.body as {
		title: string;
		description: string;
		field_values: { field_slug: string; value: unknown }[];
	};
	const value = (slug: string) =>
		body.field_values.find((entry) => slug === entry.field_slug)?.value;
	return {
		title: body.title,
		description: body.description,
		status: value('status'),
		priority: value('priority'),
	};
};

const topSlot = () => document.querySelector('.wpo-otd-task-form-top');

describe('TaskForm top slot', () => {
	beforeEach(installDialogStubs);
	afterEach(removeDialogStubs);

	it('draws nothing at the top when no add-on fills it', async () => {
		await renderTopForm();

		expect(topSlot()).not.toBeInTheDocument();
		const fieldset = document.querySelector('fieldset')!;
		expect(fieldset.firstElementChild).toContainElement(
			screen.getByLabelText('Status')
		);
	});

	it("draws an add-on's content first in the form, above Status", async () => {
		addTopFilter();
		await renderTopForm();

		const slot = topSlot()!;
		expect(slot).toHaveClass('field-group');
		expect(slot).toContainElement(screen.getByTestId('template-picker'));
		expect(document.querySelector('fieldset')!.firstElementChild).toBe(
			slot
		);
	});

	it('gives the add-on what the form holds now, typed and picked included', async () => {
		const filter = addTopFilter();
		const { user } = await renderTopForm();

		expect(lastTopArgs(filter).getValues()).toEqual({
			title: '',
			description: '',
			status: 10,
			priority: 20,
		});

		await user.type(screen.getByLabelText('Title'), 'Pack');
		await user.type(screen.getByLabelText('Description'), 'Wrap it');
		await pickByHand(user, 'Status', 'doing');

		expect(lastTopArgs(filter).getValues()).toEqual({
			title: 'Pack',
			description: 'Wrap it',
			status: 11,
			priority: 20,
		});
	});

	it('fills the form with the values set, and saves them', async () => {
		const filter = addTopFilter();
		const { user, mock } = await renderTopForm();

		act(() =>
			lastTopArgs(filter).setValues({
				title: 'Embroider',
				description: 'Thread colour: red',
				status: 11,
				priority: 21,
			})
		);

		expect(screen.getByLabelText('Title')).toHaveValue('Embroider');
		expect(screen.getByLabelText('Description')).toHaveValue(
			'Thread colour: red'
		);
		expect(screen.getByLabelText('Status')).toHaveTextContent('doing');
		expect(screen.getByLabelText('Priority')).toHaveTextContent('high');
		await user.click(screen.getByRole('button', { name: 'Create Task' }));

		await waitFor(() => expect(posts(mock.calls)).toHaveLength(1));
		expect(sentTask(mock, 'POST')).toEqual({
			title: 'Embroider',
			description: 'Thread colour: red',
			status: '11',
			priority: '21',
		});
	});

	it('leaves what it is not given as it was', async () => {
		const filter = addTopFilter();
		const { user } = await renderTopForm();
		await user.type(screen.getByLabelText('Title'), 'Pack');
		await user.type(screen.getByLabelText('Description'), 'Wrap it');
		await pickByHand(user, 'Status', 'doing');

		act(() => lastTopArgs(filter).setValues({ priority: 21 }));

		expect(lastTopArgs(filter).getValues()).toEqual({
			title: 'Pack',
			description: 'Wrap it',
			status: 11,
			priority: 21,
		});
	});

	it('ignores a status that is not an option, keeping and saving the one shown', async () => {
		const filter = addTopFilter();
		const { user, mock } = await renderTopForm();
		await pickByHand(user, 'Status', 'doing');

		act(() => lastTopArgs(filter).setValues({ status: 99 }));

		expect(screen.getByLabelText('Status')).toHaveTextContent('doing');
		expect(lastTopArgs(filter).getValues().status).toBe(11);
		await user.type(screen.getByLabelText('Title'), 'Pack');
		await user.click(screen.getByRole('button', { name: 'Create Task' }));
		await waitFor(() => expect(posts(mock.calls)).toHaveLength(1));
		expect(sentTask(mock, 'POST').status).toBe('11');
	});

	it('shows a status set again after another was picked by hand', async () => {
		const filter = addTopFilter();
		const { user, mock } = await renderTopForm();

		act(() => lastTopArgs(filter).setValues({ status: 11 }));
		await pickByHand(user, 'Status', 'todo');
		expect(screen.getByLabelText('Status')).toHaveTextContent('todo');
		act(() => lastTopArgs(filter).setValues({ status: 11 }));

		expect(screen.getByLabelText('Status')).toHaveTextContent('doing');
		await user.type(screen.getByLabelText('Title'), 'Pack');
		await user.click(screen.getByRole('button', { name: 'Create Task' }));
		await waitFor(() => expect(posts(mock.calls)).toHaveLength(1));
		expect(sentTask(mock, 'POST').status).toBe('11');
	});

	it('keeps a status picked by hand when the status options load again', async () => {
		addTopFilter();
		const { user } = await renderTopForm();
		await pickByHand(user, 'Status', 'doing');

		await user.click(
			screen.getByRole('button', { name: 'Reload statuses' })
		);

		expect(screen.getByLabelText('Status')).toHaveTextContent('doing');
	});

	it('asks before discarding what it filled in', async () => {
		const filter = addTopFilter();
		mockFetch({
			'GET /tasks/fields': ok(envelope({ status: STATUS_FIELD })),
			'GET /tasks/fields/status/options': ok(envelope([TODO, DOING])),
			'GET /tasks/fields/priority/options': ok(envelope([LOW, HIGH])),
		});
		const { user } = renderWithProviders(
			<SidebarModalProvider>
				<OpenAdd />
			</SidebarModalProvider>
		);
		await user.click(screen.getByRole('button', { name: 'Open' }));
		await screen.findByLabelText('Title');

		act(() => lastTopArgs(filter).setValues({ title: 'Embroider' }));
		await user.click(screen.getByRole('button', { name: 'Cancel' }));

		expect(await promptButtons()).toEqual(['Discard', 'Keep editing']);
		await user.click(screen.getByRole('button', { name: 'Keep editing' }));
	});

	it('changes nothing while saving, even when called from before the save', async () => {
		const filter = addTopFilter();
		const { user, mock } = await renderTopForm();
		// The task is saved only once the test lets it.
		const answer = global.fetch;
		let release = () => {};
		const held = new Promise<void>((resolve) => {
			release = resolve;
		});
		global.fetch = jest.fn(
			async (input: RequestInfo | URL, init?: RequestInit) => {
				if ('POST' === init?.method) {
					await held;
				}
				return answer(input, init);
			}
		) as typeof fetch;
		await user.type(screen.getByLabelText('Title'), 'Pack');
		await user.type(screen.getByLabelText('Description'), 'Wrap it');
		// An add-on still holding what it was given before the save.
		const { setValues } = lastTopArgs(filter);

		await user.click(screen.getByRole('button', { name: 'Create Task' }));
		expect(
			screen.getByRole('button', { name: 'Create Task' })
		).toBeDisabled();
		act(() =>
			setValues({
				title: 'Embroider',
				description: 'Thread colour: red',
				status: 11,
				priority: 21,
			})
		);

		expect(screen.getByLabelText('Title')).toHaveValue('Pack');
		expect(screen.getByLabelText('Description')).toHaveValue('Wrap it');
		expect(screen.getByLabelText('Status')).toHaveTextContent('todo');
		expect(screen.getByLabelText('Priority')).toHaveTextContent('low');
		await act(async () => release());
		await waitFor(() => expect(posts(mock.calls)).toHaveLength(1));
	});

	it('tells the add-on a task is added, with no task', async () => {
		const filter = addTopFilter();
		await renderTopForm();

		expect(lastTopArgs(filter).mode).toBe('add');
		expect(lastTopArgs(filter).task).toBeUndefined();
		expect(lastTopArgs(filter).disabled).toBe(false);
	});

	it('tells the add-on a task is edited, with the task and its values', async () => {
		const filter = addTopFilter();
		await renderTopForm(savedTask);

		expect(lastTopArgs(filter).mode).toBe('edit');
		expect(lastTopArgs(filter).task).toBe(savedTask);
		expect(lastTopArgs(filter).getValues()).toMatchObject({
			title: 'Pack',
			status: 10,
		});
	});

	it('still draws the form and saves a task when the filter throws', async () => {
		const consoleError = jest
			.spyOn(console, 'error')
			.mockImplementation(() => {});
		addFilter(TOP_HOOK, 'otd-test', () => {
			throw new Error('Broken add-on');
		});
		const { user, mock } = await renderTopForm();

		expect(topSlot()).not.toBeInTheDocument();
		await user.type(screen.getByLabelText('Title'), 'Pack');
		await user.click(screen.getByRole('button', { name: 'Create Task' }));
		await waitFor(() => expect(posts(mock.calls)).toHaveLength(1));
		consoleError.mockRestore();
	});

	it("still draws the form and saves a task when the add-on's content fails while drawing", async () => {
		const consoleError = jest
			.spyOn(console, 'error')
			.mockImplementation(() => {});
		const Broken = () => {
			throw new Error('Broken add-on');
		};
		addFilter(TOP_HOOK, 'otd-test', () => <Broken />);
		const { user, mock } = await renderTopForm();

		expect(topSlot()).toBeEmptyDOMElement();
		await user.type(screen.getByLabelText('Title'), 'Pack');
		await user.click(screen.getByRole('button', { name: 'Create Task' }));
		await waitFor(() => expect(posts(mock.calls)).toHaveLength(1));
		consoleError.mockRestore();
	});
});

describe('TaskForm top slot in settings mode', () => {
	beforeEach(installDialogStubs);
	afterEach(removeDialogStubs);

	it('tells the add-on it is in settings mode, with no task', async () => {
		const filter = addTopFilter();
		await renderSettings({ title: 'Pack', status: 12 });

		expect(lastTopArgs(filter).mode).toBe('settings');
		expect(lastTopArgs(filter).task).toBeUndefined();
		expect(lastTopArgs(filter).getValues()).toEqual({
			title: 'Pack',
			description: '',
			status: 12,
		});
	});

	it('keeps a status cleared by hand when it sets the title', async () => {
		const filter = addTopFilter();
		const { user, onSave } = await renderSettings({
			title: 'Pack',
			status: 12,
		});
		await pickByHand(user, 'Status', 'First status column');

		act(() => lastTopArgs(filter).setValues({ title: 'Embroider' }));

		expect(screen.getByLabelText('Status')).toHaveTextContent(
			'First status column'
		);
		expect(lastTopArgs(filter).getValues().status).toBeUndefined();
		await user.click(screen.getByRole('button', { name: 'Save' }));
		expect(onSave).toHaveBeenCalledWith({ title: 'Embroider' });
	});

	it('read-only, is disabled, changes nothing, and still reads what is shown', async () => {
		const filter = addTopFilter();
		const { user } = await renderSettings(
			{ title: 'Pack', status: 12, priority: 22 },
			true
		);

		expect(lastTopArgs(filter).disabled).toBe(true);
		act(() =>
			lastTopArgs(filter).setValues({
				title: 'Embroider',
				status: 11,
				priority: 21,
			})
		);

		expect(screen.getByLabelText('Title')).toHaveValue('Pack');
		expect(screen.getByLabelText('Status')).toHaveTextContent('Done');
		expect(lastTopArgs(filter).getValues()).toEqual({
			title: 'Pack',
			description: '',
			status: 12,
			priority: 22,
		});
		await user.click(
			within(screen.getByLabelText('Title').closest('form')!).getByRole(
				'button',
				{ name: 'Close' }
			)
		);
		await panelClosedIn();
		expect(
			screen.queryByText('Save your changes?')
		).not.toBeInTheDocument();
	});
});
