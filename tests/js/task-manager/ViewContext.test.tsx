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

const Switch = () => {
	const { setView } = useView();
	return (
		<button type="button" onClick={() => setView('kanban')}>
			Board
		</button>
	);
};

const Guard = ({ ask }: { ask: LeaveCheck }) => {
	useLeaveGuard(true, ask);
	return null;
};

describe('Task Manager view switch', () => {
	it('stays when a view guarding against leaving refuses', async () => {
		const ask = jest.fn(() => Promise.resolve(false));
		const { user } = renderWithProviders(
			<ViewProvider>
				<Switch />
				<Where />
				<Guard ask={ask} />
			</ViewProvider>,
			{ route: '/task-manager/templates' }
		);

		await user.click(screen.getByRole('button', { name: 'Board' }));

		await waitFor(() => expect(ask).toHaveBeenCalledTimes(1));
		expect(screen.getByTestId('path')).toHaveTextContent(
			'/task-manager/templates'
		);
	});
});
