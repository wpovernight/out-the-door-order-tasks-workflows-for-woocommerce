import React from 'react';
import { render, screen } from '@testing-library/react';
import { FieldOptionDropdown } from '@sdk';

describe('FieldOptionDropdown', () => {
	it('is described by the text it is given, and by nothing by default', () => {
		render(
			<>
				<FieldOptionDropdown
					placeholder="Status"
					options={[]}
					describedBy="refusal"
				/>
				<p id="refusal">Choose a status.</p>
				<FieldOptionDropdown placeholder="Priority" options={[]} />
			</>
		);

		expect(
			screen.getByRole('button', { name: 'Status' })
		).toHaveAccessibleDescription('Choose a status.');
		expect(
			screen.getByRole('button', { name: 'Priority' })
		).not.toHaveAttribute('aria-describedby');
	});
});
