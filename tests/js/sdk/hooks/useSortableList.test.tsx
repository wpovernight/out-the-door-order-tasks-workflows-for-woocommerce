import React, { useRef } from 'react';
import { act, fireEvent, render } from '@testing-library/react';
import { moveItem, useSortableItem, useSortableMonitor } from '@sdk';
import type { SortableItemState } from '@sdk';

type Data = Record<string | symbol, unknown>;
type Args = Record<string, (...args: never[]) => unknown> & {
	element?: HTMLElement;
	dragHandle?: HTMLElement;
};

const mockRegistered: {
	draggables: Args[];
	targets: Args[];
	monitors: Args[];
} = { draggables: [], targets: [], monitors: [] };
const registered = mockRegistered;

// The adapter needs real drag events, which jsdom does not fire: it is
// replaced by one that keeps what each hook registers, so a test can play
// the adapter's part.
jest.mock('@atlaskit/pragmatic-drag-and-drop/element/adapter', () => {
	const register =
		(list: 'draggables' | 'targets' | 'monitors') => (args: Args) => {
			mockRegistered[list].push(args);
			return () =>
				mockRegistered[list].splice(
					mockRegistered[list].indexOf(args),
					1
				);
		};

	// Like the real one, it marks the whole element draggable while set up.
	const draggable = (args: Args) => {
		args.element?.setAttribute('draggable', 'true');
		const unregister = register('draggables')(args);
		return () => {
			unregister();
			args.element?.removeAttribute('draggable');
		};
	};

	return {
		draggable,
		dropTargetForElements: register('targets'),
		monitorForElements: register('monitors'),
	};
});

type PreviewArgs = {
	nativeSetDragImage: unknown;
	getOffset?: unknown;
	render: (args: { container: HTMLElement }) => (() => void) | void;
};

const mockPreviews: PreviewArgs[] = [];

// The real one hands the browser a picture, which jsdom cannot take: the test
// plays its part with what the hook gives it.
jest.mock(
	'@atlaskit/pragmatic-drag-and-drop/element/set-custom-native-drag-preview',
	() => ({
		setCustomNativeDragPreview: (args: PreviewArgs) =>
			mockPreviews.push(args),
	})
);

const ROW_HEIGHT = 40;

/**
 * Give an element a row's box at this index, for the edge it is nearest to.
 *
 * @param element The element.
 * @param index   Its index in the list.
 */
const placeRow = (element: HTMLElement, index: number) => {
	const top = index * ROW_HEIGHT;
	element.getBoundingClientRect = () =>
		({
			top,
			bottom: top + ROW_HEIGHT,
			left: 0,
			right: 100,
			height: ROW_HEIGHT,
			width: 100,
			x: 0,
			y: top,
		}) as DOMRect;
};

const states: Record<string, SortableItemState> = {};

const Item = ({
	listId,
	id,
	index,
	disabled,
	withHandle,
	preview,
}: {
	listId: string;
	id: string;
	index: number;
	disabled?: boolean;
	withHandle?: boolean;
	preview?: (id: string) => React.ReactNode;
}) => {
	const element = useRef<HTMLLIElement>(null);
	const handle = useRef<HTMLSpanElement>(null);
	states[id] = useSortableItem({
		listId,
		id,
		index,
		element,
		handle: withHandle ? handle : undefined,
		disabled,
		preview: preview ? () => preview(id) : undefined,
	});

	return (
		<li ref={element} data-id={id}>
			{withHandle && <span ref={handle} data-handle={id} />}
			{id}
		</li>
	);
};

const List = ({
	listId = 'rules',
	ids,
	disabled,
	withHandle,
	preview,
	onMove = () => undefined,
}: {
	listId?: string;
	ids: string[];
	disabled?: boolean;
	withHandle?: boolean;
	preview?: (id: string) => React.ReactNode;
	onMove?: (from: number, to: number) => void;
}) => {
	useSortableMonitor({ listId, onMove });

	return (
		<ul>
			{ids.map((id, index) => (
				<Item
					key={id}
					listId={listId}
					id={id}
					index={index}
					disabled={disabled}
					withHandle={withHandle}
					preview={preview}
				/>
			))}
		</ul>
	);
};

const draggableOf = (id: string): Args => {
	const found = registered.draggables.find(
		(args) => args.element?.dataset.id === id
	);
	if (!found) {
		throw new Error(`${id} is not draggable`);
	}
	return found;
};

const targetOf = (id: string): Args => {
	const found = registered.targets.find(
		(args) => args.element?.dataset.id === id
	);
	if (!found) {
		throw new Error(`${id} takes no drops`);
	}
	return found;
};

/**
 * Play a drag of one item onto another's top or bottom edge, as the adapter
 * would: start, move over the target, drop.
 *
 * @param sourceId The dragged item.
 * @param targetId The item it is dropped on.
 * @param edge     The edge of the target it is nearest to.
 * @param during   Run while the item is over the target, before the drop.
 * @return The drop target's data.
 */
const drag = (
	sourceId: string,
	targetId: string,
	edge: 'top' | 'bottom',
	during: () => void = () => undefined
) => {
	const dragged = draggableOf(sourceId);
	const source = { data: dragged.getInitialData() as Data };
	const target = targetOf(targetId);
	const element = target.element as HTMLElement;
	const box = element.getBoundingClientRect();
	const input = {
		clientX: 50,
		clientY: 'top' === edge ? box.top + 2 : box.bottom - 2,
	};
	const self = {
		data: (target.getData as (args: unknown) => Data)({
			input,
			element,
		}),
	};
	const location = { current: { dropTargets: [self] } };

	act(() => {
		dragged.onDragStart();
	});
	act(() => {
		target.onDragEnter({ source, self } as never);
	});
	const over = { ...states };
	during();
	act(() => {
		for (const monitor of registered.monitors) {
			if (monitor.canMonitor({ source } as never)) {
				monitor.onDrop({ source, location } as never);
			}
		}
		target.onDrop({ source, self } as never);
		dragged.onDrop();
	});

	return over;
};

/**
 * Press a pointer button on an element. jsdom has no PointerEvent: a browser's
 * one is a MouseEvent too, which carries the button.
 *
 * @param target The element pressed.
 * @param button The button, the primary one by default.
 */
const press = (target: Element, button = 0) =>
	fireEvent(target, new MouseEvent('pointerdown', { bubbles: true, button }));

/**
 * Select the text of the whole list, the way a drag across rows would.
 */
const selectList = () => {
	const range = document.createRange();
	range.selectNodeContents(document.querySelector('ul') as HTMLElement);
	const selection = document.getSelection() as Selection;
	selection.removeAllRanges();
	selection.addRange(range);
};

const selectedText = () => String(document.getSelection());

const renderList = (props: React.ComponentProps<typeof List>) => {
	const result = render(<List {...props} />);
	document
		.querySelectorAll<HTMLElement>('li[data-id]')
		.forEach((element, index) => placeRow(element, index));
	return result;
};

beforeEach(() => {
	mockPreviews.length = 0;
	for (const id of Object.keys(states)) {
		delete states[id];
	}
});

describe('moveItem', () => {
	const list = ['a', 'b', 'c', 'd'];

	it.each([
		[0, 3, ['b', 'c', 'd', 'a']],
		[3, 0, ['d', 'a', 'b', 'c']],
		[1, 2, ['a', 'c', 'b', 'd']],
		[2, 1, ['a', 'c', 'b', 'd']],
	])('moves the item at %i to %i', (from, to, expected) => {
		expect(moveItem(list, from, to)).toEqual(expected);
	});

	it.each([
		['the same index', 2, 2],
		['a negative from', -1, 2],
		['a from past the end', 4, 0],
		['a to past the end', 0, 4],
		['a negative to', 1, -1],
		['a fraction', 0.5, 2],
	])('returns an unchanged copy for %s', (_name, from, to) => {
		const moved = moveItem(list, from, to);

		expect(moved).toEqual(list);
		expect(moved).not.toBe(list);
	});

	it('handles an empty and a one-item list', () => {
		expect(moveItem([], 0, 0)).toEqual([]);
		expect(moveItem(['a'], 0, 0)).toEqual(['a']);
	});

	it('never changes the list given', () => {
		const given = ['a', 'b', 'c'];
		moveItem(given, 0, 2);

		expect(given).toEqual(['a', 'b', 'c']);
	});
});

describe('useSortableItem and useSortableMonitor', () => {
	it.each([
		['down onto the bottom of the last', 'a', 'd', 'bottom', 0, 3],
		['down onto the top of a later one', 'a', 'c', 'top', 0, 1],
		['down onto the bottom of a later one', 'a', 'c', 'bottom', 0, 2],
		['up onto the top of the first', 'd', 'a', 'top', 3, 0],
		['up onto the bottom of an earlier one', 'd', 'a', 'bottom', 3, 1],
		['up onto the top of an earlier one', 'c', 'b', 'top', 2, 1],
	] as const)(
		'moves an item dragged %s',
		(_name, source, target, edge, from, to) => {
			const onMove = jest.fn();
			renderList({ ids: ['a', 'b', 'c', 'd'], onMove });

			const over = drag(source, target, edge);

			expect(onMove).toHaveBeenCalledTimes(1);
			expect(onMove).toHaveBeenCalledWith(from, to);
			expect(over[target].closestEdge).toBe(edge);
		}
	);

	it.each([
		['bottom of the item above it', 'b', 'a', 'bottom'],
		['top of the item below it', 'b', 'c', 'top'],
	] as const)(
		'neither moves nor shows a line for a drop on the %s',
		(_name, source, target, edge) => {
			const onMove = jest.fn();
			renderList({ ids: ['a', 'b', 'c'], onMove });

			const over = drag(source, target, edge);

			expect(onMove).not.toHaveBeenCalled();
			expect(over[target].closestEdge).toBeNull();
		}
	);

	it('marks the dragged item while it is dragged, and clears the line on drop', () => {
		renderList({ ids: ['a', 'b'] });

		act(() => {
			draggableOf('a').onDragStart();
		});
		expect(states.a.isDragging).toBe(true);
		expect(states.b.isDragging).toBe(false);

		drag('a', 'b', 'bottom');
		expect(states.a.isDragging).toBe(false);
		expect(states.b.closestEdge).toBeNull();
	});

	it('takes a drop from its own list only, never onto itself', () => {
		renderList({ ids: ['a', 'b'] });
		const ownSource = { data: draggableOf('a').getInitialData() as Data };

		expect(targetOf('b').canDrop({ source: ownSource } as never)).toBe(
			true
		);
		expect(targetOf('a').canDrop({ source: ownSource } as never)).toBe(
			false
		);

		const otherList = {
			data: { ...ownSource.data, listId: 'tasks', id: 'x' },
		};
		expect(targetOf('b').canDrop({ source: otherList } as never)).toBe(
			false
		);
		const { a: _a, ...plain } = { a: 1, listId: 'rules', id: 'x' };
		expect(
			targetOf('b').canDrop({ source: { data: plain } } as never)
		).toBe(false);
		expect(targetOf('b').canDrop({ source: { data: {} } } as never)).toBe(
			false
		);
	});

	it('leaves a drop in another list to that list', () => {
		const onRules = jest.fn();
		const onTasks = jest.fn();
		render(
			<>
				<List listId="rules" ids={['a', 'b']} onMove={onRules} />
				<List listId="tasks" ids={['x', 'y']} onMove={onTasks} />
			</>
		);
		document
			.querySelectorAll<HTMLElement>('li[data-id]')
			.forEach((element, index) => placeRow(element, index % 2));

		drag('x', 'y', 'bottom');

		expect(onTasks).toHaveBeenCalledWith(0, 1);
		expect(onRules).not.toHaveBeenCalled();
		expect(
			registered.monitors.filter((monitor) =>
				monitor.canMonitor({
					source: { data: draggableOf('x').getInitialData() },
				} as never)
			)
		).toHaveLength(1);
	});

	it('sets nothing up while disabled, and again once enabled', () => {
		const { rerender } = renderList({ ids: ['a', 'b'], disabled: true });

		expect(registered.draggables).toHaveLength(0);
		expect(registered.targets).toHaveLength(0);

		rerender(<List ids={['a', 'b']} />);
		expect(registered.draggables).toHaveLength(2);
		expect(registered.targets).toHaveLength(2);

		rerender(<List ids={['a', 'b']} disabled />);
		expect(registered.draggables).toHaveLength(0);
		expect(registered.targets).toHaveLength(0);
	});

	it('drags by the handle when one is given', () => {
		renderList({ ids: ['a'], withHandle: true });

		expect(draggableOf('a').dragHandle).toBe(
			document.querySelector('[data-handle="a"]')
		);
	});

	describe('with a handle', () => {
		const item = () =>
			document.querySelector('li[data-id="a"]') as HTMLElement;
		const handleOf = () =>
			document.querySelector('[data-handle="a"]') as HTMLElement;

		it('is draggable only while its handle is pressed', () => {
			renderList({ ids: ['a'], withHandle: true });
			expect(item().getAttribute('draggable')).toBe('false');

			press(handleOf());
			expect(item().getAttribute('draggable')).toBe('true');

			fireEvent.pointerUp(handleOf());
			expect(item().getAttribute('draggable')).toBe('false');
		});

		it('stops being draggable when the pointer is let go away from the handle', () => {
			renderList({ ids: ['a'], withHandle: true });

			press(handleOf());
			fireEvent.pointerUp(document.body);
			expect(item().getAttribute('draggable')).toBe('false');

			press(handleOf());
			fireEvent.pointerUp(window);
			expect(item().getAttribute('draggable')).toBe('false');
		});

		it('stops being draggable when the press is cancelled without a drag', () => {
			renderList({ ids: ['a'], withHandle: true });

			press(handleOf());
			fireEvent.pointerCancel(handleOf());
			expect(item().getAttribute('draggable')).toBe('false');
		});

		it('stays draggable through the cancel a starting drag causes, until the drop', () => {
			renderList({ ids: ['a', 'b'], withHandle: true });

			press(handleOf());
			fireEvent.dragStart(item());
			fireEvent.pointerCancel(handleOf());
			expect(item().getAttribute('draggable')).toBe('true');

			drag('a', 'b', 'bottom');
			expect(item().getAttribute('draggable')).toBe('false');

			// The next press starts afresh: a cancel without a drag ends it.
			press(handleOf());
			fireEvent.pointerCancel(handleOf());
			expect(item().getAttribute('draggable')).toBe('false');
		});

		it('stays undraggable when pressed away from the handle', () => {
			renderList({ ids: ['a'], withHandle: true });

			press(item());
			expect(item().getAttribute('draggable')).toBe('false');
		});

		it('empties a selection when its handle is pressed', () => {
			renderList({ ids: ['a', 'b'], withHandle: true });
			selectList();
			expect(selectedText()).toBe('ab');

			press(handleOf());
			expect(selectedText()).toBe('');
			expect(item().getAttribute('draggable')).toBe('true');
		});

		it('neither drags nor empties a selection on a press of another button', () => {
			renderList({ ids: ['a', 'b'], withHandle: true });
			selectList();

			press(handleOf(), 2);
			expect(selectedText()).toBe('ab');
			expect(item().getAttribute('draggable')).toBe('false');
		});

		it('leaves the selection alone when pressed away from the handle, or while disabled', () => {
			const { rerender } = renderList({
				ids: ['a', 'b'],
				withHandle: true,
			});
			selectList();
			press(item());
			expect(selectedText()).toBe('ab');

			rerender(<List ids={['a', 'b']} withHandle disabled />);
			selectList();
			press(handleOf());
			expect(selectedText()).toBe('ab');
		});

		it('stops being draggable once a drag ends', () => {
			renderList({ ids: ['a', 'b'], withHandle: true });

			press(handleOf());
			drag('a', 'b', 'bottom');
			expect(item().getAttribute('draggable')).toBe('false');
		});

		it('is not draggable at all while disabled, nor once unmounted', () => {
			const { rerender, unmount } = renderList({
				ids: ['a'],
				withHandle: true,
				disabled: true,
			});
			expect(item().hasAttribute('draggable')).toBe(false);
			press(handleOf());
			expect(item().hasAttribute('draggable')).toBe(false);

			rerender(<List ids={['a']} withHandle />);
			expect(item().getAttribute('draggable')).toBe('false');

			const element = item();
			const handle = handleOf();
			unmount();
			expect(element.hasAttribute('draggable')).toBe(false);
			press(handle);
			expect(element.hasAttribute('draggable')).toBe(false);
		});
	});

	it('drags from anywhere on the element without a handle', () => {
		renderList({ ids: ['a'] });
		const element = document.querySelector(
			'li[data-id="a"]'
		) as HTMLElement;
		expect(element.getAttribute('draggable')).toBe('true');

		press(element);
		fireEvent.pointerUp(element);
		expect(element.getAttribute('draggable')).toBe('true');
	});

	it('leaves the selection alone without a handle', () => {
		renderList({ ids: ['a', 'b'] });
		selectList();

		press(document.querySelector('li[data-id="a"]') as HTMLElement);
		expect(selectedText()).toBe('ab');
	});

	it('moves the right item when the list changed during the drag', () => {
		const onMove = jest.fn();
		const { rerender } = renderList({ ids: ['a', 'b', 'c', 'd'], onMove });

		// C is dragged over A's top edge; then B is removed before the drop.
		drag('c', 'a', 'top', () =>
			rerender(<List ids={['a', 'c', 'd']} onMove={onMove} />)
		);

		expect(onMove).toHaveBeenCalledTimes(1);
		expect(onMove).toHaveBeenCalledWith(1, 0);
	});

	it('moves the right item when one was added above the target during the drag', () => {
		const onMove = jest.fn();
		const { rerender } = renderList({ ids: ['a', 'b', 'c'], onMove });

		drag('a', 'c', 'bottom', () =>
			rerender(<List ids={['x', 'a', 'b', 'c']} onMove={onMove} />)
		);

		expect(onMove).toHaveBeenCalledWith(1, 3);
	});

	it.each([
		['the dragged item', 'c'],
		['the item it is over', 'a'],
	])(
		'ignores the drop when %s was removed during the drag',
		(_name, gone) => {
			const onMove = jest.fn();
			const { rerender } = renderList({ ids: ['a', 'b', 'c'], onMove });

			drag('c', 'a', 'top', () =>
				rerender(
					<List
						ids={['a', 'b', 'c'].filter((id) => id !== gone)}
						onMove={onMove}
					/>
				)
			);

			expect(onMove).not.toHaveBeenCalled();
		}
	);

	it('reads the index of each drag, so a moved item drags from where it is', () => {
		const onMove = jest.fn();
		const { rerender } = renderList({ ids: ['a', 'b', 'c'], onMove });

		rerender(<List ids={['c', 'a', 'b']} onMove={onMove} />);
		document
			.querySelectorAll<HTMLElement>('li[data-id]')
			.forEach((element, index) => placeRow(element, index));

		drag('a', 'b', 'bottom');
		expect(onMove).toHaveBeenCalledWith(1, 2);
	});

	it('stops watching and dragging once unmounted', () => {
		const { unmount } = renderList({ ids: ['a'] });
		unmount();

		expect(registered.draggables).toHaveLength(0);
		expect(registered.targets).toHaveLength(0);
		expect(registered.monitors).toHaveLength(0);
	});

	it('calls the newest move handler without watching again', () => {
		const first = jest.fn();
		const second = jest.fn();
		const { rerender } = renderList({ ids: ['a', 'b'], onMove: first });
		const monitors = [...registered.monitors];

		rerender(<List ids={['a', 'b']} onMove={second} />);
		expect(registered.monitors).toEqual(monitors);

		drag('a', 'b', 'bottom');
		expect(second).toHaveBeenCalledWith(0, 1);
		expect(first).not.toHaveBeenCalled();
	});

	it('leaves the browser its own picture of the item without a preview', () => {
		renderList({ ids: ['a'] });

		draggableOf('a').onGenerateDragPreview({
			nativeSetDragImage: jest.fn(),
		} as never);

		expect(mockPreviews).toHaveLength(0);
	});

	it('renders the preview while the browser takes its picture, and removes it after', () => {
		const nativeSetDragImage = jest.fn();
		renderList({
			ids: ['a', 'b'],
			preview: (id) => (
				<strong className="preview">{`Moving ${id}`}</strong>
			),
		});

		draggableOf('b').onGenerateDragPreview({
			nativeSetDragImage,
		} as never);

		expect(mockPreviews).toHaveLength(1);
		const [given] = mockPreviews;
		expect(given.nativeSetDragImage).toBe(nativeSetDragImage);
		expect(given.getOffset).toEqual(expect.any(Function));

		const container = document.createElement('div');
		document.body.append(container);
		// Not in act(): the browser takes its picture as soon as render returns.
		const actEnvironment = globalThis as {
			IS_REACT_ACT_ENVIRONMENT?: boolean;
		};
		actEnvironment.IS_REACT_ACT_ENVIRONMENT = false;
		const cleanup = given.render({ container });
		actEnvironment.IS_REACT_ACT_ENVIRONMENT = true;

		expect(container.querySelector('.preview')).toHaveTextContent(
			'Moving b'
		);

		act(() => {
			cleanup?.();
		});
		expect(container).toBeEmptyDOMElement();
		container.remove();
	});

	it('renders the newest preview without setting the item up again', () => {
		const { rerender } = renderList({
			ids: ['a'],
			preview: () => 'first',
		});
		const draggables = [...registered.draggables];

		rerender(<List ids={['a']} preview={() => 'second'} />);
		expect(registered.draggables).toEqual(draggables);

		draggableOf('a').onGenerateDragPreview({
			nativeSetDragImage: jest.fn(),
		} as never);
		const container = document.createElement('div');
		act(() => {
			mockPreviews[0].render({ container });
		});

		expect(container).toHaveTextContent('second');
	});
});
