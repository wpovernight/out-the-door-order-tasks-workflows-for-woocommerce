import React from 'react';
import { screen, within } from '@testing-library/react';
import { addFilter } from '@wordpress/hooks';
import { useLocation } from 'react-router-dom';
import { envelope, mockFetch, ok, renderWithProviders } from '@otd-test-utils';
import Page from '@orderManager/components/Page';
import { TabProvider } from '@orderManager/context/TabContext';
import { AVAILABLE_VIEWS } from '@taskManager/context/ViewContext';
import { TemplatesView } from '@taskManager/views/Templates/TemplatesView';
import { PRO_UPSELL_URL } from '@orderManager/views/Automations/constants';

const HINT = 'Available in Pro';

const Where = () => (
	<output data-testid="path">{useLocation().pathname}</output>
);

const renderPage = (route = '/task-manager/templates') =>
	renderWithProviders(
		<TabProvider>
			<Page />
			<Where />
		</TabProvider>,
		{ route }
	);

/**
 * Answers the requests the Archive view makes when it opens, with no tasks.
 */
const mockArchive = () =>
	mockFetch({
		'GET /tasks': ok(envelope([])),
		'GET /tasks/fields': ok(envelope([])),
	});

const viewTabs = () =>
	within(document.getElementById('view-tabs') as HTMLElement);

/**
 * The row of the example template with this name.
 *
 * @param name The template's name.
 */
const rowOf = (name: string): HTMLElement => {
	const row = screen
		.getByRole('heading', { name: new RegExp(`^${name}`) })
		.closest('li');

	if (!row) {
		throw new Error(`No row for "${name}"`);
	}

	return row;
};

describe('Task Manager Templates tab', () => {
	it('comes after Archive in the view tabs', () => {
		expect(AVAILABLE_VIEWS).toEqual([
			'kanban',
			'calendar',
			'archive',
			'templates',
		]);

		renderPage();

		expect(
			viewTabs()
				.getAllByRole('button')
				.map((tab) => tab.textContent)
		).toEqual(['Board', 'Calendar', 'Archive', 'Templates']);
		expect(
			viewTabs().getByRole('button', { name: 'Templates' }).closest('li')
		).toHaveClass('active');
	});

	it('opens at /task-manager/templates from its tab', async () => {
		mockArchive();
		const { user } = renderPage('/task-manager/archive');
		await screen.findByText(/No archived tasks/i);

		await user.click(viewTabs().getByRole('button', { name: 'Templates' }));

		expect(screen.getByTestId('path')).toHaveTextContent(
			'/task-manager/templates'
		);
		expect(
			viewTabs().getByRole('button', { name: 'Templates' }).closest('li')
		).toHaveClass('active');
		expect(
			screen.getByRole('heading', { name: 'Task templates', level: 3 })
		).toBeInTheDocument();
	});

	it('also serves paths below /task-manager/templates', () => {
		renderPage('/task-manager/templates/7/edit');

		expect(
			viewTabs().getByRole('button', { name: 'Templates' }).closest('li')
		).toHaveClass('active');
		expect(
			screen.getByRole('heading', { name: 'Task templates', level: 3 })
		).toBeInTheDocument();
	});

	it("names each view's wrapper after its path", () => {
		renderPage();

		const wrapper = document.querySelector('.views > .view');
		expect(wrapper).toHaveClass('view', 'templates-view', 'active');
		expect(wrapper?.className).not.toContain('/');
	});

	it('hides the task search but keeps Add task', () => {
		renderPage();

		expect(
			screen.queryByRole('searchbox', { name: 'Search' })
		).not.toBeInTheDocument();
		expect(
			screen.getByRole('button', { name: 'Add new task' })
		).toBeInTheDocument();
	});

	it('shows the header text and the three example templates', () => {
		renderPage();

		expect(
			screen.getByText(
				'Templates fill in a new task for you. Use them for jobs you repeat.'
			)
		).toBeInTheDocument();

		const details = (name: string) =>
			rowOf(name).querySelector('.task-templates-details')?.textContent;

		expect(details('Standard Embroidery Job')).toBe('Medium · Not started');
		expect(details('Rush T-Shirt Order')).toBe('High · In progress');
		expect(details('Holiday Promo Setup')).toBe('Low · Backlog');
		expect(
			document.querySelectorAll('.task-templates-list > li')
		).toHaveLength(3);
		expect(screen.queryByText('Tag')).not.toBeInTheDocument();
	});

	it("marks every row as an example with core's tag", () => {
		renderPage();

		const badges = screen.getAllByText('Example');
		expect(badges).toHaveLength(3);
		for (const badge of badges) {
			expect(badge).toHaveClass('wpo-otd-tag');
		}
	});

	it('draws the drag handles from CSS as empty, hidden spans, never inline SVG', () => {
		const { container } = renderPage();

		expect(container.querySelector('svg')).toBeNull();

		const handles = Array.from(
			container.querySelectorAll('.task-templates-handle')
		);
		expect(handles).toHaveLength(3);
		for (const handle of handles) {
			expect(handle.tagName).toBe('SPAN');
			expect(handle).toHaveAttribute('aria-hidden', 'true');
			expect(handle).toBeEmptyDOMElement();
		}
	});

	it("uses core's row action buttons, each the list item's own child", () => {
		renderPage();

		const row = rowOf('Rush T-Shirt Order');
		const edit = within(row).getByRole('button', {
			name: 'Edit "Rush T-Shirt Order"',
		});
		const remove = within(row).getByRole('button', {
			name: 'Delete "Rush T-Shirt Order"',
		});

		expect(edit).toHaveClass('wpo-otd-edit-button');
		expect(remove).toHaveClass('wpo-otd-delete-button');
		for (const button of [edit, remove]) {
			expect(button.parentElement?.tagName).toBe('LI');
			expect(button.parentElement?.parentElement).toHaveClass(
				'wpo-otd-row-actions'
			);
		}
	});

	it('makes every control disabled, labelled and described by the hint', () => {
		renderPage();

		const controls = within(
			document.querySelector('.task-templates') as HTMLElement
		).getAllByRole('button');
		// Add template, then edit and delete on each of the three rows.
		expect(controls).toHaveLength(7);
		expect(controls[0]).toHaveTextContent('Add template');

		for (const control of controls) {
			expect(control).toHaveAttribute('aria-disabled', 'true');
			expect(control).not.toBeDisabled();
			expect(control).toHaveAccessibleName();
			expect(control).toHaveAccessibleDescription(HINT);
		}
	});

	it('shows the hint on hover and changes nothing on click', async () => {
		const { user } = renderPage();

		const add = screen.getByRole('button', { name: 'Add template' });
		const hint = document.getElementById(
			add.getAttribute('aria-describedby') as string
		);
		expect(hint).not.toHaveClass('is-visible');

		await user.hover(add);
		expect(hint).toHaveClass('is-visible');

		await user.click(add);
		await user.click(
			screen.getByRole('button', {
				name: 'Delete "Holiday Promo Setup"',
			})
		);

		expect(
			document.querySelectorAll('.task-templates-list > li')
		).toHaveLength(3);
		expect(screen.queryByRole('dialog')).not.toBeInTheDocument();
		expect(screen.getByTestId('path')).toHaveTextContent(
			'/task-manager/templates'
		);
	});

	it('links to Pro from a Pro card about task templates', () => {
		renderPage();

		const card = screen
			.getByRole('heading', { name: /^Task templates\s*Pro$/ })
			.closest('section') as HTMLElement;
		expect(card).toHaveAccessibleName(/^Task templates\s*Pro$/);
		expect(
			within(card).getByText(
				'Save the tasks you set up again and again as templates, then start any new task from one.'
			)
		).toBeInTheDocument();
		expect(
			within(card).getByRole('link', { name: /See what's in Pro/ })
		).toHaveAttribute('href', PRO_UPSELL_URL);
	});

	it('hides the Pro card when wpo_otd.task_templates_show_upsell returns false', () => {
		addFilter('wpo_otd.task_templates_show_upsell', 'test', () => false);

		renderPage();

		expect(
			screen.getByRole('heading', { name: 'Task templates', level: 3 })
		).toBeInTheDocument();
		expect(screen.queryByRole('link')).not.toBeInTheDocument();
	});

	it('renders the view wpo_otd.task_templates_view returns instead of the preview', () => {
		addFilter('wpo_otd.task_templates_view', 'test', () => (
			<p>Pro templates screen</p>
		));

		renderWithProviders(<TemplatesView />, {
			route: '/task-manager/templates',
		});

		expect(screen.getByText('Pro templates screen')).toBeInTheDocument();
		expect(
			screen.queryByRole('button', { name: 'Add template' })
		).not.toBeInTheDocument();
		expect(screen.queryByRole('link')).not.toBeInTheDocument();
		expect(
			screen.getByRole('heading', { name: 'Task templates', level: 2 })
		).toBeInTheDocument();
	});

	it('keeps the preview when wpo_otd.task_templates_view leaves it null', () => {
		const filter = jest.fn((view: React.ReactNode) => view);
		addFilter('wpo_otd.task_templates_view', 'test', filter);

		renderWithProviders(<TemplatesView />, {
			route: '/task-manager/templates',
		});

		expect(filter).toHaveBeenCalledWith(null);
		expect(
			screen.getByRole('button', { name: 'Add template' })
		).toBeInTheDocument();
	});
});

describe('Task Manager view tabs', () => {
	it('keeps the task search and wrapper names on the other views', async () => {
		mockArchive();
		renderPage('/task-manager/archive');
		await screen.findByText(/No archived tasks/i);

		expect(
			screen.getByRole('searchbox', { name: 'Search' })
		).toBeInTheDocument();
		expect(document.querySelector('.views > .view')).toHaveClass(
			'archive-view'
		);
	});
});
