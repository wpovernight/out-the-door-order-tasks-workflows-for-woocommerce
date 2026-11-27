import React from 'react';
import { render, screen } from '@testing-library/react';
import { addFilter } from '@wordpress/hooks';
import {
	ExtensionBoundary,
	runSlotFilter,
} from '@sdk/components/ExtensionSlot';

const HOOK = 'otd_test.slot';

describe('runSlotFilter', () => {
	let consoleError: jest.SpyInstance;
	beforeEach(() => {
		consoleError = jest
			.spyOn(console, 'error')
			.mockImplementation(() => {});
	});
	afterEach(() => consoleError.mockRestore());

	it('gives nothing when no filter is added', () => {
		expect(runSlotFilter(HOOK, {})).toBeNull();
	});

	it("gives the filter's element, text or number, the arguments passed on", () => {
		const filter = jest.fn(() => <span>Shown</span>);
		addFilter(HOOK, 'otd-test', filter);

		const content = runSlotFilter(HOOK, { id: 7 });

		expect(filter).toHaveBeenCalledWith(null, { id: 7 });
		render(<>{content}</>);
		expect(screen.getByText('Shown')).toBeInTheDocument();
	});

	it.each([
		['a text', 'Shown'],
		['a number', 3],
	])('gives %s', (_kind, value) => {
		addFilter(HOOK, 'otd-test', () => value);

		expect(runSlotFilter(HOOK, {})).toBe(value);
	});

	it.each([
		['undefined', undefined],
		['an empty text', ''],
		['an object', { label: 'x' }],
		['an array', [<span key="a">a</span>]],
		['a function', () => <span>a</span>],
		['true', true],
		['NaN', NaN],
	])('gives nothing for %s', (_kind, value) => {
		addFilter(HOOK, 'otd-test', () => value);

		expect(runSlotFilter(HOOK, {})).toBeNull();
	});

	it('gives nothing when the filter throws, and logs it', () => {
		addFilter(HOOK, 'otd-test', () => {
			throw new Error('Broken add-on');
		});

		expect(runSlotFilter(HOOK, {})).toBeNull();
		expect(consoleError).toHaveBeenCalledTimes(1);
	});
});

describe('ExtensionBoundary', () => {
	it('shows its content', () => {
		render(
			<ExtensionBoundary name="test">
				<span>Shown</span>
			</ExtensionBoundary>
		);

		expect(screen.getByText('Shown')).toBeInTheDocument();
	});

	it('shows nothing when its content fails while drawing, and the rest goes on', () => {
		const consoleError = jest
			.spyOn(console, 'error')
			.mockImplementation(() => {});
		const Broken = () => {
			throw new Error('Broken add-on');
		};

		render(
			<div>
				<ExtensionBoundary name="test">
					<Broken />
				</ExtensionBoundary>
				<span>Next to it</span>
			</div>
		);

		expect(screen.getByText('Next to it')).toBeInTheDocument();
		expect(consoleError).toHaveBeenCalledWith(
			'The test content failed:',
			expect.any(Error)
		);
		consoleError.mockRestore();
	});
});
