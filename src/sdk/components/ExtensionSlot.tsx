import React from 'react';
import { applyFilters } from '@wordpress/hooks';

/**
 * What an add-on's filter gave for a slot, if it is something to show: an
 * element, a non-empty text or a number. Anything else, or a filter that
 * throws, shows nothing; a throw is logged.
 *
 * @param hookName The filter's name.
 * @param args     What the filter is given after the value.
 */
export const runSlotFilter = (
	hookName: string,
	args: object
): React.ReactElement | string | number | null => {
	let content: unknown;
	try {
		content = applyFilters(hookName, null, args);
	} catch (error) {
		console.error(`The ${hookName} filter failed:`, error);
		return null;
	}

	if (React.isValidElement(content)) {
		return content;
	}
	if ('string' === typeof content && '' !== content) {
		return content;
	}
	if ('number' === typeof content && Number.isFinite(content)) {
		return content;
	}
	return null;
};

interface ExtensionBoundaryProps {
	/** The slot's name, for the log. */
	name: string;
	children?: React.ReactNode;
}

interface ExtensionBoundaryState {
	failed: boolean;
}

/**
 * Holds an add-on's content: if it fails while drawing, it shows nothing
 * and the rest of the screen goes on.
 */
export class ExtensionBoundary extends React.Component<
	ExtensionBoundaryProps,
	ExtensionBoundaryState
> {
	state: ExtensionBoundaryState = { failed: false };

	static getDerivedStateFromError(): ExtensionBoundaryState {
		return { failed: true };
	}

	componentDidCatch(error: unknown): void {
		console.error(`The ${this.props.name} content failed:`, error);
	}

	render(): React.ReactNode {
		return this.state.failed ? null : this.props.children;
	}
}
