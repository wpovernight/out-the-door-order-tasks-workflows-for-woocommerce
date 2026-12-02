import React from 'react';
import { screen, waitFor } from '@testing-library/react';
import { useLocation } from 'react-router-dom';
import { renderWithProviders } from '@otd-test-utils';
import { useLeaveGuard } from '@sdk';
import type { LeaveCheck } from '@sdk';
import { ViewProvider, useView } from '@taskManager/context/ViewContext';

const Where = () => (
	<output data-testid="path">{useLocation().pathname}</output>
);

/**
 * Buttons that switch the view, as the Task Manager's view tabs do.
 */
const Switches = () => {
	const { setView } = useView();
	return (
		<>
			<button type="button" onClick={() => setView('kanban')}>
				Board
			</button>
			<button type="button" onClick={() => setView('calendar')}>
				Calendar
			</button>
		</>
	);
};

const Guard = ({ ask }: { ask: LeaveCheck }) => {
	useLeaveGuard(true, ask);
	return null;
};

const renderHeader = (guard?: LeaveCheck) =>
	renderWithProviders(
		<ViewProvider>
			<Switches />
			<Where />
			{guard && <Guard ask={guard} />}
		</ViewProvider>,
		{ route: '/task-manager/templates' }
	);

const viewButton = (name: string) => screen.getByRole('button', { name });

describe('Task Manager view switch', () => {
	it('switches views at once when no view guards against leaving', async () => {
		const { user } = renderHeader();

		await user.click(viewButton('Board'));

		expect(screen.getByTestId('path')).toHaveTextContent(
			'/task-manager/kanban'
		);
	});

	it('stays when a view guarding against leaving refuses', async () => {
		const ask = jest.fn(() => Promise.resolve(false));
		const { user } = renderHeader(ask);

		await user.click(viewButton('Board'));

		await waitFor(() => expect(ask).toHaveBeenCalledTimes(1));
		expect(screen.getByTestId('path')).toHaveTextContent(
			'/task-manager/templates'
		);
	});

	it('switches once a view guarding against leaving lets it go', async () => {
		const ask = jest.fn(() => Promise.resolve(true));
		const { user } = renderHeader(ask);

		await user.click(viewButton('Calendar'));

		await waitFor(() =>
			expect(screen.getByTestId('path')).toHaveTextContent(
				'/task-manager/calendar'
			)
		);
		expect(ask).toHaveBeenCalledTimes(1);
	});
});
